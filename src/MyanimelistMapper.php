<?php

/**
 * Response-mapping collaborator for the MyAnimeList provider.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

/**
 * Mapping collaborator for the MyAnimeList provider: translates the
 * upstream API's response shapes into the plugin's internal metadata
 * keys. Decomposed out of MyanimelistMetadataProvider per
 * phlix-myanimelist-049 (S-myanimelist-23); the provider keeps its
 * public surface and the reflection-pinned seams, delegating inward.
 *
 * Internal ticket IDs cited in this file's prose (PG-###, MAL-##, item-5c3)
 * are indexed with one-line topics in `docs/tickets.md`.
 *
 * @internal Implementation detail of MyanimelistMetadataProvider; not part
 *           of the plugin's public surface.
 */
final class MyanimelistMapper
{
    /**
     * Fields requested from the MAL anime-details endpoint.
     *
     * MAL returns nested data ONLY for fields listed here: trim
     * `alternative_titles`/`genres`/`studios`/`pictures` from the list and
     * the failure is silent, not loud — titles lose their English/Japanese/
     * synonym variants (scoring degrades to main-title matching only),
     * genres and studio come back empty, the `fanart_url` key disappears
     * from the detail map (absent, never present-null), and the
     * `adult_rating` gate input disappears. No error is raised anywhere;
     * metadata just quietly degrades. Keep every consumed field listed.
     */
    public const DETAIL_FIELDS = 'id,title,main_picture,alternative_titles,start_date,'
        . 'synopsis,mean,num_scoring_users,genres,num_episodes,media_type,status,'
        . 'studios,average_episode_duration,rating,pictures';

    /**
     * Number of ticks per second (host convention: 1s = 10,000,000 100ns ticks).
     */
    private const TICKS_PER_SECOND = 10_000_000;

    /**
     * Seconds per minute — the unit of the canonical host `runtime` slot
     * (phlix-myanimelist-043, S-mal-025).
     */
    private const SECONDS_PER_MINUTE = 60;

    // -------------------------------------------------------------------------
    // Hostile-input bounds (phlix-myanimelist-012/-021, S-mal-010)
    // -------------------------------------------------------------------------

    /**
     * Cap on synonyms carried out of parseAnimeResponse(). The transport
     * caps raw bytes (8 MiB), but that bounds the document, not the mapped
     * shape: every surviving synonym is materialized here and then scored
     * title-by-title downstream, so the fan-out must be cut at map time.
     * 50 is far above any legitimate MAL entry (single digits are the norm)
     * and far below what an 8 MiB document can smuggle.
     */
    private const MAX_SYNONYMS = 50;

    /** Cap on genre names carried out of parseAnimeResponse() (MAL ships <15 in practice). */
    private const MAX_GENRES = 20;

    /**
     * Consideration window on the `pictures` list (fanart is taken from the
     * first entry only — see {@see extractFanartUrl()} — so this bounds the
     * slice any future pass may walk, not the selection law itself).
     */
    private const MAX_PICTURES = 20;

    /** Consideration window on the `studios` list (the first entry is the studio). */
    private const MAX_STUDIOS = 10;

    /**
     * Plausible start-year window. 1900 sits under the first animated works
     * MAL ever lists (1907); 2099 is a generous ceiling for announced
     * titles. Anything outside is corrupt or hostile payload, not a year —
     * '0000' and '1999x' are the canonical refusals this window enforces
     * together with the YYYY / YYYY- prefix shape law.
     */
    private const YEAR_MIN = 1900;
    private const YEAR_MAX = 2099;

    /** MAL's `mean` user score lives on the 0–10 scale; outside it is junk. */
    private const RATING_MIN = 0.0;
    private const RATING_MAX = 10.0;

    /**
     * Upper bounds for the integer detail fields, chosen far above any real
     * MAL value (most-scored titles sit in the low millions; longest
     * running shows in the thousands of episodes; no episode averages over
     * a day) so saturation strings and negative junk are refused at the
     * gate instead of riding to the host wire (phlix-myanimelist-012).
     */
    private const MAX_VOTE_COUNT = 100_000_000;
    private const MAX_EPISODES = 100_000;
    private const MAX_EPISODE_LENGTH_SEC = 86_400;


