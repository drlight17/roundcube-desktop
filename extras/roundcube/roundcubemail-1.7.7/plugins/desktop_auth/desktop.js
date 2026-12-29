/* A message marked as deleted in the list (shown greyed out in Roundcube) must
   not be opened in a shell tab or window. The list row carries the deleted flag
   and class; check both, then the cached message flags as a fallback. */
function desktopMessageDeleted(uid) {
    const rc = window.rcmail;
    const row = rc && rc.message_list && rc.message_list.rows ? rc.message_list.rows[uid] : null;

    if (row) {
        if (row.deleted) {
            return true;
        }

        if (row.obj && row.obj.classList && row.obj.classList.contains('deleted')) {
            return true;
        }
    }

    return Boolean(rc && rc.env && rc.env.messages && rc.env.messages[uid] && rc.env.messages[uid].deleted);
}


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

    // A storage connection failure stays on screen until the mailbox recovers,
    // instead of vanishing after the usual short timeout.
    const patchStickyConnectionErrors = () => {
        const rc = window.rcmail;

        if (!rc || typeof rc.display_message !== 'function' || rc.__desktopStickyPatched) {
            return Boolean(rc?.__desktopStickyPatched);
        }

        const original = rc.display_message;

        rc.display_message = function (msg, type, timeout, key) {
            const text = String(msg || '');
            const isConnectionError = /storageerror|storage server|connection to [^ ]+ failed|imap[^.]*(fail|unavailable)/i.test(text)
                || /storage server failed/i.test(text);

            if (isConnectionError && (!type || type === 'error' || type === 'warning')) {
                // 24 days: effectively until the user reloads or the server recovers.
                return original.call(this, msg, type || 'error', 2147483647, key || 'desktop-connection-error');
            }

            return original.apply(this, arguments);
        };

        rc.__desktopStickyPatched = true;

        return true;
    };

    if (!patchStickyConnectionErrors()) {
        document.addEventListener('DOMContentLoaded', patchStickyConnectionErrors);
        setTimeout(patchStickyConnectionErrors, 100);
        setTimeout(patchStickyConnectionErrors, 500);
    }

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

/* Delete / Shift+Delete on a focused message preview or in a shell message tab.
   The preview forwards the deletion to the mailbox document, which owns the
   message list. A tab deletes the message itself and asks the shell to close
   the tab once Roundcube confirms the move/delete. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail' || !rcmail.env?.uid || window.parent === window) {
        return;
    }

    const isTab = Boolean(rcmail.env.extwin);
    const isPreview = !isTab && rcmail.env.action === 'preview';

    if (!isTab && !isPreview) {
        return;
    }

    let closing = false;
    let suppressDeleteUntil = 0;

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-suppress-delete') {
            return;
        }

        suppressDeleteUntil = Date.now() + Math.max(100, Number(event.data?.duration) || 1500);
    });

    const isDeleteResponse = (response) => Boolean(response && (response.action === 'move' || response.action === 'delete'));

    const failedResponse = (response) => /display_message\([^)]*,\s*["']error["']/.test(String(response?.exec || ''));

    // Roundcube moves Del to Trash and handles Shift+Delete as a permanent
    // removal. Close the tab after a successful move/delete response.
    const finish = (args) => {
        if (!closing) {
            return;
        }

        const response = args?.response;

        if (!isDeleteResponse(response)) {
            return;
        }

        closing = false;

        if (failedResponse(response)) {
            return;
        }

        window.parent.postMessage({
            type: 'desktop-tab-message-deleted',
            mailbox: rcmail.env?.mailbox || 'INBOX',
            uid: Number(rcmail.env?.uid) || 0,
        }, '*');
        window.parent.postMessage({ type: 'desktop-close-tab' }, '*');
    };

    const beginDelete = () => {
        closing = true;

        // Delete the current message, never ask the server for the next one.
        if (rcmail.env) {
            rcmail.env.display_next = false;
            rcmail.env.next_uid = '';
        }

        window.setTimeout(() => {
            closing = false;
        }, 300000);
    };

    // Keep the current message visible while the request is in flight; the tab
    // is closed as soon as Roundcube confirms, so no next/previous message and
    // no mailbox list should be loaded in the tab in the meantime.
    const suppressNavigation = (args) => {
        if (!closing) {
            return;
        }

        const response = args?.response;

        if (!isDeleteResponse(response) || typeof response.exec !== 'string') {
            return;
        }

        response.exec = response.exec
            .replace(/rcmail\.show_message\([^;]*;\s*/g, '')
            .replace(/rcmail\.command\("list"\);\s*/g, '');
    };

    const remove = (permanent) => {
        if (permanent) {
            // Same confirmation as Shift+Delete in the mailbox view.
            rcmail.confirm_dialog(rcmail.get_label('deletemessagesconfirm'), 'delete', () => {
                beginDelete();
                rcmail.permanently_remove_messages();
            });

            return;
        }

        beginDelete();
        rcmail.delete_messages();
    };

    if (isTab) {
        // Deleting from the tab toolbar or context menu must close the tab too,
        // not only the Del key handled above, and must not load the next mail.
        const deleteMessages = rcmail.delete_messages;
        rcmail.delete_messages = function (event) {
            // A Shift+Delete delete opens a confirmation first; only mark the
            // deletion once its removal request is actually issued.
            if (!(event && event.shiftKey)) {
                beginDelete();
            }

            return deleteMessages.apply(this, arguments);
        };

        const removeMessages = rcmail.permanently_remove_messages;
        rcmail.permanently_remove_messages = function () {
            beginDelete();

            return removeMessages.apply(this, arguments);
        };

        // Last-resort guard: the delete response must not navigate the tab even
        // if its commands were not stripped for some reason.
        const showMessage = rcmail.show_message;
        rcmail.show_message = function () {
            if (closing) {
                return false;
            }

            return showMessage.apply(this, arguments);
        };

        const command = rcmail.command;
        rcmail.command = function (name) {
            if (closing && name === 'list') {
                return false;
            }

            return command.apply(this, arguments);
        };

        rcmail.addEventListener('responsebefore', suppressNavigation);
        rcmail.addEventListener('responseafter', finish);

        // The shell handles Delete when its own chrome has focus instead of the
        // webmail iframe, so accept the request from the parent window too.
        window.addEventListener('message', (event) => {
            if (event.source !== window.parent || event.data?.type !== 'desktop-delete-message') {
                return;
            }

            remove(Boolean(event.data.permanent));
        });
    }

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Delete' || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }

        if (event.target?.closest?.('input, textarea, select, [contenteditable="true"]')) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        if (Date.now() < suppressDeleteUntil || (isTab && closing)) {
            return;
        }

        if (isPreview) {
            // The mailbox list owns the selection; delete the focused message
            // there so the preview and list both update.
            window.parent.rcmail?.delete_messages?.(event, rcmail.env.uid);

            return;
        }

        remove(event.shiftKey);
    }, true);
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

