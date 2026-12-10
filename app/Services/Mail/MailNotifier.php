<?php

namespace App\Services\Mail;

use App\Events\Notifications\MailNotificationClicked;
use App\Models\Account;
use App\Models\Setting;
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

    public function notify(Account $account, Message $message, string $folder = 'INBOX'): void
    {
        if (!Setting::bool('notifications_enabled', true)) {
            return;
        }

        $from = $message->getFrom()[0] ?? null;
        $fromName = MimeText::decode((string) ($from->personal ?? '')) ?: (string) ($from->mail ?? 'New mail');
        $subject = MimeText::decode((string) $message->getSubject());

        if ($subject === '') {
            $subject = __('app.notification.no_subject');
        }

        $preview = $this->preview($message);
        $body = $account->name . ' — ' . $subject . ($preview !== '' ? "\n" . $preview : '');

        $reference = $this->reference($account, (int) $message->getUid(), $folder);

        try {
            $this->show(
                title: Str::limit($fromName, 70, '…'),
                body: Str::limit($body, 240, '…'),
                reference: $reference,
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
    protected function show(string $title, string $body, string $reference): void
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
            'icon' => $this->icon(),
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
     * Absolute path to the app logo, used as the notification icon.
     */
    protected function icon(): string
    {
        return public_path('images/app-icon.png');
    }

    /**
     * Reference carried back by the click and action events.
     */
    public function reference(Account $account, int $uid, string $folder = 'INBOX'): string
    {
        return json_encode([
            'account_id' => $account->getKey(),
            'uid' => $uid,
            'mailbox' => $folder,
        ], JSON_THROW_ON_ERROR);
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
