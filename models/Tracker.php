<?php

declare(strict_types=1);

namespace Osmium\Services\OsmiumAnalytics\Models;

use Osmium\Core\Library\IpAddress;
use Osmium\Core\Library\OsmiumPDO;

require_once __DIR__ . '/MaxMindDbReader.php';
require_once __DIR__ . '/GeoCountryLookup.php';

/**
 * Records page visits, unique visitors, referrer sources, device type and visitor country. It is called
 * by the beacon route, not by a hook, because a page served from the page cache never runs PHP: the
 * cached page carries the beacon script instead. Skips bots, action endpoints, anything that is not a real
 * page and (by setting) signed-in admins.
 *
 * Device type is read off the User-Agent header and country is resolved from the request IP via a
 * local, offline GeoIP database. Unique visitors use a daily-salted hash (see PageHitVisitor). The IP is
 * never stored, only the country code, a count and that day's hash. No cookie and no browser storage is used.
 *
 * Tracking must never break a page render: any failure costs one row of data, never the page.
 */
class Tracker
{
    private const BOT_SIGNATURES = [
        'bot', 'crawler', 'spider', 'scraper', 'slurp', 'curl', 'wget', 'googlebot', 'bingbot', 'yandex',
        'baidu', 'duckduckbot', 'facebookexternalhit', 'twitterbot', 'linkedinbot', 'ahrefs', 'semrush',
        'moz.com', 'screaming frog', 'pingdom', 'uptimerobot', 'gtmetrix', 'python-requests', 'go-http-client',
    ];