/* Double-click / Enter on a message opens it as a shell tab. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.extwin || window.parent === window || rcmail.env?.task !== 'mail') {
        return;
    }

    const openTab = (uid) => {
        if (!uid || desktopMessageDeleted(uid)) {
            return false;
        }

        const meta = rcmail.env?.desktop_tab_meta?.[String(uid)] || {};

        window.parent.postMessage({
            type: 'desktop-open-message',
            uid: Number(uid),
            mailbox: rcmail.env?.mailbox || 'INBOX',
            subject: meta.subject || undefined,
            sender: meta.sender || undefined,
            senderEmail: meta.email || undefined,
            role: meta.role || 'from',
            recipient: meta.recipient || undefined,
            recipientEmail: meta.recipient_email || undefined,
            flagged: !!meta.flagged,
            spam: !!meta.spam,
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

    // An open dialog or popup menu owns the Enter key (confirm an action,
    // choose a menu entry), so it must not open the selected message as a tab.
    const dialogOwnsEnter = (event) => {
        if (event.target?.closest?.('.ui-dialog, .popover, .popupmenu')) {
            return true;
        }

        const visible = (element) => Boolean(element.offsetWidth || element.offsetHeight || element.getClientRects().length);

        return Array.from(document.querySelectorAll('.ui-dialog, .ui-widget-overlay, .popover, .popover-overlay, .popupmenu')).some(visible);
    };

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }

        if (event.target.closest('input, textarea, select, [contenteditable="true"]')) {
            return;
        }

        if (dialogOwnsEnter(event)) {
            return;
        }

        if (openTab(rcmail.message_list?.get_single_selection?.())) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
})();

/* A message dragged out of the mailbox reports where it was released: the shell
   turns it into a tab when it lands on the tab bar, or a window when dropped
   outside the app. The mouse stays captured by this frame during the drag, so
   the shell cannot observe the drop itself. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.extwin || window.parent === window || rcmail.env?.task !== 'mail') {
        return;
    }

    let lastMove = 0;

    const selectedMessages = () => {
        const list = rcmail.message_list;

        if (!list || typeof list.get_selection !== 'function') {
            return [];
        }

        const meta = rcmail.env?.desktop_tab_meta || {};

        return list.get_selection()
            .filter((uid) => !desktopMessageDeleted(uid))
            .map((uid) => {
                const item = meta[String(uid)] || {};

                return {
                    uid: Number(uid),
                    subject: item.subject || undefined,
                    sender: item.sender || undefined,
                    senderEmail: item.email || undefined,
                    flagged: !!item.flagged,
                    spam: !!item.spam,
                };
            });
    };

    const attach = () => {
        const list = rcmail.message_list;

        if (!list) {
            return false;
        }

        if (list.desktopDragReporting) {
            return true;
        }

        list.desktopDragReporting = true;

        list.addEventListener('dragstart', () => {
            const messages = selectedMessages();

            // Nothing to open (e.g. only deleted messages are selected): do not
            // start the shell's drop preview.
            if (messages.length === 0) {
                return;
            }

            document.body.style.cursor = 'grabbing';

            window.parent.postMessage({
                type: 'desktop-drag-start',
                count: messages.length,
                subject: messages[0]?.subject || undefined,
            }, '*');
        });

        list.addEventListener('dragmove', (event) => {
            if (!event || event.changedTouches || event.touches) {
                return;
            }

            const now = Date.now();

            if (now - lastMove < 60) {
                return;
            }

            lastMove = now;

            const x = Number(event.clientX);
            const y = Number(event.clientY);

            if (Number.isFinite(x) && Number.isFinite(y)) {
                window.parent.postMessage({ type: 'desktop-drag-position', x, y }, '*');
            }
        });

        list.addEventListener('dragend', (event) => {
            document.body.style.cursor = '';

            window.parent.postMessage({ type: 'desktop-drag-end' }, '*');

            // Touch drags and keyboard cancels have no pointer position.
            if (!event || event.changedTouches || event.touches) {
                return;
            }

            const x = Number(event.clientX);
            const y = Number(event.clientY);

            if (!Number.isFinite(x) || !Number.isFinite(y)) {
                return;
            }

            // Only drags that leave this frame are meant for the shell.
            if (x >= 0 && y >= 0 && x <= window.innerWidth && y <= window.innerHeight) {
                return;
            }

            const messages = selectedMessages();

            if (!messages.length) {
                return;
            }

            window.parent.postMessage({
                type: 'desktop-drag-message',
                messages,
                mailbox: rcmail.env?.mailbox || 'INBOX',
                x,
                y,
            }, '*');
        });

        return true;
    };

    attach();

    // The list widget is created during Roundcube's init.
    rcmail.addEventListener('init', attach);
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

/* Tell the desktop shell which message a tab shows, including after prev/next
   navigation inside the message view, so the tab title, sender and icon follow. */
