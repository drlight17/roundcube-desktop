<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * LDAP addressbook configuration, written into Roundcube's ldap_public config.
 * Roundcube core supports LDAP addressbooks natively; photos from the LDAP
 * record (photo attribute) are returned by the contacts photo endpoint.
 */
class LdapSettings
{
    public const SOURCE_ID = 'desktop_ldap';

    public const DEFAULTS = [
        'enabled' => false,
        'name' => 'LDAP',
        'host' => '',
        'port' => 389,
        'encryption' => 'none',
        'base_dn' => '',
        'bind_dn' => '',
        'bind_pass' => '',
        'filter' => '(objectClass=*)',
        'email_attr' => 'mail',
        'name_attr' => 'cn',
        'photo_attr' => 'jpegPhoto',
    ];

    public function available(): bool
    {
        return PhpRuntime::ldapAvailable();
    }

    public function all(): array
    {
        $data = [];

        foreach (self::DEFAULTS as $key => $default) {
            try {
                $value = Setting::get('ldap_' . $key, null);
            } catch (Throwable) {
                $value = null;
            }

            if ($value === null) {
                $data[$key] = $default;
                continue;
            }

            $data[$key] = match ($key) {
                'enabled' => (bool) $value,
                'port' => (int) $value ?: (int) $default,
                default => (string) $value,
            };
        }

        if ($data['bind_pass'] !== '') {
            try {
                $data['bind_pass'] = Crypt::decryptString($data['bind_pass']);
            } catch (Throwable) {
                $data['bind_pass'] = '';
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function save(array $input): void
    {
        Setting::set('ldap_enabled', !empty($input['enabled']) ? '1' : '0');
        Setting::set('ldap_name', trim((string) ($input['name'] ?? 'LDAP')) ?: 'LDAP');
        Setting::set('ldap_host', trim((string) ($input['host'] ?? '')));
        Setting::set('ldap_port', (string) max(1, min(65535, (int) ($input['port'] ?? 389))));
        $encryption = (string) ($input['encryption'] ?? 'none');
        Setting::set('ldap_encryption', in_array($encryption, ['none', 'tls', 'ssl'], true) ? $encryption : 'none');
        Setting::set('ldap_base_dn', trim((string) ($input['base_dn'] ?? '')));
        Setting::set('ldap_bind_dn', trim((string) ($input['bind_dn'] ?? '')));
        Setting::set('ldap_filter', trim((string) ($input['filter'] ?? '')) ?: '(objectClass=*)');
        Setting::set('ldap_email_attr', trim((string) ($input['email_attr'] ?? 'mail')) ?: 'mail');
        Setting::set('ldap_name_attr', trim((string) ($input['name_attr'] ?? 'cn')) ?: 'cn');
        Setting::set('ldap_photo_attr', trim((string) ($input['photo_attr'] ?? 'jpegPhoto')) ?: 'jpegPhoto');

        $password = (string) ($input['bind_pass'] ?? '');

        if ($password !== '') {
            Setting::set('ldap_bind_pass', Crypt::encryptString($password));
        } elseif (!empty($input['clear_pass'])) {
            Setting::set('ldap_bind_pass', '');
        }
    }

    /**
     * Roundcube ldap_public configuration, or [] when disabled/incomplete.
     */
    public function roundcubeConfig(): array
    {
        // Without the ldap extension Roundcube would fail with a fatal error, so
        // keep the address book out of the config instead of breaking the app.
        if (!$this->available()) {
            return [];
        }

        $data = $this->all();
        $host = trim($data['host']);
        $base = trim($data['base_dn']);

        if (!$data['enabled'] || $host === '' || $base === '') {
            return [];
        }

        $port = (int) $data['port'];
        $hostEntry = match ($data['encryption']) {
            'ssl' => 'ldaps://' . $host . ':' . $port,
            'tls' => 'tls://' . $host . ':' . $port,
            default => $host . ':' . $port,
        };

        $emailAttr = $data['email_attr'] ?: 'mail';
        $nameAttr = $data['name_attr'] ?: 'cn';
        $photoAttr = $data['photo_attr'] ?: 'jpegPhoto';

        return [
            self::SOURCE_ID => [
                'name' => $data['name'] ?: 'LDAP',
                'hosts' => [$hostEntry],
                'ldap_version' => 3,
                'network_timeout' => 10,
                'user_specific' => false,
                'base_dn' => $base,
                'bind_dn' => $data['bind_dn'],
                'bind_pass' => $data['bind_pass'],
                'filter' => $data['filter'] ?: '(objectClass=*)',
                'search_fields' => [$emailAttr, $nameAttr],
                'fieldmap' => [
                    'name' => $nameAttr,
                    'surname' => 'sn',
                    'firstname' => 'givenName',
                    'email' => $emailAttr . ':*',
                    'photo' => $photoAttr,
                    'phone:work' => 'telephoneNumber',
                ],
                'hidden' => false,
                'searchonly' => false,
                'writable' => false,
                'groups' => false,
            ],
        ];
    }
}
