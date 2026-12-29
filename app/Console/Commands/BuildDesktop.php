<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Native\Desktop\Builder\Builder;
use Native\Desktop\Drivers\Electron\Commands\BuildCommand;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;
use ReflectionMethod;
use Throwable;

class BuildDesktop extends Command
{
    protected $signature = 'desktop:build
        {target=build : build, build-win, build-linux, build-mac, or a single format target}
        {--force : Skip host platform checks}
        {--fresh : Force a fresh Electron dependency install}';

    protected $description = 'Build the Roundcube Desktop installers for Windows, Linux, and macOS';

    /**
     * Every plan entry is [os, arch, electron-builder targets].
     *
     * @var array<string, array<int, array{os: string, arch: string, targets: array<int, string>}>>
     */
    private const PLANS = [
        'build' => [
            ['os' => 'win', 'arch' => 'x64', 'targets' => ['nsis', 'msi', 'zip']],
            ['os' => 'linux', 'arch' => 'x64', 'targets' => ['AppImage', 'deb', 'rpm', 'tar.gz']],
            ['os' => 'mac', 'arch' => 'x64,arm64', 'targets' => ['dmg']],
        ],
        'build-win' => [
            ['os' => 'win', 'arch' => 'x64', 'targets' => ['nsis', 'msi', 'zip']],
        ],
        'build-linux' => [
            ['os' => 'linux', 'arch' => 'x64', 'targets' => ['AppImage', 'deb', 'rpm', 'tar.gz']],
        ],
        'build-mac' => [
            ['os' => 'mac', 'arch' => 'x64,arm64', 'targets' => ['dmg']],
        ],
        'build-exe' => [
            ['os' => 'win', 'arch' => 'x64', 'targets' => ['nsis']],
        ],
        'build-msi' => [
            ['os' => 'win', 'arch' => 'x64', 'targets' => ['msi']],
        ],
        'build-zip' => [
            ['os' => 'win', 'arch' => 'x64', 'targets' => ['zip']],
        ],
        'build-appimage' => [
            ['os' => 'linux', 'arch' => 'x64', 'targets' => ['AppImage']],
        ],
        'build-deb' => [
            ['os' => 'linux', 'arch' => 'x64', 'targets' => ['deb']],
        ],
        'build-rpm' => [
            ['os' => 'linux', 'arch' => 'x64', 'targets' => ['rpm']],
        ],
        'build-targz' => [
            ['os' => 'linux', 'arch' => 'x64', 'targets' => ['tar.gz']],
        ],
        'build-dmg' => [
            ['os' => 'mac', 'arch' => 'x64,arm64', 'targets' => ['dmg']],
        ],
    ];

    public function handle(): int
    {
        $target = (string) $this->argument('target');

        if (! isset(self::PLANS[$target])) {
            $this->error("Unknown build target [{$target}].");
            $this->line('Available targets: ' . implode(', ', array_keys(self::PLANS)));

            return self::FAILURE;
        }

        if ($this->devAppRunning()) {
            $this->error('The development app is still running. Close it (run-native) before building so it cannot overwrite the production Electron bundle.');
            $this->line('Stop the dev app/watcher and run the build again.');

            return self::FAILURE;
        }

        $this->applyElectronPatch();

        $skipped = [];
        $plan = self::PLANS[$target];

        if ($target === 'build' && ! $this->option('force')) {
            $hostOs = $this->hostOs();
            $plan = array_values(array_filter($plan, fn (array $step) => $step['os'] === $hostOs));

            $this->line("Host is {$hostOs}; building native artifacts only. Use build-win/build-linux/build-mac on their hosts for the complete set.");
        }

        foreach ($plan as $step) {
            $os = $step['os'];
            $arch = $step['arch'];

            if (! $this->hostSupports($os)) {
                if ($target === 'build' && ! $this->option('force')) {
                    $this->warn("Skipping {$os}: this host cannot build {$os} packages. Run build-{$os} on an appropriate host.");
                    $skipped[] = $os;

                    continue;
                }

                if (! $this->option('force')) {
                    $this->error("Cannot build {$os} on " . PHP_OS_FAMILY . '. Use the matching host or pass --force.');
                    $this->line($this->hostHint($os));

                    return self::FAILURE;
                }
            }

            $this->info("Building {$os} ({$arch}) targets: " . implode(', ', $step['targets']));

            try {
                $this->buildFor($os, $arch, $step['targets']);
            } catch (Throwable $e) {
                $this->newLine();
                $this->error("Build for {$os} failed: " . $e->getMessage());

                return self::FAILURE;
            }
        }

        $this->newLine();
        $this->info('Build artifacts in ' . $this->outputPath());
        $this->listArtifacts();

        if ($skipped !== []) {
            $this->newLine();
            $this->warn('Skipped platforms: ' . implode(', ', array_unique($skipped)) . '. Build them on their native hosts.');
        }

        return self::SUCCESS;
    }

