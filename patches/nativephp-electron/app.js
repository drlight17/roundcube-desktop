var __awaiter = (this && this.__awaiter) || function (thisArg, _arguments, P, generator) {
    function adopt(value) { return value instanceof P ? value : new P(function (resolve) { resolve(value); }); }
    return new (P || (P = Promise))(function (resolve, reject) {
        function fulfilled(value) { try { step(generator.next(value)); } catch (e) { reject(e); } }
        function rejected(value) { try { step(generator["throw"](value)); } catch (e) { reject(e); } }
        function step(result) { result.done ? resolve(result.value) : adopt(result.value).then(fulfilled, rejected); }
        step((generator = generator.apply(thisArg, _arguments || [])).next());
    });
};
import { app, BrowserWindow, dialog, session, shell } from 'electron';
import { execFile, spawn } from 'node:child_process';
import state from '../state.js';
import mergePreferences from '../webPreferences.js';

// Desktop branding: notification/app name and Windows app id.
app.setName('Roundcube Desktop');
if (process.platform === 'win32') {
    app.setAppUserModelId('com.roundcube.desktop');
}

function applyTaskbarBadge(count) {
    const value = Number(count) || 0;
    state.badgeCount = value;
    try {
        app.setBadgeCount(value);
    }
    catch (error) {
    }
    if (process.platform === 'darwin' && app.dock) {
        try {
            app.dock.setBadge(value > 0 ? String(value) : '');
        }
        catch (error) {
        }
    }
}
function clearTaskbarBadge() {
    applyTaskbarBadge(0);
}
app.on('before-quit', () => {
    state.quitting = true;
    clearTaskbarBadge();
});
app.on('will-quit', clearTaskbarBadge);
process.on('exit', clearTaskbarBadge);
for (const signal of ['SIGTERM', 'SIGINT', 'SIGHUP']) {
    process.on(signal, () => {
        clearTaskbarBadge();
        app.quit();
    });
}
// A second launch switches to the existing instance instead of starting another
// copy of the app and its background workers. A relaunched instance is spawned
// before the old process has finished quitting, so wait for it to exit first.
const relaunchParent = (() => {
    const arg = process.argv.find((value) => value.startsWith('--relaunch-parent='));
    const pid = arg ? Number(arg.slice('--relaunch-parent='.length)) : NaN;
    return Number.isInteger(pid) && pid > 0 ? pid : null;
})();
if (relaunchParent !== null) {
    const deadline = Date.now() + 20000;
    const sleepCell = new Int32Array(new SharedArrayBuffer(4));
    while (Date.now() < deadline) {
        let alive = false;
        try {
            process.kill(relaunchParent, 0);
            alive = true;
        }
        catch (error) {
            alive = error.code === 'EPERM';
        }
        if (!alive) {
            break;
        }
        Atomics.wait(sleepCell, 0, 0, 100);
    }
}
const cliImportRequested = process.argv.slice(1).some((arg) =>
    arg === '-i' || arg === '--import' || arg.startsWith('--import='),
);
const gotSingleInstanceLock = cliImportRequested ? true : app.requestSingleInstanceLock();
if (!gotSingleInstanceLock) {
    app.exit(0);
    process.exit(0);
}
else {
    app.on('second-instance', () => {
        const stateWindows = state.windows || {};
        const mainWindow = stateWindows.main && !stateWindows.main.isDestroyed()
            ? stateWindows.main
            : BrowserWindow.getAllWindows().find((window) => !window.isDestroyed()) || null;
        state.startHidden = false;
        if (mainWindow) {
            if (mainWindow.isMinimized()) {
                mainWindow.restore();
            }
            try {
                mainWindow.setAlwaysOnTop(true);
            }
            catch (error) {
            }
            mainWindow.show();
            mainWindow.focus();
            mainWindow.moveTop();
            try {
                if (process.platform === 'darwin') {
                    app.dock?.show();
                }
                app.focus({ steal: true });
            }
            catch (error) {
            }
            setTimeout(() => {
                if (!mainWindow.isDestroyed()) {
                    try {
                        mainWindow.setAlwaysOnTop(false);
                    }
                    catch (error) {
                    }
                }
            }, 250);
        }
    });
}

