<?php

/**
 * Search-shape semantics pins: the scorer's cross-page dedup/tie ranking
 * contract and the provider search() row filter (dead-arm drive).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use Phlix\Myanimelist\MyanimelistMetadataProvider;
use Phlix\Myanimelist\MyanimelistMetadataProviderAdapter;
use Phlix\Myanimelist\MyanimelistScorer;
use PHPUnit\Framework\TestCase;

/**
 * phlix-myanimelist-038 / -039 (S-mal-020): the cross-page ranking contract
 * was comment-bearing code — first wire occurrence wins across pages, ties
 * keep wire order because usort is stable since PHP 8.0 — and the provider
 * search() id filter was genuine defense-in-depth no adapter path can
 * present. Both laws now have executable pins: a refactor to krsort /
 * array_multisort, a key overwrite instead of ??=, or a dropped guard goes
 * red here instead of silently reordering the host's candidate list.
 */
final class MyanimelistSearchShapePinsTest extends TestCase
{
    /**
     * Cross-page fixture (phlix-myanimelist-038): two pages, id 101 repeated
     * at differing scores (794 on page 1 via the prefix band, 592 on page 2
     * via the contains band), and a three-way tie at 794 whose members arrive
     * on the wire interleaved with a 787 row (101, 201, [102], 202).
     *
     * Pins, in one ranked list:
     *  - first-wins: the repeat collapses to ONE row carrying the page-1
     *    score and title (a `$map[$id] = $row` overwrite would put 101 at 592
     *    behind 102 — different list);
     *  - usort stability: the 794 group keeps wire/insertion order
     *    101, 201, 202 — 202 stays behind the page-1 ties even though its
     *    map slot was inserted after 102's (an unstable sort or a krsort/
     *    array_multisort rewrite reorders this list);
     *  - the walk followed paging.next exactly once.
     */
    public function test_cross_page_dedup_first_wins_and_ties_keep_wire_order(): void
    {
        $scorer = new MyanimelistScorer(static fn (): ?\Psr\Log\LoggerInterface => null);

        $page1 = [
            'data' => [
                ['node' => ['id' => 101, 'title' => 'Ghost Story', 'alternative_titles' => []]],
                ['node' => ['id' => 201, 'title' => 'Ghost House', 'alternative_titles' => []]],
                ['node' => ['id' => 102, 'title' => 'Ghost in the Shell', 'alternative_titles' => []]],
            ],
            'paging' => ['next' => 'https://api.myanimelist.net/v2/anime?q=Ghost&limit=100&offset=100'],
        ];
        $page2 = [
            'data' => [
                // Cross-page repeat of id 101 at a DIFFERENT score: first-wins
                // must keep the page-1 advertisement (794), not this 592 row.
                ['node' => ['id' => 101, 'title' => 'A Ghost Story', 'alternative_titles' => []]],
                // Ties 794 with the page-1 rows but arrives last on the wire:
                // stability must keep it behind them.
                ['node' => ['id' => 202, 'title' => 'Ghost Towns', 'alternative_titles' => []]],
            ],
        ];

        /** @var list<string> $requested */
        $requested = [];
        $fetch = static function (string $url) use (&$requested, $page1, $page2): ?array {
            $requested[] = $url;

            return count($requested) === 1 ? $page1 : $page2;
        };

        $ranked = $scorer->searchRankedCandidates('Ghost', $fetch);

        $this->assertSame([
            ['id' => 101, 'title' => 'Ghost Story', 'score' => 794],
            ['id' => 201, 'title' => 'Ghost House', 'score' => 794],
            ['id' => 202, 'title' => 'Ghost Towns', 'score' => 794],
            ['id' => 102, 'title' => 'Ghost in the Shell', 'score' => 787],
        ], $ranked);

        $repeats = array_values(array_filter($ranked, static fn (array $row): bool => $row['id'] === 101));
        $this->assertCount(1, $repeats, 'a cross-page repeat must collapse to one row');
        $this->assertSame(794, $repeats[0]['score'], 'the first wire occurrence wins');

        $this->assertCount(2, $requested, 'the walk must follow paging.next exactly once');
        $this->assertSame(
            'https://api.myanimelist.net/v2/anime?q=Ghost&limit=100&offset=100',
            $requested[1],
            'the walk turns the page at the advertised URL verbatim'
        );
    }

    /**
     * Provider row filter (phlix-myanimelist-039): the adapter's search()
     * re-materializes every row id through a (string) cast, so the guard's
     * !is_string half is unreachable-by-adapter — the pin below proves that
     * reachability law AND drives the arm itself. A synthetic adapter (the
     * memo slot is typed against the final adapter class, so "synthetic" =
     * a real adapter instance pointed at a synthetic source provider) feeds
     * the provider rows whose ids are null and false; the adapter's cast
     * lands them as '' — the shape the guard must refuse — while the two
     * usable rows ride through untouched. The provider under test throws on
     * any wire call: this is a pure in-process drive.
     */
    public function test_provider_search_row_filter_drops_rows_without_a_usable_id(): void
    {
        $syntheticSource = new class (['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            public function findCandidatesByTitle(string $title, int $maxResults): array
            {
                return [
                    ['id' => 1, 'title' => 'Ghost Head', 'score' => 1000],
                    ['id' => null, 'title' => 'Junk null id', 'score' => 650],
                    ['id' => 202, 'title' => 'Ghost Towns', 'score' => 640],
                    ['id' => false, 'title' => 'Junk false id', 'score' => 630],
                ];
            }

            public function fetchAnimeMetadata(mixed $malId): array
            {
                return [];
            }
        };

        $provider = new class (['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                throw new \LogicException('the row-filter pin must not touch the wire: ' . $url);
            }
        };

        $adapter = new MyanimelistMetadataProviderAdapter($syntheticSource);
        $slot = new \ReflectionProperty(MyanimelistMetadataProvider::class, 'adapter');
        $slot->setAccessible(true);
        $slot->setValue($provider, $adapter);

        // Reachability law (-039): every id the real adapter emits is a
        // string — the !is_string half of the guard is belt-only. The junk
        // rows reach the provider filter as ''.
        $rawRows = $adapter->search('Ghost', ['candidates' => true]);
        $this->assertCount(4, $rawRows);
        foreach ($rawRows as $row) {
            $this->assertIsString($row['id']);
        }
        $this->assertSame('', $rawRows[1]['id'], 'the null id rides the cast as an empty string');
        $this->assertSame('', $rawRows[3]['id'], 'the false id rides the cast as an empty string');

        $result = $provider->search('Ghost', ['candidates' => true]);

        $this->assertSame([
            ['id' => '1', 'title' => 'Ghost Head', 'score' => 1000],
            ['id' => '202', 'title' => 'Ghost Towns', 'score' => 640],
        ], $result, 'rows without a usable external id must never reach the host triad');
    }
}
