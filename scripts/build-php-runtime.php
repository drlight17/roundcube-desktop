<?php

/**
 * Builds a self-contained PHP runtime zip that includes the ldap extension, so
 * packaged apps no longer depend on a system PHP installation for LDAP/Roundcube.
 *
 * Output layout (consumed by NativePHP's php.js):
 *   nativephp/php-runtime/bin/<os>/<arch>/php-<version>.zip
 *
 * Linux/macOS: static PHP 8.3 built with static-php-cli (extensions from
 *   NativePHP's php-bin config plus ldap).
 * Windows: official PHP 8.3 NTS zip repacked with a php.ini enabling ldap/gd/etc.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$options = getopt('', ['os::', 'arch::', 'version::', 'force']);

$hostOs = PHP_OS_FAMILY === 'Windows' ? 'win' : (PHP_OS_FAMILY === 'Darwin' ? 'mac' : 'linux');
$machine = strtolower((string) php_uname('m'));
$hostArch = (str_contains($machine, 'arm') || str_contains($machine, 'aarch64')) ? 'arm64' : 'x64';

$os = (string) ($options['os'] ?? $hostOs);
$arch = (string) ($options['arch'] ?? $hostArch);
$version = (string) ($options['version'] ?? '8.3');
$force = array_key_exists('force', $options);

if (!in_array($os, ['linux', 'mac', 'win'], true) || !in_array($arch, ['x64', 'arm64'], true)) {
    fwrite(STDERR, "Unsupported runtime target: {$os}/{$arch}\n");
    exit(1);
}

$runtimeRoot = $root . '/nativephp/php-runtime';
$outDir = $runtimeRoot . '/bin/' . $os . '/' . $arch;
$zipPath = $outDir . '/php-' . $version . '.zip';
$marker = $zipPath . '.ldap';

if (!$force && is_file($zipPath) && filesize($zipPath) > 0 && is_file($marker)) {
    echo "PHP runtime already available: {$zipPath}\n";
    exit(0);
}

@mkdir($outDir, 0775, true);

$tmpDir = $runtimeRoot . '/tmp/' . $os . '-' . $arch;

try {
    deleteDirectory($tmpDir);
    mkdir($tmpDir, 0775, true);

    if ($os === 'win') {
        buildWindowsRuntime($root, $version, $arch, $tmpDir, $zipPath);
    } else {
        buildStaticUnixRuntime($root, $version, $os, $arch, $hostOs, $hostArch, $runtimeRoot, $tmpDir, $zipPath);
    }

    if (!is_file($zipPath) || filesize($zipPath) === 0) {
        throw new RuntimeException('The runtime archive was not created.');
    }

    file_put_contents($marker, 'ldap' . PHP_EOL);
    deleteDirectory($tmpDir);
    echo "Built PHP runtime with ldap: {$zipPath}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'PHP runtime build failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

function buildStaticUnixRuntime(
    string $root,
    string $version,
    string $os,
    string $arch,
    string $hostOs,
    string $hostArch,
    string $runtimeRoot,
    string $tmpDir,
    string $zipPath,
): void {
    if ($os !== $hostOs || $arch !== $hostArch) {
        throw new RuntimeException("Building a static {$os}/{$arch} PHP runtime requires running on that platform/arch. Run this build on the target platform, or place a prebuilt ldap-enabled zip at {$zipPath}.");
    }

    $spcVersion = '2.8.5';
    $asset = match ($os . '-' . $arch) {
        'linux-x64' => 'spc-linux-x86_64.tar.gz',
        'linux-arm64' => 'spc-linux-aarch64.tar.gz',
        'mac-x64' => 'spc-macos-x86_64.tar.gz',
        'mac-arm64' => 'spc-macos-aarch64.tar.gz',
        default => throw new RuntimeException("No static-php-cli build for {$os}/{$arch}."),
    };

    $toolsDir = $runtimeRoot . '/tools/static-php-cli';
    @mkdir($toolsDir, 0775, true);
    $spc = $toolsDir . '/spc';

    if (!is_file($spc)) {
        echo "Downloading static-php-cli {$spcVersion} ({$asset})...\n";
        $archive = $toolsDir . '/spc.tar.gz';
        downloadFile("https://github.com/crazywhalecc/static-php-cli/releases/download/{$spcVersion}/{$asset}", $archive);
        runCommand(['tar', '-xzf', $archive, '-C', $toolsDir]);

        if (!is_file($spc)) {
            $found = null;

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($toolsDir, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && $file->getFilename() === 'spc') {
                    $found = $file->getPathname();
                    break;
                }
            }

            if ($found === null) {
                throw new RuntimeException('The static-php-cli archive did not contain the spc executable.');
            }

            if ($found !== $spc) {
                rename($found, $spc);
            }
        }

        chmod($spc, 0755);
    }

    $extensionsFile = $root . '/vendor/nativephp/php-bin/php-extensions.txt';
    $extensions = array_values(array_filter(array_map('trim', explode(',', (string) @file_get_contents($extensionsFile)))));

    if (!in_array('ldap', $extensions, true)) {
        $extensions[] = 'ldap';
    }

    $extensionList = implode(',', $extensions);
    $libraries = trim((string) @file_get_contents($root . '/vendor/nativephp/php-bin/php-libraries.txt'));

    echo "Building static PHP {$version} with extensions: {$extensionList}\n";
    runCommand([$spc, 'download', '--with-php=' . $version, '--for-extensions=' . $extensionList, '--prefer-pre-built'], $toolsDir);
    $build = [$spc, 'build', '--build-cli', $extensionList];

    if ($libraries !== '') {
        $build[] = '--with-libs=' . $libraries;
    }

    runCommand($build, $toolsDir);

    $binary = $toolsDir . '/buildroot/bin/php';

    if (!is_file($binary)) {
        throw new RuntimeException('static-php-cli finished without producing buildroot/bin/php.');
    }

    $modules = runCommand([$binary, '-m']);

    if (!preg_match('/^ldap$/mi', $modules)) {
        throw new RuntimeException('The built static PHP does not contain the ldap extension.');
    }

    createZip($zipPath, [$binary => 'php']);
}

function buildWindowsRuntime(string $root, string $version, string $arch, string $tmpDir, string $zipPath): void
{
    if ($arch !== 'x64') {
        throw new RuntimeException('Only Windows x64 PHP runtimes are supported.');
    }

    $url = 'https://windows.php.net/downloads/releases/latest/php-' . $version . '-nts-Win32-vs16-x64-latest.zip';
    $download = $tmpDir . '/php-windows.zip';
    echo "Downloading Windows PHP {$version}...\n";
    downloadFile($url, $download);

    $extractDir = $tmpDir . '/php';

    if (!is_dir($extractDir)) {
        mkdir($extractDir, 0775, true);
    }

    $zip = new ZipArchive();

    if ($zip->open($download) !== true) {
        throw new RuntimeException('Could not open the Windows PHP zip.');
    }

    $zip->extractTo($extractDir);
    $zip->close();

    $phpExe = findFile($extractDir, 'php.exe');

    if ($phpExe === null) {
        throw new RuntimeException('php.exe was not found in the Windows PHP archive.');
    }

    $baseDir = dirname($phpExe);
    $extDir = $baseDir . '/ext';
    $required = ['ldap', 'gd', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'zip', 'intl', 'curl', 'fileinfo'];
    $iniLines = [
        '[PHP]',
        'extension_dir = "ext"',
        'memory_limit = 512M',
        'date.timezone = UTC',
    ];

    foreach ($required as $extension) {
        $dll = $extDir . '/php_' . $extension . '.dll';

        if (is_file($dll)) {
            $iniLines[] = 'extension=php_' . $extension . '.dll';
        } elseif ($extension === 'ldap') {
            throw new RuntimeException('The official Windows PHP archive does not contain php_ldap.dll.');
        }
    }

    file_put_contents($baseDir . '/php.ini', implode("\n", $iniLines) . "\n");

    // Keep php.exe, its DLLs, php.ini and the extensions we need; skip CGI/PDB noise.
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS));
    $neededExtDlls = [];

    foreach ($required as $extension) {
        if (is_file($extDir . '/php_' . $extension . '.dll')) {
            $neededExtDlls['ext' . DIRECTORY_SEPARATOR . 'php_' . $extension . '.dll'] = true;
        }
    }

    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $path = $file->getPathname();
        $relative = ltrim(str_replace($baseDir, '', $path), DIRECTORY_SEPARATOR);

        if (preg_match('/\.(pdb|lib|exp|obj)$/i', $relative) || in_array(strtolower(basename($path)), ['php-cgi.exe', 'phpdbg.exe'], true)) {
            continue;
        }

        if (str_starts_with(strtolower($relative), 'ext' . DIRECTORY_SEPARATOR) && !isset($neededExtDlls[$relative])) {
            continue;
        }

        $files[$path] = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
    }

    createZip($zipPath, $files);
}

function findFile(string $dir, string $name): ?string
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && strcasecmp($file->getFilename(), $name) === 0) {
            return $file->getPathname();
        }
    }

    return null;
}

/**
 * @param  array<string, string>  $files  absolute path => zip entry name
 */
