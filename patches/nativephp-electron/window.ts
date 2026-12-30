// Patched by Roundcube Desktop. Marker: DESKTOP_CLOSE_TO_TRAY
import { app, BrowserWindow } from 'electron';
import windowStateKeeper from 'electron-window-state';
import express from 'express';
import state from '../state.js';
import { appendWindowIdToUrl, goToUrl, notifyLaravel } from '../utils.js';
import mergePreferences from '../webPreferences.js';

import { enable } from '@electron/remote/main/index.js';

const router = express.Router();

function applyDockBadge(): void {
    if (process.platform !== 'darwin' || !app.dock) {
        return;
    }

    const count = Number((state as any).badgeCount) || 0;

    try {
        app.setBadgeCount(count);
    } catch (error) {
        // Badge unavailable.
    }

    try {
        app.dock.setBadge(count > 0 ? String(count) : '');
    } catch (error) {
        // Dock badge unavailable.
    }
}

function setMainDockVisible(visible: boolean, id: string): void {
    if (process.platform !== 'darwin' || id !== 'main' || !app.dock) {
        return;
    }

    if (visible) {
        app.dock.show()
            .then(() => {
                applyDockBadge();
            })
            .catch(() => {});
    } else {
        app.dock.hide();
    }
}

const DEFAULT_ZOOM_FACTOR = 1;

let quitting = false;

app.on('before-quit', () => {
    quitting = true;
});

function parseZoomFactor(zoomFactor) {
    const zoom = parseFloat(zoomFactor);

    return Number.isFinite(zoom) && zoom > 0 ? zoom : DEFAULT_ZOOM_FACTOR;
}

router.post('/close-to-tray', (req, res) => {
    (state as any).closeToTray = Boolean(req.body.enabled);

    res.sendStatus(200);
});

router.post('/start-hidden', (req, res) => {
    (state as any).startHidden = Boolean(req.body.hidden);

    res.sendStatus(200);
});

router.post('/maximize', (req, res) => {
    const { id } = req.body;

    state.windows[id]?.maximize();

    res.sendStatus(200);
});

router.post('/unmaximize', (req, res) => {
    const { id } = req.body;

    state.windows[id]?.unmaximize();

    res.sendStatus(200);
});

router.post('/minimize', (req, res) => {
    const { id } = req.body;

    state.windows[id]?.minimize();

    res.sendStatus(200);
});

router.post('/resize', (req, res) => {
    const { id, width, height } = req.body;

    state.windows[id]?.setSize(parseInt(width), parseInt(height));

    res.sendStatus(200);
});

router.post('/title', (req, res) => {
    const { id, title } = req.body;

    state.windows[id]?.setTitle(title);

    res.sendStatus(200);
});

router.post('/url', (req, res) => {
    const { id, url } = req.body;

    goToUrl(url, id);

    res.sendStatus(200);
});

router.post('/closable', (req, res) => {
    const { id, closable } = req.body;

    state.windows[id]?.setClosable(closable);

    res.sendStatus(200);
});

router.post('/window-button-visibility', (req, res) => {
    const { id, windowButtonVisibility } = req.body;

    state.windows[id]?.setWindowButtonVisibility(windowButtonVisibility);

    res.sendStatus(200);
});

router.post('/show-dev-tools', (req, res) => {
    const { id } = req.body;

    state.windows[id]?.webContents.openDevTools();

    res.sendStatus(200);
});

router.post('/hide-dev-tools', (req, res) => {
    const { id } = req.body;

    state.windows[id]?.webContents.closeDevTools();

    res.sendStatus(200);
});

router.post('/set-zoom-factor', (req, res) => {
    const { id, zoomFactor } = req.body;

    state.windows[id]?.webContents.setZoomFactor(parseZoomFactor(zoomFactor));

    res.sendStatus(200);
});

router.post('/position', (req, res) => {
    const { id, x, y, animate } = req.body;

    state.windows[id]?.setPosition(parseInt(x), parseInt(y), animate);

    res.sendStatus(200);
});

router.post('/reload', (req, res) => {
    const { id } = req.body;

    state.windows[id]?.reload();

    res.sendStatus(200);
});

router.post('/close', (req, res) => {
    const { id } = req.body;

    if (state.windows[id]) {
        // State is deleted by the close event only if the close is not
        // intercepted by close-to-tray.
        state.windows[id].close();
    }

    res.sendStatus(200);
});

router.post('/hide', (req, res) => {
    const { id } = req.body;

    if (state.windows[id]) {
        state.windows[id].hide();
    }

    res.sendStatus(200);
});

router.post('/show', (req, res) => {
    const { id } = req.body;

    if (id === 'main') {
        (state as any).startHidden = false;
        setMainDockVisible(true, id);
    }

    if (state.windows[id]) {
        state.windows[id].show();
    }

    res.sendStatus(200);
});

router.post('/always-on-top', (req, res) => {
    const { id, alwaysOnTop } = req.body;

    state.windows[id]?.setAlwaysOnTop(alwaysOnTop);

    res.sendStatus(200);
});

