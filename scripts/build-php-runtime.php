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
    if ($os !== $hostOs) {
        throw new RuntimeException("Building a static {$os}/{$arch} PHP runtime requires running on {$os}.");
    }

    if ($arch !== $hostArch) {
        if ($os !== 'mac') {
            throw new RuntimeException("Building a static {$os}/{$arch} PHP runtime requires running on that platform/arch. Run this build on the target platform, or place a prebuilt ldap-enabled zip at {$zipPath}.");
        }

        if ($arch === 'arm64' && !macHardwareIsArm()) {
            throw new RuntimeException('Building the arm64 macOS PHP runtime requires Apple Silicon hardware. Run it on an Apple Silicon Mac, or place a prebuilt ldap-enabled zip at ' . $zipPath . '.');
        }

        if ($arch === 'x64' && macHardwareIsArm() && !macRosettaAvailable()) {
            throw new RuntimeException('Building the x64 macOS PHP runtime on Apple Silicon requires Rosetta 2. Install it with: softwareupdate --install-rosetta');
        }
    }

    $spcVersion = '2.8.5';
    $asset = match ($os . '-' . $arch) {
        'linux-x64' => 'spc-linux-x86_64.tar.gz',
        'linux-arm64' => 'spc-linux-aarch64.tar.gz',
        'mac-x64' => 'spc-macos-x86_64.tar.gz',
        'mac-arm64' => 'spc-macos-aarch64.tar.gz',
        default => throw new RuntimeException("No static-php-cli build for {$os}/{$arch}."),
    };

    $toolsDir = $runtimeRoot . '/tools/static-php-cli' . ($os === 'mac' ? '-' . $arch : '');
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

    // When the build is launched from a translated x86_64 PHP process on
    // Apple Silicon, child processes inherit the Rosetta translation and
    // report x86_64 to uname/cmake/configure even for an arm64 SPC binary.
    // Force the target architecture for SPC and everything it spawns.
    $spcExec = $os === 'mac'
        ? ['/usr/bin/arch', $arch === 'arm64' ? '-arm64' : '-x86_64', $spc]
        : [$spc];

    $extensionsFile = $root . '/vendor/nativephp/php-bin/php-extensions.txt';
    $extensions = array_values(array_filter(array_map('trim', explode(',', (string) @file_get_contents($extensionsFile)))));

    // bz2 is not needed by Roundcube/the app and its upstream source host is
    // frequently slow or blocked; skipping it removes a common build failure.
    $extensions = array_values(array_filter($extensions, fn (string $ext) => !in_array($ext, ['bz2'], true)));

    if (!in_array('ldap', $extensions, true)) {
        $extensions[] = 'ldap';
    }

    $extensionList = implode(',', $extensions);
    $libraries = trim((string) @file_get_contents($root . '/vendor/nativephp/php-bin/php-libraries.txt'));

    echo "Building static PHP {$version} with extensions: {$extensionList}\n";

    $macEnv = $os === 'mac' ? ensureMacBuildTools() : [];

    // static-php-cli expects its own pkg-config and (on Linux) Zig toolchain
    // inside its working directory. Install them with retries; fall back to the
    // native GCC toolchain if Zig cannot be downloaded.
    $pkgArch = str_replace('aarch64', 'arm64', strtolower((string) php_uname('m'))) === 'arm64' ? 'aarch64-linux' : 'x86_64-linux';

    $installSpawns = [
        ['pkg-config'],
    ];

    foreach ($installSpawns as $packages) {
        $install = array_merge($spcExec, ['install-pkg', implode(',', $packages), '--no-interaction']);
        runWithRetries($install, $toolsDir, 2, 60, 'SPC package ' . implode(',', $packages));
    }

    $toolchainEnv = $macEnv;
    $zigInstalled = false;

    if ($os === 'linux') {
        $zigPath = $toolsDir . '/pkgroot/' . $pkgArch . '/zig/zig';
        $zigInstalled = is_file($zigPath);

        if (!$zigInstalled) {
            try {
                runWithRetries(array_merge($spcExec, ['install-pkg', 'zig-' . $pkgArch, '--no-interaction']), $toolsDir, 1, 60, 'Zig toolchain');
                $zigInstalled = is_file($zigPath);
            } catch (Throwable $e) {
                echo 'Zig toolchain unavailable (' . $e->getMessage() . "); falling back to native GCC toolchain.\n";
            }
        }

        if ($zigInstalled) {
            // SPC's embedded env.ini defaults SPC_LIBC=musl, which selects the
            // musl-toolchain path. Use a generic target triple (not Zig's
            // "native" CPU) so the binary does not require the CI runner's
            // newer CPU instructions (e.g. AVX-512) and run on other machines.
            $toolchainEnv['SPC_LIBC'] = 'musl';
            $toolchainEnv['SPC_TARGET'] = $pkgArch . '-musl';
        } else {
            // SPC_LIBC=glibc selects GccNativeToolchain and avoids the Zig/musl download.
            $toolchainEnv['SPC_LIBC'] = 'glibc';
            $toolchainEnv['SPC_TARGET'] = '';
        }
    }

    if ($os === 'mac') {
        // SPC 2.8.5 passes the target triple to CFLAGS/EXTRA_CFLAGS but not to
        // CXXFLAGS, so C++ extensions (intl) are built for the host arch while
        // PHP is linked for the target arch. Inject matching C++ flags so both
        // architectures agree when cross-building (e.g. mac x64 on arm64).
        $targetTriple = $arch === 'arm64' ? 'arm64-apple-darwin' : 'x86_64-apple-darwin';
        $toolchainEnv['CXXFLAGS'] = '-g -fstack-protector-strong -fpic -fpie -Werror=unknown-warning-option --target=' . $targetTriple . ' -Os';
        // CMake defaults CMAKE_OSX_ARCHITECTURES to the arch of the cmake
        // binary (often an Intel Homebrew cmake), which appends -arch x86_64
        // and overrides --target for libraries built with CMake.
        $toolchainEnv['CMAKE_OSX_ARCHITECTURES'] = $arch === 'arm64' ? 'arm64' : 'x86_64';
    }

    // Retry the source download step: static-php-cli occasionally hits transient
    // TLS/connection timeouts from upstream mirrors.
    $download = array_merge($spcExec, [
        'download',
        '--with-php=' . $version,
        '--for-extensions=' . $extensionList,
        '--prefer-pre-built',
        '--without-suggestions',
        '--retry=3',
        '--no-interaction',
    ]);

    if ($libraries !== '') {
        // Build passes these extra libs via --with-libs; download must fetch
        // them too (--without-suggestions otherwise skips them).
        $download[] = '--for-libs=' . $libraries;
    }

    runWithRetries($download, $toolsDir, 3, 600, 'PHP source download');

    $build = array_merge($spcExec, ['build', '--build-cli', $extensionList]);

    if ($libraries !== '') {
        $build[] = '--with-libs=' . $libraries;
    }

    // Libraries in buildroot are toolchain-specific (glibc vs musl). If the
    // selected toolchain changed, or an old buildroot has no marker, rebuild
    // cleanly instead of linking incompatible objects.
    $selectedToolchain = $os === 'mac'
        ? 'clang-native-macos-' . $arch
        : ($zigInstalled ? 'zig-' . $pkgArch . '-musl' : 'gcc-glibc');
    $toolchainMarker = $toolsDir . '/.roundcube-toolchain';
    $previousToolchain = is_file($toolchainMarker) ? trim((string) file_get_contents($toolchainMarker)) : '';
    $needsClean = is_dir($toolsDir . '/buildroot') && $previousToolchain !== $selectedToolchain;

    if ($needsClean) {
        echo "Toolchain changed ({$previousToolchain} -> {$selectedToolchain}); cleaning SPC buildroot/source...\n";
        // Clean manually: SPC's --with-clean removes sources after extracting
        // them, leaving php-src missing for the patch step.
        deleteDirectory($toolsDir . '/buildroot');
        deleteDirectory($toolsDir . '/source');
    }

    runCommand($build, $toolsDir, 0, $toolchainEnv);
    file_put_contents($toolchainMarker, $selectedToolchain . PHP_EOL);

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

