import { BrowserWindow, dialog, ipcMain } from 'electron';
import express from 'express';
const router = express.Router();
function escapeHtml(value) {
    return String(value !== null && value !== void 0 ? value : '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}
function alertDocument(options) {
    const buttons = (options.buttons || []).map((label, index) => {
        const classes = ['btn'];
        if (index === options.defaultId) {
            classes.push('primary');
        }
        if (index === options.cancelId) {
            classes.push('secondary');
        }
        return `<button type="button" class="${classes.join(' ')}" data-index="${index}">${escapeHtml(label)}</button>`;
    }).join('');
    const checkbox = options.checkboxLabel !== ''
        ? `<label class="checkbox"><input id="alert-checkbox" type="checkbox"${options.checkboxChecked ? ' checked' : ''}> ${escapeHtml(options.checkboxLabel)}</label>`
        : '';
    const scriptConfig = JSON.stringify({
        id: options.id,
        defaultId: Number.isInteger(options.defaultId) ? options.defaultId : 0,
        cancelId: Number.isInteger(options.cancelId) ? options.cancelId : 0,
    }).replace(/</g, '\\u003c');
    return `<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
:root { color-scheme: light dark; --bg:#f6f7fb; --panel:#ffffff; --text:#111827; --muted:#4b5563; --border:#d1d5db; --accent:#2563eb; }
@media (prefers-color-scheme: dark) {
  :root { --bg:#0b1120; --panel:#111a2e; --text:#e8eefc; --muted:#9fb0cf; --border:#243452; --accent:#3b82f6; }
}
* { box-sizing: border-box; }
html, body { margin: 0; height: 100%; background: var(--bg); color: var(--text); font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Ubuntu, Arial, sans-serif; }
body { display: flex; flex-direction: column; padding: 18px; gap: 12px; }
h1 { margin: 0; font-size: 17px; text-align: left; }
.message { margin: 0; text-align: left; color: var(--muted); font-size: 13.5px; }
.detail { flex: 1; overflow: auto; text-align: left; background: var(--panel); border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px; font-size: 13.5px; line-height: 1.45; }
.detail p { margin: 0 0 8px; color: inherit; }
.detail h1, .detail h2, .detail h3 { margin: 8px 0 6px; font-size: 14px; text-align: left; }
.detail ul, .detail ol { margin: 6px 0; padding-left: 20px; }
.detail img { display: block; max-width: 100%; height: auto; margin: 10px 0; }
.detail code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
.checkbox { display: flex; align-items: center; gap: 8px; font-size: 13px; cursor: pointer; }
.buttons { display: flex; justify-content: flex-end; gap: 8px; }
.btn { padding: 7px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 13px; cursor: pointer; }
.btn.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
</style>
</head>
<body>
<h1>${escapeHtml(options.title)}</h1>
<p class="message">${escapeHtml(options.message)}</p>
<div class="detail">${options.htmlDetail}</div>
${checkbox}
<div class="buttons">${buttons}</div>
<script>
const { ipcRenderer } = require('electron');
const config = ${scriptConfig};
function finish(index) {
    ipcRenderer.send('nativephp-alert-result', {
        id: config.id,
        response: Number(index),
        checkboxChecked: Boolean(document.getElementById('alert-checkbox')?.checked),
    });
}
document.querySelectorAll('button[data-index]').forEach((button) => {
    button.addEventListener('click', () => finish(button.dataset.index));
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
        event.preventDefault();
        finish(config.defaultId);
    } else if (event.key === 'Escape') {
        event.preventDefault();
        finish(config.cancelId);
    }
});
</script>
</body>
</html>`;
}
router.post('/message', async (req, res) => {
    const { message, type, title, detail, htmlDetail, buttons, defaultId, cancelId, checkboxLabel, checkboxChecked, custom } = req.body;
    if (custom) {
        const id = `alert-${Date.now()}-${Math.random().toString(36).slice(2)}`;
        const parent = BrowserWindow.getFocusedWindow() || BrowserWindow.getAllWindows().find((win) => win.isVisible());
        const win = new BrowserWindow({
            width: 620,
            height: 520,
            minWidth: 420,
            minHeight: 300,
            modal: Boolean(parent),
            parent: parent || undefined,
            show: false,
            autoHideMenuBar: true,
            title: String(title || ''),
            webPreferences: {
                nodeIntegration: true,
                contextIsolation: false,
                sandbox: false,
            },
        });
        let settled = false;
        const listener = (event, payload) => {
            if (!payload || payload.id !== id) {
                return;
            }
            finish(Number(payload.response) || 0, Boolean(payload.checkboxChecked));
        };
        const finish = (result, checked) => {
            if (settled) {
                return;
            }
            settled = true;
            ipcMain.removeListener('nativephp-alert-result', listener);
            if (!win.isDestroyed()) {
                win.close();
            }
            res.json({ result, checkboxChecked: checked });
        };
        ipcMain.on('nativephp-alert-result', listener);
        win.on('closed', () => {
            if (!settled) {
                settled = true;
                ipcMain.removeListener('nativephp-alert-result', listener);
                res.json({ result: Number(cancelId) || 0, checkboxChecked: false });
            }
        });
        const html = alertDocument({
            id,
            title: String(title || ''),
            message: String(message || ''),
            htmlDetail: String(htmlDetail || ''),
            buttons: Array.isArray(buttons) ? buttons.map(String) : [],
            defaultId: Number(defaultId),
            cancelId: Number(cancelId),
            checkboxLabel: String(checkboxLabel || ''),
            checkboxChecked: Boolean(checkboxChecked),
        });
        win.once('ready-to-show', () => win.show());
        win.loadURL('data:text/html;charset=UTF-8;base64,' + Buffer.from(html, 'utf8').toString('base64'));
        return;
    }
    try {
        const result = await dialog.showMessageBox({
            message,
            type: type !== null && type !== void 0 ? type : undefined,
            title: title !== null && title !== void 0 ? title : undefined,
            detail: detail !== null && detail !== void 0 ? detail : undefined,
            buttons: buttons !== null && buttons !== void 0 ? buttons : undefined,
            defaultId: defaultId !== null && defaultId !== void 0 ? defaultId : undefined,
            cancelId: cancelId !== null && cancelId !== void 0 ? cancelId : undefined,
            checkboxLabel: checkboxLabel !== null && checkboxLabel !== void 0 ? checkboxLabel : undefined,
            checkboxChecked: checkboxChecked !== null && checkboxChecked !== void 0 ? checkboxChecked : undefined,
        });
        res.json({
            result: result.response,
            checkboxChecked: result.checkboxChecked,
        });
    }
    catch (error) {
        res.status(500).json({ error: String(error) });
    }
});
router.post('/error', (req, res) => {
    const { title, message } = req.body;
    dialog.showErrorBox(title, message);
    res.json({
        result: true,
    });
});
export default router;
