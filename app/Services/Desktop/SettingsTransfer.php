<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Services\Desktop\CredentialStore;
use App\Models\Setting;
use App\Services\Roundcube\RoundcubeAccountData;
use App\Services\Roundcube\RoundcubeConfigWriter;
use App\Services\Roundcube\RoundcubeServer;
use Throwable;

/**
 * Export/import of application settings as JSON. Settings are grouped into
 * selectable categories; LDAP address books are selectable individually.
 */
class SettingsTransfer
{
    public const CATEGORIES = [
        'general' => [
            'app_locale', 'app_theme', 'ui_zoom', 'close_to_tray', 'run_at_startup',
            'start_hidden', 'provider_icon', 'account_colors_tabs', 'account_colors_mailbox',
            'tab_sender_icons', 'tab_previews', 'test_notification_button',
            'show_ldap_cache_progress', 'show_imap_cache_progress',
        ],
        'notifications' => [
            'notifications_enabled', 'notification_account_label',
        ],
        'unread' => [
            'unread_scope', 'unread_display',
        ],
    ];

    public function __construct(
        protected PluginSettings $plugins,
        protected LdapSettings $ldap,
    ) {}

    /**
     * Non-secret account fields included in exports/imports.
     */
    public const ACCOUNT_FIELDS = [
        'name', 'email', 'imap_host', 'imap_port', 'imap_encryption', 'imap_username',
        'imap_verify_tls', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username',
        'smtp_verify_tls', 'smtp_max_message_size', 'provider_icon', 'provider_icon_address', 'uploaded_icon', 'color',
        'exclude_from_unread', 'imap_cache_message_limit', 'imap_cache_full', 'imap_cache_sync_interval',
        'sort_order', 'is_active',
    ];

    public static function accountKey(array $account): string
    {
        $email = strtolower(trim((string) ($account['email'] ?? '')));

        if ($email !== '') {
            return $email;
        }

        return strtolower(trim((string) ($account['imap_username'] ?? ''))) . '@' . strtolower(trim((string) ($account['imap_host'] ?? '')));
    }

    /**
     * @param  array<int, string>  $categories
     * @param  array<int, string>  $ldapBookIds
     * @param  array<int, string>  $accountKeys
     */
    public function export(array $categories, array $ldapBookIds, array $accountKeys = [], bool $includePasswords = false, bool $includeAccountIcons = true): array
    {
        $payload = [
            'app' => 'roundcube-desktop',
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'passwords_exported' => $includePasswords && (in_array('accounts', $categories, true) || in_array('ldap', $categories, true)),
            'settings' => [],
        ];

        foreach (array_keys(self::CATEGORIES) as $category) {
            if (!in_array($category, $categories, true)) {
                continue;
            }

            foreach (self::CATEGORIES[$category] as $key) {
                try {
                    $value = Setting::get($key, null);
                } catch (Throwable) {
                    $value = null;
                }

                if ($value !== null) {
                    $payload['settings'][$key] = (string) $value;
                }
            }
        }

        if (in_array('plugins', $categories, true)) {
            $payload['plugins'] = $this->plugins->all();
        }

        if (in_array('accounts', $categories, true)) {
            $accounts = [];

            foreach (Account::query()->orderBy('sort_order')->orderBy('id')->get() as $account) {
                $row = [];

                foreach (self::ACCOUNT_FIELDS as $field) {
                    $row[$field] = $account->getAttribute($field);
                }

                if (!$includeAccountIcons) {
                    $row['uploaded_icon'] = null;
                }

                if ($accountKeys !== [] && !in_array(self::accountKey($row), $accountKeys, true)) {
                    continue;
                }

                if ($includePasswords) {
                    $imapPassword = $account->imap_password;
                    $smtpPassword = $account->smtp_password;

                    if (is_string($imapPassword) && $imapPassword !== '') {
                        $row['imap_password_enc'] = TransferCipher::encrypt($imapPassword);
                    }

                    if (is_string($smtpPassword) && $smtpPassword !== '') {
                        $row['smtp_password_enc'] = TransferCipher::encrypt($smtpPassword);
                    }
                }

                if ($includeAccountIcons) {
                    $icon = app(ProviderIcon::class)->exportAccountIcon($account);

                    if ($icon !== []) {
                        $row['icon'] = $icon;
                    }

                    if (empty($icon['uploaded'])) {
                        $row['uploaded_icon'] = null;
                    }
                }

                $accounts[] = $row;
            }

            $payload['accounts'] = $accounts;
        }

        if (in_array('roundcube', $categories, true)) {
            $roundcubeAccounts = [];
            $service = app(RoundcubeAccountData::class);

            foreach (Account::query()->orderBy('sort_order')->orderBy('id')->get() as $account) {
                $key = self::accountKey([
                    'email' => $account->email,
                    'imap_username' => $account->imap_username,
                    'imap_host' => $account->imap_host,
                ]);

                if ($accountKeys !== [] && !in_array($key, $accountKeys, true)) {
                    continue;
                }

                $data = $service->export($account);

                if ($data !== []) {
                    $roundcubeAccounts[] = [
                        'key' => $key,
                        'name' => $account->name,
                        'email' => $account->email,
                        'data' => $data,
                    ];
                }
            }

            $payload['roundcube_accounts'] = $roundcubeAccounts;
        }

        if (in_array('ldap', $categories, true)) {
            $books = $this->ldap->all();

            if ($ldapBookIds !== []) {
                $books = array_values(array_filter($books, fn ($book) => in_array($book['id'] ?? '', $ldapBookIds, true)));
            }

            // Shared truststore: CA certificates and the global ignore flag (no secrets).
            $payload['ldap_truststore'] = [
                'ignore_ssl' => $this->ldap->ignoreSsl(),
                'ca_files' => array_map(fn ($entry) => [
                    'label' => $entry['label'],
                    'data' => base64_encode((string) @file_get_contents($this->ldap->certDir() . DIRECTORY_SEPARATOR . $entry['file'])),
                ], $this->ldap->caFiles()),
            ];

            $payload['ldap_books'] = array_map(fn ($book) => [
                'id' => $book['id'],
                'enabled' => (bool) $book['enabled'],
                'name' => $book['name'],
                'host' => $book['host'],
                'port' => (int) $book['port'],
                'encryption' => $book['encryption'],
                'base_dn' => $book['base_dn'],
                'bind_dn' => $book['bind_dn'],
                // Plaintext is never exported; encrypted only when requested.
                'bind_pass' => '',
                'bind_pass_enc' => $includePasswords && (string) ($book['bind_pass'] ?? '') !== ''
                    ? TransferCipher::encrypt((string) $book['bind_pass'])
                    : '',
                'filter' => $book['filter'],
                'email_attr' => $book['email_attr'],
                'name_attr' => $book['name_attr'],
                'photo_attr' => $book['photo_attr'],
                'cache_interval' => (int) ($book['cache_interval'] ?? 15),
            ], $books);
        }

        return $payload;
    }

