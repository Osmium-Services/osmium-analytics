<?php

use Osmium\Core\Library\PageCache;
use Osmium\Services\OsmiumAnalytics\Models\Tracker;

/**
 * Visit beacon (POST /api/analytics-hit/). The page's own script posts {path, referrer} once a page has
 * loaded, so a page served from the page cache is counted too. Core has already checked that the request is
 * a same-origin POST and rate limited it per IP.
 *
 * A visitor with no session must stay without one: a session cookie would stop the page cache serving them
 * the stored copy on their next request. So when the request arrived without a session cookie, the one the
 * session just started is dropped, the way the page cache itself drops it (PageCaching::dropSession).
 */
$input = $this->osmium->getJsonInput();
$path = \is_string($input['path'] ?? null) ? $input['path'] : '';
$referrer = \is_string($input['referrer'] ?? null) ? $input['referrer'] : '';

Tracker::record($this->osmium, $path, $referrer);

$arrivedWithSession = isset($_COOKIE[\session_name()]);
if (!$arrivedWithSession) {
    $otherCookies = (new PageCache(directory: 'app/cache/pages'))->cookiesWithoutSession(\headers_list());
    \header_remove('Set-Cookie');
    foreach ($otherCookies as $line) {
        \header($line, false);
    }
    if (\session_status() === \PHP_SESSION_ACTIVE) \session_destroy();
}

$this->osmium->jsonSuccess(['success' => true]);