    /**
     * Re-shape adapter image groups into the host-facing list contract.
     *
     * The scheme allowlist (phlix-myanimelist-022) binds upstream at
     * parseAnimeResponse(); this loop only drops blank urls and carries
     * int-typed width/height through when an entry provides them.
     *
     * @param array<array-key, array<array-key, array<string, mixed>>> $groups Adapter-shaped groups.
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>>
     */
    public function normalizeImageGroups(array $groups): array
    {
        $images = [];
        foreach ($groups as $group => $entries) {
            $list = [];
            foreach ($entries as $entry) {
                $url = $entry['url'] ?? '';
                if (!is_string($url) || $url === '') {
                    continue;
                }
                /** @var array{url: non-empty-string, width?: int, height?: int} $image */
                $image = ['url' => $url];
                if (isset($entry['width']) && is_int($entry['width'])) {
                    $image['width'] = $entry['width'];
                }
                if (isset($entry['height']) && is_int($entry['height'])) {
                    $image['height'] = $entry['height'];
                }
                $list[] = $image;
            }
            if ($list !== []) {
                $images[(string) $group] = $list;
            }
        }

        return $images;
    }

    /**
     * Parse a MAL anime-details response into a flat structured array.
     *
     * Pulls each field out of the raw JSON with null-safe fallbacks so
     * mapToMetadataReturn() can rely on a stable internal key set.
     *
     * @param array<string, mixed> $raw Decoded anime-details JSON.
     *
     * @return array<string, mixed>|null Parsed fields or null when there is
     *     no usable ID.
     */
    public function parseAnimeResponse(array $raw): ?array
    {
        // The docblock contract, enforced through the canonical id domain:
        // no usable ID -> null. MAL ids are 1-based naturals bounded by
        // MAX_MAL_ID_DIGITS, so '1.5' and '1e3' are refused outright rather
        // than laundered into 1/1000, and an oversized digit run cannot
        // sneak past as a saturating cast (phlix-myanimelist-017/-018).
        $malId = MyanimelistMetadataProvider::canonicalMalId($raw['id'] ?? null);
        if ($malId === null) {
            return null;
        }

        $altTitles = is_array($raw['alternative_titles'] ?? null) ? $raw['alternative_titles'] : [];

        $synonyms = [];
        if (isset($altTitles['synonyms']) && is_array($altTitles['synonyms'])) {
            foreach ($altTitles['synonyms'] as $synonym) {
                if (is_string($synonym) && $synonym !== '') {
                    $synonyms[] = $synonym;
                    // Map-time fan-out cap (phlix-myanimelist-021): the raw
                    // byte cap bounds the document, not this list — an 8 MiB
                    // payload can carry hundreds of thousands of synonyms
                    // that every downstream title pass would then score.
                    if (count($synonyms) >= self::MAX_SYNONYMS) {
                        break;
                    }
                }
            }
        }

        $enTitle = isset($altTitles['en']) && is_string($altTitles['en']) && $altTitles['en'] !== ''
            ? $altTitles['en']
            : null;
        $jaTitle = isset($altTitles['ja']) && is_string($altTitles['ja']) && $altTitles['ja'] !== ''
            ? $altTitles['ja']
            : null;

        $mainPicture = is_array($raw['main_picture'] ?? null) ? $raw['main_picture'] : [];
        // Scheme allowlist (phlix-myanimelist-022): only a non-empty `https://`
        // URL survives — MAL's CDN is https-only, so anything else (`http:`,
        // `data:`, `javascript:`, a bare relative path) is hostile or corrupt
        // payload and is dropped here rather than forwarded to hosts. The
        // empty-string law rides inside httpsUrl(): '' must fall through to
        // the `??` fallbacks, never paint "poster exists but is blank".
        $pictureLarge = $this->httpsUrl($mainPicture['large'] ?? null);
        $pictureMedium = $this->httpsUrl($mainPicture['medium'] ?? null);

        $genres = [];
        if (isset($raw['genres']) && is_array($raw['genres'])) {
            foreach ($raw['genres'] as $genre) {
                if (
                    is_array($genre) && isset($genre['name']) && is_string($genre['name'])
                    && $genre['name'] !== ''
                ) {
                    $genres[] = $genre['name'];
                    // Map-time fan-out cap (phlix-myanimelist-021).
                    if (count($genres) >= self::MAX_GENRES) {
                        break;
                    }
                }
            }
        }

        $studio = null;
        if (isset($raw['studios']) && is_array($raw['studios']) && $raw['studios'] !== []) {
            // Consideration window only (phlix-myanimelist-021): the first
            // entry is still the studio; the cap bounds how much of a
            // hostile list the slice materializes for any future walk.
            $studios = array_slice($raw['studios'], 0, self::MAX_STUDIOS);
            $firstStudio = $studios[0] ?? null;
            if (is_array($firstStudio) && isset($firstStudio['name']) && is_string($firstStudio['name'])) {
                $studio = $firstStudio['name'];
            }
        }

        // MAL's adult `rating` classification (g, pg-13, r-17, rx) — requested
        // via DETAIL_FIELDS and surfaced for host-side gating. Distinct from
        // the mean user score, which the internal 'rating' key already holds.
        $adultRating = isset($raw['rating']) && is_string($raw['rating']) && $raw['rating'] !== ''
            ? $raw['rating']
            : null;

        // Parse year from start_date "YYYY-MM-DD" or "YYYY" — anchored to a
        // plausible window with a real shape law (phlix-myanimelist-012).
        $year = $this->parseYear($raw['start_date'] ?? null);

        $title = isset($raw['title']) && is_string($raw['title']) ? $raw['title'] : '';

        return [
            // Canonicalised by the gate at the top of this method.
            'id'             => $malId,
            'title'          => $title,
            'en_title'       => $enTitle,
            'ja_title'       => $jaTitle,
            'synonyms'       => $synonyms,
            'synopsis'       => isset($raw['synopsis']) && is_string($raw['synopsis']) && $raw['synopsis'] !== ''
                ? $raw['synopsis']
                : null,
            'year'           => $year,
            'genres'         => $genres,
            // Bounded coercions (phlix-myanimelist-012): is_numeric + a bare
            // cast admitted '1e999' → INF, negatives and PHP_INT_MAX
            // saturation; every field now passes the shared is_finite +
            // range gate before it can ride onto the host wire.
            'rating'         => $this->boundedFloat($raw['mean'] ?? null, self::RATING_MIN, self::RATING_MAX),
            'vote_count'     => $this->boundedInt($raw['num_scoring_users'] ?? null, 0, self::MAX_VOTE_COUNT),
            'poster_url'     => $pictureLarge ?? $pictureMedium,
            'fanart_url'     => $this->extractFanartUrl($raw),
            'episodes'       => $this->boundedInt($raw['num_episodes'] ?? null, 0, self::MAX_EPISODES),
            'media_type'     => isset($raw['media_type']) && is_string($raw['media_type'])
                ? $raw['media_type']
                : null,
            'status'         => isset($raw['status']) && is_string($raw['status']) ? $raw['status'] : null,
            'studio'         => $studio,
            'adult_rating'   => $adultRating,
            'episode_length' => $this->boundedInt(
                $raw['average_episode_duration'] ?? null,
                0,
                self::MAX_EPISODE_LENGTH_SEC
            ),
        ];
    }

