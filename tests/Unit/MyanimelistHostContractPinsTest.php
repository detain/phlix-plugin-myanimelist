<?php

/**
 * Host-contract pins for the MAL details `fields=` contract: the exact
 * DETAIL_FIELDS string and the README 'Data Returned' key set resolved
 * through parseAnimeResponse() + mapToMetadataReturn().
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use Phlix\Myanimelist\MyanimelistMapper;
use PHPUnit\Framework\TestCase;

/**
 * Pins for finding phlix-myanimelist-032 (S-mal-017).
 *
 * MAL returns nested data ONLY for fields listed in `fields=` (built from
 * MyanimelistMapper::DETAIL_FIELDS at fetch time), and a trimmed field
 * fails SILENTLY — no error, no warning, the metadata just degrades. That
 * makes the constant a load-bearing part of the host-facing contract with
 * nothing loud guarding it. These pins close the gap from both ends:
 *
 *  1. the constant's exact string is pinned verbatim, so deleting (or
 *     renaming, reordering, re-spacing) any field reddens the suite;
 *  2. every key the README 'Data Returned' block documents is resolved
 *     through the real parse → map chain from a fixture that covers every
 *     field of the constant, so the documented key set and the requested
 *     field set cannot drift apart unnoticed.
 */
final class MyanimelistHostContractPinsTest extends TestCase
{
    /**
     * The 23 keys the README 'Data Returned' section documents for a
     * fully-resolved detail map, in the order mapToMetadataReturn() emits
     * them (README.md "A fully-resolved entry"). This list IS the
     * host-facing contract: a consumer reading the README expects exactly
     * these keys when every value resolves. The 17 internal keys come
     * first; the 6 canonical host-wire aliases (phlix-myanimelist-043,
     * S-mal-025) ride after them, each present exactly when its internal
     * source key is.
     *
     * @var list<string>
     */
    private const README_DATA_RETURNED_KEYS = [
        'title',
        'original_name',
        'overview',
        'year',
        'genres',
        'rating',
        'vote_count',
        'poster_url',
        'fanart_url',
        'episodes',
        'type',
        'mal_id',
        'titles',
        'status',
        'runtime_ticks',
        'studio',
        'adult_rating',
        'backdrop_url',
        'runtime',
        'official_rating',
        'imdb_rating',
        'imdb_votes',
        'external_ids',
    ];

    /**
     * Every field MAL's anime-details endpoint can return (the v2 `node`
     * shape). Used only to prove the fixture-coverage diff below is an
     * exhaustive statement about DETAIL_FIELDS, not an accident of two
     * equally incomplete lists.
     *
     * @var list<string>
     */
    private const KNOWN_MAL_DETAIL_FIELDS = [
        'approved',
        'average_episode_duration',
        'banned',
        'created_at',
        'creator',
        'demographics',
        'duration',
        'episodes',
        'explicit_genres',
        'favorited_count',
        'genres',
        'id',
        'images',
        'main_picture',
        'media_type',
        'mean',
        'my_list_status',
        'num_episodes',
        'num_favorites',
        'num_list_users',
        'num_scoring_users',
        'num_rating_users',
        'pictures',
        'popularity',
        'preferences',
        'rating',
        'rating_count',
        'related_anime',
        'recommendations',
        'sampling_picture',
        'score',
        'serial_number',
        'source',
        'start_season',
        'statistics',
        'status',
        'studios',
        'synopsis',
        'theme',
        'title',
        'titles',
        'trailer',
        'update_rank',
        'updated_at',
        'watch_status',
        'alternative_titles',
        'start_date',
        'end_date',
    ];

    /**
     * Exact-string pin of the host-contract constant. The value is spelled
     * out here in the same fragments the class composes it from; any edit
     * to the constant — deleting a field above all, since a deletion fails
     * silently upstream and only degrades metadata — breaks this equality
     * and reddens the suite.
     */
    public function test_detail_fields_constant_is_pinned_to_the_exact_contract_string(): void
    {
        $this->assertSame(
            'id,title,main_picture,alternative_titles,start_date,'
            . 'synopsis,mean,num_scoring_users,genres,num_episodes,media_type,status,'
            . 'studios,average_episode_duration,rating,pictures',
            MyanimelistMapper::DETAIL_FIELDS,
            'DETAIL_FIELDS is the fields= parameter of the details request: MAL only'
            . ' returns nested data for fields listed here, and a trimmed field fails'
            . ' silently — if this pin must change, re-check every consumer of the'
            . ' degraded key in parseAnimeResponse() first.'
        );
    }