    protected function ensurePhpRuntime(string $os, string $arch): void
    {
        $result = Process::path(base_path())
            ->forever()
            ->run([
                PHP_BINARY,
                base_path('scripts/build-php-runtime.php'),
                '--os=' . $os,
                '--arch=' . $arch,
                '--version=8.3',
            ], function (string $type, string $output) {
                $this->output->write($output);
            });

        if ($result->failed()) {
            throw new \RuntimeException(trim($result->errorOutput()) ?: 'Could not build the self-contained PHP runtime.');
        }
    }

    /**
     * Point NativePHP's local PHP binary resolver at our ldap-enabled runtime.
     */
    protected function useLocalPhpRuntime(): void
    {
        $runtime = base_path('nativephp/php-runtime');

        putenv('NATIVEPHP_BIN_SOURCE=local');
        putenv('NATIVEPHP_PHP_BINARY_PATH=' . $runtime);
        $_ENV['NATIVEPHP_BIN_SOURCE'] = 'local';
        $_ENV['NATIVEPHP_PHP_BINARY_PATH'] = $runtime;
        $_SERVER['NATIVEPHP_BIN_SOURCE'] = 'local';
        $_SERVER['NATIVEPHP_PHP_BINARY_PATH'] = $runtime;
    }

    protected function applyElectronPatch(): void
    {
        $keytar = Process::path(base_path())->run([PHP_BINARY, base_path('scripts/ensure-keytar.php')]);

        if ($keytar->failed()) {
            throw new \RuntimeException('Unable to install the keytar dependency: ' . $keytar->errorOutput());
        }

        $result = Process::path(base_path())->run([PHP_BINARY, base_path('scripts/patch-nativephp-electron.php')]);

        if ($result->failed()) {
            throw new \RuntimeException('Unable to apply the NativePHP tray patch: ' . $result->errorOutput());
        }
    }

