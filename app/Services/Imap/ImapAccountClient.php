<?php

namespace App\Services\Imap;

use App\Models\Account;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Support\FolderCollection;
use Webklex\PHPIMAP\Support\MessageCollection;

class ImapAccountClient
{
    /**
     * @return array{unread: int, messages: MessageCollection}
     */
    public function fetch(Account $account, int $limit = 50): array
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $folder = $client->getFolder('INBOX');

            if (!$folder) {
                throw new \RuntimeException('The INBOX folder could not be opened.');
            }

            $unread = $folder->search()->unseen()->setFetchBody(false)->count();

            $messages = $folder->search()
                ->unseen()
                ->setFetchBody(false)
                ->setFetchOrderDesc()
                ->limit($limit)
                ->get();

            return ['unread' => $unread, 'messages' => $messages];
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    public function fetchMessage(Account $account, int $uid): ?\Webklex\PHPIMAP\Message
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $folder = $client->getFolder('INBOX');

            if (!$folder) {
                return null;
            }

            return $folder->query()->getMessageByUid($uid);
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    /**
     * @param  array<int>  $uids
     * @return array<int, \Webklex\PHPIMAP\Message>
     */
    public function fetchMessages(Account $account, array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        $client = $this->client($account);

        try {
            $client->connect();
            $folder = $client->getFolder('INBOX');

            if (!$folder) {
                return [];
            }

            $messages = [];

            foreach ($uids as $uid) {
                $message = $folder->query()->getMessageByUid((int) $uid);

                if ($message) {
                    $messages[(int) $uid] = $message;
                }
            }

            return $messages;
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    /**
     * @param  array{host: string, port: int, encryption: string, username: string, password: string, verify_tls?: bool}  $settings
     */
    public function test(array $settings): void
    {
        $client = $this->clientFromArray($settings);

        try {
            $client->connect();
            $folders = $client->getFolders(false);

            if (!$folders instanceof FolderCollection || $folders->count() === 0) {
                throw new \RuntimeException('Connected, but no mailboxes were returned.');
            }
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    protected function client(Account $account): Client
    {
        return $this->clientFromArray([
            'host' => $account->imap_host,
            'port' => $account->imap_port,
            'encryption' => $account->imap_encryption,
            'username' => $account->imap_username,
            'password' => $account->imap_password,
            'verify_tls' => $account->imap_verify_tls,
        ]);
    }

    protected function clientFromArray(array $settings): Client
    {
        return (new ClientManager())->make([
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'encryption' => match ($settings['encryption']) {
                'ssl' => 'ssl',
                'starttls' => 'starttls',
                default => 'notls',
            },
            'validate_cert' => (bool) ($settings['verify_tls'] ?? true),
            'username' => $settings['username'],
            'password' => $settings['password'],
            'protocol' => 'imap',
            'timeout' => 20,
            'authentication' => null,
        ]);
    }
}