function macHardwareIsArm(): bool
{
    if (PHP_OS_FAMILY !== 'Darwin') {
        return false;
    }

    return trim((string) @shell_exec('sysctl -n hw.optional.arm64 2>/dev/null')) === '1';
}

function macRosettaAvailable(): bool
{
    if (PHP_OS_FAMILY !== 'Darwin' || !macHardwareIsArm()) {
        return true;
    }

    $status = 1;
    @exec('/usr/bin/arch -x86_64 /usr/bin/true >/dev/null 2>&1', $output, $status);

    return $status === 0;
}

/**
 * Ensure the macOS command-line build tools required by static-php-cli are
 * installed. Homebrew is used when available; missing Xcode CLT tools are
 * reported with the command needed to install them.
 *
 * @return array<string, string> extra environment (PATH) for the build
 */
function ensureMacBuildTools(): array
{
    $required = [
        'curl', 'make', 'bison', 're2c', 'flex', 'git',
        'autoconf', 'automake', 'tar', 'libtool', 'unzip', 'xz', 'gzip',
        'bzip2', 'cmake', 'glibtoolize',
    ];
    $systemTools = ['curl', 'make', 'tar', 'unzip', 'gzip', 'bzip2', 'git', 'libtool'];

    $missing = array_values(array_filter($required, fn (string $cmd) => !commandExists($cmd)));
    $needsBison = !macBisonVersionOk();

    if ($needsBison && !in_array('bison', $missing, true)) {
        $missing[] = 'bison';
    }

    $hardMissing = array_values(array_intersect($missing, $systemTools));

    if ($hardMissing !== []) {
        throw new RuntimeException('Install the Xcode Command Line Tools first (missing: ' . implode(', ', $hardMissing) . '): xcode-select --install');
    }

    if ($missing !== []) {
        if (!commandExists('brew')) {
            throw new RuntimeException('Missing macOS build tools (' . implode(', ', $missing) . '). Install Homebrew and run: brew install ' . implode(' ', $missing));
        }

        $formulas = [
            'glibtoolize' => 'libtool',
        ];
        $install = [];

        foreach ($missing as $cmd) {
            $install[] = $formulas[$cmd] ?? $cmd;
        }

        $install = array_values(array_unique($install));
        echo 'Installing missing macOS build tools with Homebrew: ' . implode(', ', $install) . "\n";

        runCommand(
            array_merge(['brew', 'install', '--formula'], $install),
            null,
            1800,
            [
                'HOMEBREW_NO_AUTO_UPDATE' => '1',
                'HOMEBREW_NO_INSTALL_CLEANUP' => '1',
                'HOMEBREW_NO_ENV_HINTS' => '1',
            ],
        );
    }

    $path = (string) getenv('PATH');
    $brewPrefix = commandExists('brew') ? trim(runCommand(['brew', '--prefix'])) : '';
    $extraDirs = [];

    if ($brewPrefix !== '') {
        foreach ([
            $brewPrefix . '/opt/bison/bin',
            $brewPrefix . '/opt/libtool/libexec/gnubin',
            $brewPrefix . '/opt/libtool/bin',
            $brewPrefix . '/bin',
            $brewPrefix . '/sbin',
        ] as $dir) {
            if (is_dir($dir)) {
                $extraDirs[] = $dir;
            }
        }
    }

    $env = [];

    if ($extraDirs !== []) {
        $env['PATH'] = implode(':', array_merge($extraDirs, [$path]));
        putenv('PATH=' . $env['PATH']);
    }

    $stillMissing = array_values(array_filter($required, fn (string $cmd) => !commandExists($cmd)));

    if ($stillMissing !== [] || !macBisonVersionOk()) {
        throw new RuntimeException('macOS build tools are still missing after installation: ' . implode(', ', $stillMissing));
    }

    return $env;
}

