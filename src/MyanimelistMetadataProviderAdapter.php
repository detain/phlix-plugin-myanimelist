<?php

/**
 * Adapter bridging the MyAnimeList provider to the host MetadataManager
 * source contract (the search / details / images triad).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

use Phlix\Media\Metadata\MetadataProviderInterface;

/**
 * Host-interface adapter that exposes {@see MyanimelistMetadataProvider} through the
 * server's {@see \Phlix\Media\Metadata\MetadataProviderInterface} contract so
 * the host {@see \Phlix\Media\Metadata\MetadataManager} can actually consume
 * MAL metadata.
 *
 * ## Why an adapter (and not implement the interface on the provider directly)?
 *
 * The provider ({@see MyanimelistMetadataProvider}) owns the MAL HTTP session
 * (rate limiting, caching) and a `lookup(string $filePath)` shaped for
 * filename-based matching. The host registry instead drives providers via a
 * `search()/getDetails()/getImages()` triad keyed by an *external id*. This
 * thin adapter bridges the two without entangling the HTTP logic with the host
 * contract.
 *
 * ## Reachability of `MetadataProviderInterface`
 *
 * `Phlix\Media\Metadata\MetadataProviderInterface` lives in the `phlix-server`
 * repo (PSR-4 `Phlix\` => `src/`), NOT in `phlix-shared`. At runtime that is fine:
 * Phlix is a resident-memory Workerman process, so the server's Composer
 * autoloader is already registered when `PluginLoader::enable()` `require_once`'s
 * the plugin's own `vendor/autoload.php`. Requiring the plugin autoloader ADDS
 * the `Phlix\Myanimelist\` prefix; it never unregisters the server's
 * `Phlix\` => `src/` mapping, so this interface resolves in production.
 *
 * For unit tests (where the server is absent) the test bootstrap defines a
 * minimal stub of the exact same FQCN — see `tests/bootstrap.php`.
 *
 * ## External-id convention
 *
 * The "external id" handed back from `search()` and consumed by
 * `getDetails()`/`getImages()` is the MAL anime ID rendered as a decimal
 * string (e.g. `"1"`). `getDetails()` parses it back to an int and fetches the
 * full anime record via the wrapped provider. Parsing goes through the
 * provider's canonical id domain (`MyanimelistMetadataProvider::canonicalMalId`):
 * non-digits, zero, and digit runs wider than `MAX_MAL_ID_DIGITS` all fail
 * closed to an empty result without ever reaching the HTTP transport.
 *
 * @package Phlix\Myanimelist
 * @since 0.2.0
 */
final class MyanimelistMetadataProviderAdapter implements MetadataProviderInterface
{
    /**
     * Canonical source name advertised to the host registry.
     */
    public const SOURCE_NAME = 'myanimelist';

    /**
     * The wrapped MAL provider that owns the HTTP session and lookup logic.
     */
    private MyanimelistMetadataProvider $provider;

    /**
     * @param MyanimelistMetadataProvider $provider Live, already-enabled provider.
     */
    public function __construct(MyanimelistMetadataProvider $provider)
    {
        $this->provider = $provider;
    }

    /**
     * Search MAL for anime matching a free-text query (e.g. a series title).
     *
     * Default shape (no `candidates` option): resolve the query to a MAL ID
     * via the wrapped provider's page-walked search path, then return it as a
     * single best-match result in the host's expected shape. Every candidate
     * MAL returns is scored against all of its titles (exact > prefix >
     * contains, incl. alternative titles); we return the single best-scoring
     * match, not MAL's top-ranked row.
     *
     * COST, honestly: the default is a TWO-HOP path — the ID search (which
     * may itself walk up to the provider's page budget) and the details
     * enrichment are sequential rate-limited requests (finding -050), so one
     * title lookup costs one limiter slot per search page plus one for the
     * details hop (worst case page-budget + 1 slots): the effective ceiling
     * is page-budget+1 × 1/s, not 1/s. Duplicate concurrent lookups of the
     * same URL coalesce through the provider's single-flight map
     * (phlix-myanimelist-005), but the DISTINCT hops of one search never
     * merge — that is MAL's API shape.
     *
     * CANDIDATES SEAM (phlix-myanimelist-012): when `$options['candidates']`
     * is `true` or a positive (digit-)int, the reply instead becomes the
     * ranked scored list — entries `{id, title, score}` best-first, capped
     * (true → provider maximum; int → that many, capped at the provider
     * maximum). This serves manual-match UIs that need a choice, not one
     * opaque argmax. The candidate path is ONE hop: it does not enrich via
     * the details endpoint (N candidates would cost N more rate-limited
     * hops), and the search payload already carries the titles it lists.
     * Other option keys (year/language) stay unused for contract parity.
     *
     * @param string               $query   Search query (e.g. anime title).
     * @param array<string, mixed> $options Search options; `candidates`
     *                                       selects the ranked list (see
     *                                       above), all others unused.
     *
     * @return array<int, array{id: string, title: string, overview?: string, poster_path?: string, score?: int}>
     *         Zero or one enriched result by default; a ranked scored list
     *         (possibly several entries) when `candidates` is set.
     */
    public function search(string $query, array $options = []): array
    {
        $candidateLimit = self::candidateLimit($options);
        if ($candidateLimit !== null) {
            $ranked = [];
            foreach ($this->provider->findCandidatesByTitle($query, $candidateLimit) as $candidate) {
                $ranked[] = [
                    'id' => (string) $candidate['id'],
                    'title' => $candidate['title'],
                    'score' => $candidate['score'],
                ];
            }

            return $ranked;
        }

        $malId = $this->provider->findIdByTitle($query);
        if ($malId === null) {
            return [];
        }

        if ($malId <= 0) {
            // Boundary pin: MAL ids are 1-based (the provider's scorer now
            // rejects junk nodes), and a stub result carrying id "0" would be
            // refused right back by parseMalId() on getDetails() — refuse it
            // here instead of returning a result the adapter itself cannot
            // resolve.
            return [];
        }

        $details = $this->provider->fetchAnimeMetadata($malId);
        if ($details === []) {
            // We have a MAL ID but could not enrich it; still return a usable stub
            // so the host can call getDetails() with the id.
            return [[
                'id'    => (string) $malId,
                'title' => $query,
            ]];
        }

        $result = [
            'id'    => (string) $malId,
            'title' => self::stringOr($details['title'] ?? null, $query),
        ];

        $overview = $details['overview'] ?? null;
        if (is_string($overview) && $overview !== '') {
            $result['overview'] = $overview;
        }

        $poster = $details['poster_url'] ?? null;
        if (is_string($poster) && $poster !== '') {
            $result['poster_path'] = $poster;
        }

        return [$result];
    }

