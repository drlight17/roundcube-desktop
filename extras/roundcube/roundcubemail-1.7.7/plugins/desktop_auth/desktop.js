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
