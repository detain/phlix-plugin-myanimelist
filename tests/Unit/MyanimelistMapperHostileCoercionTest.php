<?php

/**
 * Hostile-input coercion pins for MyanimelistMapper.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use Phlix\Myanimelist\MyanimelistMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins for findings phlix-myanimelist-012/-021/-037 (S-mal-010).
 *
 * The mapper's numeric/list gates are the boundary between a hostile MAL
 * payload and the host wire: `is_numeric` alone admitted '1e999' → INF
 * (json_encode throws on the response, and the poisoned success caches
 * first), integer arms admitted negatives and PHP_INT_MAX saturation, the
 * year law accepted any four-digit prefix ('1999x', '0000'), and the fan-out
 * lists were unbounded inside the transport's raw-byte cap.
 *
 * These tests drive parseAnimeResponse()/mapToMetadataReturn() directly on
 * the mapper (the shape the provider delegates to verbatim) and pin BOTH
 * arms of every documented conversion exactly once: the REJECT side (junk
 * never leaves the mapper) and the ACCEPT side (values that pass, with the
 * degraded meaning they carry — the vocabulary finding -037 flagged as
 * unexercised, where regressions hide behind green suites).
 */
final class MyanimelistMapperHostileCoercionTest extends TestCase
{
    private MyanimelistMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new MyanimelistMapper();
    }

    /**
     * Build a minimal details payload carrying one hostile field.
     *
     * @param array<string, mixed> $hostile
     *
     * @return array<string, mixed>
     */
    private function raw(array $hostile): array
    {
        return ['id' => 1, 'title' => 'Hostile'] + $hostile;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parse(array $hostile): ?array
    {
        /** @var array<string, mixed>|null $parsed */
        $parsed = $this->mapper->parseAnimeResponse($this->raw($hostile));

        return $parsed;
    }

    // -------------------------------------------------------------------------
    // rating (mean): bounded float, 0..10
    // -------------------------------------------------------------------------

    public function test_inf_mean_is_refused_not_carried_as_infinity(): void
    {
        // The canonical -012 poison: is_numeric('1e999') is true and the
        // float cast is INF — the payload that used to reach json_encode.
        $parsed = $this->parse(['mean' => '1e999']);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['rating']);

        $mapped = $this->mapper->mapToMetadataReturn($parsed);
        $this->assertArrayNotHasKey('rating', $mapped);
        // The canonical host-wire alias (S-mal-025) obeys the same law as its
        // source key: a refused mean never rides out as imdb_rating either.
        $this->assertArrayNotHasKey('imdb_rating', $mapped);
        // Belt: the whole mapped shape is json-encodable.
        $this->assertIsString(json_encode($mapped));
    }

    public function test_out_of_scale_mean_is_refused(): void
    {
        // -037's accept-path example: '1e2' coerced to 100.0 on a 0-10
        // scale — degraded meaning that must now be refused.
        $parsed = $this->parse(['mean' => '1e2']);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['rating']);
    }

    public function test_negative_mean_is_refused(): void
    {
        $parsed = $this->parse(['mean' => -1.5]);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['rating']);
    }

    public function test_numeric_string_mean_within_scale_is_accepted_as_float(): void
    {
        // ACCEPT arm: the documented degraded-but-true conversion — a
        // numeric STRING in range passes as a float.
        $parsed = $this->parse(['mean' => '8.75']);
        $this->assertIsArray($parsed);
        $this->assertSame(8.75, $parsed['rating']);
    }

    // -------------------------------------------------------------------------
    // vote_count / episodes / episode_length: bounded ints
    // -------------------------------------------------------------------------

    public function test_saturating_vote_count_is_refused(): void
    {
        $parsed = $this->parse(['num_scoring_users' => '99999999999999999999999']);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['vote_count']);
    }

    public function test_negative_vote_count_is_refused(): void
    {
        $parsed = $this->parse(['num_scoring_users' => -5]);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['vote_count']);
    }

    public function test_numeric_string_vote_count_in_range_is_accepted(): void
    {
        $parsed = $this->parse(['num_scoring_users' => '250000']);
        $this->assertIsArray($parsed);
        $this->assertSame(250000, $parsed['vote_count']);
    }

    public function test_saturating_episode_count_is_refused(): void
    {
        $parsed = $this->parse(['num_episodes' => '1e999']);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['episodes']);
    }

    public function test_oversized_episode_count_is_refused(): void
    {
        $parsed = $this->parse(['num_episodes' => 100001]);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['episodes']);
    }

    public function test_numeric_string_episode_count_in_range_is_accepted(): void
    {
        $parsed = $this->parse(['num_episodes' => '26']);
        $this->assertIsArray($parsed);
        $this->assertSame(26, $parsed['episodes']);
    }

    public function test_saturating_episode_length_is_refused(): void
    {
        // PG-176's old saturating cast, now gated: the value never reaches
        // mapRuntimeTicks at all.
        $parsed = $this->parse(['average_episode_duration' => '10000000000000000000']);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['episode_length']);
    }

    public function test_numeric_string_episode_length_in_range_is_accepted(): void
    {
        $parsed = $this->parse(['average_episode_duration' => '1440']);
        $this->assertIsArray($parsed);
        $this->assertSame(1440, $parsed['episode_length']);
    }

    // -------------------------------------------------------------------------
    // year: anchored shape + window
    // -------------------------------------------------------------------------

    public static function rejectedYearProvider(): array
    {
        return [
            // -037's canonical degraded accept: the old prefix law read
            // '1234' out of '123456'. The shape law now refuses it.
            'six digits, prefix law' => ['123456'],
            'trailing junk'          => ['1999x'],
            'zero year'              => ['0000'],
            'before window'          => ['1899-01-01'],
            'after window'           => ['2100-01-01'],
            'non digit start'        => ['x998-04-03'],
        ];
    }

    #[DataProvider('rejectedYearProvider')]
    public function test_hostile_start_date_yields_null_year(string $startDate): void
    {
        $parsed = $this->parse(['start_date' => $startDate]);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['year']);
    }

    public static function acceptedYearProvider(): array
    {
        return [
            'bare year'         => ['1998', 1998],
            'full date'         => ['1998-04-03', 1998],
            'window low edge'   => ['1900', 1900],
            'window high edge'  => ['2099-12-31', 2099],
            // Degraded-but-true accept arm: a trailing-dash date stub.
            'year with dash'    => ['2020-', 2020],
        ];
    }

    #[DataProvider('acceptedYearProvider')]
    public function test_plausible_start_date_coerces_to_year(string $startDate, int $expected): void
    {
        $parsed = $this->parse(['start_date' => $startDate]);
        $this->assertIsArray($parsed);
        $this->assertSame($expected, $parsed['year']);
    }

    // -------------------------------------------------------------------------
    // fan-out caps (phlix-myanimelist-021)
    // -------------------------------------------------------------------------

    public function test_synonym_list_is_capped_at_map_time(): void
    {
        $synonyms = [];
        for ($i = 0; $i < 60; $i++) {
            $synonyms[] = "Synonym {$i}";
        }

        $parsed = $this->parse(['alternative_titles' => ['synonyms' => $synonyms]]);
        $this->assertIsArray($parsed);
        /** @var array<int, string> $kept */
        $kept = $parsed['synonyms'];
        $this->assertCount(50, $kept);
        // First-wins: the cap keeps the head of the wire list.
        $this->assertSame('Synonym 0', $kept[0]);
        $this->assertSame('Synonym 49', $kept[49]);
    }

    public function test_genre_list_is_capped_at_map_time(): void
    {
        $genres = [];
        for ($i = 0; $i < 30; $i++) {
            $genres[] = ['id' => $i, 'name' => "Genre {$i}"];
        }

        $parsed = $this->parse(['genres' => $genres]);
        $this->assertIsArray($parsed);
        /** @var array<int, string> $kept */
        $kept = $parsed['genres'];
        $this->assertCount(20, $kept);
        $this->assertSame('Genre 0', $kept[0]);
    }

    public function test_studios_list_is_windowed_and_first_wins(): void
    {
        $studios = [];
        for ($i = 0; $i < 25; $i++) {
            $studios[] = ['id' => $i, 'name' => "Studio {$i}"];
        }

        $parsed = $this->parse(['studios' => $studios]);
        $this->assertIsArray($parsed);
        // The selection law is unchanged: first entry is the studio.
        $this->assertSame('Studio 0', $parsed['studio']);
    }

    /**
     * -037's map-shaped studios arm: a key=>value map (not a 0-based list)
     * has no index 0, so the studio silently coalesces to null. Documented
     * once here so a future refactor cannot change it unnoticed.
     */
    public function test_map_shaped_studios_coalesce_to_null_studio(): void
    {
        $parsed = $this->parse(['studios' => ['a' => ['id' => 1, 'name' => 'Sunrise']]]);
        $this->assertIsArray($parsed);
        $this->assertNull($parsed['studio']);
    }

    public function test_map_shaped_pictures_yield_null_fanart_and_list_is_windowed(): void
    {
        // Map-shaped pictures: same coalescing law as studios.
        $mapShaped = $this->parse(['pictures' => ['a' => ['large' => 'https://cdn/x.jpg']]]);
        $this->assertIsArray($mapShaped);
        $this->assertNull($mapShaped['fanart_url']);

        // A real oversized list still yields the first entry's URL.
        $pictures = [];
        for ($i = 0; $i < 40; $i++) {
            $pictures[] = ['large' => "https://cdn/p{$i}.jpg"];
        }

        $parsed = $this->parse(['pictures' => $pictures]);
        $this->assertIsArray($parsed);
        $this->assertSame('https://cdn/p0.jpg', $parsed['fanart_url']);
    }

    // -------------------------------------------------------------------------
    // end-to-end: a fully hostile payload yields a json-safe map
    // -------------------------------------------------------------------------

    public function test_fully_hostile_payload_maps_to_json_safe_shape(): void
    {
        $parsed = $this->parse([
            'mean'                     => '1e999',
            'num_scoring_users'        => '99999999999999999999999',
            'num_episodes'             => -1,
            'average_episode_duration' => '1e999',
            'start_date'               => '1999x',
        ]);
        $this->assertIsArray($parsed);

        $mapped = $this->mapper->mapToMetadataReturn($parsed);
        // S-mal-025: the canonical aliases are gated by the same refusals as
        // their source keys — runtime/imdb_rating/imdb_votes drop with
        // runtime_ticks/rating/vote_count, and the fixture carries no
        // pictures or rating classification, so backdrop_url/official_rating
        // stay absent too.
        foreach (['rating', 'vote_count', 'episodes', 'year', 'runtime_ticks', 'runtime', 'imdb_rating', 'imdb_votes', 'backdrop_url', 'official_rating'] as $key) {
            $this->assertArrayNotHasKey($key, $mapped);
        }

        // The -012 failure mode was json_encode throwing on INF; the whole
        // point of the gates is that this line can never throw.
        $this->assertIsString(json_encode($mapped, JSON_THROW_ON_ERROR));
    }
}