router.post('/fullscreen', (req, res) => {
    const { id, fullscreen } = req.body;

    state.windows[id]?.setFullScreen(fullscreen);

    res.sendStatus(200);
});

router.get('/current', (req, res) => {
    const focused = BrowserWindow.getFocusedWindow();

    if (!focused) {
        res.sendStatus(404);
        return;
    }

    // Find the current window object
    const currentWindow = Object.values(state.windows).find((window) => window.id === focused.id);

    // Get the developer-assigned id for that window
    const id = Object.keys(state.windows).find((key) => state.windows[key] === currentWindow);

    res.json(getWindowData(id));
});

router.get('/all', (req, res) => {
    res.json(Object.keys(state.windows).map((id) => getWindowData(id)));
});

router.get('/get/:id', (req, res) => {
    const { id } = req.params;

    if (state.windows[id] === undefined) {
        res.sendStatus(404);
        return;
    }

    res.json(getWindowData(id));
});

function getWindowData(id) {
    const currentWindow = state.windows[id];

    if (state.windows[id] === undefined) {
        throw `Window [${id}] not found`;
    }

    return {
        id: id,
        x: currentWindow.getPosition()[0],
        y: currentWindow.getPosition()[1],
        width: currentWindow.getSize()[0],
        height: currentWindow.getSize()[1],
        title: currentWindow.getTitle(),
        alwaysOnTop: currentWindow.isAlwaysOnTop(),
        url: currentWindow.webContents.getURL(),
        autoHideMenuBar: currentWindow.isMenuBarAutoHide(),
        fullscreen: currentWindow.isFullScreen(),
        fullscreenable: currentWindow.isFullScreenable(),
        kiosk: currentWindow.isKiosk(),
        devToolsOpen: currentWindow.webContents.isDevToolsOpened(),
        resizable: currentWindow.isResizable(),
        movable: currentWindow.isMovable(),
        minimizable: currentWindow.isMinimizable(),
        maximizable: currentWindow.isMaximizable(),
        closable: currentWindow.isClosable(),
        focusable: currentWindow.isFocusable(),
        focused: currentWindow.isFocused(),
        hasShadow: currentWindow.hasShadow(),
        // frame: currentWindow.frame(),
        // titleBarStyle: currentWindow.getTitleBarStyle(),
        // trafficLightPosition: currentWindow.getTrafficLightPosition(),
    };
}

