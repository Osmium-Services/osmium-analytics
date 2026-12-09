// Osmium Analytics beacon: reports one visit per page load. Reads nothing from, and stores nothing on, the
// visitor's device. A page served from the page cache never runs PHP, so this is how it still gets counted.
(function () {
    'use strict';
    if (!window.fetch) return;

    fetch('/api/analytics-hit/', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ path: location.pathname, referrer: document.referrer }),
        keepalive: true,
        credentials: 'same-origin'
    }).catch(function () { /* a lost visit costs one row, never the page */ });
})();
