<?php

// CLI helper run under a PHP binary with ldap: reads one book JSON from stdin,
// binds and counts matching contacts. Prints {ok, count, message}.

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

$book = json_decode((string) stream_get_contents(STDIN), true);

if (!is_array($book)) {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'Invalid configuration']);
    exit;
}

$host = trim((string) ($book['host'] ?? ''));
$base = trim((string) ($book['base_dn'] ?? ''));
$port = (int) ($book['port'] ?? 389);
$encryption = (string) ($book['encryption'] ?? 'none');

if ($host === '' || $base === '') {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'Host and base DN are required']);
    exit;
}

$uri = match ($encryption) {
    'ssl' => 'ldaps://' . $host . ':' . $port,
    default => 'ldap://' . $host . ':' . $port,
};

desktop_ldap_tls_apply($book);

$conn = @ldap_connect($uri);

if (!$conn) {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'Could not initialize LDAP connection to ' . $uri]);
    exit;
}

@ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
@ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 5);
@ldap_set_option($conn, LDAP_OPT_TIMELIMIT, 10);

if ($encryption === 'tls' && !@ldap_start_tls($conn)) {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'STARTTLS failed: ' . ldap_error($conn)]);
    exit;
}

$bindDn = (string) ($book['bind_dn'] ?? '');
$bindPass = (string) ($book['bind_pass'] ?? '');

if (!@ldap_bind($conn, $bindDn !== '' ? $bindDn : null, $bindDn !== '' ? $bindPass : null)) {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'Bind failed: ' . ldap_error($conn)]);
    exit;
}

$filter = trim((string) ($book['filter'] ?? '')) ?: '(objectClass=*)';
$attributes = [strtolower(trim((string) ($book['email_attr'] ?? 'mail')) ?: 'mail')];

if (trim((string) ($book['name_attr'] ?? '')) !== '') {
    $attributes[] = trim((string) $book['name_attr']);
}

$search = @ldap_search($conn, $base, $filter, array_values(array_unique($attributes)), 0, 500);

if (!$search) {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'Search failed: ' . ldap_error($conn)]);
    exit;
}

$count = (int) @ldap_count_entries($conn, $search);
@ldap_free_result($search);
@ldap_close($conn);

echo json_encode(['ok' => true, 'count' => $count, 'message' => 'Connected successfully']);