(function () {
    'use strict';

    let last = '';

    const post = () => {
        const env = window.rcmail && window.rcmail.env;

        if (!env || !env.uid || !env.extwin || window.parent === window) {
            return;
        }

        if (new URLSearchParams(window.location.search).has('_desktop_tab_preview')) {
            return;
        }

        // In Sent with recipient avatars on, the plugin exposes the recipient so
        // the shell tab keeps the recipient's name and avatar.
        const recipientEmail = String(env.desktop_recipient_email || '').trim();
        const recipientName = String(env.desktop_recipient_name || '').trim();
        const sender = String(env.sender || '');
        const match = (recipientEmail || sender).match(/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i);
        const name = recipientEmail
            ? (recipientName || recipientEmail)
            : sender.replace(/<[^>]*>/, '').replace(/"/g, '').trim();
        // Roundcube prefixes the page title as "Product :: Subject".
        let subject = (document.title || '').trim();
        const product = String(env.product_name || '');

        if (product !== '' && subject.startsWith(product + ' :: ')) {
            subject = subject.slice(product.length + 4);
        }

        subject = subject.replace(/\s+[-–—|]\s+.*$/, '').trim();

        const flags = Array.isArray(env.message_flags) ? env.message_flags.map((flag) => String(flag).toLowerCase()) : [];
        const flagged = document.body.classList.contains('status-flagged');
        const mailboxName = String(env.mailbox || 'INBOX');
        const spam = env.desktop_tab_spam !== undefined
            ? !!env.desktop_tab_spam
            : (flags.includes('junk') || flags.includes('spam'));
        const key = [env.uid, env.mailbox, recipientEmail || sender, subject, flagged ? 1 : 0, spam ? 1 : 0].join('\n');

        if (key === last) {
            return;
        }

        last = key;

        window.parent.postMessage({
            type: 'desktop-tab-updated',
            uid: Number(env.uid),
            mailbox: mailboxName,
            sender: name || undefined,
            senderEmail: match ? match[0] : undefined,
            subject: subject || undefined,
            flagged,
            spam,
        }, '*');
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', post);
    } else {
        post();
    }

    if (window.rcmail) {
        window.rcmail.addEventListener('init', post);
        // Prev/next navigation updates the message environment via Ajax.
        window.rcmail.addEventListener('responseafter', () => window.setTimeout(post, 0));
    }

    setTimeout(post, 150);
})();

/* Report the folder shown in the mailbox view so the shell can restore it when
   this account is opened again after switching away or restarting. */
(function () {
    'use strict';

    let last = '';

    // Report the view shown in this mailbox (folder and, when a message is open,
    // its uid) so the shell restores exactly this view when the account is
    // opened again after switching away or restarting.
    const post = () => {
        const env = window.rcmail && window.rcmail.env;

        if (!env || env.task !== 'mail' || !env.mailbox || window.parent === window) {
            return;
        }

        // A message opened in the preview pane lives in the nested content frame,
        // so its uid is read from that frame's own environment.
        // Only the message currently shown in the preview pane counts; when the
        // preview is closed or empty, report no message so a stale uid is not kept.
        const preview = env.contentframe && document.getElementById(env.contentframe);
        const previewEnv = preview && preview.contentWindow && preview.contentWindow.rcmail
            ? preview.contentWindow.rcmail.env
            : null;
        const previewUid = previewEnv && previewEnv.action === 'preview' && previewEnv.uid
            ? String(previewEnv.uid)
            : '';

        // Sender emails currently shown in this mailbox view: used to fetch
        // their avatars before older background markers.
        const emailSet = {};

        Object.values(env.desktop_tab_meta || {}).forEach((meta) => {
            const email = String(meta && meta.email || '').trim().toLowerCase();

            if (email) {
                emailSet[email] = true;
            }
        });

        if (previewEnv && previewEnv.sender) {
            const match = String(previewEnv.sender).match(/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i);

            if (match) {
                emailSet[match[0].toLowerCase()] = true;
            }
        }

        const state = {
            mailbox: env.mailbox,
            action: previewUid ? 'show' : '',
            uid: previewUid,
            emails: Object.keys(emailSet).slice(0, 100),
        };
        const key = JSON.stringify(state);

        if (key === last) {
            return;
        }

        last = key;

        window.parent.postMessage(Object.assign({ type: 'desktop-mailbox-state' }, state), '*');
    };

    const start = () => {
        post();
        setInterval(post, 3000);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

/* When a sender photo (Gravatar/domain icon) loads in the mailbox list or in a
   message view, tell the shell which message it belongs to so that message's
   tab icon is refreshed and stays in sync. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail' || window.parent === window) {
        return;
    }

    let timer = null;
    const pending = new Map();

    const flush = () => {
        timer = null;

        if (pending.size === 0) {
            return;
        }

        const items = Array.from(pending.values());
        pending.clear();

        window.parent.postMessage({
            type: 'desktop-refresh-tab-icons',
            mailbox: rcmail.env?.mailbox || 'INBOX',
            items,
        }, '*');
    };

    const queue = (uid) => {
        if (!uid) {
            return;
        }

        pending.set(String(uid), {
            uid: Number(uid),
            mailbox: rcmail.env?.mailbox || 'INBOX',
        });

        if (!timer) {
            timer = window.setTimeout(flush, 300);
        }
    };

    const uidFor = (image) => {
        const row = image.closest?.('[data-uid]');

        if (row?.dataset?.uid) {
            return row.dataset.uid;
        }

        if (rcmail.env?.uid) {
            return rcmail.env.uid;
        }

        return rcmail.message_list?.get_single_selection?.() || '';
    };

    const watched = new WeakSet();

    const watch = () => {
        document.querySelectorAll('img.sender-avatar').forEach((image) => {
            if (watched.has(image)) {
                return;
            }

            watched.add(image);

            const whenLoaded = () => {
                if (image.naturalWidth > 0) {
                    queue(uidFor(image));
                }
            };

            if (image.complete) {
                whenLoaded();
            } else {
                image.addEventListener('load', whenLoaded, { once: true });
            }
        });
    };

    ['messagelist', 'messagecontframe'].forEach((id) => {
        const node = document.getElementById(id);

        if (node && window.MutationObserver) {
            new MutationObserver(watch).observe(node, { childList: true, subtree: true });
        }
    });

    if (window.MutationObserver && document.body) {
        new MutationObserver(watch).observe(document.body, { childList: true, subtree: true });
    }

    watch();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', watch);
    }

    setTimeout(watch, 500);

    if (typeof rcmail.addEventListener === 'function') {
        rcmail.addEventListener('init', watch);
    }
})();

/* Testing aid: append a "Generate test notification" item to the message list
   context menu itself, avoiding the toolbar-clone labels. */
(function () {
    'use strict';

    const itemClass = 'desktop-test-notification';
    const label = () => {
        const rc = window.rcmail;

        return (rc && (rc.get_label('desktop_auth.desktop_test_notification')
            || rc.get_label('desktop_test_notification'))) || 'Generate test notification';
    };

    const postTest = () => {
        const uid = window.rcmail?.message_list?.get_single_selection?.();

        if (!uid || window.parent === window) {
            return;
        }

        const meta = window.rcmail.env?.desktop_tab_meta?.[String(uid)] || {};

        window.parent.postMessage({
            type: 'desktop-test-notification',
            uid: Number(uid),
            mailbox: window.rcmail.env?.mailbox || 'INBOX',
            subject: meta.subject || undefined,
            sender: meta.sender || undefined,
            senderEmail: meta.email || undefined,
            role: meta.role || 'from',
            recipient: meta.recipient || undefined,
            recipientEmail: meta.recipient_email || undefined,
        }, '*');
    };

    const appendItem = (menu) => {
        const container = menu?.container?.[0];

        if (!container) {
            return;
        }

        const list = container.querySelector('ul');
        const sampleRow = list?.querySelector('li');
        const sampleLink = sampleRow?.querySelector('a');

        if (!list || !sampleRow || !sampleLink) {
            return;
        }

        list.querySelectorAll('.' + itemClass).forEach((item) => item.remove());

        const row = document.createElement('li');
        row.className = itemClass;
        row.setAttribute('role', 'menuitem');

        const link = document.createElement('a');
        link.href = '#';
        link.setAttribute('role', 'button');
        link.tabIndex = -1;
        link.className = sampleLink.className;
        link.classList.remove('disabled', 'active');

        const text = document.createElement('span');
        text.className = sampleLink.querySelector('span')?.className || 'icon';
        text.textContent = label();
        link.appendChild(text);
        row.appendChild(link);

        link.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            postTest();

            try {
                window.rcmail.contextmenu.hide_all(event);
            } catch (e) {
                // Menu already closed.
            }
        }, true);

        list.appendChild(row);
    };

    let attempts = 0;

    const bind = () => {
        const rc = window.rcmail;

        if (!rc || rc.env?.extwin || window.parent === window) {
            return;
        }

        if (!rc.env?.desktop_test_notification) {
            return;
        }

        const menu = rc.env?.contextmenus?.messagelist;

        if (!menu) {
            if (attempts++ < 60) {
                setTimeout(bind, 250);
            }

            return;
        }

        if (menu.__desktopTestBound) {
            return;
        }

        menu.__desktopTestBound = true;
        menu.addEventListener('init', () => appendItem(menu));
        menu.addEventListener('activate', () => appendItem(menu));
        appendItem(menu);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
})();

/* Attachment links run load-attachment via inline onclick, which can also start
   a download for the fallback path. For previewable types open the window once
   and suppress the inline handler (and its download dialog). */
(function () {
    'use strict';

    document.addEventListener('click', (event) => {
        const rc = window.rcmail;
        const link = event.target?.closest?.('a[onclick*="load-attachment"], a[onclick*="open-attachment"]');

        // Tabs/windows (extwin) keep Roundcube's own handling; only the mailbox
        // preview needs the capture to avoid the download fallback.
        if (!rc || !link || rc.env?.action === 'compose' || rc.env?.extwin) {
            return;
        }

        const match = (link.getAttribute('onclick') || '').match(/'(?:load|open)-attachment',\s*'([^']*)'/);

        if (!match) {
            return;
        }

        const part = match[1];
        const href = link.getAttribute('href') || '';

        // Explicit Download links keep Roundcube's download behaviour.
        if (/_download=1/.test(href)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        try {
            const url = rc.url('get', {
                _mbox: rc.env.mailbox,
                _uid: rc.env.uid,
                _part: part,
                _frame: 1,
                _framed: 0,
            });

            // Popups can be blocked inside a nested frame; open in the top
            // frame or ask the shell to open it.
            if (!rc.open_window(url)) {
                if (window.parent !== window) {
                    window.parent.postMessage({ type: 'desktop-open-attachment', url }, '*');
                } else {
                    window.open(url, '_blank', 'noopener');
                }
            }
        } catch (e) {
            // Nothing else to do if the window cannot open.
        }
    }, true);
})();

/* Show the account's icon as the watermark in the empty preview pane instead of
   the product logo baked into the blank page. The blank page is same-origin, so
   its background image can be replaced from here. */
(function () {
    'use strict';

    const paint = (frame, icon, blankpage) => {
        let doc;

        try {
            doc = frame.contentDocument;
        } catch (e) {
            return;
        }

        if (!doc || !doc.body) {
            return;
        }

        const href = doc.location ? doc.location.href : '';

        // A real message (or anything else) is shown in the frame.
        if (blankpage && href && href.indexOf(blankpage) === -1) {
            return;
        }

        let style = doc.getElementById('desktop-account-watermark');

        if (!style) {
            style = doc.createElement('style');
            style.id = 'desktop-account-watermark';
            (doc.head || doc.documentElement).appendChild(style);
        }

        const url = String(icon).replace(/["'()\\\s]/g, (char) => encodeURIComponent(char));
        style.textContent = 'body { background-image: url("' + url + '") !important; }';
    };

    const setup = () => {
        const rc = window.rcmail;
        const icon = rc && rc.env && rc.env.desktop_account_icon;

        if (!icon || rc.env.extwin) {
            return;
        }

        const frame = document.getElementById(rc.env.contentframe || 'messagecontframe');

        if (!frame) {
            return;
        }

        const run = () => paint(frame, icon, rc.env.blankpage);

        frame.addEventListener('load', run);
        run();

        // Roundcube may swap the blank page back in without reusing this listener.
        document.addEventListener('visibilitychange', run);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setup);
    } else {
        setup();
    }
})();

/* Folders are navigation targets, not draggable items. A native anchor drag can
   drop the folder URL into the preview frame and replace the mailbox view, so
   cancel drags that start on the folder list. */
(function () {
    'use strict';

    document.addEventListener('dragstart', (event) => {
        if (event.target?.closest?.('#mailboxlist')) {
            event.preventDefault();
        }
    }, true);

    // Explicitly opt the folder links out for browsers that start drags early.
    const mark = () => {
        document.querySelectorAll('#mailboxlist a').forEach((link) => {
            link.setAttribute('draggable', 'false');
        });
    };

    const start = () => {
        mark();

        // The folder tree can be rebuilt after a refresh; keep new links out too.
        const container = document.getElementById('folderlist-content');

        if (container && window.MutationObserver) {
            new MutationObserver(mark).observe(container, { childList: true, subtree: true });
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

/* The startup mailbox can render with the Roundcube message-list widget never
   created or never initialized over the rendered rows. In that state clicks,
   dragging and double-clicks have no handlers until the page is reloaded. Force
   the widget initialization once the document is ready. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.extwin || window.parent === window || rcmail.env?.task !== 'mail') {
        return;
    }

    if (!document.getElementById('messagelist')) {
        return;
    }

    const hasRows = () => document.querySelectorAll('#messagelist tbody tr[id^="rcmrow"]').length > 0;

    const ensure = () => {
        const rc = window.rcmail;

        if (!rc) {
            return;
        }

        const list = rc.message_list;

        if (!list) {
            // Roundcube's init did not get as far as creating the widget.
            if (!rc.gui_objects?.messagelist || rc.desktopInitForced) {
                return;
            }

            rc.desktopInitForced = true;

            // rc.init() re-runs the Elastic UI init, which appends a second
            // #toolbar-menu (duplicating its buttons in the context menu).
            document.querySelectorAll('#toolbar-menu').forEach((menu) => menu.remove());
            document.querySelectorAll('a.toolbar-menu-button[data-popup="toolbar-menu"]').forEach((button) => button.remove());

            try {
                rc.init();
            } catch (error) {
                // Leave the rendered page as it is.
            }

            return;
        }

        // The widget exists but was not initialized over the rows in the DOM.
        if (!list.tbody || !list.rows || !list.frame || (hasRows() && Object.keys(list.rows).length === 0)) {
            try {
                list.init();
            } catch (error) {
                // Leave the rendered page as it is.
            }
        }

        // A frame initialized while hidden has zero column widths; recompute the
        // fixed header now that the frame is visible.
        try {
            list.resize?.();
        } catch (error) {
            // Ignore a list without a fixed header.
        }
    };

    const schedule = () => {
        window.setTimeout(ensure, 300);
        window.setTimeout(ensure, 1500);
    };

    if (document.readyState === 'complete') {
        schedule();
    } else {
        window.addEventListener('load', schedule);
    }

    // The shell opens account mailboxes in hidden iframes when the app starts on
    // a restored tab, then shows them later. Re-run the initialization once the
    // frame is actually visible.
    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-panel-shown') {
            return;
        }

        window.setTimeout(() => {
            if (window.rcmail) {
                // A hidden attempt may have aborted; retry now that the frame is
                // visible (the flag only guards against a missing widget).
                window.rcmail.desktopInitForced = false;
            }

            ensure();
        }, 50);
        window.setTimeout(ensure, 500);
    });
})();


/* Keep the webmail responsive while a request is still pending (for example a
   slow folder listing or an IMAP message load). Roundcube locks every command
   while `busy` is true. Instead of aborting in-flight requests on a timer (which
   could leave a folder list empty), this lets navigation commands run, releases
   a preview frame lock, and only aborts a conflicting mailbox list/search request
   when the user explicitly switches to another folder. Nothing in Roundcube core
   is modified. */
(function () {
    'use strict';

    const SAME_FOLDER_RETRY_MS = 20000;
    const NAVIGATION_COMMANDS = new Set(['mail', 'addressbook', 'settings', 'logout', 'about', 'compose', 'permaurl', 'extwin', 'switch-task']);
    const VIEW_ACTIONS = new Set(['list', 'search', 'list-contacts', 'search-contacts']);
    const pending = new Map();
    let seq = 0;

    const rcmail = window.rcmail;

    if (!rcmail || window.parent === window || typeof rcmail.http_request !== 'function') {
        return;
    }

    // Wrap the request entry point; the original keeps its behaviour.
    const originalRequest = rcmail.http_request;

    rcmail.http_request = function (action, data, lock, type) {
        const result = originalRequest.apply(this, arguments);

        // Only real Roundcube requests carry a jqXHR we can track.
        if (!result || typeof result.always !== 'function' || result.getResponseHeader === undefined) {
            return result;
        }

        const id = ++seq;
        const entry = { id, action: String(action || ''), lock: lock || 0, startedAt: Date.now(), request: result, data };

        pending.set(id, entry);
        result.always(() => pending.delete(id));

        return result;
    };

    const releaseFrameLock = () => {
        const rc = window.rcmail;

        if (rc && rc.env && rc.env.frame_lock) {
            try {
                rc.set_busy(false, null, rc.env.frame_lock);
            } catch (error) {
                // Ignore an already released lock.
            }

            rc.env.frame_lock = null;
        }
    };

    const entryFolder = (entry) => (entry.data && typeof entry.data === 'object' ? String(entry.data._mbox ?? '') : '');

    // Abort pending view requests, except a same-folder list that is still fresh.
    const abortViewRequests = (sameFolder = null) => {
        const now = Date.now();

        Array.from(pending.entries()).forEach(([id, entry]) => {
            if (!VIEW_ACTIONS.has(entry.action)) {
                return;
            }

            if (sameFolder !== null && entry.action === 'list' && entryFolder(entry) === sameFolder && now - entry.startedAt < SAME_FOLDER_RETRY_MS) {
                return;
            }

            pending.delete(id);

            try {
                rcmail.abort_request({ request: entry.request, lock: entry.lock });
            } catch (error) {
                // Request already settled.
            }
        });
    };

    const originalCommand = rcmail.command;

    rcmail.command = function (name, props) {
        const command = String(name || '');

        if (this.busy) {
            if (NAVIGATION_COMMANDS.has(command)) {
                // Leave the current view; the pending request does not need to
                // finish and must not be aborted.
                const wasBusy = this.busy;
                this.busy = false;

                try {
                    return originalCommand.apply(this, arguments);
                } finally {
                    this.busy = wasBusy;
                }
            }

            if (command === 'list' || command === 'search') {
                const target = command === 'list'
                    ? String(props || this.env?.mailbox || '')
                    : null;

                // Clicking the folder that is already loading should not abort and
                // restart its request; let the first one finish.
                if (command === 'list' && target !== '') {
                    const now = Date.now();
                    const loadingSame = Array.from(pending.values()).some((entry) => entry.action === 'list'
                        && entryFolder(entry) === target
                        && now - entry.startedAt < SAME_FOLDER_RETRY_MS);

                    if (loadingSame) {
                        return false;
                    }
                }

                // Switching to another folder or searching replaces the pending
                // view request; abort only those, never unrelated requests.
                abortViewRequests(target);
                releaseFrameLock();
                this.busy = false;
            }
        }

        return originalCommand.apply(this, arguments);
    };
})();

/* Release a stuck Roundcube busy lock when the shell asks for it. While
   rcmail.busy is set, rcmail.command() ignores every toolbar action, so a lock
   whose request never returned freezes the webmail until reload. The shell sends
   this on a click in its own chrome; only the loading indicators are cleared,
   and a real in-flight request simply finishes into an idle view. */
(function () {
    'use strict';

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-force-idle') {
            return;
        }

        const rcmail = window.rcmail;

        if (!rcmail || typeof rcmail.set_busy !== 'function') {
            return;
        }

        try {
            // Release the frame-level lock (and its notice) when one is held.
            if (rcmail.env && rcmail.env.frame_lock) {
                rcmail.set_busy(false, null, rcmail.env.frame_lock);
                rcmail.env.frame_lock = null;
            }

            // Clear the busy flag so commands run again. Lock notices are tracked
            // by id, so any leftover one is removed through Roundcube's own helper.
            rcmail.busy = false;
        } catch (error) {
            // The frame is not in a state to recover; leave it as it is.
        }
    });
})();

/* Confirm an action with Roundcube's own dialog when asked by the shell. */
(function () {
    'use strict';

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-confirm') {
            return;
        }

        const data = event.data;
        const rcmail = window.rcmail;
        let answered = false;

        const finish = (ok) => {
            if (answered) {
                return;
            }

            answered = true;
            window.parent.postMessage({ type: 'desktop-confirm-result', id: data.id, ok }, '*');
        };

        try {
            if (rcmail && typeof rcmail.confirm_dialog === 'function') {
                rcmail.confirm_dialog(data.message, 'delete', () => finish(true), {
                    title: rcmail.get_label('confirmationtitle'),
                    cancel_func: () => finish(false),
                    close_func: () => finish(false),
                });
            } else {
                finish(false);
            }
        } catch (e) {
            finish(false);
        }
    });
})();


/* Add "Open in tab" to the message list context menu for the selected email(s). */
(function () {
    'use strict';

    const itemClass = 'desktop-open-tab';

    const label = () => {
        const rc = window.rcmail;

        return (rc && (rc.get_label('desktop_auth.desktop_open_tab')
            || rc.get_label('desktop_open_tab'))) || 'Open in tab';
    };

    const selectedMessages = () => {
        const rc = window.rcmail;
        const list = rc?.message_list;

        if (!list || typeof list.get_selection !== 'function') {
            return [];
        }

        const meta = rc.env?.desktop_tab_meta || {};

        return list.get_selection()
            .filter((uid) => !desktopMessageDeleted(uid))
            .map((uid) => {
                const item = meta[String(uid)] || {};

                return {
                    uid: Number(uid),
                    subject: item.subject || undefined,
                    sender: item.sender || undefined,
                    senderEmail: item.email || undefined,
                };
            })
            .filter((message) => Number.isInteger(message.uid) && message.uid > 0);
    };

    const appendItem = (menu) => {
        const container = menu?.container?.[0];

        if (!container) {
            return;
        }

        const list = container.querySelector('ul');
        const sampleRow = list?.querySelector('li');
        const sampleLink = sampleRow?.querySelector('a');

        if (!list || !sampleRow || !sampleLink) {
            return;
        }

        list.querySelectorAll('.' + itemClass).forEach((item) => item.remove());

        const row = document.createElement('li');
        row.className = itemClass;
        row.setAttribute('role', 'menuitem');

        const link = document.createElement('a');
        link.href = '#';
        link.setAttribute('role', 'button');
        link.tabIndex = -1;
        link.className = sampleLink.className;
        link.classList.remove('disabled', 'active');

        // A selection of only deleted messages cannot be opened in a tab.
        if (selectedMessages().length === 0) {
            link.classList.add('disabled');
            link.setAttribute('aria-disabled', 'true');
        }

        const text = document.createElement('span');
        text.className = sampleLink.querySelector('span')?.className || 'icon';
        text.textContent = label();
        link.appendChild(text);
        row.appendChild(link);

        link.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();

            const messages = selectedMessages();

            if (messages.length > 0 && window.parent !== window) {
                window.parent.postMessage({
                    type: 'desktop-open-messages',
                    mailbox: window.rcmail.env?.mailbox || 'INBOX',
                    messages,
                }, '*');
            }

            try {
                window.rcmail.contextmenu.hide_all(event);
            } catch (e) {
                // Menu already closed.
            }
        }, true);

        // Place it at the top of the menu, above the other actions.
        list.insertBefore(row, list.firstChild);
    };

    let attempts = 0;

    const bind = () => {
        const rc = window.rcmail;

        if (!rc || rc.env?.extwin || window.parent === window) {
            return;
        }

        const menu = rc.env?.contextmenus?.messagelist;

        if (!menu) {
            if (attempts++ < 60) {
                setTimeout(bind, 250);
            }

            return;
        }

        if (menu.__desktopOpenTabBound) {
            return;
        }

        menu.__desktopOpenTabBound = true;
        menu.addEventListener('init', () => appendItem(menu));
        menu.addEventListener('activate', () => appendItem(menu));
        appendItem(menu);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
})();


/* Swap a letter avatar in the mailbox list for the sender's photo once the
   desktop app has fetched it, without reloading the list. The app caches each
   sender's photo under a version; a row keeps the version it rendered with, and
   this poll asks for the current versions and updates only the rows that
   changed. It uses plain fetch(), not Roundcube's request layer, so it never sets
   the busy lock and never delays a command. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    // Runs in the mailbox, the message preview and standalone message windows.
    if (!rcmail || rcmail.env?.task !== 'mail') {
        return;
    }

    const INTERVAL_MS = 4000;
    const MAX_EMAILS = 100;
    let timer = null;
    let inFlight = false;

    // Every sender photo on the page: list rows, the message preview and the
    // message view. Matched by URL, so it works whichever class the skin gives.
    const rowImages = () => Array.from(document.querySelectorAll('img[src*="_action=photo"][src*="_email="]'));

    // Read the email and the version a row was rendered with from its src.
    const parse = (image) => {
        try {
            const url = new URL(image.getAttribute('src'), window.location.href);
            const email = (url.searchParams.get('_email') || '').toLowerCase();
            const version = Number(url.searchParams.get('_v') || 0);

            return email ? { image, url, email, version, src: image.getAttribute('src') } : null;
        } catch (error) {
            return null;
        }
    };

    const poll = async () => {
        if (inFlight || document.hidden) {
            return;
        }

        const rows = rowImages().map(parse).filter(Boolean);

        if (rows.length === 0) {
            return;
        }

        const emails = Array.from(new Set(rows.map((row) => row.email))).slice(0, MAX_EMAILS);
        const query = new URLSearchParams();
        emails.forEach((email) => query.append('_emails[]', email));
        query.set('_remote', '1');

        inFlight = true;

        try {
            const response = await fetch(rcmail.url('plugin.rc_avatar.state') + '&' + query.toString(), {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });

            if (!response.ok) {
                return;
            }

            const data = await response.json();
            const versions = data.versions || {};

            rows.forEach((row) => {
                const current = Number(versions[row.email] || 0);

                if (current <= row.version) {
                    return;
                }

                // Skip rows that left the list or changed while this request ran.
                if (!row.image.isConnected || row.image.getAttribute('src') !== row.src) {
                    return;
                }

                row.url.searchParams.set('_v', String(current));
                row.image.setAttribute('src', row.url.pathname + row.url.search);
            });
        } catch (error) {
            // Transient failure: the next poll retries.
        } finally {
            inFlight = false;
        }
    };

    const start = () => {
        if (timer) {
            return;
        }

        timer = setInterval(poll, INTERVAL_MS);
        poll();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    // Refresh the first pass soon after the list renders, so a freshly opened
    // folder picks up photos that arrived while it was closed.
    rcmail.addEventListener?.('listupdate', poll);
    rcmail.addEventListener?.('responseafter', () => window.setTimeout(poll, 200));
})();

/* Report messages deleted in the mailbox list so the shell removes them from
   the recently-closed tabs list. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail' || rcmail.env?.extwin
        || rcmail.env?.action === 'preview' || window.parent === window) {
        return;
    }

    let pendingUids = [];

    const capture = () => {
        const list = rcmail.message_list;

        if (list && typeof list.get_selection === 'function') {
            pendingUids = list.get_selection().map((uid) => Number(uid)).filter((uid) => uid > 0);
        }
    };

    const failed = (response) => /display_message\([^)]*,\s*["']error["']/.test(String(response?.exec || ''));

    rcmail.addEventListener('responseafter', (args) => {
        const response = args?.response;

        if (!response || (response.action !== 'move' && response.action !== 'delete')) {
            return;
        }

        const uids = pendingUids;
        pendingUids = [];

        if (uids.length === 0 || failed(response)) {
            return;
        }

        window.parent.postMessage({
            type: 'desktop-messages-deleted',
            mailbox: rcmail.env?.mailbox || 'INBOX',
            uids,
        }, '*');
    });

    const wrap = (name) => {
        const original = rcmail[name];

        if (typeof original !== 'function') {
            return;
        }

        rcmail[name] = function () {
            capture();

            return original.apply(this, arguments);
        };
    };

    wrap('delete_messages');
    wrap('permanently_remove_messages');
})();


/* Right-click context menu inside message content (mailbox preview and message
   tabs/windows): copy/cut/paste, select all, links and images. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail') {
        return;
    }

    const isMessageView = Boolean(rcmail.env?.extwin || rcmail.env?.action === 'preview' || rcmail.env?.action === 'show');

    if (!isMessageView) {
        return;
    }

    const L = (key, fallback) => (rcmail.get_label('desktop_auth.' + key) || fallback);

    let menu = null;

    const DARK = () => document.documentElement.classList.contains('dark-mode');

    const closeMenu = () => {
        menu?.remove();
        menu = null;
    };

    const writeClipboard = async (text) => {
        // Prefer the shell bridge: the native clipboard is not restricted by the
        // iframe's browser permissions.
        if (window.top !== window) {
            window.top.postMessage({ type: 'desktop-clipboard-write', text: String(text) }, '*');
        }

        try {
            await navigator.clipboard.writeText(text);

            return true;
        } catch (e) {
            try {
                const area = document.createElement('textarea');
                area.value = text;
                area.style.position = 'fixed';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.focus();
                area.select();
                const ok = document.execCommand('copy');
                area.remove();

                return ok;
            } catch (err) {
                return window.top !== window;
            }
        }
    };

    const readClipboard = () => new Promise((resolve) => {
        const viaApi = async () => {
            try {
                return await navigator.clipboard.readText();
            } catch (e) {
                return '';
            }
        };

        if (window.top === window) {
            viaApi().then(resolve);

            return;
        }

        const id = 'clip-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);
        let done = false;

        const finish = (text) => {
            if (done) {
                return;
            }

            done = true;
            window.removeEventListener('message', onResult);
            clearTimeout(timer);
            resolve(text);
        };

        const onResult = (event) => {
            if (event.data?.type === 'desktop-clipboard-result' && event.data.id === id) {
                finish(String(event.data.text || ''));
            }
        };

        const timer = setTimeout(() => {
            viaApi().then(finish);
        }, 1200);

        window.addEventListener('message', onResult);
        window.top.postMessage({ type: 'desktop-clipboard-read', id }, '*');
    });

    const selectedText = () => {
        const sel = window.getSelection();

        return sel ? sel.toString() : '';
    };

    const absoluteUrl = (href) => {
        try {
            return new URL(href, document.baseURI).href;
        } catch (e) {
            return href || '';
        }
    };

    const selectWordAt = (x, y) => {
        const sel = window.getSelection();

        if (sel && !sel.isCollapsed) {
            return;
        }

        let node = null;
        let offset = 0;

        if (document.caretRangeFromPoint) {
            const range = document.caretRangeFromPoint(x, y);

            if (range) {
                node = range.startContainer;
                offset = range.startOffset;
            }
        }

        if (!node || node.nodeType !== 3) {
            return;
        }

        const text = node.textContent;
        let start = offset;
        let end = offset;

        while (start > 0 && /[^\s.,;:!?()\[\]{}"']/.test(text[start - 1])) {
            start--;
        }

        while (end < text.length && /[^\s.,;:!?()\[\]{}"']/.test(text[end])) {
            end++;
        }

        if (start === end) {
            return;
        }

        const range = document.createRange();
        range.setStart(node, start);
        range.setEnd(node, end);
        sel.removeAllRanges();
        sel.addRange(range);
    };

    const imageToDataUrl = async (url, element) => {
        try {
            if (element && element.naturalWidth) {
                const canvas = document.createElement('canvas');
                canvas.width = element.naturalWidth;
                canvas.height = element.naturalHeight;
                canvas.getContext('2d').drawImage(element, 0, 0);

                return canvas.toDataURL('image/png');
            }
        } catch (e) {
            // Cross-origin image; try fetch below.
        }

        try {
            const response = await fetch(url);

            if (!response.ok) {
                return null;
            }

            const blob = await response.blob();

            return await new Promise((resolve) => {
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result || ''));
                reader.onerror = () => resolve(null);
                reader.readAsDataURL(blob);
            });
        } catch (e) {
            return null;
        }
    };

    const copyImage = async (url, element) => {
        const dataUrl = await imageToDataUrl(url, element);

        if (dataUrl && window.top !== window) {
            window.top.postMessage({ type: 'desktop-clipboard-image', image: dataUrl }, '*');

            return true;
        }

        try {
            const response = await fetch(url);
            const blob = await response.blob();

            if (blob.type && blob.type !== 'image/png') {
                const bitmap = await createImageBitmap(blob);
                const canvas = document.createElement('canvas');
                canvas.width = bitmap.width;
                canvas.height = bitmap.height;
                canvas.getContext('2d').drawImage(bitmap, 0, 0);
                const png = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));

                if (png) {
                    await navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]);

                    return true;
                }
            }

            await navigator.clipboard.write([new ClipboardItem({ [blob.type || 'image/png']: blob })]);

            return true;
        } catch (e) {
            return false;
        }
    };

    const selectAllContent = (target) => {
        const container = target.closest('.message-part, #message-content, #messagebody') || document.body;
        const range = document.createRange();
        range.selectNodeContents(container);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    };

    const showMenu = (event, items) => {
        closeMenu();

        const dark = DARK();
        menu = document.createElement('div');
        menu.className = 'desktop-context-menu';
        menu.setAttribute('role', 'menu');
        Object.assign(menu.style, {
            position: 'fixed',
            left: Math.min(event.clientX, window.innerWidth - 200) + 'px',
            top: event.clientY + 'px',
            zIndex: '99999',
            minWidth: '160px',
            maxWidth: '260px',
            padding: '4px',
            borderRadius: '8px',
            background: dark ? '#2a2a2a' : '#ffffff',
            color: dark ? '#f0f0f0' : '#1f2937',
            border: '1px solid ' + (dark ? '#444' : '#d7dce5'),
            boxShadow: '0 8px 22px rgba(0,0,0,.28)',
            font: '13px system-ui, -apple-system, "Segoe UI", sans-serif',
        });

        items.forEach((item) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = item.label;
            button.setAttribute('role', 'menuitem');
            Object.assign(button.style, {
                display: 'block',
                width: '100%',
                textAlign: 'left',
                padding: '6px 10px',
                background: 'transparent',
                color: 'inherit',
                border: 'none',
                borderRadius: '5px',
                cursor: 'pointer',
                font: 'inherit',
                whiteSpace: 'nowrap',
            });
            button.addEventListener('mouseenter', () => { button.style.background = 'rgba(59,130,246,.18)'; });
            button.addEventListener('mouseleave', () => { button.style.background = 'transparent'; });

            let activated = false;

            // Run on pointerdown: the focus change on a plain click can blur the
            // window and remove the menu before its click event fires. Preventing
            // the default also keeps the current text selection for copy/select.
            const activate = (tap) => {
                if (activated) {
                    return;
                }

                activated = true;
                tap.preventDefault();
                tap.stopPropagation();
                closeMenu();
                item.action();
            };

            button.addEventListener('pointerdown', activate);
            button.addEventListener('mousedown', (tap) => tap.preventDefault());
            button.addEventListener('click', activate);
            menu.appendChild(button);
        });

        document.body.appendChild(menu);

        const rect = menu.getBoundingClientRect();

        if (rect.bottom > window.innerHeight) {
            menu.style.top = Math.max(4, event.clientY - rect.height) + 'px';
        }
    };

    document.addEventListener('contextmenu', (event) => {
        const target = event.target;

        if (!(target instanceof Element)) {
            return;
        }

        if (target.closest('#messagelist, #mailboxlist, .rcm-mainmenu, .desktop-context-menu, .ui-dialog, header.toolbar, #layout-menu')) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        if (!target.closest('a[href], img, input, textarea, [contenteditable="true"]')) {
            selectWordAt(event.clientX, event.clientY);
        }

        const items = [];
        const editable = target.closest('input, textarea, [contenteditable="true"]');
        const selection = selectedText();
        const link = target.closest('a[href]');
        const image = target.closest('img');
        const linkHref = link ? absoluteUrl(link.getAttribute('href')) : '';
        const imageSrc = image ? absoluteUrl(image.currentSrc || image.src || '') : '';

        if (editable) {
            items.push({
                label: L('desktop_ctx_cut', 'Cut'),
                action: () => { document.execCommand('cut'); },
            });
        }

        if (selection !== '' || editable) {
            items.push({
                label: L('desktop_ctx_copy', 'Copy'),
                action: () => {
                    if (editable) {
                        document.execCommand('copy');
                    } else {
                        writeClipboard(selection);
                    }
                },
            });
        }

        if (editable) {
            items.push({
                label: L('desktop_ctx_paste', 'Paste'),
                action: async () => {
                    const text = await readClipboard();

                    if (text) {
                        target.focus?.();

                        if (!document.execCommand('insertText', false, text)) {
                            if ('value' in target) {
                                target.setRangeText(text, target.selectionStart ?? target.value.length, target.selectionEnd ?? target.value.length, 'end');
                                target.dispatchEvent(new Event('input', { bubbles: true }));
                            }
                        }
                    }
                },
            });
        }

        items.push({
            label: L('desktop_ctx_select_all', 'Select all'),
            action: () => selectAllContent(target),
        });

        if (link && linkHref) {
            items.push({
                label: L('desktop_ctx_open_link', 'Open link'),
                action: () => window.open(linkHref, '_blank', 'noopener'),
            });
            items.push({
                label: L('desktop_ctx_copy_link', 'Copy link address'),
                action: () => writeClipboard(linkHref),
            });
        }

        if (image && imageSrc) {
            items.push({
                label: L('desktop_ctx_open_image', 'Open image'),
                action: () => window.open(imageSrc, '_blank', 'noopener'),
            });
            items.push({
                label: L('desktop_ctx_copy_image', 'Copy image'),
                action: async () => {
                    if (!(await copyImage(imageSrc, image))) {
                        writeClipboard(imageSrc);
                    }
                },
            });
            items.push({
                label: L('desktop_ctx_copy_image_url', 'Copy image address'),
                action: () => writeClipboard(imageSrc),
            });
        }

        if (items.length === 0) {
            return;
        }

        showMenu(event, items);
    }, true);

    document.addEventListener('click', (event) => {
        if (menu && !menu.contains(event.target)) {
            closeMenu();
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeMenu();
        }
    }, true);

    window.addEventListener('blur', closeMenu, true);
    document.addEventListener('scroll', closeMenu, true);
})();

/* Keep the Roundcube session alive while the desktop app stays open, including
   hidden tabs and after system sleep. A lightweight request touches the session
   (and lets Roundcube refresh its auth cookie); after a sleep/resume jump or
   when the shell asks, it pings immediately. If the session was lost, the frame
   reloads once so desktop_auth can restore it from the desktop token. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.framed || rcmail.task === 'login' || rcmail.env?.task === 'login' || typeof rcmail.url !== 'function') {
        return;
    }

    const INTERVAL_MS = 4 * 60 * 1000;
    const EVENT_MIN_GAP_MS = 60 * 1000;
    const TICK_MS = 30 * 1000;
    const SLEEP_JUMP_MS = 2 * 60 * 1000;
    const RELOAD_GUARD_KEY = 'desktop_session_recovery';
    const RELOAD_GUARD_MS = 5 * 60 * 1000;
    let lastPing = 0;
    let lastTick = Date.now();
    let inFlight = false;
    let lastRecovery = 0;

    const recoverSession = () => {
        const now = Date.now();

        if (now - lastRecovery < 60 * 1000) {
            return;
        }

        lastRecovery = now;

        try {
            const lastReload = Number(window.sessionStorage.getItem(RELOAD_GUARD_KEY) || 0);

            if (now - lastReload < RELOAD_GUARD_MS) {
                return;
            }

            window.sessionStorage.setItem(RELOAD_GUARD_KEY, String(now));
        } catch (error) {
            // Storage unavailable; the in-memory guard still applies.
        }

        try {
            window.location.reload();
        } catch (error) {
            // Ignore a detached frame.
        }
    };

    const ping = (force) => {
        const now = Date.now();

        if (inFlight || (!force && now - lastPing < EVENT_MIN_GAP_MS)) {
            return;
        }

        lastPing = now;
        inFlight = true;

        let url;

        try {
            url = rcmail.url('plugin.desktop_keepalive');
        } catch (error) {
            inFlight = false;

            return;
        }

        fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        })
            .then(async (response) => {
                const type = response.headers.get('content-type') || '';

                if (!response.ok || !type.includes('json')) {
                    recoverSession();

                    return;
                }

                const data = await response.json().catch(() => null);

                if (data && data.ok === false) {
                    recoverSession();
                }
            })
            .catch(() => {
                // Offline or server restarting: try again later.
            })
            .finally(() => {
                inFlight = false;
            });
    };

    setInterval(() => {
        const now = Date.now();

        if (now - lastTick > SLEEP_JUMP_MS) {
            lastTick = now;
            ping(true);

            return;
        }

        lastTick = now;

        if (now - lastPing >= INTERVAL_MS) {
            ping(false);
        }
    }, TICK_MS);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            ping(true);
        }
    });

    window.addEventListener('focus', () => ping(false));
    window.addEventListener('pageshow', () => ping(true));
    window.addEventListener('online', () => ping(true));
    window.addEventListener('message', (event) => {
        if (event.data && event.data.type === 'desktop-keepalive') {
            ping(true);
        }
    });
})();

/* Add a "Sync now" action to the LDAP address book context menu. */
(function () {
    'use strict';

    const itemClass = 'desktop-ldap-sync-now';
    const label = () => {
        const rc = window.rcmail;

        return (rc && (rc.get_label('desktop_auth.desktop_ldap_sync_now')
            || rc.get_label('desktop_ldap_sync_now'))) || 'Sync now';
    };
    const startedLabel = () => {
        const rc = window.rcmail;

        return (rc && (rc.get_label('desktop_auth.desktop_ldap_sync_started')
            || rc.get_label('desktop_ldap_sync_started'))) || 'LDAP address book sync started';
    };

    const requestSync = (sourceId) => {
        const rc = window.rcmail;

        if (!rc || typeof rc.url !== 'function') {
            return;
        }

        let url = rc.url('plugin.desktop_auth.ldap_sync', { _source: sourceId });

        if (typeof rc.secure_url === 'function') {
            url = rc.secure_url(url);
        }

        fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                'X-Roundcube-Request': rc.env?.request_token || '',
            },
        })
            .then(async (response) => {
                const data = await response.json().catch(() => null);

                if (!response.ok || !data || !data.ok) {
                    throw new Error('request failed');
                }

                rc.display_message(startedLabel(), 'notice');
            })
            .catch(() => {
                rc.display_message('Could not start LDAP sync', 'error');
            });
    };

    const appendItem = (menu) => {
        const container = menu?.container?.[0];

        if (!container) {
            return;
        }

        const list = container.querySelector('ul');
        const sampleRow = list?.querySelector('li');
        const sampleLink = sampleRow?.querySelector('a');

        if (!list || !sampleRow || !sampleLink) {
            return;
        }

        list.querySelectorAll('.' + itemClass).forEach((item) => item.remove());

        const sourceId = String(window.rcmail?.env?.context_menu_source_id || '');

        if (!sourceId.startsWith('desktop_ldap_')) {
            return;
        }

        const row = document.createElement('li');
        row.className = itemClass;
        row.setAttribute('role', 'menuitem');

        const link = document.createElement('a');
        link.href = '#';
        link.setAttribute('role', 'button');
        link.tabIndex = -1;
        link.className = sampleLink.className;
        link.classList.remove('disabled', 'active');

        const text = document.createElement('span');
        text.className = sampleLink.querySelector('span')?.className || 'icon';
        text.textContent = label();
        link.appendChild(text);
        row.appendChild(link);

        link.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            requestSync(sourceId);

            try {
                window.rcmail.contextmenu.hide_all(event);
            } catch (e) {
                // Menu already closed.
            }
        }, true);

        list.appendChild(row);
    };

    let attempts = 0;

    const bind = () => {
        const rc = window.rcmail;

        if (!rc || rc.env?.extwin || window.parent === window) {
            return;
        }

        const menu = rc.env?.contextmenus?.abooklist;

        if (!menu) {
            if (attempts++ < 60) {
                setTimeout(bind, 250);
            }

            return;
        }

        if (menu.__desktopLdapSyncBound) {
            return;
        }

        menu.__desktopLdapSyncBound = true;
        menu.addEventListener('init', () => appendItem(menu));
        menu.addEventListener('activate', () => appendItem(menu));
        appendItem(menu);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
})();

