(function () {
    'use strict';

    const removeTrusted = (email) => {
        if (!email) {
            return;
        }

        document.querySelectorAll('.desktop-trust-sender').forEach((button) => {
            if (button.dataset.email === email) {
                button.closest('.notice')?.remove();
            }
        });
    };

    if (window.rcmail) {
        window.rcmail.addEventListener('responseafterplugin.desktop_banner_trust', (response) => {
            removeTrusted(response?.env?.desktop_trusted_sender);
        });
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('.desktop-trust-sender');

        if (!button || button.disabled) {
            return;
        }

        event.preventDefault();
        button.disabled = true;

        window.rcmail?.http_post('plugin.desktop_banner_trust', {
            _email: button.dataset.email,
        });
    });
})();
