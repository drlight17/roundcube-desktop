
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

/* Double-click / Enter on a message opens it as a shell tab. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.extwin || window.parent === window || rcmail.env?.task !== 'mail') {
        return;
    }

    const openTab = (uid) => {
        if (!uid) {
            return false;
        }

        const meta = rcmail.env?.desktop_tab_meta?.[String(uid)] || {};

        window.parent.postMessage({
            type: 'desktop-open-message',
            uid: Number(uid),
            mailbox: rcmail.env?.mailbox || 'INBOX',
            subject: meta.subject || undefined,
            sender: meta.sender || undefined,
        }, '*');

        return true;
    };

    // Single click selects the message and keeps the shell on the mailbox;
    // only double-click and Enter open a tab.
    if (typeof rcmail.msglist_dbl_click === 'function') {
        const original = rcmail.msglist_dbl_click;

        rcmail.msglist_dbl_click = function (list) {
            if (openTab(list?.get_single_selection?.())) {
                return;
            }

            return original.apply(this, arguments);
        };
    }

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }

        if (event.target.closest('input, textarea, select, [contenteditable="true"]')) {
            return;
        }

        if (openTab(rcmail.message_list?.get_single_selection?.())) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
})();

/* The auto-login form must return to the requested message after login. */
(function () {
    'use strict';

    const target = window.rcmail?.env?.desktop_login_url;
    const apply = () => {
        if (!target) {
            return;
        }

        document.querySelectorAll('input[name="_url"]').forEach((field) => {
            field.value = target;
        });

        document.querySelectorAll('form#login-form, form[name="login-form"]').forEach((form) => {
            ['_extwin', '_task', '_mbox', '_action', '_uid'].forEach((name) => {
                if (form.querySelector(`input[name="${name}"]`)) {
                    return;
                }

                if (!new URLSearchParams(target).has(name)) {
                    return;
                }

                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = new URLSearchParams(target).get(name);
                form.appendChild(input);
            });
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', apply);
    } else {
        apply();
    }

    setTimeout(apply, 100);
})();