/* Report the current Roundcube page context (task/menu title or the subject of
   the message open in the preview pane) so the shell can update the main app
   window title. */
(function () {
    'use strict';

    let last = '';

    const stripProduct = (value, env) => {
        let title = String(value || '').trim();
        const product = String(env?.product_name || 'Roundcube Desktop');

        if (product !== '' && title.startsWith(product + ' :: ')) {
            title = title.slice(product.length + 4);
        }

        while (title.startsWith('Roundcube Desktop :: ')) {
            title = title.slice('Roundcube Desktop :: '.length);
        }

        return title.trim();
    };

    const cleanTitle = () => {
        const env = window.rcmail && window.rcmail.env;

        if (!env) {
            return '';
        }

        if (env.task === 'mail' && env.contentframe) {
            const preview = document.getElementById(env.contentframe);
            const previewEnv = preview && preview.contentWindow && preview.contentWindow.rcmail
                ? preview.contentWindow.rcmail.env
                : null;

            if (previewEnv && previewEnv.action === 'preview' && previewEnv.uid) {
                const meta = env.desktop_tab_meta && env.desktop_tab_meta[String(previewEnv.uid)];

                if (meta && meta.subject) {
                    return String(meta.subject).trim();
                }

                if (previewEnv.subject) {
                    return String(previewEnv.subject).trim();
                }

                const previewTitle = stripProduct(preview.contentDocument?.title || '', env);

                if (previewTitle !== '') {
                    return previewTitle;
                }
            }
        }

        return stripProduct(document.title, env).replace(/^\(\d+\)\s+/, '').trim();
    };

    const post = () => {
        if (window.parent === window) {
            return;
        }

        const title = cleanTitle();

        if (title === last) {
            return;
        }

        last = title;
        window.parent.postMessage({ type: 'desktop-page-title', title }, '*');
    };

    const start = () => {
        post();

        const titleEl = document.querySelector('title');

        if (titleEl && typeof MutationObserver !== 'undefined') {
            new MutationObserver(post).observe(titleEl, {
                childList: true,
                subtree: true,
                characterData: true,
            });
        }

        setInterval(post, 1000);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

/* Replies, forwards and other compose actions started from an in-app message
   tab must open in their own app window, so a successful send can close that
   window without replacing the message tab. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || !rcmail.env?.extwin || window.parent === window
        || typeof rcmail.open_compose_step !== 'function') {
        return;
    }

    rcmail.open_compose_step = function (params) {
        const url = this.url('mail/compose', params);

        if (typeof this.open_window === 'function') {
            this.open_window(url);

            return;
        }

        const separator = url.includes('?') ? '&' : '?';
        window.open(url + separator + '_extwin=1', '_blank', 'noopener');
    };
})();

/* Keep the desktop shell unread counters in sync immediately when messages are
   marked read/unread, deleted or moved, without waiting for the next watcher poll. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || !rcmail.env || rcmail.env.task !== 'mail' || window.parent === window) {
        return;
    }

    let pending = [];
    const originalSetUnreadCount = rcmail.set_unread_count;

    if (typeof originalSetUnreadCount === 'function') {
        rcmail.set_unread_count = function (mbox, count, setTitle, mark) {
            const counts = rcmail.env?.unread_counts || {};
            const hasOld = Object.prototype.hasOwnProperty.call(counts, mbox);
            const old = hasOld ? Number(counts[mbox]) : null;
            const result = originalSetUnreadCount.apply(this, arguments);
            const next = Number(count);

            if (hasOld && Number.isFinite(old) && Number.isFinite(next) && old !== next) {
                pending.push({ mailbox: String(mbox), old, new: next });
            }

            return result;
        };
    }

    rcmail.addEventListener('responseafter', (args) => {
        const response = args?.response;

        if (!response) {
            return;
        }

        if (pending.length > 0) {
            const changes = pending;
            pending = [];
            window.parent.postMessage({ type: 'desktop-unread-changes', changes }, '*');

            return;
        }

        const action = String(response.action || '');

        if (['mark', 'delete', 'move', 'copy', 'purge', 'expunge'].includes(action)) {
            window.parent.postMessage({
                type: 'desktop-unread-recount',
                mailbox: rcmail.env?.mailbox || 'INBOX',
            }, '*');
        }
    });
})();

/* Hide the folder management settings tab while the account is offline: it
   talks to IMAP directly and would clear the cached mailbox folder list. */
(function () {
    'use strict';

    if (window.parent === window) {
        return;
    }

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-refresh-quota') {
            return;
        }

        const tab = document.getElementById('settingstabfolders');

        if (tab) {
            tab.classList.toggle('hidden', !!event.data.offline);
        }
    });
})();

