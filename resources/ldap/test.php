<?php

// CLI helper run under a PHP binary with ldap: reads one book JSON from stdin,
// binds and counts matching contacts. Prints {ok, count, message}.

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

$conn = @ldap_connect($uri);

if (!$conn) {
    echo json_encode(['ok' => false, 'count' => 0, 'message' => 'Could not initialize LDAP connection to ' . $uri]);
    exit;
}

if (!empty($book['ca_cert']) && is_file($book['ca_cert'])) {
    $caFile = defined('LDAP_OPT_X_TLS_CACERTFILE') ? constant('LDAP_OPT_X_TLS_CACERTFILE') : 0x6008;
    $newCtx = defined('LDAP_OPT_X_TLS_NEWCTX') ? constant('LDAP_OPT_X_TLS_NEWCTX') : 0x600F;
    @ldap_set_option(null, $caFile, $book['ca_cert']);
    @ldap_set_option(null, $newCtx, 0);
}

if (!empty($book['ignore_ssl'])) {
    $requireCert = defined('LDAP_OPT_X_TLS_REQUIRE_CERT') ? constant('LDAP_OPT_X_TLS_REQUIRE_CERT') : 0x6007;
    $never = defined('LDAP_OPT_X_TLS_NEVER') ? constant('LDAP_OPT_X_TLS_NEVER') : 0;
    $newCtx = defined('LDAP_OPT_X_TLS_NEWCTX') ? constant('LDAP_OPT_X_TLS_NEWCTX') : 0x600F;
    @ldap_set_option(null, $requireCert, $never);
    @ldap_set_option(null, $newCtx, 0);
    @ldap_set_option($conn, $requireCert, $never);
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