// Clicking the pinned Dock icon on macOS must reveal the running main window
// even when it was hidden to the tray or started hidden.
app.on('activate', () => {
    const stateWindows = state.windows || {};
    const mainWindow = stateWindows.main && !stateWindows.main.isDestroyed()
        ? stateWindows.main
        : BrowserWindow.getAllWindows().find((window) => !window.isDestroyed()) || null;
    if (!mainWindow) {
        return;
    }
    state.startHidden = false;
    if (mainWindow.isMinimized()) {
        mainWindow.restore();
    }
    mainWindow.show();
    mainWindow.focus();
    try {
        if (process.platform === 'darwin') {
            app.dock?.show();
        }
        app.focus({ steal: true });
    }
    catch (error) {
    }
});
// The application menu is removed, so register the platform quit shortcuts on
// every window instead: Cmd+Q on macOS and Alt+X on Windows and Linux.
const isMac = process.platform === 'darwin';
app.on('browser-window-created', (_event, window) => {
    // A page's beforeunload that returns a value (Roundcube's unsaved-compose
    // check) makes Electron cancel the close silently, with no dialog. The
    // desktop app asks for no confirmation, so the close is always allowed.
    window.webContents.on('will-prevent-unload', (event) => {
        event.preventDefault();
    });

    window.webContents.on('before-input-event', (event, input) => {
        if (input.type !== 'keyDown' || input.isAutoRepeat) {
            return;
        }
        const key = (input.key || '').toLowerCase();
        const quit = isMac
            ? input.meta && !input.control && !input.alt && !input.shift && key === 'q'
            : input.alt && !input.control && !input.meta && !input.shift && key === 'x';
        if (quit) {
            event.preventDefault();
            app.quit();
        }
    });
});
import express from 'express';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
const router = express.Router();
let keytarModule = null;
function keytar() {
    return __awaiter(this, void 0, void 0, function* () {
        var _a;
        if (!keytarModule) {
            const imported = yield import('keytar');
            keytarModule = (_a = imported.default) !== null && _a !== void 0 ? _a : imported;
        }
        return keytarModule;
    });
}
function runSecurity(args) {
    return new Promise((resolve, reject) => {
        execFile('/usr/bin/security', args, (error, _stdout, stderr) => {
            if (error) {
                reject(new Error(String(stderr || error.message).trim()));
                return;
            }
            resolve();
        });
    });
}
function setMacKeychainPassword(service, account, password) {
    return __awaiter(this, void 0, void 0, function* () {
        try {
            yield runSecurity(['delete-generic-password', '-a', account, '-s', service]);
        }
        catch (error) {
        }
        try {
            yield runSecurity(['add-generic-password', '-A', '-a', account, '-s', service, '-w', password]);
        }
        catch (error) {
            yield runSecurity(['add-generic-password', '-U', '-A', '-a', account, '-s', service, '-w', password]);
        }
    });
}
function getMacKeychainPassword(service, account) {
    return new Promise((resolve, reject) => {
        execFile('/usr/bin/security', ['find-generic-password', '-a', account, '-s', service, '-w'], (error, stdout, stderr) => {
            if (error) {
                if (/could not be found|item not found/i.test(String(stderr))) {
                    resolve(null);
                    return;
                }
                reject(new Error(String(stderr || error.message).trim()));
                return;
            }
            resolve(String(stdout).replace(/\r?\n$/, ''));
        });
    });
}
router.post('/quit', (req, res) => {
    app.quit();
    res.sendStatus(200);
});
function appWindowForDevTools(preferred) {
    const isAppWindow = (window) => window
        && !window.isDestroyed()
        && !String(window.webContents?.getURL?.() || '').startsWith('devtools://');
    if (isAppWindow(preferred)) {
        return preferred;
    }
    const focused = BrowserWindow.getFocusedWindow();
    if (isAppWindow(focused)) {
        return focused;
    }
    return BrowserWindow.getAllWindows().find((window) => isAppWindow(window)) || null;
}
function toggleWindowDevTools(window) {
    if (!window || window.isDestroyed()) {
        return;
    }
    if (window.webContents.isDevToolsOpened()) {
        window.webContents.closeDevTools();
        window.focus();
    }
    else {
        window.webContents.openDevTools({ mode: 'detach' });
    }
}
router.post('/toggle-devtools', (req, res) => {
    toggleWindowDevTools(appWindowForDevTools(BrowserWindow.getFocusedWindow()));
    res.sendStatus(200);
});
// F12 toggles DevTools from the app window and also from the detached DevTools
// window, so a second press closes it regardless of which window has focus.
app.on('web-contents-created', (_event, contents) => {
    contents.on('before-input-event', (event, input) => {
        if (input.type !== 'keyDown' || input.isAutoRepeat) {
            return;
        }
        if (input.key === 'F12' || input.code === 'F12') {
            event.preventDefault();
            toggleWindowDevTools(appWindowForDevTools(BrowserWindow.fromWebContents(contents)));
        }
    });
});

