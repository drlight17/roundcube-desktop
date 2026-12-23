<?php

// CLI helper run with a PHP binary that has ldap. Reads one book config from
// stdin and updates its shared snapshot file, keeping unchanged entries.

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

if (!is_array($input) || !is_array($input['book'] ?? null)) {
    echo json_encode(['ok' => false, 'message' => 'Invalid configuration']);
    exit;
}

$book = $input['book'];
$attributes = is_array($input['attributes'] ?? null) ? $input['attributes'] : ['cn', 'mail', 'jpegPhoto'];
$snapshotPath = (string) ($input['snapshot'] ?? '');
$signature = (string) ($input['signature'] ?? '');
$progressFile = (string) ($input['progress_file'] ?? '');
$bookIndex = max(1, (int) ($input['book_index'] ?? 1));
$bookCount = max(1, (int) ($input['book_count'] ?? 1));
$bookName = (string) ($input['book_name'] ?? '');

$writeProgress = static function (float $fraction, int $processed = 0, int $total = 0) use ($progressFile, $bookIndex, $bookCount, $bookName): void {
    if ($progressFile === '') {
        return;
    }

    $fraction = max(0.0, min(1.0, $fraction));
    $percent = (int) floor((($bookIndex - 1) + $fraction) / $bookCount * 100);
    $percent = max(0, min(100, $percent));
    $payload = json_encode([
        'active' => true,
        'book_index' => $bookIndex,
        'book_count' => $bookCount,
        'book_name' => $bookName,
        'entries_processed' => $processed,
        'entries_total' => $total,
        'percent' => $percent,
        'updated_at' => time(),
    ]);

    $dir = dirname($progressFile);

    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    $tmp = $progressFile . '.' . getmypid() . '.tmp';

    if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
        @rename($tmp, $progressFile);
    } else {
        @unlink($tmp);
    }
};

$writeProgress(0.0);

if ($snapshotPath === '') {
    echo json_encode(['ok' => false, 'message' => 'Snapshot path is required']);
    exit;
}

$host = trim((string) ($book['host'] ?? ''));
$base = trim((string) ($book['base_dn'] ?? ''));
$port = (int) ($book['port'] ?? 389);
$encryption = (string) ($book['encryption'] ?? 'none');

if ($host === '' || $base === '') {
    echo json_encode(['ok' => false, 'message' => 'Host and base DN are required']);
    exit;
}

$uri = match ($encryption) {
    'ssl' => 'ldaps://' . $host . ':' . $port,
    default => 'ldap://' . $host . ':' . $port,
};

desktop_ldap_tls_apply($book);

$conn = @ldap_connect($uri);

if (!$conn) {
    echo json_encode(['ok' => false, 'message' => 'Could not initialize LDAP connection to ' . $uri]);
    exit;
}

@ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
@ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 10);
@ldap_set_option($conn, LDAP_OPT_TIMELIMIT, 30);

if ($encryption === 'tls' && !@ldap_start_tls($conn)) {
    echo json_encode(['ok' => false, 'message' => 'STARTTLS failed: ' . ldap_error($conn)]);
    exit;
}

$bindDn = (string) ($book['bind_dn'] ?? '');
$bindPass = (string) ($book['bind_pass'] ?? '');

if (!@ldap_bind($conn, $bindDn !== '' ? $bindDn : null, $bindDn !== '' ? $bindPass : null)) {
    echo json_encode(['ok' => false, 'message' => 'Bind failed: ' . ldap_error($conn)]);
    exit;
}

$filter = trim((string) ($book['filter'] ?? '')) ?: '(objectClass=*)';
$search = @ldap_search($conn, $base, $filter, array_values($attributes), 0, 0);

if (!$search) {
    echo json_encode(['ok' => false, 'message' => 'Search failed: ' . ldap_error($conn)]);
    @ldap_close($conn);
    exit;
}

$raw = @ldap_get_entries($conn, $search);
@ldap_free_result($search);
@ldap_close($conn);

if (!is_array($raw)) {
    echo json_encode(['ok' => false, 'message' => 'LDAP search returned no entries']);
    exit;
}

$entries = [];
$rawCount = (int) ($raw['count'] ?? 0);
$lastProgress = microtime(true);
$writeProgress(0.1, 0, $rawCount);

for ($i = 0; $i < $rawCount; $i++) {
    if ($i > 0 && ($i % 50 === 0 || microtime(true) - $lastProgress >= 0.2)) {
        $writeProgress(0.1 + 0.8 * ($i / max(1, $rawCount)), $i, $rawCount);
        $lastProgress = microtime(true);
    }
    $entry = $raw[$i] ?? null;

    if (!is_array($entry)) {
        continue;
    }

    $dn = (string) ($entry['dn'] ?? '');

    if ($dn === '') {
        continue;
    }

    $clean = ['dn' => $dn];

    foreach ($entry as $key => $value) {
        if ($key === 'dn' || $key === 'count' || is_int($key)) {
            continue;
        }

        $clean[strtolower((string) $key)] = $value;
    }

    $entries[$dn] = $clean;
}

$oldEntries = [];
$oldHashes = [];
$oldSignature = '';

if (is_file($snapshotPath)) {
    $old = @unserialize((string) @file_get_contents($snapshotPath), ['allowed_classes' => false]);

    if (is_array($old) && is_array($old['entries'] ?? null)) {
        $oldSignature = (string) ($old['signature'] ?? '');
        $oldHashes = is_array($old['hashes'] ?? null) ? $old['hashes'] : [];

        foreach ($old['entries'] as $entry) {
            if (is_array($entry) && !empty($entry['dn'])) {
                $oldEntries[(string) $entry['dn']] = $entry;
            }
        }
    }
}

$added = 0;
$changed = 0;
$removed = 0;
$newEntries = [];
$newHashes = [];

foreach ($entries as $dn => $entry) {
    $hash = sha1(serialize($entry));

    if (!isset($oldEntries[$dn])) {
        $added++;
    } elseif (($oldHashes[$dn] ?? null) !== $hash) {
        $changed++;
    } else {
        $entry = $oldEntries[$dn];
    }

    $newEntries[] = $entry;
    $newHashes[$dn] = $hash;
}

foreach ($oldEntries as $dn => $entry) {
    if (!isset($entries[$dn])) {
        $removed++;
    }
}

$writeProgress(0.95, $rawCount, $rawCount);
$total = count($newEntries);
$hasChanges = $added > 0 || $changed > 0 || $removed > 0;
$signatureChanged = $oldSignature !== $signature;
$exists = is_file($snapshotPath);

if ($hasChanges || $signatureChanged || !$exists) {
    $payload = serialize([
        'version' => 1,
        'signature' => $signature,
        'updated_at' => time(),
        'entries' => $newEntries,
        'hashes' => $newHashes,
    ]);

    $dir = dirname($snapshotPath);

    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    $tmp = $snapshotPath . '.' . getmypid() . '.tmp';

    if (@file_put_contents($tmp, $payload, LOCK_EX) === false || !@rename($tmp, $snapshotPath)) {
        @unlink($tmp);
        echo json_encode(['ok' => false, 'message' => 'Could not write snapshot']);
        exit;
    }

    @chmod($snapshotPath, 0600);
}

$writeProgress(1.0, $rawCount, $rawCount);

echo json_encode([
    'ok' => true,
    'changed' => $changed,
    'added' => $added,
    'removed' => $removed,
    'total' => $total,
    'updated' => $hasChanges || $signatureChanged || !$exists,
]);
