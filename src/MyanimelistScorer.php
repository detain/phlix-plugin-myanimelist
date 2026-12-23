<?php

/**
 * Search-candidate scoring collaborator for the MyAnimeList provider.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

use Psr\Log\LoggerInterface;

/**
 * Scoring collaborator for the MyAnimeList search flow. Owns the
 * candidate-title scorer, the page scorer, the single-response scorer
 * (the seam the provider's protected shim delegates to), and the
 * page-walk next-url host pin. Decomposed out of
 * MyanimelistMetadataProvider per phlix-myanimelist-049
 * (S-myanimelist-23); the provider keeps its public surface and the
 * reflection-pinned seams, delegating inward. Every method here is
 * public on this final class — the override surface lives on the
 * provider, not on this class.
 *
 * Internal ticket IDs cited in this file's prose (PG-###, MAL-##, item-5c3)
 * are indexed with one-line topics in `docs/tickets.md`.
 *
 * @internal Implementation detail of MyanimelistMetadataProvider; not part
 *           of the plugin's public surface.
 */
final class MyanimelistScorer
{
    /**
     * Maximum number of search results to request per page.
     *
     * MAL caps the `limit` query parameter at 100. The old value of 10 meant
     * every lookup was wire-truncated to the top-10 popularity page, so an
     * exact-title match ranked 11th or lower simply never reached the scorer
     * (phlix-myanimelist-012). Requesting the full window costs nothing
     * extra — it is still one slot on the 1/s limiter — and page turns
     * below {@see SEARCH_MAX_PAGES} cover the remainder.
     */
    private const SEARCH_LIMIT = 100;

    /**
     * How many search pages one lookup may follow via `paging.next`.
     *
     * Budget, not ambition: the answer to a well-formed query almost always
     * sits in the first 200 popularity-ranked rows, while MAL's own paging
     * is unbounded. The cap also bounds hostile payloads — a malicious or
     * looping `paging.next` chain stops after this many wire requests
     * (each one still consuming a 1/s limiter slot).
     */
    public const SEARCH_MAX_PAGES = 3;

    /**
     * Score reported for an exact (case-insensitive) title match through
     * the candidates seam ({@see MyanimelistMetadataProvider::findCandidatesByTitle()}).
     *
     * The scorer itself signals exactness with the -1 sentinel (it predates
     * the seam and must keep its `?int` contract); the seam surfaces real
     * integers, and 1000 sits strictly above every band (800/600 minus the
     * length delta), so exact rows always sort first.
     */
    private const EXACT_CANDIDATE_SCORE = 1000;

    /**
     * Minimum absolute score a non-exact candidate must reach for
     * {@see scoreSearchResults()} to return it.
     *
     * The scorer used to accept ANY positive score, and with the bands being
     * 800/600 minus |queryLen - titleLen|, "positive" only meant "shares a
     * substring with a title at most 600 characters away" — a short query
     * buried deep inside a rambling title won the lookup. The floor gives
     * the contains band real teeth (accepted only while the title stays
     * within 20 characters of the query length); the prefix band needs a
     * 220-character delta to ever dip below it, so realistic prefixes are
     * untouched. Exact (case-insensitive) matches bypass the floor entirely,
     * and legitimate short queries such as the two-character "CB" synonym
     * score in the 790s via the reverse-prefix band.
     */
    private const MIN_MATCH_SCORE = 580;

    /**
     * The only port a `paging.next` URL may name explicitly.
     *
     * The host pin alone is not an origin pin: `https://API_HOST:2083/` is a
     * different origin, and a follow there inherits the X-MAL-CLIENT-ID
     * header (phlix-myanimelist-019). 443 is the port the pinned `https`
     * scheme already implies, so any other explicit port is refused; an
     * absent or empty port spec keeps the scheme default and passes.
     */
    private const API_SECURE_PORT = 443;


    /**
     * Resolves the provider's current logger at call time; owned by the
     * provider and set by its setLogger().
     *
     * @var \Closure(): ?LoggerInterface
     */
    private \Closure $loggerProvider;

    /**
     * @param \Closure $loggerProvider Resolves the provider's current PSR-3
     *                                 logger at call time — fan-out closure
     *                                 owned by the provider.
     */
    public function __construct(\Closure $loggerProvider)
    {
        $this->loggerProvider = $loggerProvider;
    }

    /**
     * Resolves the provider's currently-wired logger, if any.
     */
    private function log(): ?LoggerInterface
    {
        return ($this->loggerProvider)();
    }

