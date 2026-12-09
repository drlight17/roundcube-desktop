
/* Desktop shell integration */
(function () {
    'use strict';

    // The desktop shell opens these windows itself; RC's blocker probe is a
    // false positive in Electron.
    const patchPopupWarning = () => {
        if (!window.rcmail || typeof window.rcmail.display_message !== 'function' || window.rcmail.__desktopPopupPatched) {
            return Boolean(window.rcmail?.__desktopPopupPatched);
        }

        const originalDisplay = window.rcmail.display_message;

        window.rcmail.display_message = function (message) {
            if (message === 'windowopenerror') {
                return;
            }

            return originalDisplay.apply(this, arguments);
        };

        window.rcmail.__desktopPopupPatched = true;

        return true;
    };

    if (!patchPopupWarning()) {
        document.addEventListener('DOMContentLoaded', patchPopupWarning);
        setTimeout(patchPopupWarning, 100);
        setTimeout(patchPopupWarning, 500);
    }

    // Align Roundcube's timestamps with the operating system timezone.
    const applyTimezone = () => {
        const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

        if (!timezone) {
            return;
        }

        document.cookie = 'desktop_timezone=' + encodeURIComponent(timezone) + '; path=/; max-age=31536000; samesite=lax';

        if (!window.rcmail || window.rcmail.env?.desktop_timezone === timezone) {
            return;
        }

        const url = new URL(window.location.href);

        if (url.searchParams.get('_timezone') === timezone) {
            return;
        }

        url.searchParams.set('_timezone', timezone);
        window.location.replace(url.toString());
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', applyTimezone);
    } else {
        applyTimezone();
    }
})();
/* Sync the Roundcube colour mode selected in the iframe with the desktop shell. */
(function () {
    'use strict';

    function selectedMode() {
        return document.documentElement.classList.contains('dark-mode') ? 'dark' : 'light';
    }

    function userSelectedMode() {
        return /(?:^|;\s*)colorMode=(light|dark)/.test(document.cookie);
    }

    function notifyParent() {
        // Only an explicit Roundcube selection should override the app theme.
        if (window.parent === window || !userSelectedMode()) {
            return;
        }

        window.parent.postMessage({
            type: 'roundcube-theme',
            mode: selectedMode(),
        }, '*');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', notifyParent);
    } else {
        notifyParent();
    }

    new MutationObserver(notifyParent).observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['class'],
    });
})();

/* External compose/message windows: provide a visible close button. */
(function () {
    'use strict';

    const addCloseButton = () => {
        const isExternal = (window.rcmail && window.rcmail.env && window.rcmail.env.extwin) || window.opener;

        if (!isExternal || document.getElementById('desktop-window-close')) {
            return;
        }

        const button = document.createElement('button');
        button.id = 'desktop-window-close';
        button.className = 'desktop-window-close';
        button.type = 'button';
        button.textContent = '×';
        button.title = window.rcmail?.gettext?.('close') || 'Close';
        button.setAttribute('aria-label', button.title);
        button.addEventListener('click', () => window.close());
        document.body.appendChild(button);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', addCloseButton);
    } else {
        addCloseButton();
    }
})();

/* Account switcher in the Roundcube popover header. */
(function () {
    'use strict';

    const setup = () => {
        const root = document.getElementById('desktop-accounts');

        if (!root || root.dataset.ready === '1') {
            return;
        }

        root.dataset.ready = '1';

        const toggle = root.querySelector('.desktop-accounts-toggle');
        const menu = root.querySelector('.desktop-accounts-menu');
        const currentId = Number(root.dataset.currentAccount || 0);

        const close = () => {
            menu.hidden = true;
            toggle?.setAttribute('aria-expanded', 'false');
        };

        toggle?.addEventListener('click', (event) => {
            event.stopPropagation();
            menu.hidden = !menu.hidden;
            toggle.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true');
        });

        document.addEventListener('click', (event) => {
            if (!root.contains(event.target)) {
                close();
            }
        });

        root.querySelectorAll('[data-account-id]').forEach((item) => {
            item.addEventListener('click', () => {
                close();
                window.parent.postMessage({
                    type: 'desktop-switch-account',
                    accountId: Number(item.dataset.accountId),
                }, '*');
            });
        });

        root.querySelector('[data-add-account]')?.addEventListener('click', () => {
            close();
            window.parent.postMessage({ type: 'desktop-add-account' }, '*');
        });

        window.addEventListener('message', (event) => {
            const data = event.data;

            if (!data || data.type !== 'desktop-accounts' || !Array.isArray(data.accounts)) {
                return;
            }

            const showCounts = data.display?.accounts !== false;
            let currentUnread = 0;

            data.accounts.forEach((account) => {
                const id = Number(account.id);
                const unread = Number(account.unread || 0);
                const count = root.querySelector(`[data-account-count="${id}"]`);

                if (count) {
                    count.textContent = unread;
                    count.hidden = !showCounts || unread <= 0;
                }

                const item = root.querySelector(`[data-account-id="${id}"]`);

                if (item) {
                    item.dataset.accountUnread = unread;
                }

                if (id === currentId) {
                    currentUnread = unread;
                }

                if (account.icon_ready) {
                    root.querySelectorAll(`[data-desktop-account-icon="${id}"]`).forEach((image) => {
                        if (image.dataset.remoteReady === '1') {
                            return;
                        }

                        const url = new URL(image.src, window.location.origin);
                        url.searchParams.set('v', Date.now());
                        image.src = url.toString();
                        image.dataset.remoteReady = '1';
                    });
                }
            });

            const badge = root.querySelector('[data-account-badge]');

            if (badge) {
                badge.textContent = currentUnread;
                badge.hidden = currentUnread <= 0;
            }
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setup);
    } else {
        setup();
    }
})();