function createZip(string $zipPath, array $files): void
{
    $tmp = $zipPath . '.tmp';

    if (is_file($tmp)) {
        @unlink($tmp);
    }

    $zip = new ZipArchive();

    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Could not create zip: {$tmp}");
    }

    foreach ($files as $path => $entry) {
        if ($entry === '' || !is_file($path)) {
            continue;
        }

        $zip->addFile($path, $entry);
    }

    if (!$zip->close()) {
        throw new RuntimeException("Could not finish zip: {$tmp}");
    }

    if (!@rename($tmp, $zipPath)) {
        @unlink($tmp);

        throw new RuntimeException("Could not move zip into place: {$zipPath}");
    }
}

function downloadFile(string $url, string $destination): void
{
    $dir = dirname($destination);

    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        $file = fopen($destination, 'wb');

        curl_setopt_array($handle, [
            CURLOPT_FILE => $file,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => 900,
            CURLOPT_USERAGENT => 'Roundcube Desktop build',
        ]);

        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        fclose($file);

        if ($ok === false || $status < 200 || $status >= 300) {
            @unlink($destination);

            throw new RuntimeException("Download failed ({$status}): {$url}");
        }

        return;
    }

    $data = @file_get_contents($url);

    if (!is_string($data) || $data === '') {
        throw new RuntimeException("Download failed: {$url}");
    }

    file_put_contents($destination, $data);
}

/**
 * @param  array<int, string>  $command
 */
function runCommand(array $command, ?string $cwd = null): string
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd);

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start: ' . implode(' ', $command));
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    if ($code !== 0) {
        throw new RuntimeException(
            'Command failed (' . $code . '): ' . implode(' ', $command) . PHP_EOL . trim($stdout . PHP_EOL . $stderr)
        );
    }

    return (string) $stdout;
}

function deleteDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }

    @rmdir($dir);
}