    /**
     * Summary of an imported file for the selection preview.
     */
    public function summarize(array $payload): array
    {
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $groups = [];

        foreach (self::CATEGORIES as $category => $keys) {
            $present = array_values(array_filter($keys, fn ($key) => array_key_exists($key, $settings)));

            if ($present !== []) {
                $groups[$category] = $present;
            }
        }

        $accounts = is_array($payload['accounts'] ?? null) ? $payload['accounts'] : [];
        $hasAccountIcons = false;

        foreach ($accounts as $account) {
            if (is_array($account) && (!empty($account['icon']) || !empty($account['uploaded_icon']))) {
                $hasAccountIcons = true;
                break;
            }
        }

        return [
            'settings' => $settings,
            'groups' => $groups,
            'plugins' => is_array($payload['plugins'] ?? null) ? $payload['plugins'] : null,
            'ldap_books' => is_array($payload['ldap_books'] ?? null) ? $payload['ldap_books'] : [],
            'accounts' => $accounts,
            'has_account_icons' => $hasAccountIcons,
            'roundcube_accounts' => is_array($payload['roundcube_accounts'] ?? null) ? $payload['roundcube_accounts'] : [],
        ];
    }

    /**
     * Import account settings without passwords. Existing accounts are matched
     * by email (or username+host) and updated, keeping their stored passwords;
     * new accounts are created without a password.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $selectedKeys
     */
    protected function importAccounts(array $rows, array $selectedKeys, bool $includeAccountIcons = true): void
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $key = self::accountKey($row);

            if ($selectedKeys !== [] && !in_array($key, $selectedKeys, true)) {
                continue;
            }

            $email = trim((string) ($row['email'] ?? ''));
            $imapUser = trim((string) ($row['imap_username'] ?? ''));
            $imapHost = trim((string) ($row['imap_host'] ?? ''));

            $account = null;

            if ($email !== '') {
                $account = Account::query()->whereRaw('lower(email) = ?', [strtolower($email)])->first();
            }

            if (!$account && $imapUser !== '' && $imapHost !== '') {
                $account = Account::query()->where('imap_username', $imapUser)->where('imap_host', $imapHost)->first();
            }

            $fields = [];

            foreach (self::ACCOUNT_FIELDS as $field) {
                if ($field === 'uploaded_icon' && !$includeAccountIcons) {
                    continue;
                }

                if (array_key_exists($field, $row)) {
                    $fields[$field] = $row[$field];
                }
            }

            // Never import plaintext credentials or tokens; encrypted fields are
            // handled explicitly below.
            unset($fields['imap_password'], $fields['smtp_password'], $fields['desktop_token']);

            if ($account) {
                $account->forceFill($fields)->save();
            } else {
                // A new account needs a name and a host to be useful.
                if (empty($fields['name']) || empty($fields['imap_host'])) {
                    continue;
                }

                if (!array_key_exists('sort_order', $fields) || $fields['sort_order'] === null) {
                    $fields['sort_order'] = ((int) Account::query()->max('sort_order')) + 1;
                }

                $fields['is_active'] = array_key_exists('is_active', $fields) ? (bool) $fields['is_active'] : true;

                $account = Account::query()->create($fields);
            }

