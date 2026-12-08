// Patched by Roundcube Desktop. Marker: DESKTOP_LINUX_AUTOSTART
import { app } from 'electron';
import express from 'express';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
const router = express.Router();

router.post('/quit', (req, res) => {
    app.quit();
    res.sendStatus(200);
});

router.post('/relaunch', () => {
    app.relaunch();
    app.quit();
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
        // @ts-ignore
        path: app.getPath(req.params.name),
    });
});

router.get('/version', (req, res) => {
    res.json({
        version: app.getVersion(),
    });
});

router.post('/badge-count', (req, res) => {
    app.setBadgeCount(req.body.count);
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
        } catch {
            // Already absent.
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
        'Terminal=false',
        'X-GNOME-Autostart-enabled=true',
        '',
    ].join('\n');

    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, contents, { mode: 0o644 });
}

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