    /**
     * Derive a fanart/backdrop URL from a MAL anime's additional `pictures`.
     *
     * MAL's `main_picture` is the poster; the `pictures` array carries extra
     * artwork. We take the first entry (preferring its large size) as fanart,
     * and only when it passes the https scheme allowlist (httpsUrl()).
     *
     * @param array<string, mixed> $raw Decoded anime-details JSON.
     *
     * @return string|null First additional picture URL, or null when absent.
     */
    public function extractFanartUrl(array $raw): ?string
    {
        if (!isset($raw['pictures']) || !is_array($raw['pictures']) || $raw['pictures'] === []) {
            return null;
        }

        // Consideration window only (phlix-myanimelist-021): the first entry
        // is still the fanart; the cap bounds how much of a hostile list is
        // materialized for any future walk.
        $pictures = array_slice($raw['pictures'], 0, self::MAX_PICTURES);
        $first = $pictures[0] ?? null;
        if (!is_array($first)) {
            return null;
        }

        $large = $this->httpsUrl($first['large'] ?? null);
        if ($large !== null) {
            return $large;
        }

        $medium = $this->httpsUrl($first['medium'] ?? null);
        if ($medium !== null) {
            return $medium;
        }

        return null;
    }

    /**
     * Enforce the mapper's image-URL scheme allowlist.
     *
     * Defense-in-depth for phlix-myanimelist-022: MAL's CDN serves artwork
     * over https only, so a picture field carrying any other scheme
     * (`http:`, `data:`, `javascript:`, a scheme-relative or bare relative
     * path) indicates a hostile or corrupted payload. Such values are
     * dropped here, at the single boundary where upstream artwork enters the
     * internal metadata shape, instead of reaching hosts that render them.
     * The prefix test is strict-lowercase on purpose: `HTTPS://` is not a
     * value MAL ever emits, and fail-closed is the safe reading.
     *
     * @param mixed $value Raw picture-field value from decoded MAL JSON.
     *
     * @return string|null The URL when it is a non-empty `https://` URL, else null.
     */
    public function httpsUrl(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        if (!str_starts_with($value, 'https://')) {
            return null;
        }

        return $value;
    }

