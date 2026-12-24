<?php

/**
 * Unit tests for the MyAnimeList metadata provider: filename parsing, response
 * mapping, title scoring, rate-limit back-off, and host registration.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Phlix\Myanimelist\MyanimelistMetadataProvider;
use Phlix\Myanimelist\MyanimelistTransport;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Unit tests for the MyanimelistMetadataProvider plugin.
 *
 * These tests cover the filename-parsing logic, JSON response parsing,
 * field mapping, and helper mappers without requiring network access.
 * Private methods are exercised via Reflection, timing closures are driven
 * through the visible @internal seams (PG-178); nothing here issues a real
 * HTTP request.
 */
final class MyanimelistMetadataProviderTest extends TestCase
{

    /**
     * The transport collaborator behind a provider instance; request state
     * lives on MyanimelistTransport since the S-myanimelist-23
     * decomposition.
     */
    private function transportOf(MyanimelistMetadataProvider $provider): MyanimelistTransport
    {
        $prop = new \ReflectionProperty(MyanimelistMetadataProvider::class, 'transport');
        $prop->setAccessible(true);

        return $prop->getValue($provider);
    }

    /**
     * Build a provider instance with test settings.
     */
    private function makeProvider(): MyanimelistMetadataProvider
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);

        // Replace Workerman\Timer::sleep() with a blocking usleep so tests
        // run without the event loop — via the visible seam (PG-178).
        $provider->setTimerSleepForTest(static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        });

        return $provider;
    }

    // -------------------------------------------------------------------------
    // M-21 (minors lane W-min71): required client_id fails fast at the boundary
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function blankClientIdProvider(): array
    {
        return [
            'missing key'        => [[]],
            'empty string'       => [['client_id' => '']],
            'spaces only'        => [['client_id' => '   ']],
            'tab/newline only'   => [['client_id' => "\t \n"]],
            'null value'         => [['client_id' => null]],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('blankClientIdProvider')]
    public function test_constructor_throws_on_blank_required_client_id(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('client_id');

        new MyanimelistMetadataProvider($settings);
    }

    /**
     * The guard must reject BEFORE any side effect: no properties set, no HTTP
     * client built, nothing to unwind for the host. A valid id constructs.
     */
    public function test_constructor_accepts_the_valid_test_credential_control(): void
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $prop = $ref->getProperty('httpClient');
        $prop->setAccessible(true);

        $this->assertNull($prop->getValue($this->transportOf($provider)), 'construction never builds the HTTP client');
    }

    // -------------------------------------------------------------------------
    // M-09 (minors lane W-min73): client_id must be header-safe printable ASCII
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unsafeClientIdProvider(): array
    {
        return [
            'CRLF injection'   => [['client_id' => "abc\r\nX-Injected: yes"]],
            'bare newline'     => [['client_id' => "abc\ndef"]],
            // PCRE `$` also matches before a final newline — the whole-string
            // guard must anchor with \z; this row is the PG-179 regression pin.
            'trailing LF'      => [['client_id' => "abc\n"]],
            'interior space'   => [['client_id' => 'abc def']],
            'NUL byte'         => [['client_id' => "abc\x00def"]],
            'ESC sequence'     => [['client_id' => "abc\x1b[31mdef"]],
            'non-ASCII UTF-8'  => [['client_id' => 'abcデef']],
        ];
    }

    /**
     * The value is sent verbatim as the X-MAL-CLIENT-ID header, so control
     * bytes (CR/LF above all — a header-injection primitive), spaces and
     * non-ASCII must be refused at the constructor, not laundered into the
     * wire. The raw value is checked: trimming first would hide the CR/LF.
     *
     * @param array<string, mixed> $settings
     */
    #[DataProvider('unsafeClientIdProvider')]
    public function test_constructor_throws_on_unsafe_client_id_charset(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('printable ASCII');

        new MyanimelistMetadataProvider($settings);
    }

    /**
     * Control: a realistic punctuation-bearing id constructs.
     */
    public function test_constructor_accepts_printable_ascii_client_id_control(): void
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'M-a_9!x']);

        $this->assertInstanceOf(MyanimelistMetadataProvider::class, $provider);
    }

    // -------------------------------------------------------------------------
    // S-mal-008 (phlix-myanimelist-045/-010): autowirable ctor +
    // ConfigurableInterface::configure() is the canonical intake; a
    // non-string client_id throws at the boundary instead of coercing
    // -------------------------------------------------------------------------

    /**
     * The vendored contract (phlix-shared ConfigurableInterface): the host
     * builds the entry class through its PSR-11 container, so the
     * constructor MUST be autowirable — zero required parameters.
     */
    public function test_constructor_is_autowirable_and_class_is_configurable(): void
    {
        $provider = new MyanimelistMetadataProvider();

        $this->assertInstanceOf(ConfigurableInterface::class, $provider);

        $ctorParams = (new \ReflectionClass(MyanimelistMetadataProvider::class))->getConstructor()?->getParameters() ?? [];
        foreach ($ctorParams as $param) {
            $this->assertTrue($param->isOptional(), sprintf('ctor param $%s must be optional for autowiring', $param->getName()));
        }
    }

    /**
     * configure() is the canonical settings intake the host loader drives
     * (PluginLoader::applyPersistedSettings): a bare-built instance wires
     * its transport only when the persisted map arrives, and every
     * fail-loud rule fires there — surfacing to the operator as the
     * loader's PluginEnableException carrying the plugin's own message
     * (the settings-constructor fallback used to swallow it).
     */
    public function test_configure_delivers_settings_to_a_bare_instance(): void
    {
        $provider = new MyanimelistMetadataProvider();

        $prop = new \ReflectionProperty(MyanimelistMetadataProvider::class, 'transport');
        $prop->setAccessible(true);
        $this->assertNull($prop->getValue($provider), 'bare construction wires no transport');

        $provider->configure(['client_id' => 'test-id']);

        $this->assertInstanceOf(MyanimelistTransport::class, $this->transportOf($provider));
    }

    /**
     * A bare, never-configured instance has no credential to speak with:
     * every transport touch refuses loudly (LogicException) instead of
     * firing an uncredentialed request.
     */
    public function test_bare_instance_refuses_transport_use_loudly(): void
    {
        $provider = new MyanimelistMetadataProvider();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('before its settings were delivered');

        $provider->findIdByTitle('Hellsing');
    }

    /**
     * The blank/required rules run identically at the configure() boundary
     * as at the legacy positional ctor door.
     */
    public function test_configure_throws_on_blank_client_id(): void
    {
        $provider = new MyanimelistMetadataProvider();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('client_id');

        $provider->configure(['client_id' => '   ']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonStringClientIdProvider(): array
    {
        return [
            'list'      => [[['abc']]],
            'map'       => [[['k' => 'v']]],
            'int'       => [[42]],
            'float'     => [[1.5]],
            'bool'      => [[true]],
        ];
    }

    /**
     * phlix-myanimelist-010: a non-string delivery used to be laundered by
     * the (string) cast into the literal "Array" — printable ASCII, so it
     * passed the blank and charset guards and every request carried a
     * garbage credential indistinguishable from a revoked ID. The type is
     * now a boundary rule: it throws, and no transport exists to build a
     * header with — "Array" can never reach the wire.
     *
     * @param mixed $clientId
     */
    #[DataProvider('nonStringClientIdProvider')]
    public function test_non_string_client_id_throws_at_the_boundary(mixed $clientId): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a string');

        new MyanimelistMetadataProvider(['client_id' => $clientId]);
    }

    /**
     * The headline array arm stated as the acceptance names it: after the
     * throw, the instance holds no transport at all — there is nothing that
     * could interpolate a header value, coerced or otherwise.
     */
    public function test_array_client_id_leaves_no_transport_behind(): void
    {
        try {
            new MyanimelistMetadataProvider(['client_id' => ['abc', 'def']]);
            $this->fail('array client_id must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('Array', $e->getMessage(), 'the message names the type, never the coerced value');
        }
    }

    /**
     * A settings re-delivery rotates the credential; the final-map memo is
     * derived state over the PREVIOUS transport's bodies, so it must not
     * survive the swap (same law as the onDisable() purge).
     */
    public function test_configure_rotation_drops_the_final_map_memo(): void
    {
        $provider = new class (['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return ['id' => 21, 'title' => 'Hellsing', 'main_picture' => ['large' => 'https://cdn.myanimelist.net/images/hellsing.jpg'], 'pictures' => []];
            }
        };

        $this->assertNotSame([], $provider->fetchAnimeMetadata(21), 'control: first map populates the memo');

        $memo = new \ReflectionProperty(MyanimelistMetadataProvider::class, 'mapMemo');
        $memo->setAccessible(true);
        $this->assertNotSame([], $memo->getValue($provider));

        $provider->configure(['client_id' => 'other-id']);

        $this->assertSame([], $memo->getValue($provider), 'a credential rotation must not keep maps made under the old client_id');
    }

    // -------------------------------------------------------------------------
    // S-mal-011 (phlix-myanimelist-013): ca_bundle trust-anchor boundary —
    // absent/blank = system store, non-string refused, unreadable path
    // refused, an accepted path reaches the transport resolved exactly ONCE
    // -------------------------------------------------------------------------

    /**
     * A valid readable path is trimmed and reaches the transport's typed
     * caBundle property at the settings boundary (same resolve-once shape
     * as MAL-06's verifyTls): nothing re-reads the raw settings afterwards.
     */
    public function test_ca_bundle_path_is_resolved_once_at_the_boundary(): void
    {
        $pem = tempnam(sys_get_temp_dir(), 'malca');
        $this->assertIsString($pem);
        file_put_contents($pem, "-----BEGIN CERTIFICATE-----\nthrowaway\n");

        try {
            $provider = new MyanimelistMetadataProvider(
                ['client_id' => 'test-id', 'ca_bundle' => '  ' . $pem . '  ']
            );

            $prop = new \ReflectionProperty(MyanimelistTransport::class, 'caBundle');
            $prop->setAccessible(true);
            $this->assertSame($pem, $prop->getValue($this->transportOf($provider)), 'surrounding whitespace is trimmed, the path kept verbatim');
        } finally {
            unlink($pem);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function blankCaBundleProvider(): array
    {
        return [
            'null'          => [null],
            'empty string'  => [''],
            'whitespace'    => ['   '],
        ];
    }

    /**
     * @param mixed $value
     */
    #[DataProvider('blankCaBundleProvider')]
    public function test_blank_ca_bundle_resolves_to_the_system_store(mixed $value): void
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id', 'ca_bundle' => $value]);

        $prop = new \ReflectionProperty(MyanimelistTransport::class, 'caBundle');
        $prop->setAccessible(true);
        $this->assertNull($prop->getValue($this->transportOf($provider)), 'a blank delivery must mean the system CA store, unchanged posture');
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonStringCaBundleProvider(): array
    {
        return [
            'list'  => [[['/etc/ssl/ca.pem']]],
            'map'   => [[['path' => '/etc/ssl/ca.pem']]],
            'int'   => [[42]],
            'float' => [[1.5]],
            'bool'  => [[true]],
        ];
    }

    /**
     * Same law as the client_id type rule (phlix-myanimelist-010): a
     * non-string delivery is refused at the boundary, never coerced — a
     * stringified array would land in the stream context as junk the
     * handshake cannot load, and a silently broken trust anchor is the
     * advertised-vs-real bug class this repo already convicted once
     * (the inert verify_ssl option).
     *
     * @param mixed $value
     */
    #[DataProvider('nonStringCaBundleProvider')]
    public function test_non_string_ca_bundle_throws_at_the_boundary(mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ca_bundle');

        new MyanimelistMetadataProvider(['client_id' => 'test-id', 'ca_bundle' => $value]);
    }

    /**
     * A path that is not a readable file throws at the boundary instead of
     * failing every handshake later: a typo'd bundle must never silently
     * degrade to the system store (that would leave the operator believing
     * their private CA is pinned when it is not).
     */
    public function test_unreadable_ca_bundle_throws_at_the_boundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a readable file');

        new MyanimelistMetadataProvider([
            'client_id' => 'test-id',
            'ca_bundle' => sys_get_temp_dir() . '/mal-no-such-bundle-' . bin2hex(random_bytes(4)) . '.pem',
        ]);
    }

    /**
     * A directory is not a file: the same refusal, so `ca_bundle: /etc/ssl`
     * cannot pass the boundary and break every dial.
     */
    public function test_ca_bundle_pointing_at_a_directory_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a readable file');

        new MyanimelistMetadataProvider(['client_id' => 'test-id', 'ca_bundle' => sys_get_temp_dir()]);
    }

    /**
     * The throw is boundary-side only: a refused delivery wires no transport,
     * so no client can ever be built with a broken trust anchor.
     */
    public function test_refused_ca_bundle_leaves_no_transport_behind(): void
    {
        $provider = new MyanimelistMetadataProvider();

        try {
            $provider->configure(['client_id' => 'test-id', 'ca_bundle' => '/nonexistent/bundle.pem']);
            $this->fail('unreadable ca_bundle must throw');
        } catch (\InvalidArgumentException $e) {
            $prop = new \ReflectionProperty(MyanimelistMetadataProvider::class, 'transport');
            $prop->setAccessible(true);
            $this->assertNull($prop->getValue($provider), 'a refused settings delivery must not wire a transport');
        }
    }

    // -------------------------------------------------------------------------
    // S-mal-008 (phlix-myanimelist-036): the query door counts characters
    // -------------------------------------------------------------------------

    /**
     * The old byte-count door let a single multi-byte character (e.g. one
     * Japanese kana: 1 char, 3 bytes) through the >= 2 floor — contrary to
     * the mb_strlen-normalized score bands it mirrors. The door now counts
     * characters: one kana is refused before transport, two kana pass it.
     */
    public function test_query_door_counts_characters_not_bytes(): void
    {
        $provider = new class (['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            /** @var array<int, string> */
            public array $queries = [];

            protected function httpGetJson(string $url): ?array
            {
                $this->queries[] = $url;

                return ['data' => [
                    ['node' => ['id' => 1, 'title' => 'あい', 'alternative_titles' => []]],
                ]];
            }
        };

        // One 3-byte character: byte-count passed, character-count refuses.
        $this->assertNull($provider->findIdByTitle('あ'));
        $this->assertSame([], $provider->queries, 'a 1-character query must never reach transport');

        // Two characters (6 bytes): passes the door on both counts.
        $this->assertSame(1, $provider->findIdByTitle('あい'));
        $this->assertCount(1, $provider->queries);

        // findCandidatesByTitle carries the same door.
        $provider->queries = [];
        $this->assertSame([], $provider->findCandidatesByTitle('あ', 5));
        $this->assertSame([], $provider->queries);
    }

    // -------------------------------------------------------------------------
    // M-14 (minors lane W-min73): unusable MAL ids never surface as 0
    // -------------------------------------------------------------------------

    /**
     * A node whose id is non-numeric cannot be fetched; scoring it and then
     * early-returning its laundered 0 (exact-match fast path) used to hand
     * "found anime #0" to callers. It must be skipped outright and the next
     * usable candidate win.
     */
    public function test_score_search_results_skips_exact_match_with_non_numeric_id(): void
    {
        $response = [
            'data' => [
                ['node' => ['id' => 'not-a-number', 'title' => 'Steins Gate']],
                ['node' => ['id' => 55, 'title' => 'Steins Gate 0']],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$response, 'Steins Gate']);

        // Junk node dropped; 55's title is a prefix-of-query continuation,
        // so it wins on score — and the return is a REAL id, never 0.
        $this->assertNotNull($result);
        $this->assertGreaterThan(0, $result);
    }

    /**
     * The shapes the details gate (phlix-myanimelist-017/-018) refuses, seen
     * from the search side: every one of them used to be laundered by the
     * page-row loop's `is_numeric` + bare cast into a DIFFERENT anime's id.
     *
     * @return array<string, array{array{node: array<string, mixed>}}>
     */
    public static function unusableSearchNodeIdProvider(): array
    {
        return [
            'decimal string id'      => [['node' => ['id' => '1.5', 'title' => 'Steins Gate']]],
            'exponent string id'     => [['node' => ['id' => '1e3', 'title' => 'Steins Gate']]],
            'integral-valued float'  => [['node' => ['id' => 21.0, 'title' => 'Steins Gate']]],
            'float id'               => [['node' => ['id' => 1.5, 'title' => 'Steins Gate']]],
            'thirty digit run'       => [['node' => ['id' => str_repeat('9', 30), 'title' => 'Steins Gate']]],
            'ten digit int over cap' => [['node' => ['id' => 1000000000, 'title' => 'Steins Gate']]],
            'signed string id'       => [['node' => ['id' => '+21', 'title' => 'Steins Gate']]],
            'space padded id'        => [['node' => ['id' => ' 12 ', 'title' => 'Steins Gate']]],
            'zero id'                => [['node' => ['id' => 0, 'title' => 'Steins Gate']]],
            'negative id'            => [['node' => ['id' => -5, 'title' => 'Steins Gate']]],
        ];
    }

    /**
     * phlix-myanimelist-001: the page-row loop now routes every search row
     * through the same {@see MyanimelistMetadataProvider::canonicalMalId()}
     * gate as the details response and the adapter's external id, so a
     * hostile row can never win the exact-match short-circuit with a
     * laundered id — '1e3' is skipped, not fetched as 1000, and the next
     * usable candidate is what reaches the caller.
     *
     * @param array{node: array<string, mixed>} $entry
     */
    #[DataProvider('unusableSearchNodeIdProvider')]
    public function test_score_search_results_skips_exact_row_with_unusable_id(array $entry): void
    {
        $response = [
            'data' => [
                $entry,
                ['node' => ['id' => 55, 'title' => 'Steins Gate 0']],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$response, 'Steins Gate']);

        $this->assertSame(55, $result);
    }

    /**
     * Same gate on the floor path: the junk row out-scores the usable one
     * (798 vs 797), so the laundered id used to be the winner rather than
     * merely short-circuiting. It is skipped now, and the honest row wins.
     */
    public function test_score_search_results_skips_floor_row_with_unusable_id(): void
    {
        $response = [
            'data' => [
                ['node' => ['id' => '1.5', 'title' => 'Steins Gate 0']],
                ['node' => ['id' => 55, 'title' => 'Steins Gate 00']],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$response, 'Steins Gate']);

        $this->assertSame(55, $result);
    }

    /**
     * Boundary pair for the loop: canonicalMalId admits a decimal string
     * inside the width cap, so a host that hands search rows over with
     * zero-padded ids still gets id 7 — the gate is a launder-refusal, not
     * a digits-only refusal.
     */
    public function test_score_search_results_keeps_padded_digit_string_id(): void
    {
        $response = [
            'data' => [
                ['node' => ['id' => '007', 'title' => 'Steins Gate']],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$response, 'Steins Gate']);

        $this->assertSame(7, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableAnimeIdProvider(): array
    {
        return [
            'string junk id' => [['id' => 'abc', 'title' => 'X']],
            'zero id'        => [['id' => 0, 'title' => 'X']],
            'negative id'    => [['id' => -5, 'title' => 'X']],
            // phlix-myanimelist-018: the old is_numeric gate laundered these
            // into 1/1000; phlix-myanimelist-017: the width cap refuses a
            // saturating digit run instead of fetching PHP_INT_MAX.
            'decimal string id'      => [['id' => '1.5', 'title' => 'X']],
            'exponent string id'     => [['id' => '1e3', 'title' => 'X']],
            'float id'               => [['id' => 1.5, 'title' => 'X']],
            'integral-valued float'  => [['id' => 21.0, 'title' => 'X']],
            'thirty digit run'       => [['id' => str_repeat('9', 30), 'title' => 'X']],
            'ten digit int over cap' => [['id' => 1000000000, 'title' => 'X']],
        ];
    }

    /**
     * parseAnimeResponse's docblock has always promised "null when there is
     * no usable ID" — until now only a *missing* id honored it; junk ids were
     * laundered to 0 and shipped downstream.
     *
     * @param array<string, mixed> $raw
     */
    #[DataProvider('unusableAnimeIdProvider')]
    public function test_parse_anime_response_returns_null_for_unusable_id(array $raw): void
    {
        $this->assertNull($this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]));
    }

    /**
     * Boundary pair (phlix-myanimelist-017/-018): a realistic eight-digit id
     * survives the canonical gate untouched as an int, arriving either as a
     * JSON int or as the decimal string the adapter hands around — never
     * laundered, never capped away.
     */
    public function test_parse_anime_response_keeps_eight_digit_id_int_and_string(): void
    {
        $provider = $this->makeProvider();

        $fromInt = $this->invokePrivate($provider, 'parseAnimeResponse', [['id' => 12345678, 'title' => 'Eight Digits']]);
        $this->assertIsArray($fromInt);
        $this->assertSame(12345678, $fromInt['id']);

        $fromString = $this->invokePrivate($provider, 'parseAnimeResponse', [['id' => '12345678', 'title' => 'Eight Digits']]);
        $this->assertIsArray($fromString);
        $this->assertSame(12345678, $fromString['id']);
    }

    /**
     * @return array<string, array{mixed, int|null}>
     */
    public static function canonicalMalIdProvider(): array
    {
        return [
            'int one'                => [1, 1],
            'int eight digits'       => [12345678, 12345678],
            'int at cap'             => [MyanimelistMetadataProvider::MAX_MAL_ID_VALUE, 999999999],
            'int over cap'           => [1000000000, null],
            'int zero'               => [0, null],
            'int negative'           => [-5, null],
            'digit string'           => ['42', 42],
            'padded digit string'    => ['007', 7],
            'string at cap'          => ['999999999', 999999999],
            'ten digit string'       => ['1000000000', null],
            'thirty digit string'    => [str_repeat('9', 30), null],
            'decimal string'         => ['1.5', null],
            'exponent string'        => ['1e3', null],
            'signed string'          => ['+21', null],
            'space padded string'    => [' 12 ', null],
            'zero string'            => ['0', null],
            'float'                  => [21.0, null],
            'bool'                   => [true, null],
            'null'                   => [null, null],
        ];
    }

    /**
     * The canonical id domain as a unit: one interval 1..MAX_MAL_ID_VALUE,
     * ints and plain decimal strings admitted, every laundering shape
     * (floats, exponents, padding, over-width runs) refused.
     *
     * @param mixed $value
     */
    #[DataProvider('canonicalMalIdProvider')]
    public function test_canonical_mal_id(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, MyanimelistMetadataProvider::canonicalMalId($value));
    }

    // -------------------------------------------------------------------------
    // M-15 (minors lane W-min73): empty-string artwork must fall back
    // -------------------------------------------------------------------------

    /**
     * MAL can return `main_picture: {large: "", medium: "url"}`; the empty
     * string previously beat the `??` fallback chain, producing a blank
     * poster downstream (poster_url = '' is "has poster" to the host).
     */
    public function test_parse_anime_response_falls_back_past_empty_picture_sizes(): void
    {
        $raw = [
            'id'           => 21,
            'title'        => 'One Piece',
            'main_picture' => ['large' => '', 'medium' => 'https://cdn/medium.jpg'],
        ];

        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]);

        $this->assertIsArray($parsed);
        $this->assertSame('https://cdn/medium.jpg', $parsed['poster_url']);
    }

    /**
     * Both sizes empty => poster is null ("no artwork"), not an empty string.
     */
    public function test_parse_anime_response_treats_all_empty_pictures_as_absent(): void
    {
        $raw = [
            'id'           => 21,
            'title'        => 'One Piece',
            'main_picture' => ['large' => '', 'medium' => ''],
        ];

        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]);

        $this->assertIsArray($parsed);
        $this->assertNull($parsed['poster_url']);
    }

    /**
     * Same class of leak in the genre loop: an empty genre name becomes a
     * selectable-but-blank chip; it must be dropped.
     */
    public function test_parse_anime_response_drops_empty_genre_names(): void
    {
        $raw = [
            'id'     => 21,
            'title'  => 'One Piece',
            'genres' => [['id' => 1, 'name' => ''], ['id' => 2, 'name' => 'Action']],
        ];

        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]);

        $this->assertIsArray($parsed);
        $this->assertSame(['Action'], $parsed['genres']);
    }

    // -------------------------------------------------------------------------
    // M-19 (minors lane W-min73): dangling separator after episode strip
    // -------------------------------------------------------------------------

    /**
     * The dot separator before the episode number survives the strip and used
     * to trail the cleaned name; the post-strip re-trim must catch it.
     */
    public function test_extract_anime_name_retrims_dangling_dot_after_episode_strip(): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'extractAnimeName', [
            '/anime/Cowboy Bebop. 04.mkv',
        ]);

        $this->assertSame('Cowboy Bebop', $result);
    }

    public function test_implements_shared_metadata_source_contract(): void
    {
        $provider = $this->makeProvider();

        $this->assertInstanceOf(MetadataSourceInterface::class, $provider);
        $this->assertSame('myanimelist', $provider->sourceName());
        // anime is not a media_items.type ENUM member; MAL answers for the
        // real stored types series + movie and matches by title.
        $this->assertSame(['series', 'movie'], $provider->supportedMediaTypes());
    }

    public function test_metadata_source_lookups_return_empty_for_invalid_external_id(): void
    {
        $provider = $this->makeProvider();

        // Zero-request conviction: the transport is replaced with a recording
        // fake, so a bypassed id guard surfaces as a counted HTTP request
        // instead of either a live network call or a silently-empty result
        // (phlix-myanimelist-008).
        $client = new class () extends \Workerman\Http\Client {
            public int $requestCount = 0;

            public function __construct()
            {
                // Deliberately skip parent::__construct() — real ctor builds ConnectionPool.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->requestCount++;
                if (isset($options['error'])) {
                    ($options['error'])(new \RuntimeException('test transport refuses: ' . $url));
                }

                return null;
            }
        };
        $httpClient = new \ReflectionProperty(MyanimelistTransport::class, 'httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $client);

        // Invalid external ids short-circuit through the adapter's parseMalId()
        // guard to an empty result — no network call.
        $this->assertSame([], $provider->getDetails('not-a-mal-id'));
        $this->assertSame([], $provider->getDetails('0'));
        $this->assertSame([], $provider->getImages('not-a-mal-id'));
        $this->assertSame(0, $client->requestCount, 'invalid external ids must never reach the HTTP transport');
    }

    /**
     * Invoke a private method on the provider via Reflection.
     *
     * @param array<int, mixed> $args
     */
    private function invokePrivate(MyanimelistMetadataProvider $provider, string $method, array $args): mixed
    {
        $reflection = new \ReflectionClass($provider);
        $reflectionMethod = $reflection->getMethod($method);
        $reflectionMethod->setAccessible(true);

        return $reflectionMethod->invokeArgs($provider, $args);
    }

    /**
     * Read a private property from the provider via Reflection.
     */
    private function readPrivate(MyanimelistMetadataProvider $provider, string $property): mixed
    {
        $transportProps = [
            'cache', 'negativeCache', 'inFlight', 'httpClient', 'clock',
            'timerSleep', 'waitTick', 'coroutineHooksProbe',
            'coroutineContextProbe', 'coroutineHooksActiveMemo',
            'coroutineRefusalLogged', 'verifyTls', 'clientId',
            'lastRequestTimestamp', 'retryAfterUntil',
        ];
        $source = in_array($property, $transportProps, true)
            ? $this->transportOf($provider)
            : $provider;
        $reflection = new \ReflectionClass($source);
        $reflectionProperty = $reflection->getProperty($property);
        $reflectionProperty->setAccessible(true);

        return $reflectionProperty->getValue($source);
    }

    // -------------------------------------------------------------------------
    // Lifecycle
    // -------------------------------------------------------------------------

    public function test_subscribed_events_returns_empty_array(): void
    {
        $this->assertSame([], $this->makeProvider()->subscribedEvents());
    }

    public function test_on_enable_does_not_throw(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        // Real contract: with no MetadataManager present, onEnable() must
        // short-circuit at the has() guard and never resolve anything through
        // the container's get() path. The "cheap wire step" only touches the
        // container when the manager is actually there; the next test measures
        // that this stays off the network/rate-limit path.
        $container->expects($this->never())->method('get');

        $provider = $this->makeProvider();
        // Should not throw even without MetadataManager present
        $provider->onEnable($container);
    }

    /**
     * Regression guard for the production timeout bug: `onEnable()` used to
     * perform a live connectivity/credential check (a blocking-ish MAL API
     * call under the rate limiter) before registering with the host, so a
     * slow/unreachable MyAnimeList API made the admin "enable plugin"
     * request hang until the caller's own timeout fired ("The request timed
     * out"). Fixed by removing that call entirely (commit 337c355).
     *
     * Asserting "does not throw" alone would not have caught a
     * reintroduction of that call, since a successful-but-slow HTTP
     * response also does not throw. This test proves the absence of any
     * rate-limiter traffic on the seam records instead of wall-time
     * thresholds: {@see enforceRateLimit()} synchronously reserves its slot
     * in $lastRequestTimestamp before (possibly) sleeping, so any
     * reintroduced request path leaves a non-zero stamp and/or a recorded
     * sleep — both asserted empty here, deterministically.
     */
    public function test_on_enable_completes_without_network_io_or_rate_limit_delay(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        $provider = $this->makeProvider();

        // Count instead of block: every delay the limiter tries to take is
        // recorded (S-myanimelist-03 replaces the old wall-clock threshold).
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $provider->onEnable($container);

        $this->assertSame([], $sleeps, 'onEnable() waited on the rate limiter.');

        // Slot-never-reserved is the stronger stamp: a reintroduced API call
        // would reserve its limiter slot synchronously, however instant.
        $lastReq = new \ReflectionProperty(MyanimelistTransport::class, 'lastRequestTimestamp');
        $this->assertSame(
            0.0,
            $lastReq->getValue($this->transportOf($provider)),
            'onEnable() reached the rate-limited request path — it must never '
                . 'perform network I/O; either would surface to the admin UI as '
                . '"the request timed out".'
        );
    }

    /**
     * registerWithMetadataManager is a no-op when manager exists in container
     * but does not have the registerProvider method. This exercises lines 247-248.
     */
    public function test_register_with_metadata_manager_is_noop_when_manager_lacks_register_provider(): void
    {
        $managerClass = 'Phlix\\Media\\Metadata\\MetadataManager';

        // A manager object that exists but lacks registerProvider method. The
        // __call sentinel records any attempt to invoke an undefined method, so
        // the test can assert registerWithMetadataManager() returned early at
        // the method_exists() guard instead of calling registerProvider() on a
        // manager that does not implement it (which __call would otherwise
        // swallow silently, turning the "noop" claim into theater).
        $brokenManager = new class {
            /** @var int Count of invocations of methods this stub does not define. */
            public int $unknownMethodCalls = 0;

            public function someOtherMethod(): void
            {
            }

            public function __call(string $name, array $arguments): void
            {
                $this->unknownMethodCalls++;
            }
        };

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnCallback(static fn (string $id): bool => $id === $managerClass);
        $container->method('get')
            ->willReturnCallback(static function (string $id) use ($managerClass, $brokenManager) {
                if ($id === $managerClass) {
                    return $brokenManager;
                }
                throw new \RuntimeException('unexpected container id: ' . $id);
            });

        $provider = $this->makeProvider();

        $ref = new \ReflectionMethod($provider, 'registerWithMetadataManager');
        $ref->setAccessible(true);

        // Must not throw - should detect the missing registerProvider() and
        // return early. Asserting the sentinel stays at zero proves the guard
        // actually short-circuited (a bare "didn't throw" would also pass if the
        // call silently fell through to __call).
        $ref->invoke($provider, $container);
        $this->assertSame(
            0,
            $brokenManager->unknownMethodCalls,
            'registerWithMetadataManager() must not invoke registerProvider() on a manager that lacks it',
        );
    }

    public function test_lookup_returns_empty_for_unparseable_filename(): void
    {
        // 'S01E01' strips to '' (< 2 chars) → lookup short-circuits before any HTTP.
        $this->assertSame([], $this->makeProvider()->lookup('/anime/S01E01.mkv'));
    }

    // -------------------------------------------------------------------------
    // extractAnimeName
    // -------------------------------------------------------------------------

    #[DataProvider('filenameProvider')]
    public function test_extracts_anime_name_from_various_release_naming_patterns(
        string $input,
        ?string $expectedTitle
    ): void {
        $result = $this->invokePrivate($this->makeProvider(), 'extractAnimeName', [$input]);

        $this->assertSame($expectedTitle, $result);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function filenameProvider(): array
    {
        return [
            'Sword Art Online S01E01 [GroupName].mkv' => [
                'Sword Art Online S01E01 [GroupName].mkv',
                'Sword Art Online',
            ],
            'Cowboy Bebop 01x24 [Coalgirls].avi' => [
                'Cowboy Bebop 01x24 [Coalgirls].avi',
                'Cowboy Bebop',
            ],
            'Your Name (2016) [1080p].mkv' => [
                'Your Name (2016) [1080p].mkv',
                'Your Name',
            ],
            'too short returns null' => [
                'S01E01.mkv',
                null,
            ],
            'dotted name: resolution strip before episode strip leaves no episode' => [
                'Neon.Genesis.Evangelion.01.720p.BluRay.x264.mkv',
                'Neon Genesis Evangelion',
            ],
            'year not treated as episode number' => [
                'Steins;Gate 2011',
                'Steins;Gate',
            ],
            'high episode number before resolution' => [
                'One.Piece.1000.1080p',
                'One Piece',
            ],
            'E13 episode format before resolution dimensions' => [
                'Fate.Zero.E13.1920x1080.mkv',
                'Fate Zero',
            ],
            // PG-172: the word form "Episode NN" with a SPACE before the
            // number (the very shape the strip comment promises) survived the
            // old one-letter-class regex — the 'sode' remainder blocked it —
            // and the later standalone strip only shaved the number, leaving
            // the polluted "Some Show Episode" query.
            'word-form episode with space separator' => [
                'Some Show Episode 01.mkv',
                'Some Show',
            ],
            'leading word-form episode' => [
                'Episode 12 Cowboy Bebop.mkv',
                'Cowboy Bebop',
            ],
        ];
    }

    // ------------------------------------------------------------------------
    // scoreSearchResults (B1: scored matching using alternative_titles)
    // -------------------------------------------------------------------------

    /**
     * When the query exactly matches an alternative title (not the main title),
     * that result must be selected even if it is not the first in MAL's ranking.
     */
    public function test_exact_match_on_alternative_title_is_found(): void
    {
        // Node 10087 has "Fate/Zero (TV)" as main title (prefix match, not exact).
        // Node 1210 has "Fate/Zero" as a synonym (exact match on synonym).
        // The query "Fate/Zero" should find the exact match on node 1210's synonym
        // even though node 10087 appears first and would also match (prefix).
        $json = '{"data":['
            . '{"node":{"id":10087,"title":"Fate/Zero (TV)","alternative_titles":{"synonyms":[]}}},'
            . '{"node":{"id":1210,"title":"Fate/stay night","alternative_titles":{"synonyms":["Fate/Zero","F/SN"]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Fate/Zero']);

        $this->assertSame(1210, $result);
    }

    /**
     * Exact match on the main title returns immediately without scoring others.
     */
    public function test_exact_match_on_main_title_returns_immediately(): void
    {
        $json = '{"data":['
            . '{"node":{"id":11,"title":"One Piece","alternative_titles":{"synonyms":[]}}},'
            . '{"node":{"id":21,"title":"One Punch Man","alternative_titles":{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'One Piece']);

        $this->assertSame(11, $result);
    }

    /**
     * Prefix matching: a longer matching prefix scores higher than a shorter one.
     * "Fate/stay night" (prefix 14 chars) should beat "Fate/stay" (prefix 9 chars).
     */
    public function test_prefix_match_longer_prefix_wins(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"Fate/stay night","alternative_titles":{"synonyms":[]}}},'
            . '{"node":{"id":2,"title":"Fate/stay","alternative_titles":{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Fate/stay night']);

        $this->assertSame(1, $result);
    }

    /**
     * Prefix scoring formula: 800 - |query_len - title_len|
     * Query "One Piece" (8 chars) vs "One Piece manga" (16 chars): 800 - 8 = 792
     * Query "One Piece" (8 chars) vs "One Piece" (8 chars): 800 - 0 = 800  (exact)
     * Query "One Piece" (8 chars) vs "One Piece TV" (13 chars): 800 - 5 = 795
     */
    public function test_prefix_scoring_formula(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"One Piece TV","alternative_titles":{"synonyms":[]}}},'
            . '{"node":{"id":2,"title":"One Piece anime","alternative_titles":{"synonyms":[]}}},'
            . '{"node":{"id":3,"title":"One Piece","alternative_titles":{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'One Piece']);

        // Exact match (id 3) returns immediately with highest confidence
        $this->assertSame(3, $result);
    }

    /**
     * Contains matching: the query appears somewhere inside the title.
     * Score = 600 - |query_len - title_len|
     * Query "Piece" (5 chars) in "One Piece anime adaptation" (23 chars): 600 - 18 = 582
     * Query "Piece" (5 chars) in "Dragon Piece" (11 chars): 600 - 6 = 594
     * The closer length match (id 2, 11 vs 23 chars) wins with 594 vs 582.
     */
    public function test_contains_match_favors_closer_length_match(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"One Piece anime adaptation","alternative_titles":{"synonyms":[]}}},'
            . '{"node":{"id":2,"title":"Dragon Piece","alternative_titles":{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Piece']);

        // id 2 wins: 600 - |5-11| = 594 vs id 1: 600 - |5-23| = 582
        $this->assertSame(2, $result);
    }

    /**
     * Alternative titles include English, Japanese, and synonyms.
     * The query may match the Japanese title when the main title is in English.
     */
    public function test_matches_japanese_alternative_title(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"Cowboy Bebop","alternative_titles":'
            . '{"en":"Cowboy Bebop","ja":"カウボーイビバップ","synonyms":["CB"]}}},'
            . '{"node":{"id":2,"title":"Something Else","alternative_titles":'
            . '{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'カウボーイビバップ']);

        $this->assertSame(1, $result);
    }

    /**
     * When no candidate has any title matching the query, null is returned.
     */
    public function test_no_match_returns_null(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"Unrelated Title","alternative_titles":{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'xyz no match']);

        $this->assertNull($result);
    }

    /**
     * Case-insensitive matching: "one piece" matches "One Piece".
     */
    public function test_exact_match_is_case_insensitive(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"One Piece","alternative_titles":{"synonyms":[]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'ONE PIECE']);

        $this->assertSame(1, $result);
    }

    /**
     * Empty data array returns null.
     */
    public function test_score_search_results_returns_null_for_empty_data(): void
    {
        $decoded = ['data' => []];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Any Query']);

        $this->assertNull($result);
    }

    /**
     * Node without alternative_titles key is handled gracefully.
     */
    public function test_node_without_alternative_titles_handled_gracefully(): void
    {
        $json = '{"data":['
            . '{"node":{"id":1,"title":"Solo Leveling"}},'
            . '{"node":{"id":2,"title":"Other Anime","alternative_titles":{"synonyms":["Solo"]}}}'
            . ']}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Solo Leveling']);

        $this->assertSame(1, $result);
    }

    /**
     * scoreSearchResults handles non-array entries gracefully.
     * This exercises lines 830-838 (skips non-array entries).
     */
    public function test_score_search_results_skips_non_array_entries(): void
    {
        // Mixed array with non-array entries interspersed
        $decoded = [
            'data' => [
                'not an array', // line 830-831: not an array, skip
                ['node' => ['id' => 1, 'title' => 'Valid Entry', 'alternative_titles' => []]],
                123, // skip
                false, // skip
                ['node' => 'not an array'], // line 835-838: node not array, skip
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Valid Entry']);

        $this->assertSame(1, $result);
    }

    /**
     * scoreSearchResults skips entries without id field.
     * This exercises lines 840 (is_numeric check fails).
     */
    public function test_score_search_results_skips_entries_without_id(): void
    {
        $decoded = [
            'data' => [
                ['node' => ['title' => 'No ID', 'alternative_titles' => []]],
                ['node' => ['id' => 'not numeric', 'title' => 'Bad ID', 'alternative_titles' => []]],
                ['node' => ['id' => 5, 'title' => 'Good Entry', 'alternative_titles' => []]],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'Good Entry']);

        $this->assertSame(5, $result);
    }

    /**
     * Best-match floor, score half (phlix-myanimelist-011): the scorer used
     * to accept ANY positive score; contains-band junk deep inside long
     * titles now returns null. Two-sided at the exact boundary (delta 20 →
     * 580 accepted, delta 21 → 579 rejected), with the contains position
     * kept off the title start so only the contains band can fire.
     */
    public function test_score_search_results_floor_rejects_deep_contains(): void
    {
        /** @var array<string, mixed> $atFloor */
        $atFloor = ['data' => [
            ['node' => ['id' => 7, 'title' => 'xxabc' . str_repeat('x', 18), 'alternative_titles' => []]],
        ]];
        /** @var array<string, mixed> $belowFloor */
        $belowFloor = ['data' => [
            ['node' => ['id' => 8, 'title' => 'xxabc' . str_repeat('x', 19), 'alternative_titles' => []]],
        ]];

        $provider = $this->makeProvider();

        // 23-char title vs 3-char query: delta 20 → contains score 580 = floor.
        $this->assertSame(7, $this->invokePrivate($provider, 'scoreSearchResults', [$atFloor, 'abc']));
        // 24-char title: delta 21 → 579 < floor → no confident match.
        $this->assertNull($this->invokePrivate($provider, 'scoreSearchResults', [$belowFloor, 'abc']));
    }

    /**
     * Exact matches are floor-exempt (boundary table): a short exact hit
     * wins outright even while another candidate's deep-contains score sits
     * below the floor.
     */
    public function test_score_search_results_exact_match_bypasses_floor(): void
    {
        $decoded = [
            'data' => [
                ['node' => ['id' => 1, 'title' => 'xxab' . str_repeat('x', 19), 'alternative_titles' => []]],
                ['node' => ['id' => 2, 'title' => 'AB', 'alternative_titles' => []]],
            ],
        ];

        // Node 1 only deep-contains 'ab' (delta 21 → 579, below floor);
        // node 2's title IS the query — the exact band returns it directly.
        $result = $this->invokePrivate($this->makeProvider(), 'scoreSearchResults', [$decoded, 'ab']);

        $this->assertSame(2, $result);
    }

    // -------------------------------------------------------------------------
    // parseAnimeResponse
    // -------------------------------------------------------------------------

    public function test_parses_full_anime_details_response(): void
    {
        $json = self::fullDetailsJson();
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);

        $this->assertNotNull($result);
        $this->assertSame(1, $result['id']);
        $this->assertSame('Cowboy Bebop', $result['title']);
        $this->assertSame('Cowboy Bebop', $result['en_title']);
        $this->assertSame('カウボーイビバップ', $result['ja_title']);
        $this->assertSame(['Cowboy Bebop (1998)'], $result['synonyms']);
        $this->assertSame(1998, $result['year']);
        $this->assertSame(['Action', 'Sci-Fi'], $result['genres']);
        $this->assertSame(8.75, $result['rating']);
        $this->assertSame(900000, $result['vote_count']);
        $this->assertSame('https://cdn.myanimelist.net/images/anime/4/19644l.jpg', $result['poster_url']);
        $this->assertSame(26, $result['episodes']);
        $this->assertSame('tv', $result['media_type']);
        $this->assertSame('finished_airing', $result['status']);
        $this->assertSame('Sunrise', $result['studio']);
        $this->assertSame(1440, $result['episode_length']);
    }

    public function test_parse_falls_back_to_medium_picture_when_no_large(): void
    {
        $json = '{"id":5,"title":"X","main_picture":{"medium":"https://cdn.myanimelist.net/m.jpg"}}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);

        $this->assertSame('https://cdn.myanimelist.net/m.jpg', $result['poster_url']);
    }

    public function test_parse_returns_nulls_for_missing_optional_fields(): void
    {
        $json = '{"id":7,"title":"Bare Title"}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);

        $this->assertSame(7, $result['id']);
        $this->assertSame('Bare Title', $result['title']);
        $this->assertNull($result['en_title']);
        $this->assertNull($result['ja_title']);
        $this->assertSame([], $result['synonyms']);
        $this->assertNull($result['synopsis']);
        $this->assertNull($result['year']);
        $this->assertSame([], $result['genres']);
        $this->assertNull($result['rating']);
        $this->assertNull($result['vote_count']);
        $this->assertNull($result['poster_url']);
        $this->assertNull($result['episodes']);
        $this->assertNull($result['media_type']);
        $this->assertNull($result['status']);
        $this->assertNull($result['studio']);
        $this->assertNull($result['episode_length']);
    }

    public function test_parse_returns_null_when_id_missing(): void
    {
        $json = '{"title":"No ID Here"}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        $result = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);

        $this->assertNull($result);
    }

    public function test_parse_extracts_fanart_from_additional_pictures(): void
    {
        $json = '{"id":9,"title":"With Art","main_picture":{"large":"https://cdn/poster.jpg"},'
            . '"pictures":[{"medium":"https://cdn/fan-med.jpg","large":"https://cdn/fan-large.jpg"},'
            . '{"large":"https://cdn/second.jpg"}]}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);

        // poster comes from main_picture; fanart from the first additional picture (large preferred)
        $this->assertSame('https://cdn/poster.jpg', $result['poster_url']);
        $this->assertSame('https://cdn/fan-large.jpg', $result['fanart_url']);
    }

    public function test_parse_fanart_falls_back_to_medium_then_null(): void
    {
        $withMedium = json_decode('{"id":1,"title":"X","pictures":[{"medium":"https://cdn/m.jpg"}]}', true);
        $noPictures = json_decode('{"id":2,"title":"Y"}', true);

        /** @var array<string, mixed> $a */
        $a = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$withMedium]);
        /** @var array<string, mixed> $b */
        $b = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$noPictures]);

        $this->assertSame('https://cdn/m.jpg', $a['fanart_url']);
        $this->assertNull($b['fanart_url']);
    }

    /**
     * extractFanartUrl returns null when first picture entry is not an array.
     * This exercises lines 1068-1069.
     */
    public function test_extract_fanart_url_returns_null_for_non_array_first_entry(): void
    {
        $raw = [
            'pictures' => [
                'not an array',
                ['large' => 'https://cdn/should-not-reach.jpg'],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'extractFanartUrl', [$raw]);

        $this->assertNull($result);
    }

    /**
     * extractFanartUrl returns null when pictures array is empty after first entry
     * that has no valid large/medium URL.
     * This exercises lines 1072-1079.
     */
    public function test_extract_fanart_url_returns_null_when_no_valid_url_in_first_entry(): void
    {
        $raw = [
            'pictures' => [
                ['width' => 100, 'height' => 200], // no large or medium
                ['large' => 'https://cdn/should-not-reach.jpg'],
            ],
        ];

        $result = $this->invokePrivate($this->makeProvider(), 'extractFanartUrl', [$raw]);

        $this->assertNull($result);
    }

    public function test_map_passes_through_fanart_url(): void
    {
        $parsed = [
            'id'             => 4,
            'title'          => 'Art Show',
            'en_title'       => null,
            'ja_title'       => null,
            'synonyms'       => [],
            'synopsis'       => null,
            'year'           => null,
            'genres'         => [],
            'rating'         => null,
            'vote_count'     => null,
            'poster_url'     => 'p.jpg',
            'fanart_url'     => 'backdrop.jpg',
            'episodes'       => 12,
            'media_type'     => 'tv',
            'status'         => 'finished_airing',
            'studio'         => null,
            'adult_rating'   => null,
            'episode_length' => null,
        ];

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);

        $this->assertSame('backdrop.jpg', $result['fanart_url']);
    }

    // -------------------------------------------------------------------------
    // S-myanimelist-15 (finding phlix-myanimelist-022): https scheme allowlist
    // -------------------------------------------------------------------------

    /**
     * Every picture URL must arrive over the scheme MAL's CDN actually uses.
     * These are the shapes a hostile or corrupted payload could carry; the
     * mapper drops all of them (fail-closed allowlist, strict-lowercase).
     *
     * @return array<string, array{string}>
     */
    public static function nonHttpsPictureUrlProvider(): array
    {
        return [
            'javascript'     => ['javascript:alert(1)'],
            'data uri'       => ['data:image/png;base64,AAAA'],
            'plain http'     => ['http://evil.example.com/x.jpg'],
            'scheme relative' => ['//evil.example.com/x.jpg'],
            'bare relative'  => ['poster.jpg'],
        ];
    }

    /**
     * Both main_picture sizes carrying a non-https URL => poster is null
     * ("no artwork"), never the hostile string.
     */
    #[DataProvider('nonHttpsPictureUrlProvider')]
    public function test_parse_drops_non_https_main_picture_urls(string $evil): void
    {
        $raw = [
            'id'           => 21,
            'title'        => 'X',
            'main_picture' => ['large' => $evil, 'medium' => $evil],
        ];

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]);

        $this->assertNull($parsed['poster_url']);
    }

    /**
     * First additional picture carrying a non-https URL in both sizes =>
     * fanart is null.
     */
    #[DataProvider('nonHttpsPictureUrlProvider')]
    public function test_parse_drops_non_https_fanart_picture_urls(string $evil): void
    {
        $raw = [
            'id'       => 21,
            'title'    => 'X',
            'pictures' => [['large' => $evil, 'medium' => $evil]],
        ];

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]);

        $this->assertNull($parsed['fanart_url']);
    }

    /**
     * A non-https large must fall through to an https medium (the drop is
     * per-size, not per-field), and https values pass untouched.
     */
    public function test_parse_falls_back_from_non_https_large_to_https_medium(): void
    {
        $raw = [
            'id'           => 21,
            'title'        => 'X',
            'main_picture' => ['large' => 'http://evil.example.com/l.jpg', 'medium' => 'https://cdn/medium.jpg'],
            'pictures'     => [['large' => 'javascript:alert(1)', 'medium' => 'https://cdn/fan.jpg']],
        ];

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$raw]);

        $this->assertSame('https://cdn/medium.jpg', $parsed['poster_url']);
        $this->assertSame('https://cdn/fan.jpg', $parsed['fanart_url']);
    }

    /**
     * End-to-end through the real adapter: when every artwork URL fails the
     * allowlist, getImages carries neither a poster nor a fanart key.
     */
    public function test_get_images_omits_groups_whose_urls_fail_the_scheme_allowlist(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return [
                    'id'           => 1,
                    'title'        => 'Evil Art',
                    'main_picture' => ['large' => 'http://evil.example.com/p.jpg'],
                    'pictures'     => [['large' => 'data:image/png;base64,AAAA']],
                ];
            }
        };

        $this->assertSame([], $provider->getImages('1'));
    }

    /**
     * Mirror leg: https artwork flows through to both groups unchanged.
     */
    public function test_get_images_keeps_https_poster_and_fanart_groups(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return [
                    'id'           => 1,
                    'title'        => 'Good Art',
                    'main_picture' => ['large' => 'https://cdn.myanimelist.net/p.jpg'],
                    'pictures'     => [['large' => 'https://cdn.myanimelist.net/fan.jpg']],
                ];
            }
        };

        $images = $provider->getImages('1');

        $this->assertArrayHasKey('poster', $images);
        $this->assertArrayHasKey('fanart', $images);
        $this->assertSame('https://cdn.myanimelist.net/p.jpg', $images['poster'][0]['url']);
        $this->assertSame('https://cdn.myanimelist.net/fan.jpg', $images['fanart'][0]['url']);
    }

    /**
     * The width/height passthrough arms: int dimensions ride into the
     * host-facing shape; string dimensions and missing keys do not.
     */
    public function test_normalize_image_groups_carries_present_int_width_and_height(): void
    {
        $groups = [
            'poster' => [
                ['url' => 'https://cdn/p.jpg', 'width' => 640, 'height' => 960],
                ['url' => 'https://cdn/q.jpg', 'width' => '640', 'height' => 960],
                ['url' => 'https://cdn/r.jpg'],
            ],
        ];

        /** @var array<string, list<array<string, mixed>>> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'normalizeImageGroups', [$groups]);

        $this->assertSame(640, $result['poster'][0]['width']);
        $this->assertSame(960, $result['poster'][0]['height']);
        $this->assertArrayNotHasKey('width', $result['poster'][1]);
        $this->assertSame(960, $result['poster'][1]['height']);
        $this->assertArrayNotHasKey('width', $result['poster'][2]);
        $this->assertArrayNotHasKey('height', $result['poster'][2]);
    }

    // -------------------------------------------------------------------------
    // mapToMetadataReturn (full shape)
    // -------------------------------------------------------------------------

    public function test_maps_anime_response_to_metadata_return_shape(): void
    {
        $json = self::fullDetailsJson();
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);
        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);

        // Resolved keys only, in the fixed order (S-myanimelist-06: the map
        // carries ONLY resolved values — this fixture has no `pictures`, so
        // 'fanart_url' is ABSENT, never present-null; history: the former
        // 16-key pin was rotated by M-MYANIMELIST-08 to append
        // 'adult_rating' after 'studio', surfaced from the details `rating`
        // classification the fixture carries as 'r'). S-mal-025 rotated the
        // pin again: the canonical host-wire aliases (myanimelist-043) ride
        // AFTER the 17 internal keys, each present exactly when its source
        // key is — this fixture has no pictures, so backdrop_url stays off.
        $this->assertSame([
            'title',
            'original_name',
            'overview',
            'year',
            'genres',
            'rating',
            'vote_count',
            'poster_url',
            'episodes',
            'type',
            'mal_id',
            'titles',
            'status',
            'runtime_ticks',
            'studio',
            'adult_rating',
            'runtime',
            'official_rating',
            'imdb_rating',
            'imdb_votes',
            'external_ids',
        ], array_keys($result));
        $this->assertArrayNotHasKey('fanart_url', $result);
        $this->assertArrayNotHasKey('backdrop_url', $result);

        $this->assertSame('Cowboy Bebop', $result['title']);
        $this->assertSame('カウボーイビバップ', $result['original_name']);
        $this->assertSame('In the year 2071...', $result['overview']);
        $this->assertSame(1998, $result['year']);
        $this->assertSame(['Action', 'Sci-Fi'], $result['genres']);
        $this->assertSame(8.75, $result['rating']);
        $this->assertSame(900000, $result['vote_count']);
        $this->assertSame('https://cdn.myanimelist.net/images/anime/4/19644l.jpg', $result['poster_url']);
        $this->assertSame(26, $result['episodes']);
        $this->assertSame('tv', $result['type']);
        $this->assertSame(1, $result['mal_id']);
        $this->assertContains('Cowboy Bebop', $result['titles']);
        $this->assertContains('カウボーイビバップ', $result['titles']);
        $this->assertContains('Cowboy Bebop (1998)', $result['titles']);
        $this->assertSame('Finished', $result['status']);
        $this->assertSame(1440 * 10_000_000, $result['runtime_ticks']);
        $this->assertSame('Sunrise', $result['studio']);
        $this->assertSame('r', $result['adult_rating']);
    }

    public function test_map_uses_title_as_original_name_when_no_japanese_title(): void
    {
        $parsed = [
            'id'             => 2,
            'title'          => 'Akira',
            'en_title'       => 'Akira',
            'ja_title'       => null,
            'synonyms'       => [],
            'synopsis'       => null,
            'year'           => 1988,
            'genres'         => [],
            'rating'         => null,
            'vote_count'     => null,
            'poster_url'     => null,
            'fanart_url'     => null,
            'episodes'       => 1,
            'media_type'     => 'movie',
            'status'         => 'finished_airing',
            'studio'         => null,
            'adult_rating'   => null,
            'episode_length' => null,
        ];

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);

        $this->assertSame('Akira', $result['original_name']);
        $this->assertSame('movie', $result['type']);
        $this->assertArrayNotHasKey('runtime_ticks', $result);
        $this->assertSame(1, $result['episodes']);
        // S-myanimelist-06: unresolved fields are ABSENT, never present-null.
        $this->assertArrayNotHasKey('overview', $result);
        $this->assertArrayNotHasKey('genres', $result);
        $this->assertArrayNotHasKey('studio', $result);
        $this->assertArrayNotHasKey('adult_rating', $result);
        $this->assertSame([], array_filter($result, static fn (mixed $v): bool => $v === null));
    }

    public function test_map_omits_zero_episode_count(): void
    {
        $parsed = [
            'id'             => 3,
            'title'          => 'Ongoing',
            'en_title'       => null,
            'ja_title'       => null,
            'synonyms'       => [],
            'synopsis'       => null,
            'year'           => null,
            'genres'         => [],
            'rating'         => null,
            'vote_count'     => null,
            'poster_url'     => null,
            'fanart_url'     => null,
            'episodes'       => 0,
            'media_type'     => 'tv',
            'status'         => 'currently_airing',
            'studio'         => null,
            'adult_rating'   => null,
            'episode_length' => null,
        ];

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);

        $this->assertArrayNotHasKey('episodes', $result);
        $this->assertSame('Currently Airing', $result['status']);
        // S-myanimelist-06: zero is MAL's "unknown", so the key is dropped,
        // not carried out as a present-null.
        $this->assertSame([], array_filter($result, static fn (mixed $v): bool => $v === null || $v === [] || $v === ''));
    }

    /**
     * S-myanimelist-06 acceptance: a minimal source payload must yield a map
     * of ONLY the keys it resolves — every unresolved field absent, and no
     * present-null/''/[] entry anywhere (shared getDetails() law).
     */
    public function test_map_of_minimal_payload_carries_only_resolved_keys(): void
    {
        $json = '{"id":42,"title":"Only Title"}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);
        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);

        $this->assertSame(['title', 'original_name', 'mal_id', 'titles', 'external_ids'], array_keys($result));
        $this->assertSame('Only Title', $result['title']);
        $this->assertSame('Only Title', $result['original_name']);
        $this->assertSame(42, $result['mal_id']);
        $this->assertSame(['Only Title'], $result['titles']);
        // S-mal-025: mal_id is always present, and so is its canonical
        // external_ids alias — the host's FieldMappers reads that slot, and
        // the string map is its required shape.
        $this->assertSame(['mal_id' => '42'], $result['external_ids']);

        foreach (
            [
                'overview', 'year', 'genres', 'rating', 'vote_count', 'poster_url',
                'fanart_url', 'episodes', 'type', 'status', 'runtime_ticks', 'studio',
                'adult_rating',
                // S-mal-025 aliases: each is absent exactly when its source key is.
                'backdrop_url', 'runtime', 'official_rating', 'imdb_rating', 'imdb_votes',
            ] as $key
        ) {
            $this->assertArrayNotHasKey($key, $result);
        }

        // Two-sided law guard: no false-empty value survives, whatever the key.
        $this->assertSame([], array_filter(
            $result,
            static fn (mixed $v): bool => $v === null || $v === '' || $v === []
        ));
    }

    // -------------------------------------------------------------------------
    // mapType
    // -------------------------------------------------------------------------

    #[DataProvider('typeProvider')]
    public function test_maps_media_type(?string $input, ?string $expected): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'mapType', [$input]);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function typeProvider(): array
    {
        return [
            'tv'        => ['tv', 'tv'],
            'movie'     => ['movie', 'movie'],
            'ova'       => ['ova', 'ova'],
            'special'   => ['special', 'special'],
            'ona'       => ['ona', 'ona'],
            'music'     => ['music', 'music'],
            'uppercase' => ['TV', 'tv'],
            'unknown passthrough lowercased' => ['unknown', 'unknown'],
            'null'      => [null, null],
            'empty'     => ['', null],
        ];
    }

    // -------------------------------------------------------------------------
    // mapStatus
    // -------------------------------------------------------------------------

    #[DataProvider('statusProvider')]
    public function test_maps_status_to_phlix_vocabulary(?string $input, ?string $expected): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'mapStatus', [$input]);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function statusProvider(): array
    {
        return [
            'finished'   => ['finished_airing', 'Finished'],
            'airing'     => ['currently_airing', 'Currently Airing'],
            'upcoming'   => ['not_yet_aired', 'Upcoming'],
            'uppercase'  => ['FINISHED_AIRING', 'Finished'],
            'unknown'    => ['something_else', null],
            'null'       => [null, null],
            'empty'      => ['', null],
        ];
    }

    // -------------------------------------------------------------------------
    // mapRuntimeTicks
    // -------------------------------------------------------------------------

    #[DataProvider('runtimeProvider')]
    public function test_maps_runtime_ticks(?int $seconds, ?int $expected): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'mapRuntimeTicks', [$seconds]);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{int|null, int|null}>
     */
    public static function runtimeProvider(): array
    {
        return [
            '24 minutes' => [1440, 1440 * 10_000_000],
            'one second' => [1, 10_000_000],
            'zero'       => [0, null],
            'negative'   => [-5, null],
            'null'       => [null, null],
            // PG-176: PHP_INT_MAX * TICKS_PER_SECOND overflows to float, and
            // the strict `: ?int` return type then raises TypeError on the
            // unclamped path — the clamp must yield null instead. The
            // boundary row pins that the largest SAFE seconds value still
            // converts exactly (the clamp is > intdiv, not >=).
            'overflow' => [PHP_INT_MAX, null],
            'max safe boundary' => [
                intdiv(PHP_INT_MAX, 10_000_000),
                intdiv(PHP_INT_MAX, 10_000_000) * 10_000_000,
            ],
        ];
    }

    /**
     * PG-176 end-to-end: a details payload whose average_episode_duration is a
     * numeric string beyond the plausible range is refused outright by
     * parseAnimeResponse()'s bounded-int gate (S-mal-010 /
     * phlix-myanimelist-012 — the former saturating is_numeric cast to
     * PHP_INT_MAX is gone), and the full parse → mapToMetadataReturn chain
     * then OMITS runtime_ticks entirely (S-myanimelist-06: absent, never
     * present-null) — never the float overflow escaping the strict int
     * return type as a TypeError.
     */
    public function test_saturating_episode_duration_omits_runtime(): void
    {
        $json = '{"id":3,"title":"Huge Runtime","average_episode_duration":"10000000000000000000"}';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true);

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);
        $this->assertNull($parsed['episode_length']);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);

        $this->assertArrayNotHasKey('runtime_ticks', $result);
    }

    /**
     * PG-178: the recorded back-off is slept out on the INJECTED clock, not
     * wall time. A fake clock + recording timerSleep prove the exact virtual
     * delay was honored, the deadline cleared, and the next-request stamp
     * moved — zero real sleeping is pinned by construction: every delay the
     * limiter could take goes through the recording seam, so the test itself
     * executes no wall sleep at all (no wall-time threshold assert needed).
     */
    public function test_enforce_rate_limit_waits_out_recorded_back_off(): void
    {
        $provider = $this->makeProvider();

        // 1_760_000_000.25 and +0.25 are exact IEEE-754 values — the virtual
        // arithmetic below needs no float delta. The base value itself is an
        // opaque reading of the monotonic clock, not an epoch instant.
        $now = 1_760_000_000.25;
        /** @var list<float> $sleeps */
        $sleeps = [];
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$now, &$sleeps): void {
            $sleeps[] = $seconds;
            $now += $seconds;
        });

        // Record a short back-off, then assert enforceRateLimit sleeps it out
        // on the fake clock and clears the deadline.
        $reflection = new \ReflectionClass(MyanimelistTransport::class);
        $prop = $reflection->getProperty('retryAfterUntil');
        $prop->setAccessible(true);
        $prop->setValue($this->transportOf($provider), 1_760_000_000.5);

        $this->invokePrivate($provider, 'enforceRateLimit', []);

        // Honored exactly: one virtual sleep of the remaining 0.25s, clock at
        // the deadline — a second (rate-interval) sleep, none, or a fake sleep
        // of the wrong length all land red here.
        $this->assertSame([0.25], $sleeps, 'must sleep out exactly the recorded back-off on the injected clock');
        $this->assertSame(1_760_000_000.5, $now);
        // And cleared the back-off so it is not re-applied next call.
        $this->assertSame(0.0, $prop->getValue($this->transportOf($provider)));
        // The next-request stamp moved with the (fake) clock.
        $this->assertSame(
            1_760_000_000.5,
            $this->readPrivate($provider, 'lastRequestTimestamp'),
            'lastRequestTimestamp must be stamped from the injected clock',
        );
    }

    // -------------------------------------------------------------------------
    // setLogger
    // -------------------------------------------------------------------------

    public function test_set_logger_accepts_psr_logger(): void
    {
        $provider = $this->makeProvider();
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);

        $provider->setLogger($logger);

        // Real contract: setLogger() retains the injected PSR-3 logger so the
        // request paths can emit through it later. Assert identity of the stored
        // private property rather than the vacuous "the call did not throw".
        $this->assertSame(
            $logger,
            $this->readPrivate($provider, 'logger'),
            'setLogger() must store the injected logger instance',
        );
    }

    // -------------------------------------------------------------------------
    // onDisable
    // -------------------------------------------------------------------------

    public function test_on_disable_clears_cache(): void
    {
        $provider = $this->makeProvider();

        // Populate the cache via reflection
        $reflection = new \ReflectionClass(MyanimelistTransport::class);
        $cacheProp = $reflection->getProperty('cache');
        $cacheProp->setAccessible(true);
        $cacheProp->setValue($this->transportOf($provider), ['test' => ['data' => 'value']]);

        $provider->onDisable();

        $this->assertSame([], $cacheProp->getValue($this->transportOf($provider)));
    }

    // -------------------------------------------------------------------------
    // scoreCandidateTitles (private helper)
    // -------------------------------------------------------------------------

    #[DataProvider('scoreCandidateTitlesProvider')]
    public function test_score_candidate_titles(array $titles, string $queryLower, int $queryLen, int $expected): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'scoreCandidateTitles', [$titles, $queryLower, $queryLen]);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<int, string>, string, int, int}>
     */
    public static function scoreCandidateTitlesProvider(): array
    {
        return [
            'exact match returns -1' => [
                ['One Piece', 'ONe PIece'],
                'one piece',
                9,
                -1,
            ],
            'prefix match scores 800 minus length diff' => [
                ['One Piece TV'],
                'one piece',
                9,
                800 - 3, // title is 12, query is 9, diff is 3
            ],
            'prefix match longer title better' => [
                ['One Piece anime', 'One Piece TV'],
                'one piece',
                9,
                797, // 'One Piece TV' (12 chars): 800-3=797 beats 'One Piece anime' (13 chars): 800-4=796
            ],
            'contains match scores 600 minus length diff' => [
                ['Dragon One Piece'],
                'one piece',
                9,
                593, // title 16 vs query 9 = diff 7, so 600-7=593
            ],
            'no match returns 0' => [
                ['Totally Different'],
                'one piece',
                9,
                0,
            ],
            'empty titles returns 0' => [
                [],
                'one piece',
                9,
                0,
            ],
            // PG-172: scoring was one-directional — only title-starts-with /
            // title-contains-query counted. A candidate that is itself a
            // prefix of the query (the classic sequel case: searching
            // "One Piece TV" against the registered title "One Piece") scored
            // zero and lost the lookup. The mirrored bands fix that; an EMPTY
            // title is never a reverse prefix of anything, so it stays 0.
            'reverse prefix: query starts with title' => [
                ['One Piece'],
                'one piece tv',
                12,
                797, // 800 - |12 - 9|
            ],
            'reverse contains: title inside query' => [
                ['Bebop'],
                'cowboy bebop',
                12,
                593, // 600 - |12 - 5|
            ],
            'empty title never matches (forward or reverse)' => [
                [''],
                'one piece',
                9,
                0,
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // fetchAnimeDetails (private, via probe)
    // -------------------------------------------------------------------------

    public function test_fetch_anime_details_returns_null_on_http_failure(): void
    {
        // Build provider with probe that returns null (HTTP failure)
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return null;
            }
        };

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('fetchAnimeDetails');
        $method->setAccessible(true);

        $result = $method->invoke($provider, 1);
        $this->assertNull($result);
    }

    public function test_fetch_anime_details_returns_parsed_response(): void
    {
        $expectedData = [
            'id' => 5,
            'title' => 'Test Anime',
            'main_picture' => ['large' => 'large.jpg', 'medium' => 'med.jpg'],
        ];

        $provider = new class(['client_id' => 'test-id'], $expectedData) extends MyanimelistMetadataProvider {
            private array $probeData;

            public function __construct(array $settings, array $probeData)
            {
                parent::__construct($settings);
                $this->probeData = $probeData;
            }

            protected function httpGetJson(string $url): ?array
            {
                return $this->probeData;
            }
        };

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('fetchAnimeDetails');
        $method->setAccessible(true);

        $result = $method->invoke($provider, 5);
        $this->assertIsArray($result);
        $this->assertSame(5, $result['id']);
        $this->assertSame('Test Anime', $result['title']);
    }

    // -------------------------------------------------------------------------
    // getHttpClient (private, via reflection)
    // -------------------------------------------------------------------------

    public function test_get_http_client_creates_client_on_first_call(): void
    {
        $provider = $this->makeProvider();
        // Construction is regime-gated (phlix-myanimelist-004): the hooked
        // regime is the only topology allowed to build the pool.
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);

        $reflection = new \ReflectionClass($provider);
        $httpClientProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $httpClientProp->setAccessible(true);

        // Should be null initially
        $this->assertNull($httpClientProp->getValue($this->transportOf($provider)));

        $method = $reflection->getMethod('getHttpClient');
        $method->setAccessible(true);

        $client = $method->invoke($provider);

        // Should now be a Client instance
        $this->assertInstanceOf(\Workerman\Http\Client::class, $client);

        // Second call should return same instance (cached)
        $client2 = $method->invoke($provider);
        $this->assertSame($client, $client2);
    }

    // -------------------------------------------------------------------------
    // recordRetryAfterFromResponse (private)
    // -------------------------------------------------------------------------

    public function test_record_retry_after_from_response_parses_retry_after_header(): void
    {
        $provider = $this->makeProvider();
        // Fixed monotonic fake base: the deadline records onto the clock seam,
        // so the math below is exact (S-myanimelist-03).
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $retryAfterProp->setValue($this->transportOf($provider), 0.0);

        $method = $reflection->getMethod('recordRetryAfterFromResponse');
        $method->setAccessible(true);

        // Create a mock response with Retry-After header
        $response = new \Workerman\Http\Response(200, ['Retry-After' => '5'], '');

        $method->invoke($provider, $response);

        // 5 seconds from the fake base, recorded on the monotonic base.
        $this->assertSame(1005.0, $retryAfterProp->getValue($this->transportOf($provider)));
    }

    public function test_record_retry_after_uses_default_when_no_retry_after_header(): void
    {
        $provider = $this->makeProvider();
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);

        $retryAfterProp->setValue($this->transportOf($provider), 0.0);

        $method = $reflection->getMethod('recordRetryAfterFromResponse');
        $method->setAccessible(true);

        // Response with no Retry-After header
        $response = new \Workerman\Http\Response(200, [], '');

        $method->invoke($provider, $response);

        // Default RATE_LIMIT_INTERVAL_SEC (1.0) from the fake base, exactly.
        $this->assertSame(1001.0, $retryAfterProp->getValue($this->transportOf($provider)));
    }

    public function test_record_retry_after_does_not_decrease_existing_backoff(): void
    {
        $provider = $this->makeProvider();
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);

        // Set a long backoff on the same monotonic base
        $longBackoff = 1300.0;
        $retryAfterProp->setValue($this->transportOf($provider), $longBackoff);

        $method = $reflection->getMethod('recordRetryAfterFromResponse');
        $method->setAccessible(true);

        // Response with short Retry-After
        $response = new \Workerman\Http\Response(200, ['Retry-After' => '1'], '');

        $method->invoke($provider, $response);

        // Should NOT have decreased the backoff
        $this->assertSame($longBackoff, $retryAfterProp->getValue($this->transportOf($provider)));
    }

    public function test_record_retry_after_clamps_absurdly_large_headers(): void
    {
        $provider = $this->makeProvider();
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $retryAfterProp->setValue($this->transportOf($provider), 0.0);

        $method = $reflection->getMethod('recordRetryAfterFromResponse');
        $method->setAccessible(true);

        // A year in seconds: far beyond any sane back-off window.
        $response = new \Workerman\Http\Response(429, ['Retry-After' => '3153600000'], '');

        $method->invoke($provider, $response);

        // Clamped to MAX_RETRY_AFTER_SEC (300): parked ~5 minutes on the fake
        // base (1000 + 300 = 1300), never a century.
        $this->assertSame(1300.0, $retryAfterProp->getValue($this->transportOf($provider)));
    }

    public function test_record_retry_after_falls_back_on_non_finite_header_values(): void
    {
        $provider = $this->makeProvider();
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $retryAfterProp->setValue($this->transportOf($provider), 0.0);

        $method = $reflection->getMethod('recordRetryAfterFromResponse');
        $method->setAccessible(true);

        // is_numeric('1e999') is true and (float)'1e999' overflows to INF —
        // the old code recorded retryAfterUntil = INF (Timer::sleep(INF)).
        $response = new \Workerman\Http\Response(503, ['Retry-After' => '1e999'], '');

        $method->invoke($provider, $response);

        $newValue = $retryAfterProp->getValue($this->transportOf($provider));
        $this->assertFinite($newValue);
        // Non-finite values fall back to the default RATE_LIMIT_INTERVAL_SEC
        // (1.0) from the fake base, exactly.
        $this->assertSame(1001.0, $newValue);
    }

    // -------------------------------------------------------------------------
    // Monotonic clock base: deadline math survives clock steps
    // (S-myanimelist-03 / phlix-myanimelist-033)
    // -------------------------------------------------------------------------

    /**
     * The HTTP-date Retry-After branch is the one place an ABSOLUTE wall
     * instant meets the monotonic base: the distance must be measured
     * epoch-to-epoch at parse time and only then bridged onto the clock base.
     * A fake base far from the epoch (hrtime-style small origin) makes a
     * mixed-base mistake arithmetic-convincing: pre-fix math computed
     * timestamp - fake-base(1000) ≈ 1.7e9, clamped to MAX_RETRY_AFTER_SEC,
     * landing the deadline at exactly 1300.0 instead of ≈ 1090.
     */
    public function test_retry_after_http_date_records_distance_on_monotonic_base(): void
    {
        $provider = $this->makeProvider();
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $retryAfterProp->setValue($this->transportOf($provider), 0.0);

        $method = $reflection->getMethod('recordRetryAfterFromResponse');
        $method->setAccessible(true);

        $header = (new \DateTimeImmutable('now +90 seconds', new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::RFC7231);
        $response = new \Workerman\Http\Response(503, ['Retry-After' => $header], '');

        $method->invoke($provider, $response);

        // ~90s remaining, bridged onto the fake base: deadline ≈ 1000 + 90.
        // The ±1.5s window only absorbs RFC7231 second-truncation at header
        // build; the pre-fix 1300.0 clamp value is far outside it.
        $newValue = $retryAfterProp->getValue($this->transportOf($provider));
        $this->assertGreaterThan(1087.5, $newValue);
        $this->assertLessThan(1091.5, $newValue);
    }

    /**
     * Backward step of the measured base (what an NTP correction looks like
     * to a wall clock): a recorded back-off deadline must HOLD single-base
     * math — reserve the original deadline, and keep the inter-request
     * window anchored to the reserved slot, never to the stepped-down now.
     */
    public function test_backwards_clock_step_still_holds_rate_limit_window(): void
    {
        $provider = $this->makeProvider();

        $now = 1000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
            // Consumes nothing: the caller controls $now, so every assertion
            // sees the same stepped base.
        });

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $lastReqProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('lastRequestTimestamp');
        $lastReqProp->setAccessible(true);
        $lastReqProp->setValue($this->transportOf($provider), 0.0);

        $record = $reflection->getMethod('recordRetryAfterFromResponse');
        $record->setAccessible(true);
        $record->invoke($provider, new \Workerman\Http\Response(429, ['Retry-After' => '300'], ''));
        $this->assertSame(1300.0, $retryAfterProp->getValue($this->transportOf($provider)));

        $enforce = $reflection->getMethod('enforceRateLimit');
        $enforce->setAccessible(true);

        // Step the base BACKWARD by 300s, then enforce.
        $now = 700.0;
        $enforce->invoke($provider);

        // wait = 1300 - 700: the deadline held on the base, it did not
        // collapse to the stepped-down now.
        $this->assertSame([600.0], $sleeps);
        $this->assertSame(1300.0, $lastReqProp->getValue($this->transportOf($provider)));
        // Deadline was observed and consumed by this caller → cleared.
        $this->assertSame(0.0, $retryAfterProp->getValue($this->transportOf($provider)));

        // Second call on the stepped base: the inter-request window runs from
        // the RESERVED slot (1300), so a backward step cannot launder it —
        // wait = 1301 - 700.
        $enforce->invoke($provider);
        $this->assertSame([600.0, 601.0], $sleeps);
        $this->assertSame(1301.0, $lastReqProp->getValue($this->transportOf($provider)));
    }

    /**
     * Forward step of the measured base: only the genuinely remaining slice
     * of the deadline is slept, still computed single-base.
     */
    public function test_forwards_clock_step_shortens_only_the_genuine_remaining_wait(): void
    {
        $provider = $this->makeProvider();

        $now = 1000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $reflection = new \ReflectionClass($provider);
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $lastReqProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('lastRequestTimestamp');
        $lastReqProp->setAccessible(true);
        $lastReqProp->setValue($this->transportOf($provider), 0.0);

        $record = $reflection->getMethod('recordRetryAfterFromResponse');
        $record->setAccessible(true);
        $record->invoke($provider, new \Workerman\Http\Response(429, ['Retry-After' => '300'], ''));
        $this->assertSame(1300.0, $retryAfterProp->getValue($this->transportOf($provider)));

        $enforce = $reflection->getMethod('enforceRateLimit');
        $enforce->setAccessible(true);

        // Step FORWARD by 250s: 50s genuinely remain on the deadline.
        $now = 1250.0;
        $enforce->invoke($provider);
        $this->assertSame([50.0], $sleeps);
        $this->assertSame(1300.0, $lastReqProp->getValue($this->transportOf($provider)));
        $this->assertSame(0.0, $retryAfterProp->getValue($this->transportOf($provider)));

        // Next window runs from the reserved slot: wait = 1301 - 1250.
        $enforce->invoke($provider);
        $this->assertSame([50.0, 51.0], $sleeps);
    }

    /**
     * Inter-request window across both step directions with no back-off in
     * effect: elapsed ≥ interval after a forward step sleeps nothing; a
     * later backward step must NOT let the window be re-slept from scratch —
     * it still runs from the last reserved slot.
     */
    public function test_inter_request_window_survives_clock_steps(): void
    {
        $provider = $this->makeProvider();

        $now = 1000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $reflection = new \ReflectionClass($provider);
        $lastReqProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('lastRequestTimestamp');
        $lastReqProp->setAccessible(true);
        $lastReqProp->setValue($this->transportOf($provider), 0.0);

        $enforce = $reflection->getMethod('enforceRateLimit');
        $enforce->setAccessible(true);

        // First request on a virgin limiter: slot reserved at now, no sleep.
        $enforce->invoke($provider);
        $this->assertSame(1000.0, $lastReqProp->getValue($this->transportOf($provider)));
        $this->assertSame([], $sleeps);

        // Forward step past the window: nothing owed.
        $now = 1020.0;
        $enforce->invoke($provider);
        $this->assertSame(1020.0, $lastReqProp->getValue($this->transportOf($provider)));
        $this->assertSame([], $sleeps);

        // Backward step inside the freshly reserved window: the wait runs
        // from the reserved slot (1021), not from a re-anchored interval.
        $now = 1019.5;
        $enforce->invoke($provider);
        $this->assertSame([1.5], $sleeps);
        $this->assertSame(1021.0, $lastReqProp->getValue($this->transportOf($provider)));
    }

    // -------------------------------------------------------------------------
    // adult_rating surfacing (M-MYANIMELIST-08)
    // -------------------------------------------------------------------------

    public function test_detail_rating_surfaces_as_adult_rating(): void
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode('{"id":5,"title":"Adult Title","rating":"r-17"}', true);

        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($this->makeProvider(), 'parseAnimeResponse', [$decoded]);
        $this->assertSame('r-17', $parsed['adult_rating']);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate($this->makeProvider(), 'mapToMetadataReturn', [$parsed]);
        $this->assertSame('r-17', $result['adult_rating']);
    }

    public function test_absent_empty_or_non_string_rating_yields_null_adult_rating(): void
    {
        $provider = $this->makeProvider();

        /** @var array<string, mixed> $noRating */
        $noRating = json_decode('{"id":6,"title":"No Rating"}', true);
        $this->assertNull($this->readAdultRating($provider, $noRating));

        /** @var array<string, mixed> $emptyRating */
        $emptyRating = json_decode('{"id":7,"title":"Empty","rating":""}', true);
        $this->assertNull($this->readAdultRating($provider, $emptyRating));

        /** @var array<string, mixed> $numericRating */
        $numericRating = json_decode('{"id":8,"title":"Numeric","rating":17}', true);
        $this->assertNull($this->readAdultRating($provider, $numericRating));
    }

    /**
     * Parse a raw details JSON array and read its internal adult_rating key.
     *
     * @param array<string, mixed> $raw
     */
    private function readAdultRating(MyanimelistMetadataProvider $provider, array $raw): ?string
    {
        /** @var array<string, mixed> $parsed */
        $parsed = $this->invokePrivate($provider, 'parseAnimeResponse', [$raw]);
        /** @var string|null $adultRating */
        $adultRating = $parsed['adult_rating'];

        return $adultRating;
    }

    // -------------------------------------------------------------------------
    // lookup (public, comprehensive path testing)
    // -------------------------------------------------------------------------

    public function test_lookup_with_valid_filename_returns_metadata(): void
    {
        $detail = json_encode([
            'id' => 1,
            'title' => 'Cowboy Bebop',
            'main_picture' => ['large' => 'https://cdn.myanimelist.net/poster-l.jpg'],
            'alternative_titles' => ['en' => 'Cowboy Bebop', 'ja' => 'カウボーイビバップ'],
            'start_date' => '1998-04-03',
            'synopsis' => 'In the year 2071...',
            'mean' => 8.75,
            'num_scoring_users' => 900000,
            'genres' => [['id' => 1, 'name' => 'Action'], ['id' => 24, 'name' => 'Sci-Fi']],
            'num_episodes' => 26,
            'media_type' => 'tv',
            'status' => 'finished_airing',
            'studios' => [['id' => 14, 'name' => 'Sunrise']],
            'average_episode_duration' => 1440,
        ], JSON_UNESCAPED_UNICODE) ?: '{}';

        $searchResponse = new \Workerman\Http\Response(200, [], json_encode([
            'data' => [['node' => ['id' => 1, 'title' => 'Cowboy Bebop', 'alternative_titles' => []]]],
        ]) ?: '{}');
        $detailResponse = new \Workerman\Http\Response(200, [], $detail);

        // Build a provider that uses a fake HTTP client so no real network calls are made.
        $provider = new class(['client_id' => 'test-id'], $searchResponse, $detailResponse) extends MyanimelistMetadataProvider {
            private \Workerman\Http\Response $searchResponse;
            private \Workerman\Http\Response $detailResponse;

            public function __construct(array $settings, \Workerman\Http\Response $searchResponse, \Workerman\Http\Response $detailResponse)
            {
                parent::__construct($settings);
                $this->searchResponse = $searchResponse;
                $this->detailResponse = $detailResponse;
            }

            protected function httpGetJson(string $url): ?array
            {
                if (str_contains($url, '/anime?q=')) {
                    // Search endpoint
                    $body = $this->searchResponse->getBody()->getContents();
                    /** @var mixed $decoded */
                    $decoded = json_decode($body, true);
                    return is_array($decoded) ? $decoded : null;
                }
                // Detail endpoint
                $body = $this->detailResponse->getBody()->getContents();
                /** @var mixed $decoded */
                $decoded = json_decode($body, true);
                return is_array($decoded) ? $decoded : null;
            }
        };

        $result = $provider->lookup('/anime/Cowboy Bebop S01E01.mkv');

        $this->assertNotSame([], $result);
        $this->assertSame('Cowboy Bebop', $result['title']);
        $this->assertSame(1, $result['mal_id']);
    }

    public function test_lookup_when_search_returns_no_results(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return ['data' => []];
            }
        };

        $result = $provider->lookup('/anime/Nonexistent_Anime_xyz123.mkv');

        $this->assertSame([], $result);
    }

    /**
     * findIdByTitle with an empty or whitespace-only string returns null.
     * This exercises line 386-387.
     */
    public function test_find_id_by_title_returns_null_for_empty_string(): void
    {
        $provider = $this->makeProvider();

        $this->assertNull($provider->findIdByTitle(''));
        $this->assertNull($provider->findIdByTitle('   '));
        $this->assertNull($provider->findIdByTitle("\t\n"));
    }

    /**
     * Best-match floor, door half (phlix-myanimelist-011): a query shorter
     * than MIN_QUERY_LENGTH (2 characters after trim, counted with mb_strlen
     * per phlix-myanimelist-036) is refused before any
     * HTTP request, mirroring the guard the deprecated filename path has
     * always applied in extractAnimeName(). Two-sided: the 1-char 'g' that
     * used to score 783 against "Ghost in the Shell" via the prefix band is
     * now null, while legitimate 2-char queries still reach the scorer.
     */
    public function test_find_id_by_title_refuses_one_character_queries(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            /** @var array<int, string> */
            public array $queries = [];

            /**
             * @param array<string, mixed> $settings
             */
            public function __construct(array $settings)
            {
                parent::__construct($settings);
            }

            protected function httpGetJson(string $url): ?array
            {
                $this->queries[] = $url;

                return ['data' => [
                    ['node' => ['id' => 20, 'title' => 'Ghost in the Shell', 'alternative_titles' => []]],
                ]];
            }
        };

        // The finding's headline case: 'g' bound "Ghost in the Shell" with
        // confidence. It must now be null AND must never touch transport.
        $this->assertNull($provider->findIdByTitle('g'));
        $this->assertSame([], $provider->queries);

        // Boundary, other side: the 2-char prefix of the same title passes
        // the door and still wins via the prefix band (800 - 16 = 784).
        $this->assertSame(20, $provider->findIdByTitle('gh'));
        $this->assertCount(1, $provider->queries);
    }

    /**
     * lookup returns empty array when fetchAnimeDetails returns null
     * (anime found by ID but details request fails).
     * This exercises line 488-490.
     */
    public function test_lookup_returns_empty_when_fetch_anime_details_fails(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                if (str_contains($url, '/anime?q=')) {
                    // Search returns an ID
                    return ['data' => [['node' => ['id' => 1, 'title' => 'Test', 'alternative_titles' => []]]]];
                }
                // Details fails
                return null;
            }
        };

        $result = $provider->lookup('/anime/Test Anime S01E01.mkv');

        $this->assertSame([], $result);
    }

    // -------------------------------------------------------------------------
    // getImages (public, via direct call - coverage note)
    // -------------------------------------------------------------------------
    // NOTE: The provider's getImages() method calls adapter()->getImages(), but
    // MyanimelistMetadataProviderAdapter is 'final' so it cannot be easily mocked
    // or subclassed in tests. The inner loop (lines 349-366) is exercised
    // indirectly through the adapter tests, but not directly in isolation.
    // This is a known limitation given the final class constraint.

    // -------------------------------------------------------------------------
    // adapter() (private, via reflection)
    // -------------------------------------------------------------------------

    public function test_adapter_returns_same_instance_on_repeated_calls(): void
    {
        $provider = $this->makeProvider();

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('adapter');
        $method->setAccessible(true);

        $adapter1 = $method->invoke($provider);
        $adapter2 = $method->invoke($provider);

        $this->assertSame($adapter1, $adapter2);
    }

    // -------------------------------------------------------------------------
    // getImages (public, via provider - tests the inner loop processing)
    // -------------------------------------------------------------------------

    /**
     * Test that getImages() processes adapter response correctly.
     *
     * This tests the provider's getImages method through a probe subclass
     * that returns properly structured metadata with poster_url and fanart_url.
     * The adapter returns images in format ['poster' => [['url' => ...]]] and
     * the provider's inner loop processes these entries.
     */
    public function test_get_images_processes_adapter_response_with_poster_and_fanart(): void
    {
        // Build provider with probe that returns metadata with both poster and fanart
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                // Return data that will result in both poster_url and fanart_url
                return [
                    'id'           => 1,
                    'title'        => 'Test Anime',
                    'main_picture' => ['large' => 'https://example.com/poster.jpg', 'medium' => 'https://example.com/poster-med.jpg'],
                    'pictures'     => [['large' => 'https://example.com/fanart.jpg', 'medium' => 'https://example.com/fanart-med.jpg']],
                ];
            }
        };

        // Call the public getImages method directly on the provider
        $result = $provider->getImages('1');

        // Verify the images are correctly processed
        $this->assertNotSame([], $result, 'getImages should return non-empty result');
        $this->assertArrayHasKey('poster', $result);
        $this->assertArrayHasKey('fanart', $result);
        $this->assertSame('https://example.com/poster.jpg', $result['poster'][0]['url']);
        $this->assertSame('https://example.com/fanart.jpg', $result['fanart'][0]['url']);
    }

    /**
     * Test getImages with only poster (no fanart).
     * Covers the case where only main_picture is available.
     */
    public function test_get_images_with_poster_only(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return [
                    'id'           => 2,
                    'title'        => 'Anime Without Fanart',
                    'main_picture' => ['large' => 'https://example.com/poster2.jpg'],
                    'pictures'     => [],
                ];
            }
        };

        $result = $provider->getImages('2');

        $this->assertArrayHasKey('poster', $result);
        $this->assertArrayNotHasKey('fanart', $result);
        $this->assertSame('https://example.com/poster2.jpg', $result['poster'][0]['url']);
    }

    /**
     * Test getImages with only fanart (no poster).
     * Covers the case where only additional pictures are available.
     */
    public function test_get_images_with_fanart_only(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return [
                    'id'           => 3,
                    'title'        => 'Anime Without Poster',
                    'main_picture' => null,
                    'pictures'     => [['large' => 'https://example.com/fanart3.jpg', 'medium' => 'https://example.com/fanart3-med.jpg']],
                ];
            }
        };

        $result = $provider->getImages('3');

        $this->assertArrayNotHasKey('poster', $result);
        $this->assertArrayHasKey('fanart', $result);
        $this->assertSame('https://example.com/fanart3.jpg', $result['fanart'][0]['url']);
    }

    /**
     * Test getImages returns empty array when neither poster nor fanart available.
     */
    public function test_get_images_returns_empty_when_no_images(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                return [
                    'id'           => 4,
                    'title'        => 'No Images Anime',
                    'main_picture' => null,
                    'pictures'     => [],
                ];
            }
        };

        $result = $provider->getImages('4');

        $this->assertSame([], $result);
    }

    /**
     * Test that getImages skips entries with empty url in the inner loop.
     * This exercises the continue at line 352-353.
     */
    public function test_get_images_skips_entries_with_empty_url(): void
    {
        // Create a provider subclass that returns adapter data with malformed entries
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                // Return data with main_picture but the adapter will return
                // structure that causes the provider's inner loop to encounter empty urls
                return [
                    'id'           => 5,
                    'title'        => 'Test',
                    'main_picture' => ['large' => ''], // empty URL in main_picture
                    'pictures'     => [],
                ];
            }
        };

        $result = $provider->getImages('5');

        // With empty poster_url, getImages should return empty
        $this->assertSame([], $result);
    }

    // -------------------------------------------------------------------------
    // scoreCandidateTitles - additional edge cases
    // -------------------------------------------------------------------------

    /**
     * Test scoreCandidateTitles with Japanese characters in query.
     */
    public function test_score_candidate_titles_with_japanese_query(): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'scoreCandidateTitles', [
            ['スラムダンク', 'Slam Dunk'],
            'すラムダンク', // Different capitalization
            6,
        ]);

        // Should not be exact match, but could be prefix or contains match
        $this->assertGreaterThanOrEqual(0, $result);
    }

    /**
     * Test scoreCandidateTitles with empty query.
     * An empty query matches as a prefix of any title (empty string is at the start).
     */
    public function test_score_candidate_titles_with_empty_query(): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'scoreCandidateTitles', [
            ['One Piece', 'Two Piece'],
            '',
            0,
        ]);

        // Empty string is technically a prefix of any string, scoring 800 - |0 - title_len|
        // For 'One Piece' (9 chars): 800 - 9 = 791
        $this->assertSame(791, $result);
    }

    // -------------------------------------------------------------------------
    // extractAnimeName - additional patterns
    // -------------------------------------------------------------------------

    /**
     * Test extractAnimeName with anime that has hyphens and underscores.
     * Note: hyphens are NOT converted to spaces by the code.
     */
    public function test_extract_anime_name_with_special_characters(): void
    {
        // Test with anime that has hyphens and underscores
        // Note: hyphens remain as hyphens (only dots are converted to spaces)
        $result = $this->invokePrivate($this->makeProvider(), 'extractAnimeName', [
            '/anime/Attack-on-Titan_S04E15[1080p].mkv',
        ]);
        // The code does not convert hyphens to spaces, so we expect the hyphen to remain
        $this->assertSame('Attack-on-Titan', $result);
    }

    /**
     * Test extractAnimeName with anime that has no明显的 episode pattern.
     */
    public function test_extract_anime_name_without_episode_pattern(): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'extractAnimeName', [
            '/anime/Death Note BDrip.mkv',
        ]);
        $this->assertSame('Death Note BDrip', $result);
    }

    /**
     * Test extractAnimeName with group name in brackets at start.
     * The standalone-episode strip removes the " - 05" (digits trailing after
     * a separator), and the re-trim that follows detaches the dangling ' -'
     * the episode strip leaves behind — the query must carry no residue.
     */
    public function test_extract_anime_name_with_leading_group_tag(): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'extractAnimeName', [
            '[SubsPlease] My Hero Academia - 05 (720p).mkv',
        ]);
        $this->assertSame('My Hero Academia', $result);
    }

    /**
     * Test extractAnimeName with multiple dot-separated parts.
     */
    public function test_extract_anime_name_with_multiple_dots(): void
    {
        $result = $this->invokePrivate($this->makeProvider(), 'extractAnimeName', [
            'Demon Slayer.Kimetsu no Yaiba.S01E01.1080p.FHD',
        ]);
        $this->assertSame('Demon Slayer Kimetsu no Yaiba', $result);
    }

    // -------------------------------------------------------------------------
    // Constructor - clock property
    // -------------------------------------------------------------------------

    /**
     * The default clock must be the MONOTONIC base (S-myanimelist-03):
     * finite, non-decreasing, and — the discriminating part — NOT epoch-scale.
     * An hrtime-since-boot reading in seconds is orders of magnitude below
     * the current Unix epoch; a wall/microtime base would sit at or above it,
     * so the epoch-magnitude pin below convicts any regression to
     * microtime/time while staying hermetic (no timing thresholds).
     */
    public function test_constructor_sets_clock_closure(): void
    {
        $provider = $this->makeProvider();

        $reflection = new \ReflectionClass(MyanimelistTransport::class);
        $clockProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('clock');
        $clockProp->setAccessible(true);

        $clock = $clockProp->getValue($this->transportOf($provider));
        $this->assertIsCallable($clock);

        $first = $clock();
        // Ensure measurable progress between the two reads if the clock can
        // resolve at all; the assert below only needs non-decreasing order.
        usleep(1000);
        $second = $clock();

        $this->assertIsFloat($first);
        $this->assertIsFloat($second);
        $this->assertFinite($first);
        $this->assertFinite($second);
        $this->assertGreaterThanOrEqual($first, $second, 'monotonic clock must never step backward');

        // Non-epoch base: uptime-since-boot in seconds is far below "seconds
        // since 1970". This is the exact property the old wall-clock base
        // violated.
        $this->assertLessThan(
            (float) time(),
            $second,
            'clock base must be monotonic (hrtime), not seconds-since-epoch'
        );
    }

    // -------------------------------------------------------------------------
    // enforceRateLimit - second branch (no backoff, short elapsed time)
    // -------------------------------------------------------------------------

    /**
     * MAL-02/MAL-08: two callers interleaving across the yield each reserve a
     * distinct slot (no shared-slot burst), a newer back-off survives the
     * first caller's wake, and a throwing sleep is contained.
     */
    public function test_enforce_rate_limit_reserves_slot_before_yield_and_contains_sleep_throw(): void
    {
        $provider = $this->makeProvider();
        $now = 1_760_000_000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), 1_760_000_002.0);

        /** @var list<float> $sleeps */
        $sleeps = [];
        $nested = false;
        $self = $this;
        // First caller yields; while it sleeps a second caller enters and a
        // newer back-off is recorded.
        $provider->setTimerSleepForTest(static function (float $s) use (&$sleeps, &$nested, $self, $provider, $until): void {
            $sleeps[] = $s;
            if (!$nested) {
                $nested = true;
                $until->setValue($self->transportOf($provider), 1_760_000_009.0);
                $self->invokePrivate($provider, 'enforceRateLimit', []);
            }
        });
        $this->invokePrivate($provider, 'enforceRateLimit', []);

        $this->assertSame(2.0, $sleeps[0]);
        // Second caller: slot after the first's reservation, bounded by the newer deadline.
        $this->assertSame(9.0, $sleeps[1]);
        $this->assertSame(1_760_000_009.0, $last->getValue($this->transportOf($provider)));

        // Sleep that throws is contained.
        $provider->setTimerSleepForTest(static function (float $s): void {
            throw new \RuntimeException('boom');
        });
        $until->setValue($this->transportOf($provider), 0.0);
        $this->invokePrivate($provider, 'enforceRateLimit', []);
        $this->assertSame(1_760_000_010.0, $last->getValue($this->transportOf($provider)));
    }

    /**
     * Test enforceRateLimit when elapsed time is less than the rate limit
     * interval and there is no back-off. The method should sleep for the
     * remaining time and update lastRequestTimestamp.
     * This exercises the second branch of enforceRateLimit().
     */
    public function test_enforce_rate_limit_without_backoff_applies_delay(): void
    {
        $provider = $this->makeProvider();

        // Constant fake monotonic base — the interval math is exact, no
        // wall-time delta needed (S-myanimelist-03).
        $provider->setClockForTest(static fn(): float => 1000.0);

        $reflection = new \ReflectionClass(MyanimelistTransport::class);

        // Slot reserved at exactly the current reading (elapsed = 0).
        $lastReqProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('lastRequestTimestamp');
        $lastReqProp->setAccessible(true);
        $lastReqProp->setValue($this->transportOf($provider), 1000.0);

        // Track whether timerSleep was called
        $sleepCalled = false;
        $sleepDuration = 0.0;

        // Replace makeProvider's usleep-backed fake with a recording fake
        // via the visible seam (PG-178).
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleepCalled, &$sleepDuration): void {
            $sleepCalled = true;
            $sleepDuration = $seconds;
        });

        // Reset retryAfterUntil to 0 (no back-off)
        $retryAfterProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('retryAfterUntil');
        $retryAfterProp->setAccessible(true);
        $retryAfterProp->setValue($this->transportOf($provider), 0.0);

        $this->invokePrivate($provider, 'enforceRateLimit', []);

        $this->assertTrue($sleepCalled, 'timerSleep should have been called');
        $this->assertSame(1.0, $sleepDuration, 'Should sleep exactly RATE_LIMIT_INTERVAL_SEC on the fake base');
    }

    // -------------------------------------------------------------------------
    // requestAndWait - default path carries no request-level TLS option
    // -------------------------------------------------------------------------

    /**
     * Anti-phantom pin for the default path: the inert `verify_ssl` request
     * option must never be emitted (workerman/http-client reads no such key).
     * The TLS posture is owned solely by the client-constructor stream
     * context — see MyanimelistTransportTest's dialed-connection pins; this
     * test only proves request options stay free of the phantom key when
     * use_ssl_verification is true/unset.
     */
    public function test_get_http_client_with_default_ssl_settings_does_not_disable_verification(): void
    {
        $capturedOptions = [];
        $fakeClient = new class ($capturedOptions) extends \Workerman\Http\Client {
            /** @var array */
            private $captured;

            public function __construct(array &$capture)
            {
                $this->captured = &$capture;
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->captured = $options;
                if (isset($options['success'])) {
                    ($options['success'])(new \Workerman\Http\Response(200, [], '{}'));
                }
                return null;
            }
        };

        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);

        $reflection = new \ReflectionClass(MyanimelistTransport::class);
        $httpClientProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $httpClientProp->setAccessible(true);
        $httpClientProp->setValue($this->transportOf($provider), $fakeClient);

        // No-op the timing closures via the visible test seams (PG-178).
        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $this->invokePrivate($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

        // verify_ssl should NOT be present (default is SSL verification enabled)
        $this->assertArrayNotHasKey('verify_ssl', $capturedOptions, 'verify_ssl should not be set when using defaults');
    }

    // -------------------------------------------------------------------------
    // fetchAnimeMetadata - when parseAnimeResponse returns null (no id)
    // -------------------------------------------------------------------------

    /**
     * Test fetchAnimeMetadata when the MAL API response is valid JSON but
     * missing the 'id' field, causing parseAnimeResponse to return null.
     * This exercises lines 406-417 and 937-947.
     */
    public function test_fetch_anime_metadata_returns_empty_when_response_missing_id(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                // Valid JSON but missing 'id' field - parseAnimeResponse returns null
                return [
                    'title'   => 'Test Anime',
                    'mean'    => 8.5,
                ];
            }
        };

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('fetchAnimeMetadata');
        $method->setAccessible(true);

        $result = $method->invoke($provider, 1);

        $this->assertSame([], $result);
    }

    // -------------------------------------------------------------------------
    // search - adapter result with missing optional fields
    // -------------------------------------------------------------------------

    /**
     * Test search when the adapter returns a result with id and title but
     * no overview or poster_path (the else branches at lines 319-324 are skipped).
     * This exercises lines 309-329.
     */
    public function test_search_with_adapter_result_missing_optional_fields(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                if (str_contains($url, '/anime?q=')) {
                    return [
                        'data' => [['node' => ['id' => 999, 'title' => 'Test', 'alternative_titles' => []]]],
                    ];
                }
                // Details - return data with no synopsis or main_picture
                return [
                    'id'    => 999,
                    'title' => 'Test',
                ];
            }
        };

        $result = $provider->search('Test');

        $this->assertCount(1, $result);
        $this->assertSame('999', $result[0]['id']);
        $this->assertSame('Test', $result[0]['title']);
        $this->assertArrayNotHasKey('overview', $result[0]);
        $this->assertArrayNotHasKey('poster_path', $result[0]);
    }

    /**
     * S-mal-009 end-to-end pin (phlix-myanimelist-047): when the adapter
     * deliberately omits the title (details hop blips — the 029 stub row), the
     * MetadataSourceInterface search() wrapper must NOT re-materialize it as
     * `''`. The former `(string) ($row['title'] ?? '')` undid the absence one
     * frame later, and the host's asNullableString reads an empty string as
     * "has title". The key stays off the row all the way to the host.
     */
    public function test_search_wrapper_preserves_absent_title_on_details_blip(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                if (str_contains($url, '/anime?q=')) {
                    return [
                        'data' => [['node' => ['id' => 42, 'title' => 'Trigun', 'alternative_titles' => []]]],
                    ];
                }
                // Details hop blips (the transient-failure shape): no result.
                return null;
            }
        };

        $result = $provider->search('Trigun');

        $this->assertSame([['id' => '42']], $result);
        $this->assertArrayNotHasKey('title', $result[0]);
        $this->assertStringNotContainsString('Trigun', json_encode($result));
    }

    /**
     * Companion arm: a resolved details map whose MAL title is blank keeps the
     * row title-less through the wrapper too — the resolved overview still
     * rides, the query never leaks in as a placeholder.
     */
    public function test_search_wrapper_omits_title_when_details_title_blank(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            protected function httpGetJson(string $url): ?array
            {
                if (str_contains($url, '/anime?q=')) {
                    return [
                        'data' => [['node' => ['id' => 77, 'title' => 'Trigun', 'alternative_titles' => []]]],
                    ];
                }
                return [
                    'id' => 77,
                    'title' => '',
                    'synopsis' => 'A one-armed gunslinger.',
                ];
            }
        };

        $result = $provider->search('Trigun');

        $this->assertCount(1, $result);
        $this->assertSame('77', $result[0]['id']);
        $this->assertArrayNotHasKey('title', $result[0]);
        $this->assertSame('A one-armed gunslinger.', $result[0]['overview']);
        $this->assertStringNotContainsString('Trigun', json_encode($result));
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    /**
     * A representative full MAL anime-details JSON payload (Cowboy Bebop, id 1).
     */
    private static function fullDetailsJson(): string
    {
        return json_encode([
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
            'rating'                   => 'r',
        ], JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    // -------------------------------------------------------------------------
    // PG-171: disabled latch — the orphaned host registration goes inert
    // -------------------------------------------------------------------------

    /**
     * Build a provider whose transport is a counting LIVE probe: it answers a
     * perfectly matching MAL search payload and a fully parseable details
     * payload, and records every URL that reached it. Any entry in the
     * transport log after {@see onDisable()} is a request the disabled plugin
     * should never have made.
     *
     * The host-side vector this models: onEnable() registers the adapter with
     * the server's MetadataManager, whose provider map has NO removal API —
     * after disable the adapter object stays registered and keeps driving
     * this instance's two public bridge calls with its stored Client ID.
     */
    private function makeCountingProbeProvider(): MyanimelistMetadataProvider
    {
        $provider = new class (['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            /** @var list<string> URLs that reached the transport layer. */
            public array $transportUrls = [];

            protected function httpGetJson(string $url): ?array
            {
                $this->transportUrls[] = $url;

                if (str_contains($url, '/anime?q=')) {
                    return ['data' => [['node' => ['id' => 21, 'title' => 'Hellsing']]]];
                }

                return [
                    'id'           => 21,
                    'title'        => 'Hellsing',
                    'main_picture' => ['large' => 'https://cdn.myanimelist.net/images/hellsing.jpg'],
                    'pictures'     => [],
                ];
            }
        };

        return $provider;
    }

    /**
     * Control pin: before disable the bridge is fully live — the latch must
     * start open and only ever be closed by onDisable(), never by construction.
     */
    public function test_control_bridge_is_live_before_disable(): void
    {
        $provider = $this->makeCountingProbeProvider();

        $this->assertSame(21, $provider->findIdByTitle('Hellsing'));
        $this->assertNotSame([], $provider->fetchAnimeMetadata(21));
        $this->assertCount(2, $provider->transportUrls, 'live bridge must reach the transport');
    }

    public function test_find_id_by_title_is_inert_after_on_disable(): void
    {
        $provider = $this->makeCountingProbeProvider();
        $provider->onDisable();
        $provider->transportUrls = [];

        $this->assertNull($provider->findIdByTitle('Hellsing'));
        $this->assertSame(
            [],
            $provider->transportUrls,
            'a disabled provider must not issue MAL requests through findIdByTitle()',
        );
    }

    public function test_fetch_anime_metadata_is_inert_after_on_disable(): void
    {
        $provider = $this->makeCountingProbeProvider();
        $provider->onDisable();
        $provider->transportUrls = [];

        $this->assertSame([], $provider->fetchAnimeMetadata(21));
        $this->assertSame(
            [],
            $provider->transportUrls,
            'a disabled provider must not issue MAL requests through fetchAnimeMetadata()',
        );
    }

    /**
     * Latch parity for the deprecated lookup() entry point: it is not routed
     * through the adapter, but a latched instance must refuse it too — after
     * onDisable() it returns empty without touching transport, exactly like
     * the two bridge calls above.
     */
    public function test_lookup_is_inert_after_on_disable(): void
    {
        $provider = $this->makeCountingProbeProvider();

        // Proof the probe path is live for lookup() before disable —
        // otherwise the post-disable emptiness below would be vacuous.
        $this->assertNotSame([], $provider->lookup('/anime/Hellsing S01E01.mkv'));

        $provider->onDisable();
        $provider->transportUrls = [];

        $this->assertSame([], $provider->lookup('/anime/Hellsing S01E01.mkv'));
        $this->assertSame(
            [],
            $provider->transportUrls,
            'a disabled provider must not issue MAL requests through lookup()',
        );
    }

    /**
     * The latch is per-instance and stays closed for the orphaned instance:
     * re-enable normally builds a FRESH instance (the server's PluginLoader
     * re-instantiates the entry class), so a disabled instance must never
     * flip back to live on its own — only an explicit onEnable() reopens it.
     */
    public function test_disabled_latch_is_permanent_for_the_orphaned_instance(): void
    {
        $provider = $this->makeCountingProbeProvider();
        $provider->onDisable();
        $provider->transportUrls = [];

        $this->assertNull($provider->findIdByTitle('Hellsing'));
        $this->assertNull($provider->findIdByTitle('Hellsing'));
        $this->assertSame([], $provider->transportUrls);
    }

    /**
     * MAL-11 self-heal: should a host ever re-enable the SAME instance after
     * onDisable(), onEnable() reopens the latch so the bridge goes live again
     * instead of staying silently inert.
     */
    public function test_on_enable_reopens_the_latch_on_a_reused_instance(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        $provider = $this->makeCountingProbeProvider();
        $provider->onDisable();
        $provider->onEnable($container);
        $provider->transportUrls = [];

        $this->assertSame(21, $provider->findIdByTitle('Hellsing'));
        $this->assertNotSame([], $provider->fetchAnimeMetadata(21));
        $this->assertCount(2, $provider->transportUrls, 're-enabled bridge must reach the transport');
    }

    // -------------------------------------------------------------------------
    // S-myanimelist-01 (phlix-myanimelist-003/-019/-027): enable-time logger
    // wiring, contained registration last mile, disable-time client drop
    // -------------------------------------------------------------------------

    /**
     * A PSR-3 logger that records every message it is handed, for asserting
     * on the warning paths {@see MyanimelistMetadataProvider::onEnable()}
     * lights up.
     */
    private function makeRecordingLogger(): \Psr\Log\AbstractLogger
    {
        return new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
    }

    /**
     * phlix-myanimelist-003: onEnable() must pull the host PSR-3 logger out
     * of the container and hand it to setLogger() — every
     * $this->logger?-> warning in the HTTP/parse paths is dead code until
     * this wiring lands.
     */
    public function test_on_enable_pulls_the_logger_from_the_container_and_stores_it(): void
    {
        $logger = $this->makeRecordingLogger();

        $container = new class ($logger) implements ContainerInterface {
            /** @var list<string> */
            public array $fetched = [];

            public function __construct(private readonly \Psr\Log\LoggerInterface $injected)
            {
            }

            public function has(string $id): bool
            {
                return $id === \Psr\Log\LoggerInterface::class;
            }

            public function get(string $id)
            {
                $this->fetched[] = $id;

                return $id === \Psr\Log\LoggerInterface::class ? $this->injected : null;
            }
        };

        $provider = $this->makeProvider();
        $provider->onEnable($container);

        $this->assertContains(
            \Psr\Log\LoggerInterface::class,
            $container->fetched,
            'onEnable() must resolve the host LoggerInterface from the container'
        );
        $this->assertSame(
            $logger,
            $this->readPrivate($provider, 'logger'),
            'the resolved logger must land in the provider via setLogger()'
        );
    }

    /**
     * phlix-myanimelist-019: the registration last mile must not throw out
     * of onEnable() — a container whose get() explodes on the manager
     * resolution yields a logged warning line, not an aborted plugin boot.
     */
    public function test_registration_throw_from_container_get_is_caught_and_logged(): void
    {
        $logger = $this->makeRecordingLogger();
        $managerClass = 'Phlix\\Media\\Metadata\\MetadataManager';

        $container = new class ($logger, $managerClass) implements ContainerInterface {
            public function __construct(
                private readonly \Psr\Log\LoggerInterface $injected,
                private readonly string $managerClass
            ) {
            }

            public function has(string $id): bool
            {
                return $id === \Psr\Log\LoggerInterface::class || $id === $this->managerClass;
            }

            public function get(string $id)
            {
                if ($id === \Psr\Log\LoggerInterface::class) {
                    return $this->injected;
                }

                throw new \RuntimeException('container boom: /home/secrets/.mal-token');
            }
        };

        $provider = $this->makeProvider();

        $provider->onEnable($container); // must not throw — containment IS the assertion

        $joined = implode("\n", $logger->messages);
        $this->assertStringContainsString(
            'MetadataManager',
            $joined,
            'a contained registration failure must leave an audit line'
        );
        $this->assertStringContainsString(
            'container boom',
            $joined,
            'the audit line must carry the exception summary'
        );
    }

    /**
     * phlix-myanimelist-027: onDisable() must drop the pooled HTTP client so
     * a re-enabled SAME instance (the MAL-11 self-heal path) rebuilds its
     * transport instead of inheriting a pool opened under the previous
     * enable. Sockets are not actively closed (the vendor has no close API) —
     * the reference drop is what the hook can honestly do.
     */
    public function test_on_disable_nulls_the_pooled_http_client(): void
    {
        $provider = $this->makeProvider();
        $property = (new \ReflectionClass($this->transportOf($provider)))->getProperty('httpClient');
        $property->setAccessible(true);

        $stale = new \Workerman\Http\Client();
        $property->setValue($this->transportOf($provider), $stale);
        $this->assertSame($stale, $property->getValue($this->transportOf($provider)));

        $provider->onDisable();

        $this->assertNull($property->getValue($this->transportOf($provider)), 'onDisable() must drop the pooled client');

        // The rebuild goes through the construction-point regime gate
        // (phlix-myanimelist-004): declare the hooked regime so the lazy
        // connect step this test pins is reachable.
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);

        $rebuilt = $this->invokePrivate($provider, 'getHttpClient', []);
        $this->assertInstanceOf(\Workerman\Http\Client::class, $rebuilt);
        $this->assertNotSame(
            $stale,
            $rebuilt,
            'the client built after a disable must be fresh, not the pool of the previous enable'
        );
    }

    // -------------------------------------------------------------------------
    // S-myanimelist-08 (phlix-myanimelist-009, phlix-myanimelist-035):
    // 503 back-off pinned end-to-end, and the six arms from the coverage
    // audit accounted for by name.
    //
    // Arm ledger (each exercised by a named test — no @codeCoverageIgnore
    // was needed once the cheap drivers were added):
    //   1. default timerSleep closure (constructor: Timer::sleep leg)
    //      -> test_default_timer_sleep_blocks_through_the_vendor_timer()
    //   2. default waitTick closure (constructor: 1ms usleep leg)
    //      -> test_default_wait_tick_blocks_the_one_millisecond_interval()
    //   3. image width passthrough arm (normalizeImageGroups)
    //      -> test_normalize_image_groups_carries_present_int_width_and_height()
    //   4. image height passthrough arm (same site)
    //      -> test_normalize_image_groups_carries_present_int_width_and_height()
    //   5. lookup() disabled guard
    //      -> test_lookup_is_inert_after_on_disable()
    //   6. formatByteSize all-zero digit arm
    //      -> test_format_byte_size_renders_zero_as_single_zero_digit()
    // -------------------------------------------------------------------------

    /**
     * phlix-myanimelist-009: a 503 must record a Retry-After back-off through
     * the REAL transport path (fake client -> requestAndWait ->
     * handleResponseObject), not just in the isolated parser tests. Deleting
     * the `|| $status === 503` arm makes handleResponseObject treat 503 like
     * any other non-2xx: no deadline is recorded, and the next lookup waits
     * only the 1 s request interval instead of the advertised 8 s — both
     * deadline assertions below then go RED.
     *
     * S-mal-013: the advertised window sits inside the leader's inline-park
     * envelope (HTTP_TIMEOUT_SEC + 1 = 11 s), so the second lookup still
     * parks and issues — a window past the envelope now defers instead
     * (pinned separately in MyanimelistTransportTest).
     */
    public function test_503_response_records_retry_after_backoff_end_to_end(): void
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);
        $provider->setClockForTest(static fn (): float => 1_000.0);

        /** @var list<float> $sleeps */
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $fakeClient = new class(new \Workerman\Http\Response(503, ['Retry-After' => '8'], 'service unavailable')) extends \Workerman\Http\Client {
            public function __construct(private \Workerman\Http\Response $response)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                ($options['success'])($this->response);

                return null;
            }
        };

        $reflection = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $reflection->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $retryAfter = $reflection->getProperty('retryAfterUntil');
        $retryAfter->setAccessible(true);
        $cache = $reflection->getProperty('cache');
        $cache->setAccessible(true);

        // First lookup: served a 503 -> the failure shape, nothing cached, and
        // the recorded deadline is clock() + 8 s on the fake monotonic base.
        $this->assertSame([], $provider->fetchAnimeMetadata(1));
        $this->assertSame(1_008.0, $retryAfter->getValue($this->transportOf($provider)));
        $this->assertSame([], $sleeps, 'the first request is not rate-limited');
        $this->assertCount(0, $cache->getValue($this->transportOf($provider)), 'a 503 body is never cached');

        // Second lookup: the recorded deadline gates it — enforceRateLimit()
        // sleeps exactly the 8 s the header advertised (not the 1 s interval,
        // not an arbitrary wait), consumes the deadline...
        $this->assertSame([], $provider->fetchAnimeMetadata(1));
        $this->assertSame([8.0], $sleeps);

        // ...and the fresh 503 re-records it for whoever comes next.
        $this->assertSame(1_008.0, $retryAfter->getValue($this->transportOf($provider)));
    }

    /**
     * phlix-myanimelist-035, arm 6: the all-zero digit arm of formatByteSize.
     * Zero bytes (int 0 and the raw '000' digit-string a broken Content-Length
     * could carry) ltrim to the empty string — the arm pins them back to a
     * single '0' so the line renders '0-byte (0 MiB)', not '-byte (... MiB)'.
     */
    public function test_format_byte_size_renders_zero_as_single_zero_digit(): void
    {
        $method = new \ReflectionMethod(MyanimelistMetadataProvider::class, 'formatByteSize');
        $method->setAccessible(true);

        $this->assertSame('0-byte (0 MiB)', $method->invoke(null, 0));
        $this->assertSame('0-byte (0 MiB)', $method->invoke(null, '000'));
    }

    /**
     * phlix-myanimelist-035, arm 1: the constructor's default timerSleep —
     * the production leg that hands the wait to Workerman\Timer::sleep(). The
     * visible seam replaces it in every other test, so this arm never ran
     * until now. Driven without an event loop, Timer::sleep() takes its
     * documented no-loop fallback (a plain usleep), so a 2 ms delay is safe
     * to execute here. The lower bound proves the leg really waits, with a
     * half-margin so signal-interrupted usleep() returns cannot flake.
     */
    public function test_default_timer_sleep_blocks_through_the_vendor_timer(): void
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);

        $property = (new \ReflectionClass($this->transportOf($provider)))->getProperty('timerSleep');
        $property->setAccessible(true);
        /** @var \Closure(float): void $timerSleep */
        $timerSleep = $property->getValue($this->transportOf($provider));

        $start = hrtime(true);
        $timerSleep(0.002);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        $this->assertGreaterThanOrEqual(1.0, $elapsedMs);
    }

    /**
     * phlix-myanimelist-035, arm 2: the constructor's default waitTick — the
     * cooperative deadline-loop's 1 ms block when no runtime hooks are
     * present (the hooked runtime turns the same usleep into a yield). Same
     * half-margin policy as the timerSleep pin above.
     */
    public function test_default_wait_tick_blocks_the_one_millisecond_interval(): void
    {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);

        $property = (new \ReflectionClass($this->transportOf($provider)))->getProperty('waitTick');
        $property->setAccessible(true);
        /** @var \Closure(): void $waitTick */
        $waitTick = $property->getValue($this->transportOf($provider));

        $start = hrtime(true);
        $waitTick();
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        $this->assertGreaterThanOrEqual(0.5, $elapsedMs);
    }

    // -------------------------------------------------------------------------
    // S-myanimelist-04 (findings phlix-myanimelist-004 / -023 / -024):
    // per-entry retained-size cap, 404 negative cache, LRU usage eviction
    // -------------------------------------------------------------------------

    /**
     * Driver exposing the REAL protected httpGetJson leg to this file — the
     * shape already established by MyanimelistTransportTest/
     * MyanimelistCoroutineRegimeTest, re-declared locally so this file stays
     * self-contained.
     */
    private function makeHttpDriver(): MyanimelistMetadataProvider
    {
        return new class (['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            public function httpGetJson(string $url): ?array
            {
                return parent::httpGetJson($url);
            }
        };
    }

    /**
     * Hermetic transport harness: scriptable fake client (reflection-injected
     * into the parent's private httpClient), a fake monotonic clock the caller
     * advances on demand, regime probe pinned active, and a recording logger.
     * The success callback fires synchronously so no event loop is needed;
     * the no-op timerSleep/waitTick seams keep enforceRateLimit()'s
     * reserve-before-yield from costing wall time.
     *
     * @param \Closure(int): \Workerman\Http\Response $responder
     *
     * @return array{0: MyanimelistMetadataProvider, 1: object{public int $requests}, 2: object{public list<array{0: string, 1: string}> $records}, 3: \Closure(float): void}
     */
    private function makeTransportHarness(\Closure $responder): array
    {
        $provider = $this->makeHttpDriver();

        $now = 1000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$now): void {
            // A park that actually ran advances the monotonic base — what
            // Timer::sleep genuinely does in production. A no-op sleep on a
            // fixed base drifts the reserve-before-yield slot forward 1 s per
            // lookup, which the bounded inline park (S-mal-013) correctly
            // defers once the owed wait passes the deadline envelope.
            $now += $seconds;
        });
        $provider->setWaitTickForTest(static function (): void {
        });
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);

        $client = new class ($responder) extends \Workerman\Http\Client {
            public int $requests = 0;

            private \Closure $responder;

            public function __construct(\Closure $responder)
            {
                // Deliberately skip parent::__construct(): the real ctor
                // builds a ConnectionPool + coroutine Channel.
                $this->responder = $responder;
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->requests++;
                ($options['success'])(($this->responder)($this->requests));

                return null;
            }
        };

        $httpClient = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $client);

        $logger = new class () extends \Psr\Log\AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        $provider->setLogger($logger);

        $advance = static function (float $seconds) use (&$now): void {
            $now += $seconds;
        };

        return [$provider, $client, $logger, $advance];
    }

    /**
     * Estimate retained bytes via the private static the source uses — the
     * (c) weight math below needs the numbers, the behavioural teeth stay in
     * the accept/refuse outcomes themselves.
     *
     * @param array<mixed, mixed> $data
     */
    private function estimateRetained(array $data): int
    {
        $method = (new \ReflectionClass(MyanimelistMetadataProvider::class))->getMethod('estimateRetainedBytes');
        $method->setAccessible(true);

        return $method->invoke(null, $data);
    }

    /**
     * Read a private provider property through the PARENT class — the
     * harness drivers are anonymous subclasses, and ReflectionClass built
     * from the instance cannot see private parent declarations.
     */
    private function readDriverProperty(MyanimelistMetadataProvider $provider, string $property): mixed
    {
        $transportProps = [
            'cache', 'negativeCache', 'inFlight', 'httpClient', 'clock',
            'timerSleep', 'waitTick', 'coroutineHooksProbe',
            'coroutineContextProbe', 'coroutineHooksActiveMemo',
            'coroutineRefusalLogged', 'verifyTls', 'clientId',
            'lastRequestTimestamp', 'retryAfterUntil',
        ];
        $source = in_array($property, $transportProps, true)
            ? $this->transportOf($provider)
            : $provider;
        $prop = (new \ReflectionClass($source))->getProperty($property);
        $prop->setAccessible(true);

        return $prop->getValue($source);
    }

    /**
     * phlix-myanimelist-004: the raw-body cap alone cannot keep one 2xx from
     * parking hundreds of KiB — the cached value is the DECODED structure.
     * This payload is ~126 KB on the wire (far under MAX_RESPONSE_BYTES and
     * even under the 256 KiB decoded bound as raw text) yet its retained
     * estimate exceeds that bound — conviction that the residency measure
     * runs on the retained structure, not the transfer. The old code cached
     * it; the new law serves it once and never parks it.
     */
    public function test_decoded_entry_over_the_retained_size_cap_is_served_once_but_never_cached(): void
    {
        $rows = [];
        for ($i = 0; $i < 6000; $i++) {
            $rows['f' . $i] = '0123456789';
        }
        $body = json_encode($rows);
        $this->assertIsString($body);

        // Discriminator pin: raw wire bytes sit under BOTH caps; only the
        // retained-structure measurement can decline the cache here.
        $this->assertLessThan(256 * 1024, strlen($body));

        [$provider, $client, $logger] = $this->makeTransportHarness(
            static fn (int $n): \Workerman\Http\Response => new \Workerman\Http\Response(200, [], $body)
        );

        $url = 'https://api.myanimelist.net/v2/anime/1?fields=id';

        $result = $provider->httpGetJson($url);
        $this->assertIsArray(
            $result,
            'an over-cap entry is still a valid response — the cap polices residency, not validity'
        );
        $this->assertSame($rows, $result);
        $this->assertSame(1, $client->requests);
        $this->assertSame([], $this->readDriverProperty($provider, 'cache'), 'the over-cap entry must never enter the cache');

        // A repeat call refetches: uncached is exactly what served-once means.
        $this->assertIsArray($provider->httpGetJson($url));
        $this->assertSame(2, $client->requests, 'an uncached over-cap URL must not answer from memory');

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r[0] === 'warning'));
        $this->assertCount(2, $warnings, 'each over-cap response discloses exactly once (two responses here)');
        foreach ($warnings as $record) {
            $this->assertStringContainsString('per-entry cache cap', $record[1]);
            $this->assertStringContainsString('response served, not cached', $record[1]);
        }
    }

    /**
     * phlix-myanimelist-004 positive control: a realistic MAL detail payload
     * sits far under the per-entry bound and caches exactly as before — the
     * residency cap never bites real traffic, only bloated structures.
     */
    public function test_legitimate_detail_payload_is_cached_under_the_decoded_cap(): void
    {
        $body = '{"id":21,"title":"One Piece","main_picture":{"large":"https://cdn.myanimelist.net/images/anime/21/large.jpg","medium":"https://cdn.myanimelist.net/images/anime/21/medium.jpg"},'
            . '"alternative_titles":{"en":"One Piece"},"synopsis":"' . str_repeat('A pirate adventure. ', 20) . '","mean":8.71,"num_scoring_users":250000,'
            . '"genres":[{"id":1,"name":"Action"},{"id":2,"name":"Adventure"},{"id":10,"name":"Comedy"},{"id":22,"name":"Fantasy"}],'
            . '"num_episodes":1100,"media_type":"tv","status":"currently_airing","studios":[{"id":18,"name":"Toei Animation"}],'
            . '"average_episode_duration":1440,"rating":"pg_13","pictures":[{"medium":"https://cdn.myanimelist.net/images/anime/21/p1.jpg","large":"https://cdn.myanimelist.net/images/anime/21/p1l.jpg"}]}';

        [$provider, $client] = $this->makeTransportHarness(
            static fn (int $n): \Workerman\Http\Response => new \Workerman\Http\Response(200, [], $body)
        );

        $url = 'https://api.myanimelist.net/v2/anime/21?fields=id,title';

        $result = $provider->httpGetJson($url);
        $this->assertIsArray($result);

        $cache = $this->readDriverProperty($provider, 'cache');
        $this->assertCount(1, $cache, 'the legit fixture must be cached');
        $this->assertArrayHasKey(md5($url), $cache);

        // The fixture's own retained weight: under the per-entry cap (the
        // refusal never bites real payloads) and small enough to anchor the
        // 512x budget arithmetic below.
        $estimate = $this->estimateRetained($result);
        $this->assertLessThan(256 * 1024, $estimate);
        $this->assertLessThan(16 * 1024, $estimate, 'the reference fixture keeps the 8 MiB budget proof honest');

        // A repeat call is served from memory untouched by the new legs.
        $again = $provider->httpGetJson($url);
        $this->assertSame($result, $again);
        $this->assertSame(1, $client->requests);
    }

    /**
     * phlix-myanimelist-004 verify step: a FULL 512-entry cache of realistic
     * fixture-shaped payloads must fit the nominal 8 MiB intent — previously
     * unbounded per entry (raw cap x 2-5x decode amplification x 512). The
     * new hard worst case is 512 x CACHE_MAX_ENTRY_DECODED_BYTES = 128 MiB,
     * documented in the constant's docblock as an explicit ceiling.
     */
    public function test_full_cache_of_realistic_payloads_fits_the_nominal_size_intent(): void
    {
        $synopsis = str_repeat('A compact realistic synopsis. ', 15);

        [$provider] = $this->makeTransportHarness(
            static function (int $n) use ($synopsis): \Workerman\Http\Response {
                $body = '{"id":' . $n . ',"title":"Anime ' . $n . '","main_picture":{"large":"https://cdn.myanimelist.net/images/anime/' . $n . '/large.jpg","medium":"https://cdn.myanimelist.net/images/anime/' . $n . '/medium.jpg"},'
                    . '"synopsis":"' . $synopsis . '","mean":7.5,'
                    . '"genres":[{"id":1,"name":"Action"},{"id":2,"name":"Adventure"}],"studios":[{"id":18,"name":"Studio"}],'
                    . '"pictures":[{"medium":"https://cdn.myanimelist.net/images/anime/' . $n . '/p1.jpg","large":"https://cdn.myanimelist.net/images/anime/' . $n . '/p1l.jpg"}]}';

                return new \Workerman\Http\Response(200, [], $body);
            }
        );

        for ($i = 1; $i <= 512; $i++) {
            $this->assertIsArray($provider->httpGetJson('https://api.myanimelist.net/v2/anime/' . $i . '?fields=id'));
        }

        $cache = $this->readDriverProperty($provider, 'cache');
        $this->assertCount(512, $cache);

        $total = 0;
        foreach ($cache as $entry) {
            $total += $this->estimateRetained($entry[0]);
        }

        $this->assertLessThanOrEqual(8 * 1024 * 1024, $total, 'the realistic 512-entry working set stays inside the nominal 8 MiB intent');
    }

    /**
     * phlix-myanimelist-023: one 404 parks a short tombstone. Within the
     * window the dead URL answers null at ZERO transport and ZERO rate
     * budget, silently; after it the id gets another live attempt. Clearing
     * on disable is pinned while the old window is still open — the only
     * clock posture that distinguishes "cleared" from "survived".
     */
    public function test_404_tombstone_suppresses_refetch_until_it_ages_out_and_dies_on_disable(): void
    {
        [$provider, $client, $logger, $advance] = $this->makeTransportHarness(
            static fn (int $n): \Workerman\Http\Response => new \Workerman\Http\Response(404, [], '{"error":"not_found"}')
        );

        $url = 'https://api.myanimelist.net/v2/anime/999999?fields=id';
        $key = md5($url);

        $this->assertNull($provider->httpGetJson($url));
        $this->assertSame(1, $client->requests);

        $negative = $this->readDriverProperty($provider, 'negativeCache');
        $this->assertArrayHasKey($key, $negative, 'a 404 must park a tombstone');
        $this->assertSame(1060.0, $negative[$key], 'expiry rides the same monotonic base: now(1000) + 60s TTL');

        // Inside the window: zero transport, zero budget, zero log.
        $advance(30.0);
        $this->assertNull($provider->httpGetJson($url));
        $this->assertSame(1, $client->requests, 'a fresh tombstone must consume no transport slot');

        // Past the window: another live attempt, tombstone renewed off the
        // fresh clock reading.
        $advance(31.0);
        $this->assertNull($provider->httpGetJson($url));
        $this->assertSame(2, $client->requests);
        $negative = $this->readDriverProperty($provider, 'negativeCache');
        $this->assertSame(1121.0, $negative[$key], 'the refetched 404 renews the tombstone (now(1061) + 60s)');

        // Tombstone hits are silent: the only 404 traces are the two real
        // responses' debug lines.
        $traces = array_values(array_filter($logger->records, static fn (array $r): bool => str_contains($r[1], 'HTTP 404')));
        $this->assertCount(2, $traces, 'the cache answer logs nothing; the real 404 logs once each');

        // Disable drops tombstones with the positive cache…
        $provider->onDisable();
        $this->assertSame([], $this->readDriverProperty($provider, 'negativeCache'));

        // …and the clearing is LOAD-BEARING: re-arm transport as a re-enable
        // would (onDisable nulls the pooled client, phlix-myanimelist-027),
        // at a clock still INSIDE the old 1121 window. Had the tombstone
        // survived, this lookup would stay suppressed with zero requests.
        $prop = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $prop->setAccessible(true);
        $prop->setValue($this->transportOf($provider), $client);

        $this->assertNull($provider->httpGetJson($url));
        $this->assertSame(3, $client->requests, 'a cleared tombstone must not keep suppressing lookups inside its old window');
    }

    /**
     * phlix-myanimelist-023 scope law: ONLY 404 parks a tombstone. 429/503
     * already pace themselves through Retry-After back-off, and 401/403 stay
     * unbudgeted so an auth repair takes effect immediately — consecutive
     * lookups under each reach transport every time.
     */
    public function test_only_404_parks_a_tombstone_other_statuses_keep_refetching(): void
    {
        foreach ([401, 403, 429, 500, 503] as $status) {
            [$provider, $client] = $this->makeTransportHarness(
                static fn (int $n): \Workerman\Http\Response => new \Workerman\Http\Response($status, [], '{"error":"e"}')
            );

            $url = 'https://api.myanimelist.net/v2/anime/5?fields=id&x=' . $status;

            $this->assertNull($provider->httpGetJson($url));
            $this->assertNull($provider->httpGetJson($url), "HTTP $status must not park a tombstone");
            $this->assertSame(2, $client->requests, "HTTP $status must reach transport again immediately");
            $this->assertSame([], $this->readDriverProperty($provider, 'negativeCache'));
        }
    }

    /**
     * phlix-myanimelist-024: eviction order tracks USE, not insertion. Seed a
     * full 512-entry map (constant clock, every entry fresh), READ the front
     * entry — the LRU touch must move it to the back — then write entry 513.
     * The victim must now be seed-1 (least-recently-used), while the just-read
     * seed-0 survives. The old FIFO evicted seed-0 even though it had just
     * been served.
     */
    public function test_cache_eviction_follows_usage_order_not_insertion_order(): void
    {
        [$provider, $client] = $this->makeTransportHarness(
            static fn (int $n): \Workerman\Http\Response => new \Workerman\Http\Response(200, [], '{"id":5000,"title":"Entry Five Thousand"}')
        );

        $keys = [];
        $seed = [];
        for ($i = 0; $i < 512; $i++) {
            $url = 'https://api.myanimelist.net/v2/anime/' . $i . '?fields=id';
            $keys[$i] = md5($url);
            $seed[$keys[$i]] = [['seed' => $i], 1000.0];
        }

        $cacheProp = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('cache');
        $cacheProp->setAccessible(true);
        $cacheProp->setValue($this->transportOf($provider), $seed);

        // Fresh cache hit serves from memory AND touches the entry.
        $this->assertSame(['seed' => 0], $provider->httpGetJson('https://api.myanimelist.net/v2/anime/0?fields=id'));
        $this->assertSame(0, $client->requests, 'a fresh cache hit must not consume transport');

        // 513th write (id 5000: deliberately OUTSIDE the seeded 0..511 key
        // space, so this is a genuine cache miss reaching transport) evicts
        // the LEAST-RECENTLY-USED entry — seed-1 — not the just-read seed-0
        // that insertion order would have named.
        $this->assertIsArray($provider->httpGetJson('https://api.myanimelist.net/v2/anime/5000?fields=id'));
        $this->assertSame(1, $client->requests, 'the eviction test depends on a real 513th WRITE happening');

        $cache = $cacheProp->getValue($this->transportOf($provider));
        $this->assertCount(512, $cache);
        $this->assertArrayNotHasKey($keys[1], $cache, 'the least-recently-used entry is the eviction victim');
        $this->assertArrayHasKey($keys[0], $cache, 'a just-read entry survives the next eviction (LRU, not FIFO)');
        $this->assertArrayHasKey($keys[511], $cache);
        $this->assertArrayHasKey(md5('https://api.myanimelist.net/v2/anime/5000?fields=id'), $cache);
        $this->assertSame($keys[2], array_key_first($cache), 'usage order: seed-0 moved to the back, seed-2 now leads');
    }

    // -------------------------------------------------------------------------
    // S-mal-025 (finding phlix-myanimelist-030): final-map memo — the triad
    // re-entering for one id parses+maps at most once per lookup window
    // -------------------------------------------------------------------------

    /**
     * The -030 acceptance: repeated detail lookups of one id walk
     * parseAnimeResponse + mapToMetadataReturn ONCE. The counting probe
     * answers every httpGetJson() with a fresh wire hit (it bypasses the
     * transport cache entirely), so without the memo each call re-parses —
     * three lookups would mean three parse legs. The memo short-circuits
     * the details hop before transport: exactly one URL, and the second and
     * third answers are the identical mapped array.
     */
    public function test_repeated_detail_lookups_parse_at_most_once_per_window(): void
    {
        $provider = $this->makeCountingProbeProvider();

        $first = $provider->fetchAnimeMetadata(21);
        $second = $provider->fetchAnimeMetadata(21);
        $third = $provider->fetchAnimeMetadata(21);

        $this->assertNotSame([], $first, 'the probe must answer the first lookup');
        $this->assertSame($first, $second, 'the memo must return the same map');
        $this->assertSame($first, $third);
        $this->assertCount(
            1,
            $provider->transportUrls,
            'three detail lookups of one id must cost ONE details hop (parse count <= 1)'
        );
    }

    /**
     * The memo keys by cacheKey (md5 details URL), not by call order: a
     * different id is a different key and must still reach the wire, and
     * interleaving must not cross-contaminate maps.
     */
    public function test_memo_is_keyed_per_id_not_per_last_lookup(): void
    {
        $provider = $this->makeCountingProbeProvider();

        $bebop = $provider->fetchAnimeMetadata(21);
        $other = $provider->fetchAnimeMetadata(22);
        $bebopAgain = $provider->fetchAnimeMetadata(21);

        $this->assertNotSame([], $bebop);
        $this->assertNotSame([], $other);
        $this->assertSame($bebop, $bebopAgain, 'the first id must still be memoized after an interleaved lookup');
        $this->assertCount(
            2,
            $provider->transportUrls,
            'distinct ids are distinct cacheKeys: two details hops, never one contaminated answer'
        );
    }

    /**
     * The memo ages against the SAME clock seam and the SAME TTL constant as
     * the transport response cache: inside the window a lookup is free, and
     * past CACHE_TTL_SEC the entry is dropped and the details hop runs
     * again — the memo can never serve a map older than one TTL.
     */
    public function test_memo_expires_at_the_transport_ttl_on_the_shared_clock(): void
    {
        $provider = $this->makeCountingProbeProvider();

        $now = 1_000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $provider->fetchAnimeMetadata(21);
        $this->assertCount(1, $provider->transportUrls);

        // Inside the window: memo hit, zero new details hops.
        $now += MyanimelistTransport::CACHE_TTL_SEC - 1.0;
        $provider->fetchAnimeMetadata(21);
        $this->assertCount(1, $provider->transportUrls, 'a memo inside the TTL must short-circuit the details hop');

        // Past the window: the entry is stale and dropped, so the hop re-runs.
        $now += 2.0;
        $provider->fetchAnimeMetadata(21);
        $this->assertCount(2, $provider->transportUrls, 'a lapsed memo must not keep suppressing detail lookups');
    }

    /**
     * The disable purge covers the memo too (it is derived state over
     * transport-cached bodies): after onDisable() + onEnable() — the same-
     * instance re-enable MAL-11 models — the first lookup must reach the
     * wire again, never resurface a map made under the previous enable.
     */
    public function test_on_disable_clears_the_map_memo(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        $provider = $this->makeCountingProbeProvider();
        $provider->fetchAnimeMetadata(21);
        $this->assertCount(1, $provider->transportUrls);

        $provider->onDisable();

        $memoProp = new \ReflectionProperty(MyanimelistMetadataProvider::class, 'mapMemo');
        $memoProp->setAccessible(true);
        $this->assertSame([], $memoProp->getValue($provider), 'onDisable() must purge the memo alongside transport->dropState()');

        $provider->onEnable($container);
        $provider->transportUrls = [];

        $this->assertNotSame([], $provider->fetchAnimeMetadata(21));
        $this->assertCount(1, $provider->transportUrls, 'after a disable cycle the first lookup must re-map from a fresh details hop');
    }
}
