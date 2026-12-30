(function () {
    'use strict';

    const init = () => {
        const rcmail = window.rcmail;

        if (!rcmail || rcmail.env?.task !== 'mail' || !rcmail.message_list) {
            return;
        }

        const table = rcmail.gui_objects?.messagelist;

        if (!table || table.dataset.rcAvatarSelectBound === '1') {
            return;
        }

        table.dataset.rcAvatarSelectBound = '1';

        const isAvatar = (target) => Boolean(target?.closest?.('img.sender-avatar'));

        // Stop the row drag/click handlers so clicking the avatar only toggles
        // the row selection instead of opening or dragging the message.
        ['mousedown', 'mouseup'].forEach((type) => {
            table.addEventListener(type, (event) => {
                if (isAvatar(event.target)) {
                    event.stopPropagation();
                }
            }, true);
        });

        table.addEventListener('click', (event) => {
            if (!isAvatar(event.target)) {
                return;
            }

            const row = event.target.closest('tr');
            const list = rcmail.message_list;
            const uid = row?.uid || (list && row ? list.get_row_uid?.(row) : null);

            if (!uid || !list || !list.rows?.[uid]) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            let mod = window.rcube_event?.get_modifier ? window.rcube_event.get_modifier(event) : 0;

            // Plain avatar clicks accumulate a multi-selection like checkboxes;
            // Shift/Ctrl/Meta keep Roundcube's own range/toggle semantics.
            if (!mod) {
                mod = typeof window.CONTROL_KEY !== 'undefined' ? window.CONTROL_KEY : 1;
            }

            list.select_row(uid, mod, true);
            list.focus();
        }, true);
    };

    if (window.rcmail) {
        init();
    }

    document.addEventListener('DOMContentLoaded', init);
    window.rcmail?.addEventListener?.('init', init);
})();
