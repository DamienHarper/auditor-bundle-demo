// Scripts of the demo pages, loaded synchronously in <head> (no inline script):
// - the theme is applied before the first paint, from the stored choice or the system preference;
// - the theme is stored under the key of the audit viewer, so that both follow the switch of either, and the theme
//   switch also sets the "dark" class that the auditor views (history component) follow;
// - a form with data-confirm asks before it is submitted.
(function () {
    var root = document.documentElement;
    var THEME_KEY = 'dh_auditor_theme';

    // the storage may be denied (blocked site data): the theme then follows the system and is not kept
    function readTheme() {
        try {
            return window.localStorage.getItem(THEME_KEY);
        } catch (e) {
            return null;
        }
    }

    function writeTheme(theme) {
        try {
            window.localStorage.setItem(THEME_KEY, theme);
        } catch (e) {
            // not kept
        }
    }

    function apply(theme) {
        root.setAttribute('data-theme', theme);
        root.classList.toggle('dark', theme === 'dark');
    }

    document.addEventListener('submit', function (event) {
        var message = event.target.getAttribute && event.target.getAttribute('data-confirm');
        if (message && !window.confirm(message)) {
            event.preventDefault();
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        var toggle = document.getElementById('theme-toggle');
        if (toggle) {
            toggle.addEventListener('click', function () {
                var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
                apply(next);
                writeTheme(next);
            });
        }
    });

    var stored = readTheme();
    apply(stored === 'dark' || stored === 'light'
        ? stored
        : (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));
})();
