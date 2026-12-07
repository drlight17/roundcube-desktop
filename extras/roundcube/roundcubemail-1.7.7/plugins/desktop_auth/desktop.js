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
