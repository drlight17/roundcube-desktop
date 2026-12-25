<?php

namespace App\Services\Roundcube;

use App\Models\Account;
use PDO;
use Throwable;

/**
 * Exports/imports per-account Roundcube SQLite data: user preferences and
 * special-folder settings, identities (profiles), contacts, groups, collected
 * addresses, responses, saved searches and the user dictionary.
 */
class RoundcubeAccountData
{
    /** @var array<string, mixed> */
    public const DEFAULT_PREFERENCES = [
        'show_images' => 2,
        'skip_deleted' => true,
        'check_all_folders' => true,
        'reply_mode' => 1,
        'htmleditor' => 1,
    ];

    public function __construct(
        protected AppPaths $paths,
        protected RoundcubeDatabase $database,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function export(Account $account): array
    {
        $path = $this->paths->accountDatabase($account);

        if (!is_file($path)) {
            return [];
        }

        try {
            $pdo = $this->open($path);
            $user = $this->findUser($pdo, $account);

            if (!$user) {
                return [];
            }

            $userId = (int) $user['user_id'];
            $data = [
                'preferences' => $user['preferences'],
                'language' => $user['language'],
                'identities' => $this->fetchAll($pdo, 'SELECT identity_id, changed, del, standard, name, organization, email, "reply-to", bcc, signature, html_signature FROM identities WHERE user_id = ? ORDER BY identity_id', [$userId]),
                'contacts' => $this->fetchAll($pdo, 'SELECT contact_id, changed, del, name, email, firstname, surname, vcard, words FROM contacts WHERE user_id = ? ORDER BY contact_id', [$userId]),
                'contactgroups' => $this->fetchAll($pdo, 'SELECT contactgroup_id, changed, del, name FROM contactgroups WHERE user_id = ? ORDER BY contactgroup_id', [$userId]),
                'contactgroupmembers' => $this->fetchAll(
                    $pdo,
                    'SELECT m.contactgroup_id, m.contact_id, m.created
                     FROM contactgroupmembers m
                     LEFT JOIN contactgroups g ON g.contactgroup_id = m.contactgroup_id
                     LEFT JOIN contacts c ON c.contact_id = m.contact_id
                     WHERE g.user_id = ? OR c.user_id = ?',
                    [$userId, $userId],
                ),
                'collected_addresses' => $this->fetchAll($pdo, 'SELECT address_id, changed, name, email, "type" FROM collected_addresses WHERE user_id = ? ORDER BY address_id', [$userId]),
                'responses' => $this->fetchAll($pdo, 'SELECT response_id, changed, del, name, data, is_html FROM responses WHERE user_id = ? ORDER BY response_id', [$userId]),
                'searches' => $this->fetchAll($pdo, 'SELECT search_id, "type", name, data FROM searches WHERE user_id = ? ORDER BY search_id', [$userId]),
                'dictionary' => $this->fetchAll($pdo, 'SELECT language, data FROM dictionary WHERE user_id = ?', [$userId]),
            ];

            return $data;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function import(Account $account, array $data): void
    {
        if ($data === []) {
            return;
        }

        $path = $this->database->ensure($account);
        $pdo = $this->open($path);
        $pdo->beginTransaction();

        try {
            $user = $this->findUser($pdo, $account);

            if ($user) {
                $userId = (int) $user['user_id'];
                $sets = [];
                $params = [];

                if (array_key_exists('preferences', $data)) {
                    $sets[] = 'preferences = ?';
                    $params[] = $data['preferences'];
                }

                if (array_key_exists('language', $data)) {
                    $sets[] = 'language = ?';
                    $params[] = $data['language'];
                }

                if ($sets !== []) {
                    $params[] = $userId;
                    $this->exec($pdo, 'UPDATE users SET ' . implode(', ', $sets) . ' WHERE user_id = ?', $params);
                }
            } else {
                $this->exec(
                    $pdo,
                    'INSERT INTO users (username, mail_host, created, language, preferences) VALUES (?, ?, ?, ?, ?)',
                    [
                        $this->username($account),
                        $this->mailHost($account),
                        gmdate('Y-m-d H:i:s'),
                        array_key_exists('language', $data) ? $data['language'] : null,
                        array_key_exists('preferences', $data) ? $data['preferences'] : null,
                    ],
                );
                $userId = (int) $pdo->lastInsertId();
            }

            $this->replaceTable($pdo, 'identities', 'identity_id', $userId, $data);
            $this->deleteContactMemberships($pdo, $userId);
            $this->replaceTable($pdo, 'contacts', 'contact_id', $userId, $data);
            $this->replaceTable($pdo, 'contactgroups', 'contactgroup_id', $userId, $data);
            $this->replaceMemberships($pdo, $userId, $data);
            $this->replaceTable($pdo, 'collected_addresses', 'address_id', $userId, $data);
            $this->replaceTable($pdo, 'responses', 'response_id', $userId, $data);
            $this->replaceTable($pdo, 'searches', 'search_id', $userId, $data);
            $this->replaceDictionary($pdo, $userId, $data);

            $pdo->commit();
            $this->applyDefaultPreferences($account);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Merge application default preferences into the Roundcube user row when
     * the user has not saved their own values yet.
     */
    public function applyDefaultPreferences(Account $account): void
    {
        $path = $this->paths->accountDatabase($account);

        if (!is_file($path)) {
            return;
        }

        try {
            $pdo = $this->open($path);
            $user = $this->findUser($pdo, $account);

            if (!$user) {
                return;
            }

            $raw = (string) ($user['preferences'] ?? '');
            $prefs = $raw !== '' ? @unserialize($raw, ['allowed_classes' => false]) : [];

            if ($raw !== '' && !is_array($prefs)) {
                return;
            }

            if (!is_array($prefs)) {
                $prefs = [];
            }

            $changed = false;

            $dateFormat = $this->defaultDateFormat();
            $timeFormat = (string) ($prefs['time_format'] ?? 'H:i');
            $defaults = self::DEFAULT_PREFERENCES + [
                'date_format' => $dateFormat,
                'date_long' => $dateFormat . ' ' . $timeFormat,
            ];

            foreach ($defaults as $key => $value) {
                if (!array_key_exists($key, $prefs)) {
                    $prefs[$key] = $value;
                    $changed = true;
                }
            }

            if (empty($prefs['desktop_htmleditor_v1'])) {
                if (array_key_exists('htmleditor', $prefs) && in_array((int) $prefs['htmleditor'], [3, 4], true)) {
                    $prefs['htmleditor'] = 1;
                }

                $prefs['desktop_htmleditor_v1'] = 1;
                $changed = true;
            }

            if ($changed) {
                $this->exec($pdo, 'UPDATE users SET preferences = ? WHERE user_id = ?', [serialize($prefs), (int) $user['user_id']]);
            }
        } catch (Throwable) {
            // Preference seeding is best effort.
        }
    }

    protected function defaultDateFormat(): string
    {
        return match (app(\App\Services\Desktop\AppLocale::class)->current()) {
            'ru' => 'd.m.Y',
            default => 'm/d/Y',
        };
    }

    protected function open(string $path): PDO
    {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }

    protected function username(Account $account): string
    {
        return mb_strtolower(trim((string) $account->imap_username));
    }

    protected function mailHost(Account $account): string
    {
        $raw = (string) $account->imap_host;
        $raw = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $raw) ?? $raw;
        $raw = preg_replace('#[:/].*$#', '', $raw) ?? $raw;

        return strtolower((string) $raw);
    }

    /**
     * @return array<string, mixed>|false
     */
    protected function findUser(PDO $pdo, Account $account): array|false
    {
        $statement = $pdo->prepare('SELECT * FROM users WHERE lower(username) = ? AND lower(mail_host) = ? LIMIT 1');
        $statement->execute([$this->username($account), $this->mailHost($account)]);
        $user = $statement->fetch();

        if ($user) {
            return $user;
        }

        return $pdo->query('SELECT * FROM users ORDER BY user_id LIMIT 1')->fetch();
    }

    /**
     * @param  array<int, mixed>  $params
     * @return array<int, array<string, mixed>>
     */
    protected function fetchAll(PDO $pdo, string $sql, array $params = []): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    /**
     * @param  array<int, mixed>  $params
     */
    protected function exec(PDO $pdo, string $sql, array $params = []): void
    {
        $pdo->prepare($sql)->execute($params);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function replaceTable(PDO $pdo, string $table, string $idColumn, int $userId, array $data): void
    {
        if (!array_key_exists($table, $data) || !is_array($data[$table])) {
            return;
        }

        if (!$this->tableExists($pdo, $table)) {
            return;
        }

        $this->exec($pdo, 'DELETE FROM ' . $table . ' WHERE user_id = ?', [$userId]);

        foreach (array_values($data[$table]) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $row['user_id'] = $userId;
            $this->insertRow($pdo, $table, $row, [$idColumn, 'user_id']);
        }
    }

    protected function deleteContactMemberships(PDO $pdo, int $userId): void
    {
        $this->exec(
            $pdo,
            'DELETE FROM contactgroupmembers
             WHERE contactgroup_id IN (SELECT contactgroup_id FROM contactgroups WHERE user_id = ?)
                OR contact_id IN (SELECT contact_id FROM contacts WHERE user_id = ?)',
            [$userId, $userId],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function replaceMemberships(PDO $pdo, int $userId, array $data): void
    {
        if (!array_key_exists('contactgroupmembers', $data) || !is_array($data['contactgroupmembers'])) {
            return;
        }

        if (!$this->tableExists($pdo, 'contactgroupmembers')) {
            return;
        }

        foreach (array_values($data['contactgroupmembers']) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $this->insertRow($pdo, 'contactgroupmembers', $row, ['contactgroup_id', 'contact_id']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function replaceDictionary(PDO $pdo, int $userId, array $data): void
    {
        if (!array_key_exists('dictionary', $data) || !is_array($data['dictionary'])) {
            return;
        }

        if (!$this->tableExists($pdo, 'dictionary')) {
            return;
        }

        $this->exec($pdo, 'DELETE FROM dictionary WHERE user_id = ?', [$userId]);

        foreach (array_values($data['dictionary']) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $row['user_id'] = $userId;
            $this->insertRow($pdo, 'dictionary', $row, ['user_id']);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $required
     */
    protected function insertRow(PDO $pdo, string $table, array $row, array $required): void
    {
        foreach ($required as $column) {
            if (!array_key_exists($column, $row)) {
                return;
            }
        }

        $columns = array_map(fn ($column) => '"' . str_replace('"', '""', (string) $column) . '"', array_keys($row));
        $placeholders = array_fill(0, count($row), '?');

        $this->exec(
            $pdo,
            'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
            array_values($row),
        );
    }

    protected function tableExists(PDO $pdo, string $table): bool
    {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
    }
}