router.post('/open', (req, res) => {
    const {
        id,
        x,
        y,
        frame,
        width,
        height,
        minWidth,
        minHeight,
        maxWidth,
        maxHeight,
        focusable,
        skipTaskbar,
        hiddenInMissionControl,
        hasShadow,
        resizable,
        movable,
        minimizable,
        maximizable,
        closable,
        title,
        alwaysOnTop,
        titleBarStyle,
        trafficLightPosition,
        windowButtonVisibility,
        vibrancy,
        backgroundColor,
        transparency,
        showDevTools,
        fullscreen,
        fullscreenable,
        kiosk,
        autoHideMenuBar,
        webPreferences,
        zoomFactor,
        preventLeaveDomain,
        preventLeavePage,
        suppressNewWindows,
    } = req.body;

    if (state.windows[id]) {
        if (!((state as any).startHidden && id === 'main')) {
            state.windows[id].show();
            state.windows[id].focus();
        }

        res.sendStatus(200);

        return;
    }

    let windowState: windowStateKeeper.State | undefined = undefined;

    if (req.body.rememberState === true) {
        windowState = windowStateKeeper({
            file: `window-state-${id}.json`,
            defaultHeight: parseInt(height),
            defaultWidth: parseInt(width),
        });
    }

    const window = new BrowserWindow({
        width: resizable ? windowState?.width || parseInt(width) : parseInt(width),
        height: resizable ? windowState?.height || parseInt(height) : parseInt(height),
        frame: frame !== undefined ? frame : true,
        x: windowState?.x || x,
        y: windowState?.y || y,
        minWidth: minWidth,
        minHeight: minHeight,
        maxWidth: maxWidth,
        maxHeight: maxHeight,
        show: false,
        title,
        backgroundColor,
        transparent: transparency,
        alwaysOnTop,
        resizable,
        movable,
        minimizable,
        maximizable,
        closable,
        hasShadow,
        titleBarStyle,
        trafficLightPosition,
        vibrancy,
        focusable,
        skipTaskbar,
        hiddenInMissionControl,
        autoHideMenuBar,
        ...(process.platform === 'linux' ? { icon: state.icon } : {}),
        webPreferences: mergePreferences(webPreferences),
        fullscreen,
        fullscreenable,
        kiosk,
    });

    if (showDevTools === true) {
        window.webContents.openDevTools();
    }

    enable(window.webContents);

    window.on('show', () => {
        if ((state as any).startHidden && id === 'main' && (state as any).closeToTray !== false) {
            window.hide();
        }
    });

    if (req.body.rememberState === true) {
        windowState?.manage(window);
    }

    if (id === 'main') {
        setMainDockVisible(!(state as any).startHidden || (state as any).closeToTray === false, id);
    }

    if ((state as any).startHidden && id === 'main' && (state as any).closeToTray !== false) {
        window.hide();
    }

    if (suppressNewWindows) {
        window.webContents.setWindowOpenHandler(() => {
            return { action: 'deny' };
        });
    }

    if (process.platform === 'darwin') {
        window.setWindowButtonVisibility(windowButtonVisibility);
    }

    window.on('blur', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowBlurred',
            payload: [id],
        });
    });

    window.on('focus', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowFocused',
            payload: [id],
        });
    });

    let minimizing = false;

    window.on('minimize', () => {
        minimizing = true;

        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowMinimized',
            payload: [id],
        });
    });

    window.on('restore', () => {
        minimizing = false;

        if (id === 'main' && !(state as any).startHidden) {
            setMainDockVisible(true, id);
        }
    });

    window.on('maximize', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowMaximized',
            payload: [id],
        });
    });

    window.on('unmaximize', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowUnmaximized',
            payload: [id],
        });
    });

    window.on('enter-full-screen', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowFullscreened',
            payload: [id],
        });
    });

    window.on('leave-full-screen', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowUnfullscreened',
            payload: [id],
        });
    });

    window.on('show', () => {
        if (id === 'main' && !(state as any).startHidden) {
            setMainDockVisible(true, id);
        }

        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowShown',
            payload: [id],
        });
    });

    window.on('resized', () => {
        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowResized',
            payload: [id, window.getSize()[0], window.getSize()[1]],
        });
    });

    window.on('page-title-updated', (evt) => {
        if (id !== 'main') {
            evt.preventDefault();
        }
    });

    window.on('close', (event) => {
        // Desktop behavior: closing the main window hides it to the tray.
        if (!quitting && (state as any).closeToTray !== false && state.tray) {
            event.preventDefault();
            window.hide();

            return;
        }

        if (id === 'main' && (state as any).closeToTray === false) {
            if (state.windows[id]) {
                delete state.windows[id];
            }

            app.quit();

            return;
        }

        if (state.windows[id]) {
            delete state.windows[id];
        }

        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowClosed',
            payload: [id],
        });
    });

    // @ts-ignore
    window.on('hide', () => {
        if (id === 'main' && (minimizing || window.isMinimized())) {
            return;
        }

        if (id === 'main') {
            setMainDockVisible(false, id);
        }

        notifyLaravel('events', {
            event: 'Native\\Desktop\\Events\\Windows\\WindowHidden',
            payload: [id],
        });
    });

    const url = appendWindowIdToUrl(req.body.url, id);

    window.loadURL(url);

    window.webContents.on('dom-ready', () => {
        window.webContents.setZoomFactor(parseZoomFactor(zoomFactor));
    });

    if (preventLeaveDomain || preventLeavePage) {
        window.webContents.on('will-navigate', (event, target) => {
            const origUrl = new URL(url);
            const targetUrl = new URL(target);

            if (preventLeaveDomain && targetUrl.hostname !== origUrl.hostname) {
                event.preventDefault();
            }

            if (preventLeavePage && (targetUrl.origin !== origUrl.origin || targetUrl.pathname !== origUrl.pathname)) {
                event.preventDefault();
            }
        });
    }

    window.webContents.on('did-finish-load', () => {
        if ((state as any).startHidden && id === 'main') {
            if ((state as any).closeToTray !== false) {
                window.hide();
                return;
            }

            (state as any).startHidden = false;
            setMainDockVisible(true, id);

            if (process.platform === 'win32') {
                // Windows needs the window shown long enough to create its
                // taskbar button before minimizing, otherwise the button is
                // never created and the window disappears from the taskbar.
                try {
                    window.setOpacity(0);
                } catch (error) {
                    // Opacity is best effort.
                }

                window.show();

                try {
                    window.setSkipTaskbar(false);
                } catch (error) {
                    // Ignore.
                }

                setTimeout(() => {
                    if (window.isDestroyed()) {
                        return;
                    }

                    try {
                        window.minimize();
                    } catch (error) {
                        // Ignore transient window manager errors.
                    }

                    try {
                        window.setOpacity(1);
                    } catch (error) {
                        // Ignore.
                    }

                    setTimeout(() => {
                        if (!window.isDestroyed() && !window.isMinimized()) {
                            try {
                                window.minimize();
                            } catch (error) {
                                // Ignore.
                            }
                        }
                    }, 120);
                }, 250);
            } else {
                window.show();

                setTimeout(() => {
                    if (!window.isDestroyed()) {
                        try {
                            window.minimize();
                        } catch (error) {
                            // Ignore transient window manager errors.
                        }
                    }
                }, 30);
            }

            return;
        }

        if ((state as any).startHidden) {
            return;
        }

        if (state.noFocusOnRestart && window.isVisible()) {
            return;
        }

        window.show();
    });

    window.webContents.on('did-fail-load', (event) => {
        console.error('failed to open window...', event);
    });

    state.windows[id] = window;

    res.sendStatus(200);
});

export default router;