function commandExists(string $command): bool
{
    $output = @shell_exec('command -v ' . escapeshellarg($command) . ' 2>/dev/null');

    return is_string($output) && trim($output) !== '';
}

function macBisonVersionOk(): bool
{
    $output = @shell_exec('bison --version 2>/dev/null');

    if (!is_string($output) || !preg_match('/bison \(GNU Bison\) (\d+)\./', $output, $matches)) {
        return false;
    }

    return (int) $matches[1] >= 3;
}

function buildWindowsRuntime(string $root, string $version, string $arch, string $tmpDir, string $zipPath): void
{
    if ($arch !== 'x64') {
        throw new RuntimeException('Only Windows x64 PHP runtimes are supported.');
    }

    $url = 'https://windows.php.net/downloads/releases/latest/php-' . $version . '-nts-Win32-vs16-x64-latest.zip';
    $download = $tmpDir . '/php-windows.zip';
    echo "Downloading Windows PHP {$version}...\n";
    downloadFileWithRetry($url, $download);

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

/**
 * @param  array<int, string>  $command
 * @param  array<string, string>  $env
 */
function runWithRetries(array $command, ?string $cwd, int $attempts, int $timeout, string $label, array $env = []): string
{
    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        try {
            return runCommand($command, $cwd, $timeout, $env);
        } catch (RuntimeException $e) {
            if ($attempt >= $attempts) {
                throw new RuntimeException($label . ' failed after ' . $attempts . ' attempt(s): ' . $e->getMessage(), 0, $e);
            }

            $wait = 5 * $attempt;
            echo "{$label} attempt {$attempt} failed; retrying in {$wait}s...\n";
            sleep($wait);
        }
    }

    throw new RuntimeException($label . ' failed.');
}

