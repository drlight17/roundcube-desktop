<?php

namespace App\Jobs;

use App\Models\WindowTab;
use App\Services\Imap\ImapAccountClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the sender of a message tab over IMAP and stores it on the tab, so the
 * tab can show the sender photo. Runs on the queue: an IMAP round-trip must
 * never delay an icon request or the UI that is waiting on it.
 */
class ResolveTabSenderJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 60;

    public function __construct(public int $tabId)
    {
        $this->onQueue('ui');
    }

    public function handle(ImapAccountClient $imap): void
    {
        $tab = WindowTab::query()->find($this->tabId);

        if (!$tab || !$tab->account) {
            return;
        }

        $mailbox = (string) ($tab->params['mailbox'] ?? 'INBOX');
        $params = (array) $tab->params;

        try {
            $message = $imap->fetchMessage($tab->account, (int) ($params['uid'] ?? 0), $mailbox);
            $from = $message?->getFrom()[0] ?? null;
            $email = strtolower(trim((string) ($from?->mail ?? '')));
            $name = trim((string) ($from?->personal ?? ''));

            if ($email === '') {
                $params['sender_checked_at'] = time();
                $tab->forceFill(['params' => $params])->save();

                return;
            }

            $params['sender_email'] = $email;
            unset($params['sender_checked_at']);

            $tab->forceFill([
                'params' => $params,
                'subtitle' => $tab->subtitle ?: ($name === '' ? null : Str::limit(\App\Support\MimeText::decode($name), 80, '…')),
            ])->save();

            app(\App\Services\Desktop\AvatarCache::class)->queueRefresh($tab->account, $email);
        } catch (Throwable) {
            // Retried after the back-off recorded below, on the next icon request.
            $params['sender_checked_at'] = time();
            $tab->forceFill(['params' => $params])->save();
        }
    }
}
