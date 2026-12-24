<?php

namespace App\Services\Roundcube;

use App\Models\Account;

class RoundcubeManager
{
    public function __construct(protected RoundcubeServer $server) {}

    public function url(Account $account, array $parameters = []): string
    {
        $port = $this->server->ensureRunning($account);

        $parameters = array_merge([
            '_desktop_token' => $account->desktop_token,
            '_desktop_account_id' => $account->getKey(),
        ], $parameters);

        return 'http://127.0.0.1:' . $port . '/?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public function cacheUrl(Account $account, array $parameters = []): string
    {
        $port = $this->server->ensureCacheRunning($account);

        $parameters = array_merge([
            '_desktop_token' => $account->desktop_token,
            '_desktop_account_id' => $account->getKey(),
        ], $parameters);

        return 'http://127.0.0.1:' . $port . '/?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Standalone message view: the exact URL Roundcube's "open in new window"
     * builds, so the message renders with only layout-content (no task menu,
     * sidebar or message list) and the full message toolbar.
     */
    public function messageUrl(Account $account, int $uid, string $mailbox = 'INBOX'): string
    {
        return $this->url($account, [
            '_task' => 'mail',
            '_mbox' => $mailbox,
            '_action' => 'show',
            '_uid' => $uid,
            '_extwin' => 1,
        ]);
    }
}