    protected function buildFor(string $os, string $arch, array $targets): bool
    {
        $builder = app(Builder::class);

        $architectures = array_values(array_filter(array_map('trim', explode(',', $arch))));

        if ($os === 'mac') {
            $machine = strtolower((string) php_uname('m'));
            $hostArch = (str_contains($machine, 'arm') || str_contains($machine, 'aarch64')) ? 'arm64' : 'x64';
            $armHardware = trim((string) @shell_exec('sysctl -n hw.optional.arm64 2>/dev/null')) === '1';
            $supported = [];

            foreach ($architectures as $architecture) {
                $runtimeZip = base_path("nativephp/php-runtime/bin/mac/{$architecture}/php-8.3.zip");
                $canBuildHere = $architecture !== 'arm64' || $armHardware || $architecture === $hostArch;

                if ($canBuildHere || is_file($runtimeZip)) {
                    $supported[] = $architecture;
                } else {
                    $this->warn("Skipping mac/{$architecture}: building the arm64 PHP runtime requires Apple Silicon hardware and no prebuilt zip was found.");
                }
            }

            $architectures = $supported !== [] ? $supported : [$hostArch];
            $arch = implode(',', $architectures);
        }

        foreach ($architectures as $architecture) {
            $this->components->task("Preparing self-contained PHP runtime with LDAP ({$os}/{$architecture})", function () use ($os, $architecture) {
                $this->ensurePhpRuntime($os, $architecture);
            });
        }

        $this->useLocalPhpRuntime();

        $environment = $this->buildEnvironment();
        $environment['NATIVEPHP_PHP_BINARY_PATH'] = base_path('nativephp/php-runtime/bin');
        $environment['NATIVEPHP_BIN_SOURCE'] = 'local';

        $this->components->task('Preparing PHP and application bundle', function () use ($builder) {
            $builder->preProcess();
            $this->patchElectronPackage();
        });

        $electronDependencies = ElectronServiceProvider::electronPath('node_modules/electron/path.txt');

        if ($this->option('fresh') || ! is_file($electronDependencies)) {
            $this->components->task('Installing Electron dependencies', function () use ($environment) {
                // electron-builder is a devDependency and its postinstall script
                // runs during `npm ci`; NODE_ENV=production would omit it.
                $installEnvironment = $environment;
                unset($installEnvironment['NODE_ENV']);

                $this->runProcess([$this->npm(), 'ci', '--include=dev'], $installEnvironment);
            });
        } else {
            $this->components->task('Electron dependencies already installed', fn () => null);
        }

        $this->components->task('Building production Electron bundle', function () use ($environment) {
            $this->runProcess([$this->npm(), 'run', 'build'], $environment);
            $this->assertProductionBundle();
        });

        $this->components->task('Copying application into the Electron build', function () use ($builder) {
            if ($builder->hasBundled()) {
                $builder->copyBundleToBuildDirectory();
            } else {
                $builder->warnUnsecureBuild();
                $builder->copyToBuildDirectory();
                $builder->cleanEnvFile();
                $builder->pruneVendorDirectory();
            }

            $builder->copyCertificateAuthority();
            $this->installIcons();
        });

        $command = [
            $this->node(),
            'node_modules/electron-builder/cli.js',
            '-p', 'never',
            '--' . $os,
        ];

        // electron-builder consumes the platform targets as an array directly
        // after the platform flag, before architecture or config flags.
        foreach ($targets as $format) {
            $command[] = $format;
        }

        foreach ($architectures as $architecture) {
            $command[] = '--' . $architecture;
        }

        $command[] = '--config';
        $command[] = 'electron-builder.mjs';

        $this->components->task("Packaging {$os} artifacts", function () use ($command, $environment) {
            $this->runProcess($command, $environment);
        });

        $this->components->task('Running post-build steps', function () use ($builder) {
            $builder->postProcess();
        });

        return true;
    }

    protected function runProcess(array $command, array $environment): void
    {
        $result = Process::path(ElectronServiceProvider::electronPath())
            ->env($environment)
            ->forever()
            ->run($command, function (string $type, string $output) {
                $this->output->write($output);
            });

        if ($result->failed()) {
            throw new \RuntimeException(trim($result->errorOutput()) ?: 'The build command failed.');
        }
    }