/* Refresh the mailbox view when a message was deleted from one of its tabs. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail' || rcmail.env?.extwin
        || rcmail.env?.action === 'preview' || window.parent === window) {
        return;
    }

    let suppressDeleteUntil = 0;

    // A held Shift+Delete key can auto-repeat after the tab closes and focus
    // returns to the mailbox list, which would open a second confirmation.
    document.addEventListener('keydown', (event) => {
        if ((event.key === 'Delete' || event.key === 'Backspace') && Date.now() < suppressDeleteUntil) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-refresh-quota') {
            return;
        }

        try {
            if (typeof rcmail.refresh === 'function') {
                rcmail.refresh();
            }
        } catch (error) {
            // The mailbox is not ready to refresh right now.
        }
    });

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-refresh-mailbox') {
            return;
        }

        suppressDeleteUntil = Date.now() + 1500;

        // The mailbox preview iframe may receive focus back and auto-repeat
        // the held Delete key; silence it there too.
        document.querySelectorAll('iframe').forEach((frame) => {
            try {
                frame.contentWindow?.postMessage({ type: 'desktop-suppress-delete', duration: 1500 }, '*');
            } catch (error) {
                // Ignore frames that are not ready.
            }
        });

        const targetMailbox = String(event.data?.mailbox || '');
        const currentMailbox = String(rcmail.env?.mailbox || '');
        const sameFolder = targetMailbox === '' || targetMailbox.toLowerCase() === currentMailbox.toLowerCase();

        try {
            if (sameFolder) {
                rcmail.command('list');
            } else if (typeof rcmail.refresh === 'function') {
                rcmail.refresh();
            }
        } catch (error) {
            // The mailbox is not ready to refresh right now.
        }
    });
})();

/* "Go to this email": locate the target message in the mailbox list,
   loading additional pages (infinite scroll appends them, classic pagination
   replaces the list) until the message row is available and can be selected. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail' || (rcmail.env?.action && rcmail.env.action !== 'list') || window.parent === window) {
        return;
    }

    const params = new URLSearchParams(window.location.search);
    const targetUid = String(params.get('_uid') || '').trim();

    if (!/^\d+$/.test(targetUid)) {
        return;
    }

    const targetMailbox = String(params.get('_mbox') || rcmail.env?.mailbox || '').trim();
    const infiniteScroll = !!rcmail.env?.use_infinite_scroll;
    let started = false;

    const rowKey = () => {
        const list = rcmail.message_list;

        if (!list) {
            return null;
        }

        const candidates = [
            targetUid,
            `${targetUid}-${targetMailbox}`,
            `${targetUid}-${rcmail.env?.mailbox || ''}`,
        ];

        for (const key of candidates) {
            if (key && list.rows && list.rows[key]) {
                return key;
            }
        }

        // Fallback: scan row values in case the list widget keys rows differently
        // (e.g. with a folder suffix or encoded identifier).
        const rows = list.rows || {};

        for (const key of Object.keys(rows)) {
            const rowUid = String(rows[key]?.uid ?? key);

            if (rowUid === targetUid || rowUid.startsWith(`${targetUid}-`)) {
                return key;
            }
        }

        return null;
    };

    const selectRow = (key) => {
        const list = rcmail.message_list;

        if (!list || !list.rows?.[key]) {
            return false;
        }

        try {
            list.select(key);
            list.scrollto(key);
        } catch (error) {
            return false;
        }

        return true;
    };

    const requestPage = (page, clear) => new Promise((resolve, reject) => {
        let settled = false;
        const finish = (error) => {
            if (settled) {
                return;
            }

            settled = true;
            clearTimeout(timer);
            rcmail.removeEventListener('responseafterlist', onList);

            if (error) {
                reject(error);
            } else {
                resolve();
            }
        };

        const onList = (event) => {
            if (event?.response?.action !== 'list') {
                return;
            }

            finish();
        };
        const timer = setTimeout(() => finish(new Error('timeout')), 20000);

        rcmail.addEventListener('responseafterlist', onList);

        const lock = rcmail.set_busy(true, 'loading');
        const data = {
            _mbox: targetMailbox || rcmail.env?.mailbox,
            _page: page,
        };

        if (clear) {
            data._clear = 1;
        }

        if (rcmail.env?.search_request) {
            data._search = rcmail.env.search_request;
        }

        try {
            rcmail.http_request('list', data, lock);
        } catch (error) {
            finish(error);
        }
    });

    const run = async () => {
        const list = rcmail.message_list;

        if (!list) {
            return;
        }

        let key = rowKey();

        if (key && selectRow(key)) {
            return;
        }

        let pageCount = Math.max(0, Number(rcmail.env?.pagecount) || 0);

        if (!pageCount) {
            const total = Math.max(0, Number(rcmail.env?.messagecount) || 0);
            const pageSize = Math.max(1, Number(rcmail.env?.pagesize) || 50);
            pageCount = Math.ceil(total / pageSize);
        }

        if (pageCount < 2) {
            return;
        }

        for (let page = 2; page <= pageCount; page++) {
            try {
                await requestPage(page, !infiniteScroll);
            } catch (error) {
                return;
            }

            key = rowKey();

            if (key && selectRow(key)) {
                return;
            }
        }
    };

    const start = () => {
        if (started || !rcmail.message_list) {
            return false;
        }

        // Wait for the initial list response so pagecount and rows are known.
        if (rcmail.env?.pagecount === undefined && !rowKey()) {
            return false;
        }

        started = true;
        window.setTimeout(run, 60);

        return true;
    };

    rcmail.addEventListener('responseafterlist', (event) => {
        if (event?.response?.action === 'list') {
            start();
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    const timer = window.setInterval(() => {
        if (start()) {
            window.clearInterval(timer);
        }
    }, 200);

    window.setTimeout(() => window.clearInterval(timer), 15000);
})();

/* Refresh the mailbox view (folder badge + message list) when the desktop
   shell detects an unread counter change for this account. */
