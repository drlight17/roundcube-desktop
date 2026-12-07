<?php

namespace App\Services\Mail;

use App\Events\Notifications\MailNotificationClicked;
use App\Models\Account;
use App\Models\Setting;
use Illuminate\Support\Str;
use Native\Desktop\Facades\Notification;
use Throwable;
use Webklex\PHPIMAP\Message;

class MailNotifier
{
    public function notify(Account $account, Message $message): void
    {
        if (!Setting::bool('notifications_enabled', true)) {
            return;
        }

        $from = $message->getFrom()[0] ?? null;
        $fromName = trim((string) ($from->personal ?? '')) ?: (string) ($from->mail ?? 'New mail');
        $subject = trim((string) $message->getSubject());

        if ($subject === '') {
            $subject = __('app.notification.no_subject');
        }

        $preview = $this->preview($message);
        $body = $account->name . ' — ' . $subject . ($preview !== '' ? "\n" . $preview : '');

        $reference = json_encode([
            'account_id' => $account->getKey(),
            'uid' => (int) $message->getUid(),
            'mailbox' => 'INBOX',
        ], JSON_THROW_ON_ERROR);

        try {
            Notification::title(Str::limit($fromName, 70, '…'))
                ->message(Str::limit($body, 240, '…'))
                ->reference($reference)
                ->event(MailNotificationClicked::class)
                ->show();
        } catch (Throwable $e) {
            report($e);
        }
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
