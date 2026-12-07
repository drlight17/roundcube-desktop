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
        ], $parameters);

        return 'http://127.0.0.1:' . $port . '/?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public function messageUrl(Account $account, int $uid, string $mailbox = 'INBOX'): string
    {
        $target = http_build_query([
            '_task' => 'mail',
            '_mbox' => $mailbox,
            '_action' => 'show',
            '_uid' => $uid,
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->url($account, [
            '_task' => 'mail',
            '_mbox' => $mailbox,
            '_action' => 'show',
            '_uid' => $uid,
            '_desktop_target' => $target,
        ]);
    }
}
