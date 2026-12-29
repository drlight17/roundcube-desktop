<?php

namespace App\Services\Mail;

use App\Events\Notifications\MailNotificationClicked;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AvatarCache;
use App\Services\Desktop\ProviderIcon;
use App\Support\MimeText;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Throwable;
use Webklex\PHPIMAP\Message;

class MailNotifier
{
    public const ACTION_MARK_READ = 0;

    public const ACTION_DELETE = 1;

    public function __construct(protected ?MailActivityLog $activity = null) {}

    /**
     * @param  array<string, mixed>  $context
     */
    protected function log(string $event, array $context = []): void
    {
        ($this->activity ??= app(MailActivityLog::class))->log($event, $context);
    }

    public function notify(Account $account, Message $message, string $folder = 'INBOX'): void
    {
        if (!Setting::bool('notifications_enabled', true)) {
            $this->log('notify.skipped_disabled', [
                'account_id' => (int) $account->getKey(),
                'folder' => $folder,
            ]);

            return;
        }

        $from = $message->getFrom()[0] ?? null;
        $senderEmail = strtolower(trim((string) ($from->mail ?? '')));

        if ($senderEmail === '') {
            // Some servers return a display name only; read the raw From header.
            try {
                $raw = (string) ($message->getHeaderInfo()->from ?? '');
            } catch (\Throwable) {
                $raw = '';
            }

            if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $raw, $match)) {
                $senderEmail = strtolower($match[0]);
            }
        }

        $fromName = MimeText::decode((string) ($from->personal ?? '')) ?: ($senderEmail !== '' ? $senderEmail : 'New mail');
        $subject = MimeText::decode((string) $message->getSubject());

        if ($subject === '') {
            $subject = __('app.notification.no_subject');
        }

        $preview = $this->preview($message);
        $title = $this->accountLabel($account);
        $body = $this->composeBody($subject, $fromName, $senderEmail, $preview);

        $reference = $this->reference(
            $account,
            (int) $message->getUid(),
            $folder,
            $subject,
            $fromName,
            $senderEmail,
        );

        $icon = $this->senderIconPath($account, $senderEmail, $fromName);

        $this->log('notify.building', [
            'account_id' => (int) $account->getKey(),
            'folder' => $folder,
            'uid' => (int) $message->getUid(),
            'sender' => $fromName,
            'sender_email' => $senderEmail,
            'subject' => $subject,
            'title' => $title,
            'has_icon' => $icon !== null,
        ]);

        try {
            $this->show(
                title: (string) Str::limit($title, 70, '…'),
                body: (string) Str::limit($body, 240, '…'),
                reference: $reference,
                icon: $icon,
            );

            $this->storeLatest(
                $account,
                (string) Str::limit($title, 70, '…'),
                (string) Str::limit($body, 240, '…'),
                $reference,
                $icon,
            );

            $this->log('notify.shown', [
                'account_id' => (int) $account->getKey(),
                'folder' => $folder,
                'uid' => (int) $message->getUid(),
                'title' => (string) Str::limit($title, 70, '…'),
            ]);
        } catch (Throwable $e) {
            $this->log('notify.failed', [
                'account_id' => (int) $account->getKey(),
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    /**
     * Notification body with labelled lines: subject, sender and preview.
     * The account is the notification title, so it is not repeated here.
     * The body is capped at 240 characters, so the subject comes before the preview.
     */
    protected function composeBody(string $subject, string $name, string $email, string $preview, string $label = 'from'): string
    {
        $lines = [
            __('app.notification.label_subject') . ': ' . $subject,
        ];

        $sender = trim($this->senderLine($name, $email));

        if ($sender !== '') {
            $lines[] = __($label === 'to' ? 'app.notification.label_to' : 'app.notification.label_from') . ': ' . $sender;
        }

        if ($preview !== '') {
            $lines[] = $preview;
        }

        return implode("\n", $lines);
    }

    /**
     * The sender's name and address (for example "Name <addr>"), or just the
     * address when there is no display name. Empty when unknown.
     */
    protected function senderLine(string $name, string $email): string
    {
        $name = trim($name);
        $email = trim($email);

        if ($email === '' || strcasecmp($name, $email) === 0) {
            return $name;
        }

        return $name !== '' ? $name . ' <' . $email . '>' : $email;
    }

    /**
     * The account name or email shown in the notification body, per preference.
     */
    protected function accountLabel(Account $account): string
    {
        return Setting::get('notification_account_label', 'name') === 'email' && !empty($account->email)
            ? (string) $account->email
            : (string) $account->name;
    }

    /**
     * Show a sample notification so the user can check how notifications look
     * and that they are delivered on this desktop.
     */
    public function example(): void
    {
        $this->log('notify.example');
        $icon = Setting::bool('tab_sender_icons', true) ? $this->firstAccountIconPath() : $this->icon();

        try {
            $this->show(
                title: __('app.notification.example_title'),
                body: __('app.notification.example_body'),
                reference: 'example',
                icon: $icon,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Post the notification with the app logo and the mark-as-read and delete
     * buttons. The NativePHP builder has no icon or action-type support yet, so
     * the same endpoint is called directly with the extra fields.
     */
    protected function show(string $title, string $body, string $reference, ?string $icon = null): void
    {
        $base = rtrim((string) config('nativephp-internal.api_url', 'http://localhost:4000/api/'), '/');

        $response = Http::asJson()
            ->connectTimeout(2)
            ->timeout(5)
            ->withHeaders(['X-NativePHP-Secret' => (string) config('nativephp-internal.secret')])
            ->post($base . '/notification', [
                'reference' => $reference,
                'title' => $title,
                'body' => $body,
                'event' => MailNotificationClicked::class,
                'sound' => '',
                'silent' => false,
                'hasReply' => false,
                'replyPlaceholder' => '',
                'icon' => $icon ?: $this->icon(),
                'actions' => [
                    ['type' => 'button', 'text' => __('app.notification.mark_read')],
                    ['type' => 'button', 'text' => __('app.notification.delete')],
                ],
            ]);

        if ($response instanceof Response && $response->failed()) {
            report(new \RuntimeException('Notification endpoint returned ' . $response->status()));
        }
    }

    /**
     * Testing aid: show a notification for a message without waiting for mail.
     *
     * @param  array{uid: int, mailbox?: string, subject?: string, sender?: string, sender_email?: string}  $data
     */
    public function test(Account $account, array $data): void
    {
        $uid = (int) ($data['uid'] ?? 0);
        $mailbox = (string) ($data['mailbox'] ?? 'INBOX');
        $subject = MimeText::decode((string) ($data['subject'] ?? ''));
        $sender = MimeText::decode((string) ($data['sender'] ?? ''));
        $email = (string) ($data['sender_email'] ?? '');

        $title = $this->accountLabel($account);
        $role = (string) ($data['role'] ?? 'from') === 'to' ? 'to' : 'from';
        $body = $this->composeBody($subject !== '' ? $subject : __('app.notification.example_body'), $sender, $email, '', $role);
        $reference = $this->reference($account, $uid, $mailbox, $subject, $sender, $email);
        $icon = $this->senderIconPath($account, $email, $title);

        try {
            $this->show(
                title: (string) Str::limit($title, 70, '…'),
                body: (string) Str::limit($body, 240, '…'),
                reference: $reference,
                icon: $icon,
            );

            $this->storeLatest($account, (string) Str::limit($title, 70, '…'), (string) Str::limit($body, 240, '…'), $reference, $icon);

            try {
                app(\App\Services\Desktop\TrayManager::class)->refreshFromAccounts();
            } catch (Throwable) {
                // Tray refresh is best effort.
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function storeLatest(Account $account, string $title, string $body, string $reference, ?string $icon): void
    {
        Setting::set('notification.latest.' . $account->getKey(), json_encode([
            'title' => $title,
            'body' => $body,
            'reference' => $reference,
            'icon' => $icon,
            'at' => now()->toIso8601String(),
        ]));
    }

    /**
     * The last notification stored for an account, if any.
     *
     * @return array{title: string, body: string, reference: string, icon?: string, at?: string}|null
     */
    public function latest(Account $account): ?array
    {
        $raw = Setting::get('notification.latest.' . $account->getKey());
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) && !empty($data['title']) ? $data : null;
    }

    /**
     * Show a previously stored notification again.
     *
     * @param  array{title: string, body: string, reference: string, icon?: string}  $data
     */
    public function showStored(array $data): void
    {
        $icon = !empty($data['icon']) && is_file($data['icon']) ? $data['icon'] : null;

        try {
            $this->show(
                title: (string) $data['title'],
                body: (string) $data['body'],
                reference: (string) ($data['reference'] ?? ''),
                icon: $icon,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Sender avatar as a file path for the notification icon, or the app logo
     * when the sender has no cached avatar. Native notifications need a raster
     * file, so SVG avatars fall back to the app logo.
     */
    protected function senderIconPath(Account $account, string $email, ?string $label = null): string
    {
        if (!Setting::bool('tab_sender_icons', true)) {
            return $this->icon();
        }

        try {
            // Prefer cached fetched avatars, but if none is cached yet resolve it
            // now (LDAP/Gravatar/custom/domain icon) so the notification waits
            // for the real sender avatar instead of immediately showing a letter.
            $avatar = $email !== '' ? app(AvatarCache::class)->forEmail($account, $email, true) : null;
            $path = $this->writeIconFile($avatar);

            if ($path !== null) {
                return $path;
            }

            // No fetched photo available: use the same generated letter icon as the tabs.
            return $this->letterIconPath($label ?? $email, $email) ?? $this->icon();
        } catch (Throwable) {
            return $this->icon();
        }
    }

    /**
     * Render the generated letter avatar to a PNG for native notifications.
     */
    protected function letterIconPath(string $label, string $email): ?string
    {
        $name = $email === '' ? $label : '';
        $avatar = \App\Support\LetterAvatar::make($email !== '' ? $email : $label, $name, 128);

        return $this->writeIconFile($avatar);
    }

    /**
     * The first account's icon for the example notification, or the app logo
     * when it cannot be used.
     */
    protected function firstAccountIconPath(): string
    {
        try {
            $account = Account::query()->orderBy('sort_order')->orderBy('id')->first();

            if (!$account) {
                return $this->icon();
            }

            return $this->writeIconFile(app(ProviderIcon::class)->forAccount($account)) ?? $this->icon();
        } catch (Throwable) {
            return $this->icon();
        }
    }

    /**
     * Persist avatar bytes to a file the native notification can load. Only
     * raster formats are written; SVG returns null so the caller falls back.
     *
     * @param  array{data: string, mime: string}|null  $avatar
     */
    protected function writeIconFile(?array $avatar): ?string
    {
        if (!is_array($avatar) || empty($avatar['data'])) {
            return null;
        }

        $data = (string) $avatar['data'];
        $mime = (string) ($avatar['mime'] ?? '');

        // Native notifications need a raster image; ICO favicons (very common
        // domain icons) are converted to PNG here.
        if (in_array($mime, ['image/vnd.microsoft.icon', 'image/x-icon', 'image/ico'], true)) {
            $png = $this->icoToPng($data);

            if ($png === null) {
                return null;
            }

            $data = $png;
            $mime = 'image/png';
        }

        $ext = match ($mime) {
            'image/png' => 'png',
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => null,
        };

        if ($ext === null) {
            return null;
        }

        $dir = storage_path('app/notification-icons');

        try {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($dir, 0700, true);
            $file = $dir . '/' . sha1($data) . '.' . $ext;
            @file_put_contents($file, $data, LOCK_EX);

            return is_file($file) ? $file : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Convert an ICO file to PNG bytes. Handles PNG-compressed entries directly
     * and decodes 32/24-bit BMP entries (with the AND mask) through GD.
     */
    protected function icoToPng(string $ico): ?string
    {
        if (strlen($ico) < 22 || unpack('v', substr($ico, 0, 2))[1] !== 0 || unpack('v', substr($ico, 2, 2))[1] !== 1) {
            return null;
        }

        $count = unpack('v', substr($ico, 4, 2))[1] ?? 0;

        if ($count < 1) {
            return null;
        }

        $bmpChunk = null;
        $bmpWidth = -1;

        for ($i = 0; $i < $count; $i++) {
            $entry = substr($ico, 6 + $i * 16, 16);

            if (strlen($entry) !== 16) {
                break;
            }

            $width = ord($entry[0]) ?: 256;
            $size = unpack('V', substr($entry, 8, 4))[1] ?? 0;
            $offset = unpack('V', substr($entry, 12, 4))[1] ?? 0;

            if ($size <= 0 || $offset + $size > strlen($ico)) {
                continue;
            }

            $chunk = substr($ico, $offset, $size);

            if (str_starts_with($chunk, "\x89PNG\r\n\x1a\n")) {
                return $chunk;
            }

            $dibSize = strlen($chunk) >= 40 ? unpack('V', substr($chunk, 0, 4))[1] : 0;
            $bitCount = strlen($chunk) >= 16 ? unpack('v', substr($chunk, 14, 2))[1] : 0;
            $compression = strlen($chunk) >= 20 ? unpack('V', substr($chunk, 16, 4))[1] : 0;

            if ($dibSize < 40 || $compression !== 0 || !in_array($bitCount, [24, 32], true)) {
                continue;
            }

            if ($width > $bmpWidth) {
                $bmpWidth = $width;
                $bmpChunk = $chunk;
            }
        }

        return $bmpChunk !== null ? $this->icoBmpToPng($bmpChunk) : null;
    }

    protected function icoBmpToPng(string $chunk): ?string
    {
        if (!function_exists('imagecreatetruecolor') || strlen($chunk) < 40) {
            return null;
        }

        $headerSize = unpack('V', substr($chunk, 0, 4))[1] ?? 40;
        $width = unpack('V', substr($chunk, 4, 4))[1] ?? 0;
        $heightDouble = unpack('V', substr($chunk, 8, 4))[1] ?? 0;
        $bitCount = unpack('v', substr($chunk, 14, 2))[1] ?? 0;
        $compression = unpack('V', substr($chunk, 16, 4))[1] ?? 0;
        $height = intdiv($heightDouble, 2);

        if ($width < 1 || $height < 1 || $width > 512 || $height > 512 || $compression !== 0 || !in_array($bitCount, [24, 32], true)) {
            return null;
        }

        $pixelOffset = $headerSize;
        $pixelStride = $bitCount === 32 ? $width * 4 : ((int) (($width * 3 + 3) / 4)) * 4;
        $pixelLength = $pixelStride * $height;

        if ($pixelOffset + $pixelLength > strlen($chunk)) {
            return null;
        }

        $maskStride = ((int) (($width + 31) / 32)) * 4;
        $maskOffset = $pixelOffset + $pixelLength;
        $hasMask = $maskOffset + $maskStride * $height <= strlen($chunk);

        $alphaAllZero = true;

        if ($bitCount === 32) {
            for ($y = 0; $y < $height && $alphaAllZero; $y++) {
                $row = $pixelOffset + $y * $pixelStride;

                for ($x = 0; $x < $width; $x++) {
                    if (ord($chunk[$row + $x * 4 + 3]) !== 0) {
                        $alphaAllZero = false;
                        break;
                    }
                }
            }
        }

        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        for ($y = 0; $y < $height; $y++) {
            $sourceRow = $height - 1 - $y;
            $row = $pixelOffset + $sourceRow * $pixelStride;
            $maskRow = $maskOffset + $sourceRow * $maskStride;

            for ($x = 0; $x < $width; $x++) {
                if ($bitCount === 32) {
                    $p = $row + $x * 4;
                    $blue = ord($chunk[$p]);
                    $green = ord($chunk[$p + 1]);
                    $red = ord($chunk[$p + 2]);
                    $alpha = ord($chunk[$p + 3]);

                    if ($alphaAllZero && $hasMask) {
                        $transparent = (ord($chunk[$maskRow + ($x >> 3)]) >> (7 - ($x & 7))) & 1;
                        $alpha = $transparent ? 0 : 255;
                    }
                } else {
                    $p = $row + $x * 3;
                    $blue = ord($chunk[$p]);
                    $green = ord($chunk[$p + 1]);
                    $red = ord($chunk[$p + 2]);
                    $alpha = 255;

                    if ($hasMask) {
                        $transparent = (ord($chunk[$maskRow + ($x >> 3)]) >> (7 - ($x & 7))) & 1;
                        $alpha = $transparent ? 0 : 255;
                    }
                }

                $gdAlpha = 127 - (int) round($alpha * 127 / 255);
                $color = imagecolorallocatealpha($image, $red, $green, $blue, $gdAlpha);
                imagesetpixel($image, $x, $y, $color);
            }
        }

        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);

        return is_string($png) && $png !== '' ? $png : null;
    }

    /**
     * Absolute path to the app logo, used as the notification icon.
     */
    protected function icon(): string
    {
        return public_path('images/app-icon.png');
    }

    /**
     * Reference carried back by the click and action events.
     */
    public function reference(
        Account $account,
        int $uid,
        string $folder = 'INBOX',
        ?string $subject = null,
        ?string $sender = null,
        ?string $senderEmail = null,
    ): string {
        return json_encode(array_filter([
            'account_id' => $account->getKey(),
            'uid' => $uid,
            'mailbox' => $folder,
            'subject' => $subject !== null && $subject !== '' ? $subject : null,
            'sender' => $sender !== null && $sender !== '' ? $sender : null,
            'sender_email' => $senderEmail !== null && $senderEmail !== '' ? $senderEmail : null,
        ], fn ($value) => $value !== null), JSON_THROW_ON_ERROR);
    }

    protected function preview(Message $message): string
    {
        $text = trim((string) $message->getTextBody());

        if ($text === '') {
            $text = strip_tags((string) $message->getHTMLBody());
        }

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim(Str::limit($text, 140, '…'));
    }
}
