# Osmium Analytics

Cookieless, first-party visitor statistics for Osmium sites: visits over time, top pages, top referrers,
device type and visitor country. IP addresses are never stored. Sets no cookie and stores nothing in the visitor's
browser. Whether that needs consent is for the site owner to judge; this service makes no claim either way.

- Admin pages sit in the Traffic group: Visits, Top Pages, Top Referrers. Settings live under Services.
- Counts through a small beacon, not a hook: a `body-end` block puts a short script in the page, which posts the page path and
  referrer to `api/analytics-hit` once the page has loaded. A page served from the page cache never runs PHP,
  so the old `page.viewed` hook missed every cached visit (1.2.0). The route counts only a path that is
  exactly a real page, and skips bots, action endpoints, error pages and (setting) signed-in admins.
- A visitor with no session is left without one: the route removes the session cookie it just started, or the
  page cache would stop serving that visitor the stored copy.
- Unique visitors: a SHA-256 of IP + user agent + page + referrer + a salt replaced every day
  (`app/cache/osmium-analytics-salt`). Only that hash is kept (`page_hit_visitors`), and yesterday's hashes are
  deleted when the salt changes, so they cannot be matched to anyone again. The IP itself is never stored.
- A theme must echo `$template['serviceBodyEndHtml']`, or nothing is counted.
- Retention is a setting (1, 2, 3, 5 or 10 years, or forever; default 5). Old rows are pruned at most once a
  day from inside the hook, so no cron is needed.
- Country needs a MaxMind `GeoLite2-Country.mmdb` at `app/data/geoip/` (see GEOIP.md). Without it, only the
  country breakdown stays empty.
- Tables: `page_hits`, `page_hit_urls`, `page_hit_referrers`, `page_hit_devices`, `page_hit_countries`, `page_hit_visitors`.
  Uninstalling leaves them in place.
