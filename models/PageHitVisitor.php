<?php

declare(strict_types=1);

namespace Osmium\Services\OsmiumAnalytics\Models;

use Osmium\Core\Library\OsmiumPDO;

/**
 * Tells whether a visitor is new to a page today, with no cookie and no browser storage.
 *
 * The key is a SHA-256 of the visitor's IP, user agent, page and referrer, mixed with a salt that is
 * replaced every day. Only that hash is kept, for that day: when the salt changes the old hashes are
 * deleted, and without the old salt they could not be matched to anyone again. The IP itself is never stored.
 */
class PageHitVisitor extends PageHitBase
{
    private const SALT_PATH = 'app/cache/osmium-analytics-salt';

    public function __construct(OsmiumPDO $database)
    {
        parent::__construct($database, 'page_hit_visitors');
    }

    /**
     * True the first time this visitor is seen on this page and referrer today.
     */
    public function isFirstToday(string $ip, string $userAgent, string $pageUrl, ?string $referrerDomain): bool
    {
        $salt = $this->todaysSalt();
        $visitHash = self::hash($salt, $ip, $userAgent, $pageUrl, $referrerDomain);

        $sql = $this->loadSqlFile('visitor-mark-new.sql');
        $statement = $this->database->prepare(sql: $sql, bindings: [':visit_hash' => $visitHash]);
        $statement->execute();

        return $statement->rowCount() === 1; // 0 when the hash is already there
    }

    public static function hash(string $salt, string $ip, string $userAgent, string $pageUrl, ?string $referrerDomain): string
    {
        return \hash('sha256', \implode("\0", [$salt, $ip, $userAgent, $pageUrl, $referrerDomain ?? '']));
    }

    /**
     * The salt file holds today's date and a random salt. A new day replaces the salt and deletes yesterday's hashes.
     */
    private function todaysSalt(): string
    {
        $today = \date('Y-m-d');
        $stored = \is_file(self::SALT_PATH) ? \explode(' ', \trim((string) \file_get_contents(self::SALT_PATH)), 2) : [];
        $isToday = ($stored[0] ?? '') === $today && \strlen($stored[1] ?? '') === 64;
        if ($isToday) return $stored[1];

        $salt = \bin2hex(\random_bytes(32));
        \file_put_contents(self::SALT_PATH, "{$today} {$salt}", LOCK_EX);
        $this->database->prepare($this->loadSqlFile('visitor-cleanup-old.sql'))->execute();

        return $salt;
    }
}
