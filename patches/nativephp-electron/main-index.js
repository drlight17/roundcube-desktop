// Patched by Roundcube Desktop. Marker: DESKTOP_CLI_IMPORT
import NativePHP from '#plugin';
import { app, BrowserWindow } from 'electron';
import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'path';
import { createSplash } from './splash.js';
// Inherit User's PATH in Process & ChildProcess
import fixPath from 'fix-path';
fixPath();

const buildPath = path.resolve(import.meta.dirname, import.meta.env.MAIN_VITE_NATIVEPHP_BUILD_PATH);
const defaultIcon = path.join(buildPath, 'icon.png');
const certificate = path.join(buildPath, 'cacert.pem');

const executable = process.platform === 'win32' ? 'php.exe' : 'php';
const phpBinary = path.join(buildPath, 'php', executable);
const appPath = path.join(buildPath, 'app');

let splashWindow;

function findImportArgument(argv) {
    for (let i = 0; i < argv.length; i += 1) {
        const arg = argv[i];

        if (arg === '-i' || arg === '--import') {
            const value = argv[i + 1];

            return value && !value.startsWith('-') ? value : '';
        }

        if (arg.startsWith('--import=')) {
            return arg.slice('--import='.length);
        }
    }

    return null;
}

function stripImportArguments(argv) {
    const result = [];

    for (let i = 0; i < argv.length; i += 1) {
        const arg = argv[i];

        if (arg === '-i' || arg === '--import') {
            i += 1;
            continue;
        }

        if (arg.startsWith('--import=')) {
            continue;
        }

        result.push(arg);
    }

    return result;
}

function safeAppPath(name) {
    try {
        return app.getPath(name);
    } catch (error) {
        return '';
    }
}

function ensureCliImportEnvironment(runtimeAppPath) {
    const userData = safeAppPath('userData');
    const storagePath = path.join(userData, 'storage');
    const databasePath = path.join(userData, 'database');
    const databaseFile = path.join(databasePath, 'database.sqlite');
    const bootstrapCache = path.join(userData, 'bootstrap', 'cache');

    for (const dir of [
        bootstrapCache,
        path.join(storagePath, 'logs'),
        path.join(storagePath, 'framework', 'cache'),
        path.join(storagePath, 'framework', 'sessions'),
        path.join(storagePath, 'framework', 'views'),
        databasePath,
    ]) {
        fs.mkdirSync(dir, { recursive: true });
    }

    if (!fs.existsSync(storagePath)) {
        try {
            fs.cpSync(path.join(runtimeAppPath, 'storage'), storagePath, { recursive: true });
        } catch (error) {
            // Laravel will create its required folders as needed.
        }
    }

    if (!fs.existsSync(databaseFile)) {
        fs.writeFileSync(databaseFile, '');
    }

    const env = {
        ...process.env,
        APP_ENV: process.env.NODE_ENV === 'development' ? 'local' : 'production',
        APP_DEBUG: process.env.NODE_ENV === 'development' ? 'true' : 'false',
        LARAVEL_STORAGE_PATH: storagePath,
        NATIVEPHP_RUNNING: 'true',
        NATIVEPHP_STORAGE_PATH: storagePath,
        NATIVEPHP_DATABASE_PATH: databaseFile,
        NATIVEPHP_USER_HOME_PATH: safeAppPath('home'),
        NATIVEPHP_APP_DATA_PATH: safeAppPath('appData'),
        NATIVEPHP_USER_DATA_PATH: userData,
        NATIVEPHP_DESKTOP_PATH: safeAppPath('desktop'),
        NATIVEPHP_DOCUMENTS_PATH: safeAppPath('documents'),
        NATIVEPHP_DOWNLOADS_PATH: safeAppPath('downloads'),
        NATIVEPHP_MUSIC_PATH: safeAppPath('music'),
        NATIVEPHP_PICTURES_PATH: safeAppPath('pictures'),
        NATIVEPHP_VIDEOS_PATH: safeAppPath('videos'),
        NATIVEPHP_RECENT_PATH: safeAppPath('recent'),
        NATIVEPHP_EXTRAS_PATH: app.isPackaged
            ? path.join(process.resourcesPath, '..', 'extras')
            : path.join(process.env.APP_PATH || runtimeAppPath, 'extras'),
    };

    if (process.env.NODE_ENV !== 'development') {
        env.APP_SERVICES_CACHE = path.join(bootstrapCache, 'services.php');
        env.APP_PACKAGES_CACHE = path.join(bootstrapCache, 'packages.php');
        env.APP_CONFIG_CACHE = path.join(bootstrapCache, 'config.php');
        env.APP_ROUTES_CACHE = path.join(bootstrapCache, 'routes-v7.php');
        env.APP_EVENTS_CACHE = path.join(bootstrapCache, 'events.php');
    }

    return { env, storagePath, databaseFile };
}