    /**
     * Interpret the `candidates` search option as a candidate-list cap.
     *
     * `true` asks for the provider maximum; a positive int (or its decimal
     * string) asks for that many, clamped to the provider maximum; anything
     * else — absent, false, zero, negative, non-numeric — means "no
     * candidates", and the caller gets today's zero-or-one enriched shape.
     *
     * @param array<string, mixed> $options Raw caller options.
     *
     * @return int|null Candidate cap, or null for the default top-1 path.
     */
    private static function candidateLimit(array $options): ?int
    {
        $raw = $options['candidates'] ?? null;

        if ($raw === true) {
            return MyanimelistMetadataProvider::MAX_SEARCH_CANDIDATES;
        }

        $limit = is_int($raw) || (is_string($raw) && ctype_digit($raw))
            ? (int) $raw
            : 0;

        if ($limit <= 0) {
            return null;
        }

        return min($limit, MyanimelistMetadataProvider::MAX_SEARCH_CANDIDATES);
    }

    /**
     * Fetch the full MAL metadata record for an external id (the MAL anime ID).
     *
     * @param string               $externalId MAL anime ID as a decimal string.
     * @param array<string, mixed> $options    Additional options (language); unused.
     *
     * @return array<string, mixed> Detailed metadata, or `[]` when not found.
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        $malId = self::parseMalId($externalId);
        if ($malId === null) {
            return [];
        }

        return $this->provider->fetchAnimeMetadata($malId);
    }

    /**
     * Fetch image URLs for an external id (the MAL anime ID), grouped by image type.
     *
     * MAL provides a poster (`main_picture`) and additional pictures. The first
     * additional picture is returned as fanart; all are surfaced under their
     * respective groups.
     *
     * @param string $externalId MAL anime ID as a decimal string.
     *
     * @return array<string, array<int, array{url: string, width?: int, height?: int}>>
     *         Images keyed by type (`poster`, `fanart`).
     */
    public function getImages(string $externalId): array
    {
        $malId = self::parseMalId($externalId);
        if ($malId === null) {
            return [];
        }

        $details = $this->provider->fetchAnimeMetadata($malId);
        $poster = $details['poster_url'] ?? null;
        $fanart = $details['fanart_url'] ?? null;

        $result = [];
        if (is_string($poster) && $poster !== '') {
            $result['poster'] = [['url' => $poster]];
        }
        if (is_string($fanart) && $fanart !== '') {
            $result['fanart'] = [['url' => $fanart]];
        }

        return $result;
    }

    /**
     * Provider-name aliases this implementation answers to.
     *
     * @return array<string> Always `['myanimelist']`.
     */
    public function getProviders(): array
    {
        return [self::SOURCE_NAME];
    }

    /**
     * Canonical source name of this provider.
     *
     * @return string Always `'myanimelist'`.
     */
    public function getSourceName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * Parse a decimal MAL anime ID string into a positive int, or null when invalid.
     *
     * Delegates to the provider's canonical id domain — the single numeric
     * source of truth (phlix-myanimelist-017/-018). Beyond the digit-only
     * rules this caps the width at MAX_MAL_ID_DIGITS, so a 30-digit run that
     * would saturate the int cast fails closed here, before the URL builder
     * can spend a rate-limited request on `/anime/9223372036854775807`.
     */
    private static function parseMalId(string $externalId): ?int
    {
        return MyanimelistMetadataProvider::canonicalMalId(trim($externalId));
    }

    /**
     * Return $value as a non-empty string, otherwise the fallback.
     */
    private static function stringOr(mixed $value, string $fallback): string
    {
        return (is_string($value) && trim($value) !== '') ? $value : $fallback;
    }
}