    /**
     * Extract the next-page URL a search response advertises, if trustworthy.
     *
     * `paging.next` is remote-controlled bytes, and every follow inherits the
     * `X-MAL-CLIENT-ID` header — so it is accepted only as an absolute https
     * URL on the pinned API host AND at the port that host's scheme implies
     * (an explicit port other than 443 is a different origin —
     * phlix-myanimelist-019), and only when the whole string is printable
     * ASCII (phlix-myanimelist-020: parse_url happily keeps raw CR/LF/tab
     * bytes inside an otherwise on-host URL, and the returned value is
     * forwarded verbatim into the request line — the same printable-ASCII law
     * the client_id guard enforces, PG-179). This mirrors the transport's
     * `allow_redirects = false` posture and the scheme allowlist of
     * phlix-myanimelist-022: a hostile or misconfigured payload can never
     * turn a page turn into a client-id leak to another origin.
     *
     * @param array<string, mixed> $response Decoded search JSON from MAL.
     *
     * @return string|null Absolute on-host on-port printable-ASCII next URL,
     *                      or null to stop paging.
     */
    public function nextPageUrl(array $response): ?string
    {
        $paging = $response['paging'] ?? null;
        if (!is_array($paging)) {
            return null;
        }

        $next = $paging['next'] ?? null;
        if (!is_string($next) || $next === '') {
            return null;
        }

        $parts = parse_url($next);
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== MyanimelistTransport::API_HOST
            // An explicit port other than the one https implies is a
            // different origin (phlix-myanimelist-019); isset() on a false
            // parse_url() result is false, so this stays warning-free.
            || (isset($parts['port']) && $parts['port'] !== self::API_SECURE_PORT)
            || preg_match('/^[\x21-\x7E]+\z/', $next) !== 1
        ) {
            $this->log()?->debug(
                'MAL paging.next refused (off-host, off-port, non-https or non-printable): ' . MyanimelistTransport::scrubForLog($next)
            );

            return null;
        }

