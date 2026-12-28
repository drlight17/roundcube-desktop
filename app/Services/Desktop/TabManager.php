<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Models\Setting;
use App\Models\WindowTab;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

class TabManager
{
    public const MAX_TABS = 20;

    public const MAX_CLOSED = 5;

    public function messageKey(Account $account, int $uid, string $mailbox): string
    {
        return 'message:' . $account->getKey() . ':' . $mailbox . ':' . $uid;
    }

    public function openMessage(Account $account, int $uid, string $mailbox = 'INBOX', ?string $subject = null, ?string $sender = null, ?string $senderEmail = null, ?bool $flagged = null, ?bool $spam = null): WindowTab
    {
        $key = $this->messageKey($account, $uid, $mailbox);
        $tab = WindowTab::query()->where('key', $key)->first();
        $params = [
            'uid' => $uid,
            'mailbox' => $mailbox,
        ];

        if ($senderEmail !== null && $senderEmail !== '') {
            $params['sender_email'] = $senderEmail;
        } elseif (is_array($tab?->params) && !empty($tab->params['sender_email'])) {
            $params['sender_email'] = $tab->params['sender_email'];
        }

        if ($flagged !== null) {
            $params['flagged'] = $flagged;
        } elseif (is_array($tab?->params) && !empty($tab->params['flagged'])) {
            $params['flagged'] = true;
        }

        if ($spam !== null) {
            $params['spam'] = $spam;
        } elseif (is_array($tab?->params) && !empty($tab->params['spam'])) {
            $params['spam'] = true;
        }

        if ($tab === null) {
            $tab = WindowTab::query()->create([
                'account_id' => $account->getKey(),
                'key' => $key,
                'title' => $this->limit($subject ?: __('app.tabs.no_subject')),
                'subtitle' => $this->limit($sender),
                'params' => $params,
                'sort_order' => ((int) WindowTab::query()->max('sort_order')) + 1,
            ]);
        } else {
            $tab->forceFill([
                'title' => $this->limit($subject ?: $tab->title ?: __('app.tabs.no_subject')),
                'subtitle' => $this->limit($sender),
                'params' => $params,
            ])->save();
        }

        return $tab;
    }

    public function close(WindowTab $tab, bool $remember = true): void
    {
        if ($remember) {
            $this->pushClosed($tab);
        }

        $tab->delete();
    }

    /**
     * Drop recently-closed entries for a message that was removed, so it cannot
     * be restored from the recent list.
     */
    public function forgetClosedMessage(int $accountId, string $mailbox, int $uid): void
    {
        $closed = collect($this->closedTabs())
            ->reject(function ($item) use ($accountId, $mailbox, $uid) {
                $params = (array) ($item['params'] ?? []);

                return (int) ($item['account_id'] ?? 0) === $accountId
                    && (string) ($params['mailbox'] ?? 'INBOX') === $mailbox
                    && (int) ($params['uid'] ?? 0) === $uid;
            })
            ->values()
            ->all();

        $this->storeClosed($closed);
    }

    public function closeOthers(WindowTab $tab): void
    {
        WindowTab::query()->where('id', '!=', $tab->id)->get()
            ->each(fn (WindowTab $other) => $this->close($other));
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function reorder(array $keys): void
    {
        $position = 0;

        foreach ($keys as $key) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            WindowTab::query()->where('key', $key)->update(['sort_order' => $position++]);
        }
    }

    /**
     * @return Collection<int, WindowTab>
     */
    public function all(): Collection
    {
        return WindowTab::query()->orderBy('sort_order')->orderBy('id')->get()
            ->sort(function (WindowTab $a, WindowTab $b) {
                $aPinned = !empty($a->params['pinned']) ? 0 : 1;
                $bPinned = !empty($b->params['pinned']) ? 0 : 1;

                return [$aPinned, (int) $a->sort_order, (int) $a->id]
                    <=> [$bPinned, (int) $b->sort_order, (int) $b->id];
            })
            ->values();
    }

    public function setPinned(WindowTab $tab, bool $pinned): WindowTab
    {
        $params = (array) $tab->params;

        if ($pinned) {
            $params['pinned'] = true;
        } else {
            unset($params['pinned']);
        }

        $tab->forceFill(['params' => $params])->save();

        return $tab;
    }

    /**
     * @return array<int, array{key: string, title: ?string, subtitle: ?string, account_id: int, params: array}>
     */
    public function closedTabs(): array
    {
        try {
            $decoded = json_decode((string) Setting::get('closed_tabs', '[]'), true);
        } catch (Throwable) {
            $decoded = [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    public function restore(string $key): ?WindowTab
    {
        $entry = collect($this->closedTabs())->firstWhere('key', $key);

        if (!$entry || empty($entry['account_id'])) {
            return null;
        }

        $account = Account::query()->find($entry['account_id']);

        if (!$account) {
            return null;
        }

        $this->storeClosed(
            collect($this->closedTabs())->reject(fn ($item) => ($item['key'] ?? null) === $key)->values()->all()
        );

        return WindowTab::query()->firstOrCreate(
            ['key' => $key],
            [
                'account_id' => $account->getKey(),
                'title' => $entry['title'] ?? null,
                'subtitle' => $entry['subtitle'] ?? null,
                'params' => $entry['params'] ?? ['uid' => 0, 'mailbox' => 'INBOX'],
                'sort_order' => ((int) WindowTab::query()->max('sort_order')) + 1,
            ],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $closed
     */
    protected function storeClosed(array $closed): void
    {
        try {
            Setting::set('closed_tabs', json_encode(array_slice($closed, 0, self::MAX_CLOSED)));
        } catch (Throwable) {
            // Closing tabs must not fail when settings are unavailable.
        }
    }

    protected function pushClosed(WindowTab $tab): void
    {
        $closed = collect($this->closedTabs())
            ->reject(fn ($item) => ($item['key'] ?? null) === $tab->key)
            ->prepend([
                'key' => $tab->key,
                'title' => $tab->title,
                'subtitle' => $tab->subtitle,
                'account_id' => (int) $tab->account_id,
                'params' => $tab->params,
            ])
            ->take(self::MAX_CLOSED)
            ->values()
            ->all();

        $this->storeClosed($closed);
    }

    protected function limit(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Str::limit(\App\Support\MimeText::decode($value), 80, '…');
    }
}