    /**
     * Records one visit. The path and referrer come from the visitor's browser, so the path is trusted only
     * when it is exactly the address of a real page: nothing else ever becomes a row.
     *
     * @param \Osmium\Core\Osmium $osmium
     * @return bool true when a visit was recorded
     */
    public static function record(object $osmium, string $path, string $referrer): bool
    {
        try {
            $settings = AnalyticsSettings::get();
            if (!$settings['enabled']) return false;

            $pageUrl = self::realPageUrl($osmium, $path);
            if ($pageUrl === null) return false;
            if (!self::shouldTrack($pageUrl, $settings)) return false;

            self::recordHit($osmium, $pageUrl, $referrer);
            Retention::maybeRun(self::database($osmium));

            return true;
        } catch (\Throwable $e) {
            \error_log('Osmium Analytics: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * The stored address ('/' or '/slug') when $path is a real page, else null. A deleted page, the error
     * page and anything the site has no page for are refused, so a made-up request cannot add rows.
     *
     * @param \Osmium\Core\Osmium $osmium
     */
    private static function realPageUrl(object $osmium, string $path): ?string
    {
        $isPath = $path !== '' && $path[0] === '/' && \strlen($path) <= 255 && !\str_contains($path, '?') && !\str_contains($path, '#');
        if (!$isPath) return null;

        $models = $osmium->model;
        $strings = $osmium->strings;
        $servicesMissing = $models === null || $strings === null;
        if ($servicesMissing) throw new \LogicException('Models and strings are not available.');

        $page = $models->page;
        $slug = $page->find($strings->trimSlashes($path)); // The same lookup core makes for a request (Osmium::findRequestedPage)
        $isRealPage = $page->load($slug) && $page->id > 0 && $page->slug !== 'error';
        if (!$isRealPage) return null;

        return $slug === '' ? '/' : '/' . $slug;
    }

    /** @param array<string, mixed> $settings */
    private static function shouldTrack(string $pageUrl, array $settings): bool
    {
        if (\str_contains($pageUrl, '/action')) return false;

        if ($settings['ignoreAdmins'] && !empty($_SESSION['admin_user_id']) && !empty($_SESSION['admin_login_time'])) return false;

        $userAgent = \mb_strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($userAgent === '' || self::isBot($userAgent)) return false;

        return true;
    }

    /** @param \Osmium\Core\Osmium $osmium */
    private static function recordHit(object $osmium, string $pageUrl, string $referrer): void
    {
        $database = self::database($osmium);

        $referrerDomain = self::extractReferrerDomain($referrer);
        $isUniqueVisitor = self::isUniqueVisitor($osmium, $pageUrl, $referrerDomain);

        $pageUrlId = (new PageHitUrl($database))->getOrCreateId($pageUrl);
        if ($pageUrlId === 0) {
            \error_log("Osmium Analytics: no URL row for {$pageUrl} - hit not recorded");
            return; // Recording against a non-existent id violates fk_page_hits_url
        }

        $referrerId = null;
        if ($referrerDomain !== null) {
            $id = (new PageHitReferrer($database))->getOrCreateId($referrerDomain);
            $referrerId = $id === 0 ? null : $id; // Record the hit without a referrer rather than dropping it
        }

        (new PageHit($database))->record(pageUrlId: $pageUrlId, referrerId: $referrerId, isUniqueVisitor: $isUniqueVisitor);
        (new PageHitDevice($database))->record(self::detectDeviceType($_SERVER['HTTP_USER_AGENT'] ?? ''));

        self::recordCountry($osmium);
    }

    /**
     * Best-effort: does nothing until a GeoLite2-Country.mmdb file is in place (see GEOIP.md).
     *
     * @param \Osmium\Core\Osmium $osmium
     */
    private static function recordCountry(object $osmium): void
    {
        $geo = new GeoCountryLookup();
        if (!$geo->isAvailable()) return;

        $trustProxyHeaders = $osmium->config->site->trustProxyHeaders ?? false;
        $visitorIp = (new IpAddress())->getVisitorIP($trustProxyHeaders);

        $countryCode = $geo->lookup($visitorIp);
        if ($countryCode === null) return;

        (new PageHitCountry(self::database($osmium)))->record($countryCode);
    }

    /**
     * Tablets often also match the generic "Mobile" token (iPadOS Safari, most Android tablets), so
     * tablet signatures are checked first or every tablet would be counted as a phone.
     */
    private static function detectDeviceType(string $userAgent): string
    {
        $ua = \mb_strtolower($userAgent);

        $isTablet = \str_contains($ua, 'ipad')
            || \str_contains($ua, 'tablet')
            || (\str_contains($ua, 'android') && !\str_contains($ua, 'mobile'));
        if ($isTablet) return 'tablet';

        $isMobile = \str_contains($ua, 'mobile')
            || \str_contains($ua, 'iphone')
            || \str_contains($ua, 'ipod')
            || \str_contains($ua, 'android')
            || \str_contains($ua, 'blackberry')
            || \str_contains($ua, 'windows phone');

        return $isMobile ? 'mobile' : 'desktop';
    }

    private static function isBot(string $userAgent): bool
    {
        foreach (self::BOT_SIGNATURES as $signature) {
            if (\str_contains($userAgent, $signature)) return true;
        }

        return false;
    }

    private static function extractReferrerDomain(string $referrer): ?string
    {
        if ($referrer === '' || \strlen($referrer) > 2048) return null;

        $referrerHost = \parse_url(url: $referrer, component: PHP_URL_HOST);
        $ownHost = $_SERVER['HTTP_HOST'] ?? '';

        $isExternal = $referrerHost
            && $referrerHost !== $ownHost
            && !\str_ends_with($referrerHost, '.' . $ownHost); // Only external referrers

        $validHostname = $isExternal && \strlen($referrerHost) <= 253 && \preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z0-9-]{2,}$/i', $referrerHost) === 1; // Junk hosts never become rows

        return $validHostname ? \mb_strtolower($referrerHost) : null;
    }

    /** @param \Osmium\Core\Osmium $osmium */
    private static function isUniqueVisitor(object $osmium, string $pageUrl, ?string $referrerDomain): bool
    {
        $trustProxyHeaders = $osmium->config->site->trustProxyHeaders ?? false;
        $visitorIp = (new IpAddress())->getVisitorIP($trustProxyHeaders);

        return (new PageHitVisitor(self::database($osmium)))->isFirstToday(
            ip: $visitorIp,
            userAgent: $_SERVER['HTTP_USER_AGENT'] ?? '',
            pageUrl: $pageUrl,
            referrerDomain: $referrerDomain,
        );
    }

    /** @param \Osmium\Core\Osmium $osmium */
    private static function database(object $osmium): OsmiumPDO
    {
        $database = $osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) throw new \LogicException('Database is not available.');

        return $database;
    }
}