    protected function buildEnvironment(): array
    {
        try {
            $command = app(BuildCommand::class);
            $method = new ReflectionMethod($command, 'getEnvironmentVariables');
            $method->setAccessible(true);

            return $method->invoke($command) + [
                'NATIVEPHP_BUILDING' => true,
                'NODE_ENV' => 'production',
            ];
        } catch (Throwable $e) {
            throw new \RuntimeException('Unable to resolve the NativePHP build environment: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * The production bundle must resolve resources/build relative to the app
     * archive, never to the developer's project path.
     */
    protected function assertProductionBundle(): void
    {
        $file = ElectronServiceProvider::electronPath('out/main/index.js');
        $contents = is_file($file) ? (string) file_get_contents($file) : '';

        if ($contents === '' || !str_contains($contents, '/build') && !str_contains($contents, '\\\\build')) {
            throw new \RuntimeException('The production Electron bundle was not generated.');
        }

        $normalized = str_replace('\\', '/', $contents);
        $source = rtrim(str_replace('\\', '/', base_path()), '/');

        if ($source !== '' && str_contains($normalized, $source . '/')) {
            throw new \RuntimeException('The Electron bundle still contains development paths; the production build did not replace the dev bundle.');
        }
    }

    protected function devAppRunning(): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return false;
        }

        try {
            $result = Process::run(['pgrep', '-f', 'node_modules/electron/dist/electron \.$']);

            if ($result->successful() && trim($result->output()) !== '') {
                return true;
            }

            $watcher = Process::run(['pgrep', '-f', 'electron-vite dev']);

            return $watcher->successful() && trim($watcher->output()) !== '';
        } catch (Throwable) {
            return false;
        }
    }

    protected function patchElectronPackage(): void
    {
        $path = ElectronServiceProvider::electronPath('package.json');
        $package = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $package['name'] = Str::slug((string) config('app.name'));
        $package['version'] = (string) config('nativephp.version');
        $package['description'] = (string) config('nativephp.description');
        $package['author'] = (string) config('nativephp.author');
        $package['homepage'] = (string) config('nativephp.website');

        file_put_contents($path, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    protected function installIcons(): void
    {
        foreach (['icon.png', 'icon.ico', 'icon.icns'] as $icon) {
            $source = public_path($icon);

            if (! is_file($source)) {
                continue;
            }

            File::ensureDirectoryExists(ElectronServiceProvider::electronPath('build'));
            File::ensureDirectoryExists(ElectronServiceProvider::buildPath());

            File::copy($source, ElectronServiceProvider::electronPath('build/' . $icon));
            File::copy($source, ElectronServiceProvider::buildPath($icon));
        }
    }

    protected function hostOs(): string
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => 'win',
            'Darwin' => 'mac',
            default => 'linux',
        };
    }

    protected function hostSupports(string $os): bool
    {
        return match ($os) {
            'linux' => PHP_OS_FAMILY === 'Linux',
            'mac' => PHP_OS_FAMILY === 'Darwin',
            'win' => in_array(PHP_OS_FAMILY, ['Windows', 'Linux', 'Darwin'], true) && (PHP_OS_FAMILY === 'Windows' || $this->wineAvailable()),
            default => false,
        };
    }

    protected function hostHint(string $os): string
    {
        return match ($os) {
            'linux' => 'Build Linux packages on Linux (or in a Linux container/CI runner).',
            'mac' => 'Build macOS DMGs on macOS (Apple tooling is required for signing and DMG creation).',
            'win' => 'Build Windows installers on Windows, or install Wine on Linux/macOS.',
            default => '',
        };
    }

    protected function wineAvailable(): bool
    {
        $result = Process::run('wine --version');

        return $result->successful();
    }

    protected function npm(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'npm.cmd' : 'npm';
    }

    protected function node(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'node.exe' : 'node';
    }

    protected function outputPath(): string
    {
        return base_path('nativephp/electron/dist');
    }

    protected function listArtifacts(): void
    {
        $directory = $this->outputPath();

        if (! is_dir($directory)) {
            return;
        }

        $extensions = ['exe', 'msi', 'zip', 'AppImage', 'deb', 'rpm', 'gz', 'dmg'];

        $files = collect(File::files($directory))
            ->filter(fn ($file) => in_array($file->getExtension(), $extensions, true))
            ->sortByDesc(fn ($file) => $file->getMTime());

        if ($files->isEmpty()) {
            $this->line('  (no artifacts found)');

            return;
        }

        foreach ($files as $file) {
            $this->line(sprintf('  %s  %s', $this->humanSize($file->getSize()), $file->getRelativePathname()));
        }
    }

    protected function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        return round($bytes / (1024 ** $power), 1) . ' ' . $units[$power];
    }
}
