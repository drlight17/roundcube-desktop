<?php

// CLI helper run with a PHP binary that has the ldap extension. Reads
// {email, books} as JSON from stdin and prints the first matching LDAP photo.

// Global LDAP TLS mode: all books share it (libldap options are per process).
function desktop_ldap_tls_apply(array $payload): void
{
    $caFileOpt = defined('LDAP_OPT_X_TLS_CACERTFILE') ? constant('LDAP_OPT_X_TLS_CACERTFILE') : 0x6002;
    $requireCert = defined('LDAP_OPT_X_TLS_REQUIRE_CERT') ? constant('LDAP_OPT_X_TLS_REQUIRE_CERT') : 0x6006;
    $never = defined('LDAP_OPT_X_TLS_NEVER') ? constant('LDAP_OPT_X_TLS_NEVER') : 0;
    $demand = defined('LDAP_OPT_X_TLS_DEMAND') ? constant('LDAP_OPT_X_TLS_DEMAND') : 2;

    if (!empty($payload['ignore_ssl'])) {
        @ldap_set_option(null, $requireCert, $never);
        return;
    }

    $caCert = (string) ($payload['ca_cert'] ?? '');

    if ($caCert !== '') {
        $caCert = str_replace('\\', '/', $caCert);
    }

    if ($caCert !== '' && is_file($caCert)) {
        @ldap_set_option(null, $caFileOpt, $caCert);
    }

    @ldap_set_option(null, $requireCert, $demand);
}

$input = json_decode((string) stream_get_contents(STDIN), true);
$email = trim((string) ($input['email'] ?? ''));
$books = is_array($input['books'] ?? null) ? $input['books'] : [];
$result = ['found' => false];

if ($email !== '' && $books !== []) {
    $escape = static function (string $value): string {
        if (function_exists('ldap_escape')) {
            return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
        }

        return addcslashes($value, "\\*()\0");
    };

    foreach ($books as $book) {
        $host = trim((string) ($book['host'] ?? ''));
        $base = trim((string) ($book['base_dn'] ?? ''));
        $emailAttr = trim((string) ($book['email_attr'] ?? 'mail')) ?: 'mail';
        $nameAttr = trim((string) ($book['name_attr'] ?? 'cn')) ?: 'cn';
        $photoAttr = trim((string) ($book['photo_attr'] ?? 'jpegPhoto')) ?: 'jpegPhoto';
        $port = (int) ($book['port'] ?? 389);
        $encryption = (string) ($book['encryption'] ?? 'none');

        if ($host === '' || $base === '') {
            continue;
        }

        $uri = match ($encryption) {
            'ssl' => 'ldaps://' . $host . ':' . $port,
            default => 'ldap://' . $host . ':' . $port,
        };

        desktop_ldap_tls_apply($book);

        $conn = @ldap_connect($uri);

        if (!$conn) {
            continue;
        }

        @ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        @ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 5);
        @ldap_set_option($conn, LDAP_OPT_TIMELIMIT, 5);

        if ($encryption === 'tls' && !@ldap_start_tls($conn)) {
            @ldap_close($conn);
            continue;
        }

        $bindDn = (string) ($book['bind_dn'] ?? '');
        $bindPass = (string) ($book['bind_pass'] ?? '');

        if (!@ldap_bind($conn, $bindDn !== '' ? $bindDn : null, $bindDn !== '' ? $bindPass : null)) {
            @ldap_close($conn);
            continue;
        }

        $baseFilter = trim((string) ($book['filter'] ?? '')) ?: '(objectClass=*)';
        $filter = '(&' . $baseFilter . '(' . $emailAttr . '=' . $escape($email) . '))';
        $attrs = array_values(array_unique([$emailAttr, $nameAttr, $photoAttr]));

        $search = @ldap_search($conn, $base, $filter, $attrs, 0, 1);

        if ($search) {
            $entries = @ldap_get_entries($conn, $search);
            // ldap_get_entries() lowercases attribute keys.
            $photoKey = strtolower($photoAttr);
            $nameKey = strtolower($nameAttr);

            if (!empty($entries['count']) && !empty($entries[0][$photoKey][0])) {
                $photo = $entries[0][$photoKey][0];

                if (is_string($photo) && $photo !== '') {
                    $mime = 'application/octet-stream';

                    if (function_exists('getimagesizefromstring')) {
                        $info = @getimagesizefromstring($photo);

                        if ($info !== false) {
                            $mime = image_type_to_mime_type($info[2]);
                        }
                    }

                    if ($mime === 'application/octet-stream') {
                        if (str_starts_with($photo, "\xFF\xD8\xFF")) {
                            $mime = 'image/jpeg';
                        } elseif (str_starts_with($photo, "\x89PNG")) {
                            $mime = 'image/png';
                        } elseif (str_starts_with($photo, 'GIF8')) {
                            $mime = 'image/gif';
                        }
                    }

                    $result = [
                        'found' => true,
                        'photo' => base64_encode($photo),
                        'mime' => $mime,
                        'name' => (string) ($entries[0][$nameKey][0] ?? ''),
                        'book' => (string) ($book['name'] ?? ''),
                    ];

                    @ldap_close($conn);
                    break;
                }
            }
        }

        @ldap_close($conn);
    }
}

echo json_encode($result);