            if ($account) {
                $credentials = app(CredentialStore::class);

                foreach (['imap', 'smtp'] as $type) {
                    $encrypted = (string) ($row[$type . '_password_enc'] ?? '');

                    if ($encrypted === '') {
                        continue;
                    }

                    $plain = TransferCipher::decrypt($encrypted);

                    if ($plain !== null && $plain !== '') {
                        $credentials->put($account, $type, $plain);
                    }
                }

                if ($includeAccountIcons && is_array($row['icon'] ?? null)) {
                    app(ProviderIcon::class)->importAccountIcon($account, $row['icon']);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    protected function findAccountByKey(string $key, array $entry): ?Account
    {
        $email = strtolower(trim((string) ($entry['email'] ?? '')));

        if ($email !== '') {
            $account = Account::query()->whereRaw('lower(email) = ?', [$email])->first();

            if ($account) {
                return $account;
            }
        }

        foreach (Account::query()->get() as $account) {
            $accountKey = self::accountKey([
                'email' => $account->email,
                'imap_username' => $account->imap_username,
                'imap_host' => $account->imap_host,
            ]);

            if ($accountKey === $key) {
                return $account;
            }
        }

        return null;
    }

    /**
     * Apply selected parts of the imported payload.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $categories
     * @param  array<int, string>  $ldapBookIds
     */
    public function import(array $payload, array $categories, array $ldapBookIds, array $accountKeys = [], bool $includeAccountIcons = true): bool
    {
        $summary = $this->summarize($payload);
        $settings = $summary['settings'];

        foreach ($categories as $category) {
            if ($category === 'plugins') {
                if (is_array($summary['plugins']) && $summary['plugins'] !== []) {
                    $this->plugins->save($summary['plugins']);
                }

                continue;
            }

            if ($category === 'ldap') {
                continue;
            }

            if (!isset(self::CATEGORIES[$category])) {
                continue;
            }

            foreach ($summary['groups'][$category] ?? [] as $key) {
                try {
                    Setting::set($key, (string) $settings[$key]);
                } catch (Throwable) {
                    // Skip a key that cannot be stored.
                }
            }
        }

        if (in_array('accounts', $categories, true) && $summary['accounts'] !== []) {
            $this->importAccounts($summary['accounts'], $accountKeys, $includeAccountIcons);
        }

        if (in_array('roundcube', $categories, true) && $summary['roundcube_accounts'] !== []) {
            $service = app(RoundcubeAccountData::class);

            foreach ($summary['roundcube_accounts'] as $entry) {
                if (!is_array($entry) || !is_array($entry['data'] ?? null)) {
                    continue;
                }

                $key = (string) ($entry['key'] ?? '');

                if ($accountKeys !== [] && !in_array($key, $accountKeys, true)) {
                    continue;
                }

                $account = $this->findAccountByKey($key, $entry);

                if (!$account) {
                    continue;
                }

                try {
                    app(RoundcubeServer::class)->stop($account);
                    $service->import($account, $entry['data']);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        if (in_array('ldap', $categories, true) && $summary['ldap_books'] !== []) {
            $books = $summary['ldap_books'];

            if ($ldapBookIds !== []) {
                $books = array_values(array_filter($books, fn ($book) => in_array($book['id'] ?? '', $ldapBookIds, true)));
            }

            $books = array_map(function ($book) {
                if (!is_array($book)) {
                    return $book;
                }

                $encrypted = (string) ($book['bind_pass_enc'] ?? '');

                if ($encrypted !== '') {
                    $plain = TransferCipher::decrypt($encrypted);

                    if ($plain !== null) {
                        $book['bind_pass'] = $plain;
                    }
                }

                return $book;
            }, $books);

            $this->ldap->importBooks($books);
        }

        if (in_array('ldap', $categories, true) && is_array($payload['ldap_truststore'] ?? null)) {
            $truststore = $payload['ldap_truststore'];
            $this->ldap->setIgnoreSsl(!empty($truststore['ignore_ssl']));

            if (empty($truststore['ignore_ssl'])) {
                foreach ((array) ($truststore['ca_files'] ?? []) as $entry) {
                    $bytes = is_array($entry) ? base64_decode((string) ($entry['data'] ?? ''), true) : false;

                    if ($bytes !== false && $bytes !== '') {
                        $this->ldap->addCaCertificates((string) ($entry['label'] ?? 'CA'), $bytes);
                    }
                }
            }
        }

        // Stop account servers and rewrite configs; the app relaunch picks them up.
        try {
            $writer = app(RoundcubeConfigWriter::class);

            foreach (Account::query()->get() as $account) {
                try {
                    $writer->write($account);
                } catch (Throwable $e) {
                    report($e);
                }

                app(RoundcubeServer::class)->stop($account);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }
}