function downloadFileWithRetry(string $url, string $destination, int $attempts = 3): void
{
    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        try {
            downloadFile($url, $destination);

            return;
        } catch (Throwable $e) {
            @unlink($destination);

            if ($attempt >= $attempts) {
                throw $e;
            }

            $wait = 3 * $attempt;
            echo "Download attempt {$attempt} failed ({$e->getMessage()}); retrying in {$wait}s...\n";
            sleep($wait);
        }
    }
}

function downloadFile(string $url, string $destination): void
{
    $dir = dirname($destination);

    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $curlError = '';

    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        $file = fopen($destination, 'wb');
        $options = [
            CURLOPT_FILE => $file,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => 900,
            CURLOPT_USERAGENT => 'Roundcube Desktop build',
        ];
        $caFile = findCaBundle();

        if ($caFile !== null) {
            $options[CURLOPT_CAINFO] = $caFile;
            $options[CURLOPT_SSL_VERIFYPEER] = true;
            $options[CURLOPT_SSL_VERIFYHOST] = 2;
        }

        curl_setopt_array($handle, $options);

        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = (string) curl_error($handle);
        curl_close($handle);
        fclose($file);

        if ($ok !== false && $status >= 200 && $status < 300) {
            return;
        }

        @unlink($destination);
        $curlError = "status {$status}" . ($curlError !== '' ? ': ' . $curlError : '');
    }

    // Fall back to the system curl binary (for example when PHP's curl has no
    // configured CA bundle on Windows or a sandboxed macOS PHP).
    if (commandExists('curl')) {
        try {
            runCommand(['curl', '-fsSL', '--retry', '2', '--connect-timeout', '30', '-o', $destination, $url], null, 900);

            if (is_file($destination) && filesize($destination) > 0) {
                return;
            }
        } catch (Throwable $e) {
            $curlError = trim($curlError . '; system curl: ' . $e->getMessage(), '; ');
        }

        @unlink($destination);
    }

    throw new RuntimeException('Download failed' . ($curlError !== '' ? " ({$curlError})" : '') . ": {$url}");
}

function findCaBundle(): ?string
{
    $candidates = [];

    foreach (['curl.cainfo', 'openssl.cafile'] as $ini) {
        $value = ini_get($ini);

        if (is_string($value) && $value !== '') {
            $candidates[] = $value;
        }
    }

    $candidates[] = dirname(__DIR__) . '/vendor/nativephp/desktop/resources/cacert.pem';
    $candidates[] = dirname(__DIR__) . '/vendor/nativephp/php-bin/cacert.pem';
    $candidates[] = '/etc/ssl/certs/ca-certificates.crt';
    $candidates[] = '/etc/ssl/cert.pem';

    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * @param  array<int, string>  $command
 */
function runCommand(array $command, ?string $cwd = null, int $timeout = 0, array $env = []): string
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $processEnv = null;

    if ($env !== []) {
        $baseEnv = getenv();
        $processEnv = is_array($baseEnv) ? array_merge($baseEnv, $env) : $env;
    }

    $process = proc_open($command, $descriptors, $pipes, $cwd, $processEnv);

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start: ' . implode(' ', $command));
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $started = microtime(true);
    $exitCode = null;

    while (true) {
        $status = proc_get_status($process);
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);

        if (!$status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }

        if ($timeout > 0 && (microtime(true) - $started) > $timeout) {
            proc_terminate($process, 9);
            usleep(100000);
            $exitCode = 124;
            $stderr .= "\nTimed out after {$timeout}s.";
            break;
        }

        usleep(50000);
    }

    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closeCode = proc_close($process);

    if ($exitCode === null || $exitCode === -1) {
        $exitCode = $closeCode;
    }

    if ($exitCode !== 0) {
        throw new RuntimeException(
            'Command failed (' . ($exitCode === 124 ? 'timeout' : $exitCode) . '): ' . implode(' ', $command) . PHP_EOL . trim($stdout . PHP_EOL . $stderr)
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