(function () {
    'use strict';

    const rcmail = window.rcmail;

    if (!rcmail || rcmail.env?.task !== 'mail' || window.parent === window) {
        return;
    }

    window.addEventListener('message', (event) => {
        if (event.source !== window.parent || event.data?.type !== 'desktop-checkmail') {
            return;
        }

        try {
            if (typeof rcmail.command === 'function') {
                rcmail.command('checkmail', '', null, null);
            } else if (typeof rcmail.checkmail === 'function') {
                rcmail.checkmail();
            }
        } catch (error) {
            // The mailbox view is not ready yet.
        }
    });
})();

/* Deduplicate toolbar popup menu entries (e.g. duplicated markasjunk buttons
   in the top RC toolbar menu), mirroring the context-menu dedupe. */
(function () {
    'use strict';

    if (window.parent === window || !window.rcmail) {
        return;
    }

    const dedupe = () => {
        document.querySelectorAll('#toolbar-menu, #toolbar-list-menu, #markmessage-menu > ul, #message-menu > ul').forEach((menu) => {
            const seen = new Set();

            Array.from(menu.children).forEach((item) => {
                if (item.tagName !== 'LI' || item.classList.contains('spacer')) {
                    return;
                }

                const link = item.querySelector(':scope > a');

                if (!link) {
                    return;
                }

                let key = link.dataset.command || '';
                const onclick = link.getAttribute('onclick') || '';
                const match = onclick.match(/rcmail\.command\(\s*['"]([^'"]+)['"]\s*,\s*['"]([^'"]*)['"]/);

                if (!key && match) {
                    key = match[1] + ':' + match[2];
                }

                if (!key) {
                    key = (link.className || '') + '|' + (link.textContent || '').trim();
                }

                if (!key) {
                    return;
                }

                if (seen.has(key)) {
                    item.remove();
                } else {
                    seen.add(key);
                }
            });
        });
    };

    const run = () => {
        dedupe();
        window.setTimeout(dedupe, 100);
        window.setTimeout(dedupe, 500);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }

    if (window.rcmail.addEventListener) {
        window.rcmail.addEventListener('init', run);
        window.rcmail.addEventListener('responseafter', () => window.setTimeout(dedupe, 0));
    }

    window.setTimeout(run, 150);
})();
