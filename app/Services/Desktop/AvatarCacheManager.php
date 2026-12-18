<?php

namespace App\Services\Desktop;

use App\Jobs\ResolveTabSenderJob;
use App\Jobs\WarmAvatarCacheJob;
use App\Models\Account;
use App\Models\WindowTab;
use App\Services\Roundcube\AppPaths;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Clears every cached sender avatar (LDAP photos, Gravatar/custom photos,
 * domain icons, generated letters, notification icons) together with their
 * lookup markers, then queues a fresh background build for open tabs.
 */
class AvatarCacheManager
{
    public function __construct(
        protected AppPaths $paths,
        protected AvatarCache $avatars,
    ) {}

    /**
     * @return array{directories: int, tabs: int}
     */
    public function clearAndRebuild(): array
    {
        $accounts = Account::query()->get();
        $directories = [
            storage_path('app/ldap-avatars'),
            storage_path('app/letter-avatars'),
            storage_path('app/notification-icons'),
            storage_path('app/sender-icons'),
        ];

        foreach ($accounts as $account) {
            $temp = $this->paths->accountTempDir($account);

            foreach (['desktop-avatars', 'desktop-avatar-domains', 'ldap-photos'] as $sub) {
                $directories[] = $temp . DIRECTORY_SEPARATOR . $sub;
            }
        }

        $removed = 0;

        foreach (array_values(array_unique($directories)) as $dir) {
            try {
                if (is_dir($dir)) {
                    File::deleteDirectory($dir);
                    $removed++;
                }
            } catch (Throwable) {
                // Best effort.
            }
        }

        app(AvatarProgress::class)->reset('preparing');

        $tabsQueued = 0;
        $queuedEmails = [];

        // Senders visible in each account's last mailbox view (no open tab needed).
        foreach ($accounts as $account) {
            $raw = \App\Models\Setting::get('mailbox_state.' . $account->getKey(), '');
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

            if (!is_array($state) || !is_array($state['emails'] ?? null)) {
                continue;
            }

            foreach ($state['emails'] as $email) {
                $email = strtolower(trim((string) $email));

                if ($email === '') {
                    continue;
                }

                $key = $account->getKey() . '|' . $email;

                if (isset($queuedEmails[$key])) {
                    continue;
                }

                $queuedEmails[$key] = true;
                $this->avatars->queueRefresh($account, $email);
                $tabsQueued++;
            }
        }

        foreach (WindowTab::query()->with('account')->get() as $tab) {
            $params = (array) $tab->params;
            $dirty = false;

            // Forget failed-lookup markers so resolution is retried.
            if (array_key_exists('sender_checked_at', $params)) {
                unset($params['sender_checked_at']);
                $dirty = true;
            }

            if ($dirty) {
                $tab->forceFill(['params' => $params])->save();
            }

            if (!$tab->account) {
                continue;
            }

            $email = strtolower(trim((string) ($params['sender_email'] ?? '')));

            if ($email !== '') {
                $key = $tab->account->getKey() . '|' . $email;

                if (!isset($queuedEmails[$key])) {
                    $queuedEmails[$key] = true;
                    $this->avatars->queueRefresh($tab->account, $email);
                    $tabsQueued++;
                }
            } else {
                try {
                    ResolveTabSenderJob::dispatch((int) $tab->getKey());
                    $tabsQueued++;
                } catch (Throwable) {
                    // Best effort.
                }
            }
        }

        try {
            WarmAvatarCacheJob::dispatch();
        } catch (Throwable) {
            // The watcher will also dispatch it on its next cycle.
        }

        return ['directories' => $removed, 'tabs' => $tabsQueued];
    }
}
