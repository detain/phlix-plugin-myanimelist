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
 * Internal ticket IDs cited in this file's prose (PG-###, MAL-##, item-5c3)
 * are indexed with one-line topics in `docs/tickets.md`.
 *
 * ## Why an adapter (and not implement the interface on the provider directly)?
 *
 * The provider ({@see MyanimelistMetadataProvider}) fronts the MAL HTTP
 * session — the rate limiting, caching, and retry machinery behind it live
 * on its MyanimelistTransport collaborator (phlix-myanimelist-049
 * decomposition) — and carries a `lookup(string $filePath)` shaped for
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
     * Candidate count returned when the caller asks for the multi-candidate
     * seam with `$options['candidates'] === true` (phlix-myanimelist-012).
     */
    public const SEARCH_CANDIDATES_DEFAULT = 10;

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
     * Resolves the query to a MAL ID via the wrapped provider's search path,
     * then returns it as a single best-match result in the host's expected
     * shape. Every candidate MAL returns is scored against all of its titles
     * (exact > prefix > contains, incl. alternative titles); we return the
     * single best-scoring match, not MAL's top-ranked row. Callers wanting
     * the full ranked choice set (phlix-myanimelist-012) pass
     * `$options['candidates']` and receive every floor-clearing candidate,
     * best first, each carrying its `score`.
     *
     * COST, honestly: this is a TWO-HOP path — the ID search and the details
     * enrichment are two sequential rate-limited requests (finding -050), so
     * one title lookup costs up to 2 limiter slots and ~2 s of limiter
     * pacing per worker. Duplicate
     * concurrent lookups of the same URL coalesce through the transport's
     * single-flight map (phlix-myanimelist-005), but the two DISTINCT hops
     * of one search are deliberately split — each search costs 2 limiter
     * slots (~0.5 searches/s per worker) — a choice this plugin makes to
     * keep page payloads small, not MAL's API shape: the search endpoint
     * honors the same `fields=` vocabulary as details, so a single search
     * page could carry the detail fields and halve the limiter cost.
     * The search hop may itself turn up to the scorer's page budget
     * (phlix-myanimelist-012): `paging.next` walks issue one slot-priced
     * request per page, so the honest worst case is page-turns + 1 details
     * slots; exact and single-page answers keep the plain 2-slot cost.
     *
     * @param string               $query   Search query (e.g. anime title).
     * @param array<string, mixed> $options Search options (year/language) —
     *                                       unused by MAL but accepted for
     *                                       contract parity; `candidates`
     *                                       (true or int > 1) opts into the
     *                                       ranked multi-candidate seam (see
     *                                       {@see MyanimelistMetadataProvider::findCandidatesByTitle()},
     *                                       phlix-myanimelist-012).
     *
     * @return array<int, array{id: string, title?: string, score?: int, overview?: string, poster_path?: string}>
     *         Zero or one search result by default; ranked best-first with a
     *         `score` per row when `candidates` is set (head row enriched
     *         exactly like the default result). The `title` key is absent
     *         wherever no MAL-sourced title resolved — the details-blip stub
     *         row (resolved id, empty details) AND a details map that carries
     *         no usable title alike — never the query string and never any
     *         other placeholder (phlix-myanimelist-029/-011); the host fills
     *         the display title from its own metadata per the absent-vs-null
     *         shape law (phlix-myanimelist-006).
     */
    public function search(string $query, array $options = []): array
    {
        $candidateLimit = self::candidateLimit($options);
        if ($candidateLimit !== null) {
            return $this->searchCandidates($query, $candidateLimit);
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
            // We have a MAL ID but enrichment blipped (a transient upstream
            // 5xx counts as one, and there is no retry behind this call). The
            // row carries the id only — the host can still resolve it through
            // getDetails(). The user's query is NOT persisted as the title:
            // a search string is not metadata, and writing it here would
            // store the input blob as the display title on the host row
            // (phlix-myanimelist-029). Absent title is the shape law form
            // (phlix-myanimelist-006): the host fills the title from its own
            // metadata rather than a placeholder string.
            return [[
                'id' => (string) $malId,
            ]];
        }

        $result = [
            'id'    => (string) $malId,
        ];

        // Absent-not-null (phlix-myanimelist-011): the details map is the only
        // legitimate title source here. When MAL's record carries no usable
        // title, the key stays off the row — the query string is a search
        // input, not metadata, and writing it as `title` is exactly the
        // persistence the 029 law forbids. The host fills the display title
        // from its own metadata (phlix-myanimelist-006).
        $title = self::usableTitle($details['title'] ?? null);
        if ($title !== null) {
            $result['title'] = $title;
        }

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
     * Candidate window requested through `$options['candidates']`, if any.
     *
     * The seam is strictly opt-in: every value other than `true` or an int
     * > 1 keeps today's single-result contract, so existing host callers
     * never observe a shape change (phlix-myanimelist-012).
     *
     * @param array<string, mixed> $options Caller options.
     *
     * @return int|null Requested candidate count, or null for the default path.
     */
    private static function candidateLimit(array $options): ?int
    {
        $value = $options['candidates'] ?? null;

        if ($value === true) {
            return self::SEARCH_CANDIDATES_DEFAULT;
        }

        if (is_int($value) && $value > 1) {
            return $value;
        }

        return null;
    }

    /**
     * Ranked candidates in host row shape, head row enriched.
     *
     * SEAM STATUS (phlix-myanimelist-048, S-mal-025): this multi-candidate
     * seam has NO host consumer yet. The server's only plugin-search reader
     * (`PluginSourceConsultation`) consumes the top-1 shape, and the one
     * surface that could persist a chosen runner-up — manual match overrides
     * — cannot name `myanimelist` at all today (its provider column is a
     * fixed ENUM). The seam ships forward-looking for a host match-picker
     * UI, exactly like the AniDB precedent; it is opt-in per call, so the
     * absent consumer costs nothing. Server-side ENUM/consultation gaps are
     * tracked separately (S-mal-028) and are NOT this plugin's to close.
     *
     * The head pays the details hop exactly like the default path (same two
     * hops, no extra wire cost); runner-up rows carry MAL's own advertised
     * title plus the scorer's `score`, so a host UI can weigh the choice
     * instead of receiving a single silent winner.
     *
     * @param string $query Search query (e.g. anime title).
     * @param int    $limit Upper bound on returned rows.
     *
     * @return list<array{id: string, title?: string, score: int, overview?: string, poster_path?: string}>
     *         Head row first, best-scored runner-ups after it. `title` is
     *         absent on a head row whose MAL node and details map both fail to
     *         carry one (phlix-myanimelist-011).
     */
    private function searchCandidates(string $query, int $limit): array
    {
        $candidates = $this->provider->findCandidatesByTitle($query, $limit);
        if ($candidates === []) {
            return [];
        }

        $head = $candidates[0];
        $details = $this->provider->fetchAnimeMetadata($head['id']);

        // Same absent-not-null posture as the default row (phlix-myanimelist-011):
        // the title is MAL's advertised node title, else the details map's, and
        // the key stays off the row when neither resolves — the query string is
        // never a title fallback. Built in this order so the frozen head shape
        // (id, title, overview, poster_path, score) survives the omit arm.
        $result = ['id' => (string) $head['id']];

        $headTitle = self::usableTitle($head['title'] ?? null)
            ?? self::usableTitle($details['title'] ?? null);
        if ($headTitle !== null) {
            $result['title'] = $headTitle;
        }

        $overview = $details['overview'] ?? null;
        if (is_string($overview) && $overview !== '') {
            $result['overview'] = $overview;
        }

        $poster = $details['poster_url'] ?? null;
        if (is_string($poster) && $poster !== '') {
            $result['poster_path'] = $poster;
        }

        $result['score'] = $head['score'];

        $rows = [$result];
        foreach (array_slice($candidates, 1) as $candidate) {
            $rows[] = [
                'id'    => (string) $candidate['id'],
                'title' => $candidate['title'],
                'score' => $candidate['score'],
            ];
        }

        return $rows;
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
     * Return $value as a usable display title, or null when it does not resolve.
     *
     * The null answer is what makes the row OMIT the key: there is no fallback
     * string to hand back, because the only candidates for a fallback are the
     * user's query (never metadata — phlix-myanimelist-029) and '' (a present
     * key the host reads as "has title" — phlix-myanimelist-006/-011).
     */
    private static function usableTitle(mixed $value): ?string
    {
        return (is_string($value) && trim($value) !== '') ? $value : null;
    }
}