        return $next;
    }

    /**
     * Score one search page: the exact winner (first one) and floor-clearing rows.
     *
     * @param array<string, mixed> $response Decoded search JSON from MAL.
     * @param string               $query    Original search query (user intent).
     *
     * @return array{
     *     exact: array{id: int, title: string, score: int}|null,
     *     rows: list<array{id: int, title: string, score: int}>
     * }
     */
    public function scoreSearchPage(array $response, string $query): array
    {
        $data = $response['data'] ?? null;
        if (!is_array($data) || $data === []) {
            return ['exact' => null, 'rows' => []];
        }

        $queryLower = mb_strtolower($query, 'UTF-8');
        $queryLen = mb_strlen($queryLower, 'UTF-8');

        $exact = null;
        $rows = [];

        foreach ($data as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $node = $entry['node'] ?? null;
            if (!is_array($node) || !isset($node['id'])) {
                continue;
            }

            // The shared canonical gate (phlix-myanimelist-001): the old
            // is_numeric + bare cast laundered '1.5' into 1, '1e3' into 1000
            // and 21.0 into 21, and let a >9-digit run saturate to
            // PHP_INT_MAX — each a row whose scored id names a DIFFERENT
            // anime than the one MAL advertised, which the details fetch on
            // the other side of the seam would then fetch.
            $id = MyanimelistMetadataProvider::canonicalMalId($node['id']);
            if ($id === null) {
                // No usable MAL id: junk, zero, negative or over-width nodes
                // can never be fetched for details — scoring them would let a
                // bogus row win and surface a wrong id to the caller.
                continue;
            }

            // Collect all titles for this candidate
            $titles = [];

            // Main title
            if (isset($node['title']) && is_string($node['title']) && $node['title'] !== '') {
                $titles[] = $node['title'];
            }

            // Alternative titles
            $altTitles = is_array($node['alternative_titles'] ?? null) ? $node['alternative_titles'] : [];
            if (isset($altTitles['en']) && is_string($altTitles['en']) && $altTitles['en'] !== '') {
                $titles[] = $altTitles['en'];
            }
            if (isset($altTitles['ja']) && is_string($altTitles['ja']) && $altTitles['ja'] !== '') {
                $titles[] = $altTitles['ja'];
            }
            if (isset($altTitles['synonyms']) && is_array($altTitles['synonyms'])) {
                foreach ($altTitles['synonyms'] as $synonym) {
                    if (is_string($synonym) && $synonym !== '') {
                        $titles[] = $synonym;
                    }
                }
            }

            // Score this candidate's titles
            $candidateScore = $this->scoreCandidateTitles($titles, $queryLower, $queryLen);

            // Advertised title for the seam (a malformed node may lack one —
            // the string-gated main title, never a mixed cast).
            $nodeTitle = isset($node['title']) && is_string($node['title']) ? $node['title'] : '';

            if ($candidateScore === -1) {
                // Exact match found — first one wins outright (legacy
                // short-circuit semantics), while the walk continues so the
                // candidates seam still sees this page's runner-up rows.
                $exact ??= [
                    'id' => $id,
                    'title' => $nodeTitle,
                    'score' => self::EXACT_CANDIDATE_SCORE,
                ];
                continue;
            }

            // Floor half (phlix-myanimelist-011): keep only a confident
            // score, not "any positive score" — see the boundary table on
            // {@see scoreSearchResults()}.
            if ($candidateScore >= self::MIN_MATCH_SCORE) {
                $rows[] = [
                    'id' => $id,
                    'title' => $nodeTitle,
                    'score' => $candidateScore,
                ];
            }
        }

        return ['exact' => $exact, 'rows' => $rows];
    }

    /**
     * Score each search result against all its titles and return the best match.
     *
     * MAL search returns results ranked by popularity, which may not correspond
     * to the user's intent when querying by a subtitle, short name, or
     * alternative title. This method evaluates every candidate across all of its
     * available titles (main, English, Japanese, synonyms) using the
     * exact/prefix/contains scoring algorithm:
     *
     * - Exact match (case-insensitive): return immediately (highest confidence)
     * - Prefix match (query starts title): score = 800 - |query_len - title_len|
     * - Contains match (query inside title): score = 600 - |query_len - title_len|
     *
     * Best-match floor (phlix-myanimelist-011) — the boundary table. Bands
     * subtract only the length delta from 800/600, so ANY positive score
     * used to win; the floor gates both doors and every band:
     *
     * | trimmed query < 2 bytes  | refused at the live door        |
     * |                          | (findIdByTitle()) — the         |
     * |                          | mirrored extractAnimeName()     |
     * |                          | guard; 'g' would otherwise      |
     * |                          | score 783 vs "Ghost in the      |
     * |                          | Shell" via the prefix band.     |
     * | exact title match        | immediate winner, floor-exempt. |
     * | prefix / reverse-prefix  | accepted at >= 580 (needs a     |
     * |                          | 220-char delta to fail — no     |
     * |                          | realistic title is that far).   |
     * | contains / rev-contains  | accepted at >= 580: title must  |
     * |                          | stay within 20 chars of the     |
     * |                          | query; deep junk ('gto' inside  |
     * |                          | a 28-char title, 600-25=575)    |
     * |                          | now returns null.               |
     * | best score < 580         | null — no confident match.      |
     *
     * The live door is {@see MyanimelistMetadataProvider::findIdByTitle()};
     * its MIN_QUERY_LENGTH_BYTES floor and this scorer's private
     * MIN_MATCH_SCORE are the two
     * halves of this floor; 2-char legitimate titles and synonyms (e.g. the
     * "CB" reverse-prefix at 790) sit far above both lines.
     *
     * The node walk lives on {@see scoreSearchPage()}; this method is the
     * single-response scorer (and the `?int` contract the unit tests pin).
     * The live search path reaches the same policy through
     * {@see searchRankedCandidates()}, which applies it across pages.
     *
     * Response shape: `{ "data": [ { "node": { "id", "title", "alternative_titles": {en, ja, synonyms} } }, ... ] }`.
     *
     * @internal Test seam (PG-177 family): the single-response scorer stays
     *           reachable for the boundary-table pins below; production reads
     *           the same policy through {@see scoreSearchPage()} inside the
     *           page walk. Public on this final class: the reflection-pinned
     *           seam is the provider's protected shim
     *           {@see MyanimelistMetadataProvider::scoreSearchResults()},
     *           which delegates here. The live path no longer calls this
     *           method directly — its callers are the pins.
     *
     * @param array<string, mixed> $response Decoded search JSON from MAL.
     * @param string              $query    Original search query (user intent).
     *
     * @return int|null Highest-scoring MAL ID, or null when no candidate matches.
     */
    public function scoreSearchResults(array $response, string $query): ?int
    {
        $page = $this->scoreSearchPage($response, $query);
        if ($page['exact'] !== null) {
            return $page['exact']['id'];
        }

        $rows = $page['rows'];
        usort($rows, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $rows === [] ? null : $rows[0]['id'];
    }

    /**
     * Score a single candidate's titles against the query.
     *
     * Matching is symmetric (PG-172): the query sitting inside/starting the
     * title and the title sitting inside/starting the query score on the
     * same 800-prefix / 600-contains bands, length-difference-penalized.
     *
     * @param array<int, string> $titles      All titles for this candidate.
     * @param string             $queryLower  Lowercased query string.
     * @param int                $queryLen    Length of the lowercased query.
     *
     * @return int -1 on exact match (signal to stop searching), >0 score
     *     for prefix/contains matches, 0 when no match.
     */
    public function scoreCandidateTitles(array $titles, string $queryLower, int $queryLen): int
    {
        $bestScore = 0;

        foreach ($titles as $title) {
            $titleLower = mb_strtolower($title, 'UTF-8');
            $titleLen = mb_strlen($titleLower, 'UTF-8');

            // Exact match (case-insensitive) — checked FIRST, before prefix
            if ($titleLower === $queryLower) {
                return -1;
            }

            // Prefix match: query starts the title
            if (str_starts_with($titleLower, $queryLower)) {
                $score = 800 - abs($queryLen - $titleLen);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }
            }

            // Contains match: query inside title
            if (str_contains($titleLower, $queryLower)) {
                $score = 600 - abs($queryLen - $titleLen);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }
            }

            // PG-172: symmetric bands. A registered title that is itself the
            // query's prefix or substring used to score zero, so the
            // sequel-shaped lookup ("One Piece TV" against candidate
            // "One Piece") silently lost the match. Mirroring the forward
            // bands at the same strengths fixes that. An EMPTY title is
            // never a reverse prefix of any query — without the guard, one
            // blank alternative-title entry would make its candidate score
            // 800 - |queryLen| against EVERY query.
            if ($titleLower !== '') {
                if (str_starts_with($queryLower, $titleLower)) {
                    $score = 800 - abs($queryLen - $titleLen);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                    }
                }

                if (str_contains($queryLower, $titleLower)) {
                    $score = 600 - abs($queryLen - $titleLen);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                    }
                }
            }
        }

        return $bestScore;
    }

    // -------------------------------------------------------------------------
    // Search page walk (public on this final class; the override seam
    // lives on the provider)
    // -------------------------------------------------------------------------

    /**
     * Walk the search pages and return every floor-clearing candidate.
     *
     * The wire contract (phlix-myanimelist-012): MAL ranks by popularity and
     * caps `limit` at {@see SEARCH_LIMIT}, so an exact-title match ranked 11th
     * or lower used to be truncated away before the scorer ever saw it, and
     * `paging.next` was ignored entirely. This walks page 1 through at most
     * {@see SEARCH_MAX_PAGES} pages (following server-advertised `paging.next`
     * links, host-pinned via {@see nextPageUrl()}) and merges every
     * floor-clearing row into one score-ranked list, best first; an exact
     * match short-circuits further paging because no band can outrank it.
     *
     * Page turns are still ordinary {@see MyanimelistMetadataProvider::httpGetJson()}
     * calls, so each
     * consumes exactly one slot of the 1/s limiter and each honors the
     * transport's failure semantics: a null page (error or no body) ends the
     * walk with whatever earlier pages produced.
     *
     * @param string $title Anime title to search for (already door-guarded).
     * @param \Closure $fetch Page-turn seam; the provider wires this to its
     *                        httpGetJson() override so driver subclasses stay
     *                        load-bearing.
     *
     * @return list<array{id: int, title: string, score: int}> Ranked best-first.
     */
    public function searchRankedCandidates(string $title, \Closure $fetch): array
    {
        $url = MyanimelistMetadataProvider::API_BASE . '/anime?q=' . rawurlencode($title)
            . '&limit=' . self::SEARCH_LIMIT . '&fields=id,title,alternative_titles';
        $visited = [$url => true];
        /** @var array<int, array{id: int, title: string, score: int}> $map */
        $map = [];

        for ($page = 1; $page <= self::SEARCH_MAX_PAGES; $page++) {
            $response = $fetch($url);
            if ($response === null) {
                break;
            }

            $scored = $this->scoreSearchPage($response, $title);
            $exact = $scored['exact'];
            $rows = $scored['rows'];
            foreach ($rows as $row) {
                $id = $row['id'];
                // First wire occurrence wins; a cross-page repeat is the same
                // advertisement of the same entry, and ties keep wire order
                // because usort is stable since PHP 8.0.
                $map[$id] ??= $row;
            }

            if ($exact !== null) {
                $map[$exact['id']] = $exact;
                // An exact match dominates every band — paging further could
                // only reorder rows beneath it, so stop on the wire.
                break;
            }

            $next = $this->nextPageUrl($response);
            if ($next === null || isset($visited[$next])) {
                // Absent, off-host, malformed, or looping: honest stop.
                break;
            }
            $visited[$next] = true;
            $url = $next;
        }

        $ranked = array_values($map);
        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $ranked;
    }
}
