<?php

declare(strict_types=1);

namespace Tests\Services\OsmiumAnalytics;

use Osmium\Services\OsmiumAnalytics\Models\PageHitVisitor;
use Osmium\Services\OsmiumAnalytics\Models\Tracker;
use Tests\Integration\DatabaseTestCase;

require_once __DIR__ . '/../models/PageHitBase.php';
require_once __DIR__ . '/../models/PageHitVisitor.php';
require_once __DIR__ . '/../models/AnalyticsSettings.php';
require_once __DIR__ . '/../models/Tracker.php';

/**
 * The beacon records what a visitor's browser says, so the path must be exactly a real page before anything is
 * written, and a visitor is told apart only by a daily-salted hash, never by an address that could be read back.
 */
final class BeaconTest extends DatabaseTestCase
{
    /**
     * An Osmium stand-in whose page model knows the given slugs ('' is the home page) and nothing else
     * @param list<string> $knownSlugs
     */
    private function site(array $knownSlugs, string $errorSlug = 'error'): object
    {
        $page = new class ($knownSlugs, $errorSlug) {
            public int $id = 0;
            public string $slug = '';

            /** @param list<string> $known */
            public function __construct(private array $known, private string $errorSlug) {}

            public function find(string $location): string
            {
                return $location;
            }

            public function load(string $slug): bool
            {
                $isKnown = \in_array($slug, $this->known, true);
                $this->id = $isKnown ? 1 : 0;
                $this->slug = $slug === $this->errorSlug ? $this->errorSlug : $slug;

                return $isKnown;
            }
        };
        $strings = new class {
            public function trimSlashes(string $path): string
            {
                return \trim($path, '/');
            }
        };

        return (object) ['model' => (object) ['page' => $page], 'strings' => $strings, 'dataSource' => null];
    }

    /** @return array<string, array{string}> */
    public static function refusedPaths(): array
    {
        return [
            'empty' => [''],
            'no leading slash' => ['about'],
            'a query string' => ['/about?x=1'],
            'a fragment' => ['/about#top'],
            'a page the site does not have' => ['/made-up-page/'],
            'too long' => ['/' . \str_repeat('a', 300)],
        ];
    }

    /**
     * @dataProvider refusedPaths
     */
    public function test_a_path_that_is_not_a_real_page_records_nothing(string $path): void
    {
        $site = $this->site(['', 'about']);

        $this->assertFalse(Tracker::record($site, $path, '')); // @phpstan-ignore argument.type (test double stands in for Osmium)
    }

    public function test_the_error_page_is_never_a_visit(): void
    {
        $site = $this->site(['', 'about', 'error']);

        $this->assertFalse(Tracker::record($site, '/error/', '')); // @phpstan-ignore argument.type (test double stands in for Osmium)
    }

    public function test_the_same_visitor_hashes_the_same_and_anything_different_hashes_apart(): void
    {
        $base = PageHitVisitor::hash('salt', '203.0.113.9', 'Mozilla/5.0', '/about', 'example.org');

        $this->assertSame($base, PageHitVisitor::hash('salt', '203.0.113.9', 'Mozilla/5.0', '/about', 'example.org'));
        $this->assertNotSame($base, PageHitVisitor::hash('other-salt', '203.0.113.9', 'Mozilla/5.0', '/about', 'example.org'), 'a new day cannot be matched to yesterday');
        $this->assertNotSame($base, PageHitVisitor::hash('salt', '203.0.113.10', 'Mozilla/5.0', '/about', 'example.org'));
        $this->assertNotSame($base, PageHitVisitor::hash('salt', '203.0.113.9', 'Mozilla/5.0', '/contact', 'example.org'));
        $this->assertNotSame($base, PageHitVisitor::hash('salt', '203.0.113.9', 'Mozilla/5.0', '/about', null));
    }

    public function test_the_hash_does_not_contain_the_address(): void
    {
        $hash = PageHitVisitor::hash('salt', '203.0.113.9', 'Mozilla/5.0', '/about', null);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function test_a_visitor_is_new_once_per_page_and_referrer_per_day(): void
    {
        $prefix = $this->db->tablePrefix();
        $tableExists = $this->db->prepare("SHOW TABLES LIKE '{$prefix}page_hit_visitors'")->single() !== false;
        if (!$tableExists) $this->markTestSkipped('The Analytics tables are not installed');

        $visitors = new PageHitVisitor($this->db);
        $ip = '198.51.100.' . \random_int(1, 254);
        $ua = 'BeaconTest/' . \uniqid();

        $this->assertTrue($visitors->isFirstToday($ip, $ua, '/about', null));
        $this->assertFalse($visitors->isFirstToday($ip, $ua, '/about', null), 'the second view is a hit, not a new visitor');
        $this->assertTrue($visitors->isFirstToday($ip, $ua, '/contact', null), 'another page is new');
        $this->assertTrue($visitors->isFirstToday($ip, $ua, '/about', 'example.org'), 'another referrer is new');
    }
}
