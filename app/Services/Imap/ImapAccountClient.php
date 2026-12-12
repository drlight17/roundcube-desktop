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
    public function fetch(Account $account, int $limit = 50, bool $allFolders = true): array
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $inbox = $client->getFolder('INBOX');

            if (!$inbox) {
                throw new \RuntimeException('The INBOX folder could not be opened.');
            }

            // New-mail detection covers the same folders as the unread counter,
            // so mail filed into a custom folder still notifies.
            $messages = [];

            foreach ($this->unseenFolders($client, $allFolders) as $folder) {
                try {
                    $found = $folder->search()
                        ->unseen()
                        ->setFetchBody(false)
                        ->setFetchOrderDesc()
                        ->limit($limit)
                        ->get();
                } catch (\Throwable) {
                    // A folder that cannot be searched must not hide the others.
                    continue;
                }

                foreach ($found as $message) {
                    $messages[] = ['folder' => $folder->path, 'message' => $message];
                }
            }

            return [
                'unread' => $allFolders ? $this->countUnread($client) : $this->inboxUnread($inbox),
                'messages' => $messages,
            ];
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    /**
     * Selectable folders that count as mail (INBOX always included).
     *
     * @return array<int, \Webklex\PHPIMAP\Folder>
     */
    protected function unseenFolders(Client $client, bool $allFolders): array
    {
        $inbox = $client->getFolder('INBOX');
        $folders = [$inbox];

        if (!$allFolders) {
            return array_filter($folders);
        }

        try {
            foreach ($client->getFolders(false) as $folder) {
                if ($folder->no_select || $folder->path === $inbox?->path || $this->isExcludedFolder($folder)) {
                    continue;
                }

                $folders[] = $folder;
            }
        } catch (\Throwable) {
            // Fall back to INBOX when the folder list is unavailable.
        }

        return array_values(array_filter($folders));
    }

    public function fetchMessage(Account $account, int $uid, string $folder = 'INBOX'): ?\Webklex\PHPIMAP\Message
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $folder = $client->getFolderByPath($folder);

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
     * Load messages by folder and UID. Each entry is [folder path, uid].
     *
     * @param  array<int, array{0: string, 1: int}>  $refs
     * @return array<int, array{folder: string, message: \Webklex\PHPIMAP\Message}>
     */
    public function fetchMessages(Account $account, array $refs): array
    {
        if ($refs === []) {
            return [];
        }

        $client = $this->client($account);

        try {
            $client->connect();

            $messages = [];

            foreach ($refs as [$path, $uid]) {
                $folder = $client->getFolderByPath($path);

                if (!$folder) {
                    continue;
                }

                $message = $folder->query()->getMessageByUid((int) $uid);

                if ($message) {
                    $messages[] = ['folder' => $path, 'message' => $message];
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
     * Mark one INBOX message as read on the server.
     */
    public function markRead(Account $account, string $folder, int $uid): bool
    {
        return $this->withMessage($account, $folder, $uid, function (\Webklex\PHPIMAP\Message $message) {
            $message->setFlag('Seen');

            return true;
        });
    }

    /**
     * Move one INBOX message to the Trash folder, so it stays recoverable.
     */
    public function delete(Account $account, string $folder, int $uid): bool
    {
        return $this->withMessage($account, $folder, $uid, function (\Webklex\PHPIMAP\Message $message) use ($account) {
            $client = $this->client($account);
            $trash = $this->trashFolder($client);

            if ($trash === null) {
                return false;
            }

            $message->move($trash->path);

            return true;
        });
    }

    /**
     * @param  callable(\Webklex\PHPIMAP\Message): bool  $action
     */
    protected function withMessage(Account $account, string $path, int $uid, callable $action): bool
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $folder = $client->getFolderByPath($path);

            if (!$folder) {
                return false;
            }

            $message = $folder->query()->getMessageByUid($uid);

            return $message ? (bool) $action($message) : false;
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    protected function trashFolder(Client $client): ?\Webklex\PHPIMAP\Folder
    {
        foreach ($client->getFolders(false) as $folder) {
            $name = strtolower(trim($folder->name !== '' ? $folder->name : $folder->path));

            if (in_array($name, ['trash', 'deleted', 'deleted items', 'deleted messages'], true)) {
                return $folder;
            }
        }

        return $client->getFolder('Trash');
    }

    protected function inboxUnread(\Webklex\PHPIMAP\Folder $folder): int
    {
        try {
            return (int) ($folder->getStatus()['unseen'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Sum unread messages across real mail folders. Trash, drafts, sent,
     * outbox, archive, and templates are excluded because their unread state
     * does not represent mail waiting to be read.
     */
    protected function countUnread(Client $client): int
    {
        $total = 0;

        try {
            foreach ($client->getFolders(false) as $folder) {
                if ($folder->no_select || $this->isExcludedFolder($folder)) {
                    continue;
                }

                try {
                    $total += (int) ($folder->getStatus()['unseen'] ?? 0);
                } catch (\Throwable) {
                    // Some servers expose namespace nodes that cannot be selected.
                }
            }
        } catch (\Throwable) {
            try {
                return (int) ($client->getFolder('INBOX')?->getStatus()['unseen'] ?? 0);
            } catch (\Throwable) {
                return 0;
            }
        }

        return $total;
    }

    protected function isExcludedFolder(\Webklex\PHPIMAP\Folder $folder): bool
    {
        return $this->isExcludedFolderName($folder->name !== '' ? $folder->name : $folder->path);
    }

    public function isExcludedFolderName(string $name): bool
    {
        $value = strtolower(trim($name));
        $segments = preg_split('#[/.]#', $value) ?: [$value];
        $leaf = trim((string) end($segments));

        $excluded = [
            'trash',
            'deleted',
            'deleted items',
            'deleted messages',
            'drafts',
            'draft',
            'sent',
            'sent items',
            'sent mail',
            'sent messages',
            'outbox',
            'archive',
            'all mail',
            'templates',
        ];

        return in_array($leaf, $excluded, true);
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