function runCliImport(importPath) {
    if (!importPath) {
        console.error('Missing JSON file path after -i/--import.');

        return false;
    }

    const absolutePath = path.resolve(process.cwd(), importPath);

    if (!fs.existsSync(absolutePath)) {
        console.error(`Import file not found: ${absolutePath}`);

        return false;
    }

    const runtimeAppPath = process.env.NODE_ENV === 'development' ? (process.env.APP_PATH || appPath) : appPath;
    const { env } = ensureCliImportEnvironment(runtimeAppPath);
    const securedBundle = process.env.NODE_ENV !== 'development'
        && fs.existsSync(path.join(appPath, 'build', '__nativephp_app_bundle'));
    const prefix = securedBundle ? [path.join(appPath, 'build', '__nativephp_app_bundle'), 'artisan'] : ['artisan'];
    const options = {
        cwd: runtimeAppPath,
        env,
        stdio: 'inherit',
    };

    console.log('Importing settings from', absolutePath);

    const migrate = spawnSync(phpBinary, [...prefix, 'migrate', '--force'], options);

    if (migrate.error) {
        console.error('Unable to run migrations:', migrate.error.message);

        return false;
    }

    const result = spawnSync(phpBinary, [...prefix, 'desktop:import', absolutePath], options);

    if (result.error) {
        console.error('Unable to run import:', result.error.message);

        return false;
    }

    if (result.status !== 0) {
        console.error('Import failed with exit code', result.status);

        return false;
    }

    return true;
}

function relaunchNormally() {
    const appImage = process.env.APPIMAGE;
    let args = stripImportArguments(process.argv.slice(1)).filter((arg) =>
        !arg.startsWith('--appimage')
        && !arg.startsWith('--relaunch-parent=')
        && (!appImage || arg !== '.'),
    );

    if (appImage) {
        const quote = (value) => `'${String(value).replace(/'/g, `'\\''`)}'`;
        const command = `while kill -0 ${process.pid} 2>/dev/null; do sleep 0.1; done; exec ${[appImage, ...args].map(quote).join(' ')}`;

        try {
            spawn('/bin/sh', ['-c', command], { detached: true, stdio: 'ignore' }).unref();
        } catch (error) {
            app.relaunch({ execPath: appImage, args });
        }

        app.exit(0);

        return;
    }

    app.relaunch({ args: [...args, `--relaunch-parent=${process.pid}`] });
    app.exit(0);
}

app.whenReady().then(() => {
    const importPath = findImportArgument(process.argv.slice(1));

    if (importPath !== null) {
        try {
            if (runCliImport(importPath)) {
                relaunchNormally();
            } else {
                app.exit(1);
            }
        } catch (error) {
            console.error('CLI import failed:', error instanceof Error ? error.message : error);
            app.exit(1);
        }

        return;
    }

    try {
        splashWindow = createSplash(appPath, import.meta.dirname);
    } catch (error) {
        console.error('Error creating splash screen:', error);
    }

    NativePHP.bootstrap(app, defaultIcon, phpBinary, certificate, appPath);
});

app.on('browser-window-created', (event, window) => {
    if (splashWindow && window !== splashWindow) {
        window.webContents.on('did-navigate', (evt, url) => {
            if (url.startsWith('http://127.0.0.1') || url.startsWith('http://localhost')) {
                if (splashWindow) {
                    splashWindow.close();
                    splashWindow = null;
                }
            }
        });
    }
});