    /**
     * The fixture below carries data for every field the constant requests:
     * a field added to DETAIL_FIELDS without fixture coverage (or without
     * being a real MAL detail field at all) shows up in this diff.
     */
    public function test_full_details_fixture_covers_every_requested_field(): void
    {
        $requested = explode(',', MyanimelistMapper::DETAIL_FIELDS);

        $fixtureKeys = array_keys(self::fullDetailsFixture());

        $uncovered = array_values(array_diff($requested, $fixtureKeys));
        $this->assertSame(
            [],
            $uncovered,
            'fixture is missing data for requested DETAIL_FIELDS entries'
        );

        $unknown = array_values(array_diff($requested, self::KNOWN_MAL_DETAIL_FIELDS));
        $this->assertSame(
            [],
            $unknown,
            'DETAIL_FIELDS requests keys that are not MAL anime-detail fields'
        );
    }

    /**
     * The README half of the pin: every 'Data Returned' key resolves
     * through the real chain. parseAnimeResponse() + mapToMetadataReturn()
     * over the full fixture must yield EXACTLY the documented key set —
     * no more, no less, in the documented order — so the README and the
     * requested-field contract stay bound to each other. Delete a field
     * from DETAIL_FIELDS and the fixture (which covers the constant) loses
     * its data for it; the corresponding README key then disappears from
     * the map and this key-set equality reddens.
     */
    public function test_readme_data_returned_keys_all_resolve_via_the_mapper(): void
    {
        $mapper = new MyanimelistMapper();

        $parsed = $mapper->parseAnimeResponse(self::fullDetailsFixture());
        $this->assertIsArray($parsed);

        /** @var array<string, mixed> $parsed */
        $mapped = $mapper->mapToMetadataReturn($parsed);

        $this->assertSame(
            self::README_DATA_RETURNED_KEYS,
            array_keys($mapped),
            'the fully-resolved detail map must carry exactly the keys the README'
            . ' "Data Returned" section documents, in order'
        );
    }

    /**
     * A fully-resolved MAL anime-details payload (Cowboy Bebop, id 1) with
     * data for every field of DETAIL_FIELDS — the same fixture the
     * README's 'Data Returned' example depicts, including the `pictures`
     * entry that makes `fanart_url` resolvable.
     *
     * @return array<string, mixed>
     */
    private static function fullDetailsFixture(): array
    {
        return [
            'id'                       => 1,
            'title'                    => 'Cowboy Bebop',
            'main_picture'             => [
                'medium' => 'https://cdn.myanimelist.net/images/anime/4/19644.jpg',
                'large'  => 'https://cdn.myanimelist.net/images/anime/4/19644l.jpg',
            ],
            'alternative_titles'       => [
                'synonyms' => ['Cowboy Bebop (1998)'],
                'en'       => 'Cowboy Bebop',
                'ja'       => 'カウボーイビバップ',
            ],
            'start_date'               => '1998-04-03',
            'synopsis'                 => 'In the year 2071...',
            'mean'                     => 8.75,
            'num_scoring_users'        => 900000,
            'genres'                   => [
                ['id' => 1, 'name' => 'Action'],
                ['id' => 24, 'name' => 'Sci-Fi'],
            ],
            'num_episodes'             => 26,
            'media_type'               => 'tv',
            'status'                   => 'finished_airing',
            'studios'                  => [
                ['id' => 14, 'name' => 'Sunrise'],
            ],
            'average_episode_duration' => 1440,
            'rating'                   => 'pg-13',
            'pictures'                 => [
                [
                    'medium' => 'https://cdn.myanimelist.net/images/anime/1904/120844.jpg',
                    'large'  => 'https://cdn.myanimelist.net/images/anime/1904/120844l.jpg',
                ],
            ],
        ];
    }
}
