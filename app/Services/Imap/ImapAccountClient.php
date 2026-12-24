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
     * Scan folders for unseen mail. When $onFolder is given it is called after
     * each folder is scanned, so new mail can be notified immediately instead of
     * waiting for the remaining folders. The connection stays open for that
     * callback so message bodies can be fetched without reconnecting.
     *
     * @param  callable(string, MessageCollection, Client): void|null  $onFolder
     * @return array{unread: int, messages: MessageCollection}
     */
    public function fetch(Account $account, int $limit = 50, bool $allFolders = true, ?callable $onFolder = null): array
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $inbox = $client->getFolder('INBOX');

            if (!$inbox) {
                throw new \RuntimeException('The INBOX folder could not be opened.');
            }

            $messages = [];
            $unread = 0;

            // New-mail detection and the unread counter share one folder pass:
            // each folder is searched once (INBOX first) and its unseen count
            // comes from that search, falling back to STATUS only when capped.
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
                    try {
                        $unread += (int) ($folder->getStatus()['unseen'] ?? 0);
                    } catch (\Throwable) {
                        // Skip folders whose status is unavailable too.
                    }

                    continue;
                }

                $count = $found->count();
                $unread += $count;

                if ($count >= $limit) {
                    try {
                        $unread += max(0, (int) ($folder->getStatus()['unseen'] ?? $count) - $count);
                    } catch (\Throwable) {
                        // Keep the capped search count.
                    }
                }

                foreach ($found as $message) {
                    $messages[] = ['folder' => $folder->path, 'message' => $message];
                }

                if ($onFolder !== null) {
                    try {
                        $onFolder($folder->path, $found, $client);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }

            return [
                'unread' => $unread,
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
     * Recalculate the unread count using only IMAP STATUS responses (no
     * message search), for instant counter updates after client-side actions.
     */
    public function countUnreadNow(Account $account, bool $allFolders = true): int
    {
        $client = $this->client($account);

        try {
            $client->connect();

            if (!$allFolders) {
                return (int) ($client->getFolder('INBOX')?->getStatus()['unseen'] ?? 0);
            }

            return $this->countUnread($client);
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

            return $this->fetchMessagesOn($client, $refs);
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    /**
     * Load messages by folder and UID on an already connected client.
     *
     * @param  array<int, array{0: string, 1: int}>  $refs
     * @return array<int, array{folder: string, message: \Webklex\PHPIMAP\Message}>
     */
    public function fetchMessagesOn(Client $client, array $refs): array
    {
        $messages = [];

        foreach ($refs as [$path, $uid]) {
            $folder = $this->resolveFolder($client, $path);

            if (!$folder) {
                continue;
            }

            $message = $folder->query()->getMessageByUid((int) $uid);

            if ($message) {
                $messages[] = ['folder' => $path, 'message' => $message];
            }
        }

        return $messages;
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
     * Mark a message read only when it was unread; returns true if it changed.
     */
    public function markReadIfUnread(Account $account, string $folder, int $uid): bool
    {
        return $this->withMessage($account, $folder, $uid, function (\Webklex\PHPIMAP\Message $message) {
            if ($message->hasFlag('Seen')) {
                return false;
            }

            $message->setFlag('Seen');

            return true;
        });
    }

    /**
     * Whether a message still exists in a folder. Throws when the server cannot
     * be reached, so callers can distinguish "missing" from "unknown".
     */
    public function messageExists(Account $account, string $folder, int $uid): bool
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $resolved = $this->resolveFolder($client, $folder);

            if (!$resolved) {
                return false;
            }

            $resolved->select();
            $result = $client->getConnection()->search(['UID ' . $uid], \Webklex\PHPIMAP\IMAP::ST_UID);
            $found = $result->validatedData();

            return is_array($found) && in_array((string) $uid, array_map('strval', $found), true);
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Connection may already be closed.
            }
        }
    }

    /**
     * Move one message to the Trash folder, so it stays recoverable.
     */
    public function delete(Account $account, string $folder, int $uid): bool
    {
        return $this->withMessage($account, $folder, $uid, function (\Webklex\PHPIMAP\Message $message, $client, $source) {
            $trash = $this->trashFolder($client);

            if ($trash === null) {
                return false;
            }

            // Already in Trash: remove it permanently.
            if ($trash->path === $source->path) {
                $message->delete(true);

                return true;
            }

            $message->move($trash->path);

            return true;
        });
    }

    /**
     * Delete one message permanently (mark deleted and expunge its folder).
     */
    public function deletePermanently(Account $account, string $folder, int $uid): bool
    {
        return $this->withMessage($account, $folder, $uid, function (\Webklex\PHPIMAP\Message $message) {
            $message->delete(true);

            return true;
        });
    }

    /**
     * Find a folder by its path or name, matching both the raw and the decoded
     * (modified UTF-7) mailbox name.
     */
    protected function resolveFolder(Client $client, string $path): ?\Webklex\PHPIMAP\Folder
    {
        $folder = $client->getFolderByPath($path);

        if ($folder) {
            return $folder;
        }

        $decoded = self::decodeMailboxName($path);

        foreach ($client->getFolders(false) as $candidate) {
            $candidatePath = (string) $candidate->path;
            $candidateName = (string) $candidate->name;

            $decodedPath = self::decodeMailboxName($candidatePath);
            $decodedName = self::decodeMailboxName($candidateName);

            if ($candidatePath === $path || $candidateName === $path
                || $candidatePath === $decoded || $candidateName === $decoded
                || $decodedPath === $decoded || $decodedName === $decoded
                || str_ends_with($decodedPath, '/' . $decoded)
                || str_ends_with($decodedPath, '.' . $decoded)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Decode an IMAP modified UTF-7 mailbox name (RFC 3501) to UTF-8.
     */
    public static function decodeMailboxName(string $name): string
    {
        if (!str_contains($name, '&')) {
            return $name;
        }

        $result = '';
        $parts = preg_split('/(&[A-Za-z0-9+,]*-)/', $name, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$name];

        foreach ($parts as $part) {
            if ($part === '&-') {
                $result .= '&';
                continue;
            }

            if (preg_match('/^&([A-Za-z0-9+,]*)-$/', $part, $match)) {
                $base64 = str_replace(',', '/', $match[1]);
                $raw = base64_decode($base64, true);

                if ($raw !== false) {
                    $utf8 = @iconv('UTF-16BE', 'UTF-8//IGNORE', $raw);
                    $result .= $utf8 !== false ? $utf8 : $part;
                    continue;
                }
            }

            $result .= $part;
        }

        return $result;
    }

    /**
     * @param  callable(\Webklex\PHPIMAP\Message, \Webklex\PHPIMAP\Client, \Webklex\PHPIMAP\Folder): bool  $action
     */
    protected function withMessage(Account $account, string $path, int $uid, callable $action): bool
    {
        $client = $this->client($account);

        try {
            $client->connect();
            $folder = $this->resolveFolder($client, $path);

            if (!$folder) {
                return false;
            }

            $message = $folder->query()->getMessageByUid($uid);

            return $message ? (bool) $action($message, $client, $folder) : false;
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
