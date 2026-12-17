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
use Native\Desktop\Client\Client;
use Native\Desktop\Facades\Notification;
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
    protected function composeBody(string $subject, string $name, string $email, string $preview): string
    {
        $lines = [
            __('app.notification.label_subject') . ': ' . $subject,
        ];

        $sender = trim($this->senderLine($name, $email));

        if ($sender !== '') {
            $lines[] = __('app.notification.label_from') . ': ' . $sender;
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
        $response = app(Client::class)->post('notification', [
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
        $subject = (string) ($data['subject'] ?? '');
        $sender = (string) ($data['sender'] ?? '');
        $email = (string) ($data['sender_email'] ?? '');

        $title = $this->accountLabel($account);
        $body = $this->composeBody($subject !== '' ? $subject : __('app.notification.example_body'), $sender, $email, '');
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
            $avatar = $email !== '' ? app(AvatarCache::class)->forEmail($account, $email) : null;
            $path = $this->writeIconFile($avatar);

            if ($path !== null) {
                return $path;
            }

            // No fetched photo: use the same generated letter icon as the tabs.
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

        $ext = match ($avatar['mime'] ?? '') {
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
            $file = $dir . '/' . sha1($avatar['data']) . '.' . $ext;
            @file_put_contents($file, $avatar['data'], LOCK_EX);

            return is_file($file) ? $file : null;
        } catch (Throwable) {
            return null;
        }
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