router.post('/relaunch', (req, res) => {
    const appImage = process.env.APPIMAGE;
    const args = process.argv.slice(1).filter((arg) => !arg.startsWith('--appimage')
        && !arg.startsWith('--relaunch-parent=')
        && (!appImage || arg !== '.'));
    if (appImage) {
        const quote = (value) => `'${String(value).replace(/'/g, `'\\''`)}'`;
        const command = `while kill -0 ${process.pid} 2>/dev/null; do sleep 0.1; done; exec ${[appImage, ...args].map(quote).join(' ')}`;
        try {
            spawn('/bin/sh', ['-c', command], { detached: true, stdio: 'ignore' }).unref();
        }
        catch (error) {
            app.relaunch({ execPath: appImage, args });
        }
        res.sendStatus(200);
        setTimeout(() => app.quit(), 150);
        return;
    }
    const relaunchArgs = [...args, `--relaunch-parent=${process.pid}`];
    try {
        app.relaunch({ args: relaunchArgs });
    }
    catch (error) {
        app.relaunch();
    }
    res.sendStatus(200);
    setTimeout(() => app.quit(), 150);
});
router.post('/show', (req, res) => {
    app.show();
    res.sendStatus(200);
});
router.post('/hide', (req, res) => {
    app.hide();
    res.sendStatus(200);
});
router.get('/is-hidden', (req, res) => {
    res.json({
        is_hidden: app.isHidden(),
    });
});
router.get('/locale', (req, res) => {
    res.json({
        locale: app.getLocale(),
    });
});
router.get('/locale-country-code', (req, res) => {
    res.json({
        locale_country_code: app.getLocaleCountryCode(),
    });
});
router.get('/system-locale', (req, res) => {
    res.json({
        system_locale: app.getSystemLocale(),
    });
});
router.get('/app-path', (req, res) => {
    res.json({
        path: app.getAppPath(),
    });
});
router.get('/path/:name', (req, res) => {
    res.json({
        path: app.getPath(req.params.name),
    });
});
router.get('/version', (req, res) => {
    res.json({
        version: app.getVersion(),
    });
});
router.post('/badge-count', (req, res) => {
    applyTaskbarBadge(Number(req.body.count) || 0);
    res.sendStatus(200);
});
router.get('/badge-count', (req, res) => {
    res.json({
        count: app.getBadgeCount(),
    });
});
router.post('/recent-documents', (req, res) => {
    app.addRecentDocument(req.body.path);
    res.sendStatus(200);
});
router.delete('/recent-documents', (req, res) => {
    app.clearRecentDocuments();
    res.sendStatus(200);
});
function linuxAutostartFile() {
    const base = process.env.XDG_CONFIG_HOME || path.join(os.homedir(), '.config');
    return path.join(base, 'autostart', 'roundcube-desktop.desktop');
}
function linuxAutostartEnabled() {
    return fs.existsSync(linuxAutostartFile());
}
function setLinuxAutostart(open) {
    const file = linuxAutostartFile();
    if (!open) {
        try {
            fs.unlinkSync(file);
        }
        catch (_a) {
        }
        return;
    }
    const executable = process.env.APPIMAGE || process.execPath;
    const escaped = executable.replace(/"/g, '\\"');
    const contents = [
        '[Desktop Entry]',
        'Type=Application',
        'Name=Roundcube Desktop',
        `Exec="${escaped}"`,
        'Icon=roundcube-desktop',
        'Categories=Network;',
        'StartupWMClass=roundcube-desktop',
        'Terminal=false',
        'X-GNOME-Autostart-enabled=true',
        '',
    ].join('\n');
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, contents, { mode: 0o644 });
}
router.post('/keytar/set', (req, res) => __awaiter(void 0, void 0, void 0, function* () {
    try {
        const service = String(req.body.service);
        const account = String(req.body.account);
        const password = String(req.body.password);
        if (process.platform === 'darwin') {
            try {
                yield setMacKeychainPassword(service, account, password);
            }
            catch (error) {
                yield (yield keytar()).setPassword(service, account, password);
            }
        }
        else {
            yield (yield keytar()).setPassword(service, account, password);
        }
        res.sendStatus(200);
    }
    catch (error) {
        res.status(500).json({ error: String(error) });
    }
}));
router.get('/keytar/get', (req, res) => __awaiter(void 0, void 0, void 0, function* () {
    try {
        const service = String(req.query.service);
        const account = String(req.query.account);
        if (process.platform === 'darwin') {
            res.json({ password: yield getMacKeychainPassword(service, account) });
            return;
        }
        const password = yield (yield keytar()).getPassword(service, account);
        res.json({ password });
    }
    catch (error) {
        res.status(500).json({ error: String(error) });
    }
}));
router.get('/keytar/find', (req, res) => __awaiter(void 0, void 0, void 0, function* () {
    try {
        const credentials = yield (yield keytar()).findCredentials(String(req.query.service));
        res.json({ credentials });
    }
    catch (error) {
        res.status(500).json({ error: String(error) });
    }
}));
router.delete('/keytar/delete', (req, res) => __awaiter(void 0, void 0, void 0, function* () {
    try {
        yield (yield keytar()).deletePassword(String(req.body.service), String(req.body.account));
        res.sendStatus(200);
    }
    catch (error) {
        res.status(500).json({ error: String(error) });
    }
}));
router.post('/open-at-login', (req, res) => {
    if (process.platform === 'linux') {
        setLinuxAutostart(Boolean(req.body.open));
        res.sendStatus(200);
        return;
    }
    app.setLoginItemSettings({
        openAtLogin: req.body.open,
    });
    res.sendStatus(200);
});
router.get('/open-at-login', (req, res) => {
    if (process.platform === 'linux') {
        res.json({ open: linuxAutostartEnabled() });
        return;
    }
    res.json({
        open: app.getLoginItemSettings().openAtLogin,
    });
});
router.get('/is-emoji-panel-supported', (req, res) => {
    res.json({
        supported: app.isEmojiPanelSupported(),
    });
});
router.post('/show-emoji-panel', (req, res) => {
    app.showEmojiPanel();
    res.sendStatus(200);
});
export default router;

// Give Linux notifications a proper app icon next to the app name.
function ensureDesktopEntry() {
    if (process.platform !== 'linux') {
        return;
    }
    try {
        const icon = state.icon;
        const userDir = path.join(os.homedir(), '.local/share/applications');
        const userFile = path.join(userDir, 'roundcube-desktop.desktop');
        const systemEntries = [
            '/usr/share/applications/roundcube-desktop.desktop',
            '/usr/local/share/applications/roundcube-desktop.desktop',
        ];
        const hasSystemEntry = systemEntries.some((file) => fs.existsSync(file));
        // Remove the old hidden entry that used to shadow the installed .desktop file.
        if (fs.existsSync(userFile)) {
            try {
                const previous = fs.readFileSync(userFile, 'utf8');
                if (hasSystemEntry || previous.includes('NoDisplay=true') || previous.includes('Exec=false')) {
                    fs.unlinkSync(userFile);
                }
            }
            catch (error) {
                // Ignore an unreadable/unremovable old entry.
            }
        }
        if (!icon) {
            return;
        }
        const ext = path.extname(icon) || '.png';
        const icons = path.join(os.homedir(), '.local/share/icons/hicolor/256x256/apps');
        fs.mkdirSync(icons, { recursive: true });
        fs.copyFileSync(icon, path.join(icons, 'roundcube-desktop' + ext));
        if (hasSystemEntry) {
            app.setDesktopName('roundcube-desktop.desktop');
            return;
        }
        const executable = process.env.APPIMAGE || (app.isPackaged ? process.execPath : '');
        if (!executable) {
            return;
        }
        const escaped = executable.replace(/(["\\`$])/g, '\\$1');
        const contents = [
            '[Desktop Entry]',
            'Type=Application',
            'Name=Roundcube Desktop',
            'Comment=Desktop webmail client',
            `Exec="${escaped}" %U`,
            'Icon=roundcube-desktop',
            'Terminal=false',
            'Categories=Network;',
            'StartupWMClass=roundcube-desktop',
            'StartupNotify=true',
            '',
        ].join('\n');
        fs.mkdirSync(userDir, { recursive: true });
        fs.writeFileSync(userFile, contents, { mode: 0o644 });
        app.setDesktopName('roundcube-desktop.desktop');
    }
    catch (e) {
        // Best effort only.
    }
}
app.whenReady().then(() => {
    // NativePHP sets the _php_native cookie for localhost only, while the app
    // window loads 127.0.0.1. Mirror the cookie for both hosts once the PHP
    // server is ready, so requests bypassing the header filter still pass.
    const ensureAccessCookie = (attempts = 0) => {
        try {
            if (state.randomSecret && state.phpPort) {
                ['127.0.0.1', 'localhost'].forEach((host) => {
                    session.defaultSession.cookies.set({
                        url: `http://${host}:${state.phpPort}`,
                        name: '_php_native',
                        value: state.randomSecret,
                    }).catch(() => {});
                });

                return;
            }
        } catch (error) {
            // Cookie setup is best effort.
        }

        if (attempts < 120) {
            setTimeout(() => ensureAccessCookie(attempts + 1), 250);
        }
    };

    ensureAccessCookie();

    // NativePHP sets the icon during bootstrap; retry until it is available.
    let tries = 0;
    const tick = () => {
        if (state.icon) {
            ensureDesktopEntry();
        } else if (tries++ < 20) {
            setTimeout(tick, 500);
        }
    };

    tick();
}).catch(() => {});

