/* The theme button of the public pages and the admin panel. */

(function () {
  'use strict';

  const root = document.documentElement;
  const systemDark = window.matchMedia('(prefers-color-scheme: dark)');

  document.getElementById('theme-button').addEventListener('click', () => {
    const isDark = root.dataset.theme ? root.dataset.theme === 'dark' : systemDark.matches;
    root.dataset.theme = isDark ? 'light' : 'dark';

    const headColor = getComputedStyle(document.querySelector('.site-head')).backgroundColor;
    document.querySelectorAll('meta[name=theme-color]').forEach((meta) => { meta.content = headColor; });

    // Without keepalive, a click on a link right after this could cancel the request.
    fetch('/theme', { method: 'POST', body: new URLSearchParams({ theme: root.dataset.theme }), keepalive: true });
  });
})();