    /**
     * Bounded float coercion for upstream numeric fields.
     *
     * The mapper's law, shared with `recordRetryAfterFromResponse()`'s
     * `is_finite()` guard (phlix-myanimelist-012; the precedent lives at
     * MyanimelistTransport.php:1356-1358): `is_numeric` alone admits
     * `'1e999'`, which casts to INF and survives every downstream
     * null/''/[] filter until `json_encode` throws on the host wire — and
     * the poisoned answer is cached as a success before that. So a value
     * only converts when it is numeric, its float cast is finite, and it
     * lands inside the named range; anything else is null (absent, never
     * present-null, per the S-myanimelist-06 map contract).
     *
     * @param mixed $value Raw field value from decoded MAL JSON.
     * @param float $min   Lower bound of the plausible range (inclusive).
     * @param float $max   Upper bound of the plausible range (inclusive).
     *
     * @return float|null The coerced value, or null when out of range/junk.
     */
    public function boundedFloat(mixed $value, float $min, float $max): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }

        $candidate = (float) $value;
        if (!is_finite($candidate)) {
            return null;
        }

        if ($candidate < $min || $candidate > $max) {
            return null;
        }

        return $candidate;
    }

    /**
     * Bounded int coercion for upstream numeric fields.
     *
     * The int twin of {@see boundedFloat()} (phlix-myanimelist-012): a
     * numeric string beyond the int range saturates to PHP_INT_MAX under an
     * `(int)` cast, and negatives sail through untouched. Going through the
     * float domain rejects both in one move — saturation is caught by the
     * range bound (every cap here is far below PHP_INT_MAX), and
     * `is_finite()` catches an INF arm before any int cast sees it.
     *
     * @param mixed $value Raw field value from decoded MAL JSON.
     * @param int   $min   Lower bound of the plausible range (inclusive).
     * @param int   $max   Upper bound of the plausible range (inclusive).
     *
     * @return int|null The coerced value, or null when out of range/junk.
     */
    public function boundedInt(mixed $value, int $min, int $max): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        $asFloat = (float) $value;
        if (!is_finite($asFloat)) {
            return null;
        }

        if ($asFloat < (float) $min || $asFloat > (float) $max) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Parse a MAL `start_date` into a plausible calendar year.
     *
     * The former law accepted any string whose first four bytes were digits
     * ("1999x" → 1999, "0000" → 0): a prefix test with no shape and no
     * window. The anchor (phlix-myanimelist-012) is threefold — the value
     * must read as `YYYY` or `YYYY-` (a full date is NOT demanded, MAL
     * legitimately emits bare years), the digits must form a year inside
     * YEAR_MIN..YEAR_MAX, and anything else yields null.
     *
     * @param mixed $startDate Raw `start_date` value from decoded MAL JSON.
     *
     * @return int|null The year, or null when absent/hostile.
     */
    public function parseYear(mixed $startDate): ?int
    {
        if (!is_string($startDate) || strlen($startDate) < 4) {
            return null;
        }

        // Shape: exactly four digits, then end-of-string or '-'. A fourth
        // byte of 'x', '5' or '/' fails the anchor outright.
        if (preg_match('/^(\d{4})(?:-|$)/', $startDate, $m) !== 1) {
            return null;
        }

        $year = (int) $m[1];
        if ($year < self::YEAR_MIN || $year > self::YEAR_MAX) {
            return null;
        }

        return $year;
    }

    // -------------------------------------------------------------------------
    // Filename parsing (public on this final class; the override seam
    // lives on the provider)
    // -------------------------------------------------------------------------

    /**
     * Extract a likely anime title from a file path.
     *
     * Uses heuristics: strips S##E## patterns, group tags, file extensions,
     * resolution suffixes, etc.
     *
     * @deprecated since v0.3.0 — exercised only by the legacy
     *     {@see MyanimelistMetadataProvider::lookup()} path the host no
     *     longer calls (PG-057); removal is
     *     planned for v0.4.0 together with it.
     *
     * @param string $filePath Absolute path to media file.
     *
     * @return string|null Extracted title or null if no clear match.
     */
    public function extractAnimeName(string $filePath): ?string
    {
        // pathinfo() with PATHINFO_FILENAME returns string|false at runtime
        // (never null); the analyzer's stubs model a wider union, so narrow
        // with is_string() instead of asserting the shape through a @var tag.
        // A non-string lands on '' — exactly what the old `?: ''` produced.
        $filenameComponent = pathinfo($filePath, PATHINFO_FILENAME);
        $filename = is_string($filenameComponent) ? $filenameComponent : '';

        // Every strip coerces its result to string: preg_replace() returns
        // null only on a PCRE runtime error, and (string) null === '' —
        // byte-identical to the per-step `?? ''` hedges these lines carried
        // (PG-058). Subjects are therefore string by construction.
        // Strip common release group patterns: [GroupName], (TX), (...)
        $clean = (string) preg_replace('/\[[^\]]+\]/', '', $filename);
        $clean = (string) preg_replace('/\(TX\)/', '', $clean);
        $clean = (string) preg_replace('/\([^\)]+\)/', '', $clean);

        // Strip episode patterns: S01E02, 01x02, Episode 01, Episode.01
        // (standalone episode strip happens AFTER resolution/codec/source strip below).
        // PG-172: the previous per-letter-optional construction
        // ([Ee]p?[i]?[t]?[.]?) could never cross the 'sode' remainder or a
        // space separator, so the very "Episode 01" form this comment
        // promises survived polluted ("Show Episode 01" → "Show Episode"
        // after the later trailing-number shave). Word-form alternatives
        // under a separator class — with 'e'/'ep' still covering the short
        // 'E13'/'EP04' corpus shapes — make the claimed behavior real.
        $clean = (string) preg_replace('/[Ss]\d{1,2}[Ee]\d{1,4}/', '', $clean);
        $clean = (string) preg_replace('/\d{1,2}[Xx]\d{1,4}/', '', $clean);
        $clean = (string) preg_replace('/(?:^|[.\-_ ])(?:episode|ep|e)[ ._-]*\d{1,4}\b/i', '', $clean);

        // Strip common suffixes: 720p, 1080p, BluRay, HDTV, etc.
        // MUST run before standalone-episode strip so episode numbers become genuinely trailing
        $clean = (string) preg_replace(
            '/(720p|1080p|2160p|480p|BluRay|BRRip|HDRip|HDTV|DVDRip|x264|x265|HEVC|AAC|AC3)/i',
            '',
            $clean
        );

        // Collapse any consecutive dots left behind by resolution/codec stripping
        // (e.g. ".720p.BluRay.x264" → "..." then → ".")
        $clean = (string) preg_replace('/\.{2,}/', '.', $clean);

        // Strip year patterns: (2016), trailing 2001/2023
        $clean = (string) preg_replace('/\(\d{4}\)/', '', $clean);
        $clean = (string) preg_replace('/\s+\d{4}$/', '', $clean);

        // Strip resolution and codec patterns (e.g. 1920x1080)
        $clean = (string) preg_replace('/\d{3,4}[xX]\d{3,4}/', '', $clean);

        // Strip leading/trailing dashes, dots, underscores, spaces
        // Must happen BEFORE standalone-episode strip so trailing separators don't block episode detection
        $clean = trim($clean, '.-_ ');

        // Strip standalone episode numbers: leading separator before 1-4 digits at end
        // Now genuinely trailing after resolution/codec/source has been stripped
        $clean = (string) preg_replace('/[.\- ][0-9]{1,4}$/', '', $clean);

        // Re-trim: the strips above (episode number most visibly) detach text
        // from the right end and can leave a dangling separator —
        // 'My Hero Academia - 05' becomes 'My Hero Academia -' here, which the
        // pre-episode trim (running BEFORE these strips) could not have caught.
        // Without this, the dangling ' -' rides into the MAL query verbatim.
        $clean = trim($clean, '.-_ ');

        // Replace remaining dots with spaces (common in anime filenames)
        $clean = str_replace('.', ' ', $clean);

        // If result is too short or looks like garbage, skip
        if (strlen($clean) < 2) {
            return null;
        }

        return $clean;
    }

    // -------------------------------------------------------------------------
    // Response mapping (public on this final class; the override seam
    // lives on the provider)
    // -------------------------------------------------------------------------

    /**
     * Map a parsed MAL anime array to the detail-payload return contract.
     *
     * Shared {@see \Phlix\Shared\Metadata\MetadataSourceInterface} getDetails() law:
     * the returned map carries ONLY resolved keys — "never a partially
     * `null`-filled map (absent keys signal 'this source has no value')".
     * Present-null/false-empty entries would make host `array_key_exists`
     * consumers see data that does not exist (finding phlix-myanimelist-006).
     *
     * Key ORDER and the values of resolved keys are unchanged from the former
     * 17-fixed-key shape: the filter below drops a key exactly when its value
     * would have been null, '' or [], so every present key is byte-identical.
     *
     * Since phlix-myanimelist-043 (S-mal-025) the map additionally carries
     * canonical host-wire ALIASES appended after the 17 internal keys —
     * `backdrop_url`, `runtime` (minutes), `official_rating`, `imdb_rating`,
     * `imdb_votes`, `external_ids['mal_id']` — the names
     * `phlix-server src/Media/Metadata/Resolution/FieldMappers.php::fromGeneric()`
     * actually reads. The internal keys are untouched (write-compat for every
     * existing consumer); each alias is emitted from the same resolved value
     * as its source key, so the absent-never-present-null law applies to it
     * identically: no source, no alias key.
     *
     * @param array<string, mixed> $anime Parsed from parseAnimeResponse().
     *     Every key read below is set by that boundary (PG-058), so values
     *     are trusted as-is — no post-condition coalescing.
     *
     * @return array<string, mixed> Mapped metadata; unresolved fields absent.
     *     `mal_id` is always present (parseAnimeResponse gates it positive),
     *     and with it its canonical `external_ids['mal_id']` alias.
     */
    public function mapToMetadataReturn(array $anime): array
    {
        /** @var string $title */
        $title = $anime['title'];
        /** @var string|null $enTitle */
        $enTitle = $anime['en_title'];
        /** @var string|null $jaTitle */
        $jaTitle = $anime['ja_title'];
        /** @var array<int, string> $synonyms */
        $synonyms = $anime['synonyms'];

        // Build the title list: primary, English, Japanese, synonyms (de-duplicated)
        $allTitles = array_filter(array_merge(
            [$title],
            $enTitle !== null ? [$enTitle] : [],
            $jaTitle !== null ? [$jaTitle] : [],
            $synonyms
        ));

        /** @var array<string, mixed> $mapped */
        $mapped = [
            'title'         => $title,
            'original_name' => $jaTitle ?? ($title !== '' ? $title : null),
            'overview'      => $anime['synopsis'],
            'year'          => $anime['year'],
            'genres'        => $anime['genres'],
            'rating'        => $anime['rating'],
            'vote_count'    => $anime['vote_count'],
            'poster_url'    => $anime['poster_url'],
            'fanart_url'    => $anime['fanart_url'],
            'episodes'      => is_int($anime['episodes']) && $anime['episodes'] > 0 ? $anime['episodes'] : null,
            'type'          => $this->mapType($anime['media_type']),
            'mal_id'        => $anime['id'],
            'titles'        => array_values(array_unique($allTitles)),
            'status'        => $this->mapStatus($anime['status']),
            'runtime_ticks' => $this->mapRuntimeTicks($anime['episode_length']),
            'studio'        => $anime['studio'],
            'adult_rating'  => $anime['adult_rating'],
            // Canonical host-wire aliases (phlix-myanimelist-043, S-mal-025):
            // the names FieldMappers::fromGeneric() reads, appended AFTER the
            // 17 internal keys, which keep their exact order and values.
            // Each alias mirrors a resolved source key; the shared filter
            // below drops it whenever the source is unresolved, so the
            // absent-never-present-null law holds for the aliases too.
            'backdrop_url'  => $anime['fanart_url'],
            // `runtime` is int MINUTES on the host wire (FieldMappers:264),
            // not the plugin's tick unit; a sub-minute duration would round
            // to a present 0, which reads as "zero runtime" rather than
            // unknown, so it stays absent like every other unresolved value.
            'runtime'       => is_int($anime['episode_length']) && $anime['episode_length'] >= self::SECONDS_PER_MINUTE
                ? intdiv($anime['episode_length'], self::SECONDS_PER_MINUTE)
                : null,
            'official_rating' => $anime['adult_rating'],
            // imdb_rating/imdb_votes are the host's generic numeric score
            // slots (FieldMappers:266-267); MAL's mean/vote-count ride them
            // so the numbers land on the item instead of being write-only.
            'imdb_rating'   => $anime['rating'],
            'imdb_votes'    => $anime['vote_count'],
            // external_ids must be a string map for the host's
            // FieldMappers::stringMap() — hence the (string) cast on the
            // canonical int id. parseAnimeResponse() gates 'id' to a positive
            // int, but a direct seam caller could hand this map anything, so
            // the alias follows the same absent-on-junk law as the rest:
            // an int id mints the map, anything else leaves it unresolved.
            'external_ids'  => is_int($anime['id']) ? ['mal_id' => (string) $anime['id']] : null,
        ];

        // Absent, never present-null: drop unresolved keys (null), false-empty
        // strings ('' title/studio) and empty lists ([] genres/titles) alike.
        return array_filter(
            $mapped,
            static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []
        );
    }

    /**
     * Map a MAL `media_type` value to a normalized type string.
     *
     * Normalization is intentionally pass-through-lowercase: the MAL v2
     * media_type vocabulary (tv, ova, movie, special, ona, music) already
     * arrives lowercase, so the former named match-arms were all identity
     * (PG-059 — documented as prose, not as a no-op table). A future mapping
     * onto the host media-type vocabulary (e.g. MAL tv → host series) belongs
     * HERE, as a real transformation with its own pinned tests.
     *
     * @param mixed $mediaType Raw MAL media_type (e.g. "tv", "movie").
     *
     * @return string|null Normalized type or null when unknown/absent.
     */
    public function mapType(mixed $mediaType): ?string
    {
        if (!is_string($mediaType)) {
            return null;
        }

        if ($mediaType === '') {
            return null;
        }

        return strtolower($mediaType);
    }

    /**
     * Map a MAL `status` value to Phlix's status vocabulary.
     *
     * Mirrors AnidbMetadataProvider's status strings:
     * finished_airing → 'Finished', currently_airing → 'Currently Airing',
     * not_yet_aired → 'Upcoming'.
     *
     * @param mixed $status Raw MAL status string.
     *
     * @return string|null Mapped status or null when unknown/absent.
     */
    public function mapStatus(mixed $status): ?string
    {
        if (!is_string($status)) {
            return null;
        }

        if ($status === '') {
            return null;
        }

        return match (strtolower($status)) {
            'finished_airing'  => 'Finished',
            'currently_airing' => 'Currently Airing',
            'not_yet_aired'    => 'Upcoming',
            default            => null,
        };
    }

    /**
     * Convert a MAL average episode duration (seconds) to runtime ticks.
     *
     * Uses the host tick convention (1 second = 10,000,000 100ns ticks).
     * Durations at or beyond the largest safely-multipliable int are reported
     * as unknown (PG-176): under strict_types an overflowing product would
     * leave this `: ?int` as a TypeError thrown inside the metadata refresh,
     * not a null runtime. Since S-mal-010 the parse boundary already refuses
     * out-of-range values through the bounded-int gate, so the guard here is
     * defense-in-depth for this public seam's direct callers.
     *
     * @param mixed $seconds Average episode duration in seconds.
     *
     * @return int|null Runtime in ticks, or null when duration is unknown/zero.
     */
    public function mapRuntimeTicks(mixed $seconds): ?int
    {
        if (!is_int($seconds)) {
            return null;
        }

        if ($seconds <= 0) {
            return null;
        }

        if ($seconds > intdiv(PHP_INT_MAX, self::TICKS_PER_SECOND)) {
            return null;
        }

        return $seconds * self::TICKS_PER_SECOND;
    }
}