// Suppress the save dialog for attachment preview loads. Explicit downloads
// carry _download=1 and are left alone.
app.whenReady().then(() => {
    try {
        session.defaultSession.on('will-download', (event, item) => {
            const url = item.getURL();
            const isPart = /[?&]_part=/.test(url);
            const isDownload = /[?&]_download=/.test(url);
            // Preview loads without an explicit download flag are cancelled.
            // Explicit downloads (_download=1) must always be allowed, even in
            // attachment windows/message tabs that carry _extwin=1.
            const preview = isPart && !isDownload;

            if (preview) {
                event.preventDefault();
            }
        });
    } catch (e) {
        // Download interception is best effort.
    }
}).catch(() => {});

// Open links to external sites in the system default browser instead of a new
// Electron window; localhost addresses stay inside the app.
const openExternalLink = (target) => {
    try {
        const url = new URL(String(target));
        const local = ['127.0.0.1', 'localhost', '::1', '[::1]'];

        return /^https?:$/.test(url.protocol) && !local.includes(url.hostname);
    } catch (e) {
        return false;
    }
};

app.on('web-contents-created', (_event, contents) => {
    try {
        contents.setWindowOpenHandler((details) => {
            if (openExternalLink(details.url)) {
                shell.openExternal(details.url).catch(() => {});

                return { action: 'deny' };
            }

            // Popups must share the opener's sandbox and preload (see app.ts).
            return {
                action: 'allow',
                overrideBrowserWindowOptions: { webPreferences: mergePreferences({}) },
            };
        });

        const intercept = (event, url) => {
            if (openExternalLink(url)) {
                event.preventDefault();
                shell.openExternal(url).catch(() => {});
            }
        };

        contents.on('will-navigate', intercept);
        contents.on('will-frame-navigate', intercept);
    } catch (e) {
        // Best effort.
    }
});
