<?php

/**
 * Unit tests for the MyAnimeList metadata provider HTTP transport path.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Phlix\Myanimelist\MyanimelistMetadataProvider;
use Phlix\Myanimelist\MyanimelistTransport;
use Phlix\Myanimelist\MyanimelistScorer;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Workerman\Http\Client;
use Workerman\Http\Response;

/**
 * Consequence tests for the HTTP transport path.
 *
 * These are the tests that were MISSING while the transport was broken: the
 * suite was green because every prior test stubbed `httpGetJson()`, so the
 * `Fiber::start()` misuse (which returned the first-suspend value, never the
 * closure's return, so the decoded body never reached the caller) was
 * invisible. Here we drive the REAL `httpGetJson()` / `requestAndWait()` with a
 * fake async client and assert the decoded JSON body actually reaches the
 * caller and populates `getDetails()`.
 *
 * PG-177: `httpGetJson()` is the provider's deliberate protected
 * test-override seam — with the pinned scorer `scoreSearchResults()` the only
 * other protected method on the class — so this
 * suite reaches it through {@see self::makeDriver()}'s anonymous subclass,
 * which overrides the seam in place rather than widening visibility in a
 * named wrapper. Genuinely-private collaborators
 * (`requestAndWait`, `getHttpClient`, `findIdByTitleInternal`) keep
 * reflection, the timing closures (`clock`, `timerSleep`, `waitTick`) are
 * injected through the visible @internal seams added by PG-178, and only the
 * parent-private `httpClient` property injection still reflects
 * {@see MyanimelistMetadataProvider} itself, because PHP does not expose a
 * private parent property through a child's reflection.
 */
final class MyanimelistTransportTest extends TestCase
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
     * Build a provider whose HTTP client is a fake that fires the `success`
     * callback synchronously with a canned {@see Response} chosen by matching
     * a substring of the request URL. Rate-limit + wait sleeps are no-ops so
     * the test is deterministic and instant.
     *
     * @param array<string, Response> $responses URL-substring => Response.
     *
     * The instance is the anonymous-subclass driver from
     * {@see self::makeDriver()}, which overrides the protected httpGetJson
     * seam in place so tests drive the real transport without
     * reflection-by-string (PG-177). The timing closures go
     * through the @internal seams (PG-178); the `httpClient` injection
     * below reflects the MyanimelistTransport collaborator behind the
     * provider (transportOf(); S-myanimelist-23).
     */
    private function makeProvider(array $responses): MyanimelistMetadataProvider
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class ($responses) extends Client {
            /** @var array<string, Response> */
            private array $responses;

            /** @param array<string, Response> $responses */
            public function __construct(array $responses)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
                $this->responses = $responses;
            }

            public function request(string $url, array $options = []): mixed
            {
                foreach ($this->responses as $needle => $response) {
                    if (str_contains($url, $needle)) {
                        ($options['success'])($response);
                        return null;
                    }
                }
                if (isset($options['error'])) {
                    ($options['error'])(new \RuntimeException('no stub for ' . $url));
                }
                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        // No-op the rate-limit sleep and the cooperative-wait tick so the test
        // neither blocks nor depends on an event loop (the fake client resolves
        // the callback synchronously, so `done` is already true).
        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        return $provider;
    }

    /**
     * Invoke a protected/private method via reflection.
     *
     * @param array<int, mixed> $args
     */
    private function invoke(MyanimelistMetadataProvider $provider, string $method, array $args): mixed
    {
        $m = new \ReflectionMethod($provider, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($provider, $args);
    }

    /**
     * THE regression guard: with a mocked client returning a known 200 JSON
     * body, httpGetJson() must RETURN that decoded body — not null, and not the
     * value passed to the (defunct) fiber suspend. Under the old
     * `return $fiber->start();` code this array is never produced on the first
     * call, so this assertion is RED.
     */
    public function test_http_get_json_returns_decoded_body_on_2xx(): void
    {
        $body = '{"id":1,"title":"Cowboy Bebop","mean":8.75}';
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], $body),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['id']);
        $this->assertSame('Cowboy Bebop', $result['title']);
        $this->assertSame(8.75, $result['mean']);
    }

    /**
     * The decoded body is cached under md5(url) so a repeat call is served from
     * memory (and, critically, the FIRST call already returned it).
     */
    public function test_http_get_json_caches_and_serves_repeat_call(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":42,"title":"Trigun"}'),
        ]);

        $first = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/42');
        $second = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/42');

        $this->assertIsArray($first);
        $this->assertSame(42, $first['id']);
        $this->assertSame($first, $second);
    }

    /**
     * A non-2xx error body must never be decoded-and-returned as if it were
     * real data.
     */
    public function test_http_get_json_returns_null_on_non_2xx(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(404, [], '{"error":"not_found"}'),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/999999');

        $this->assertNull($result);
    }

    /**
     * A malformed (non-JSON) 2xx body yields null rather than a bogus value.
     */
    public function test_http_get_json_returns_null_on_invalid_json(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], 'not json at all'),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertNull($result);
    }

    /**
     * End-to-end through the public MetadataSourceInterface: getDetails() with a
     * real MAL detail payload returns POPULATED, mapped fields. This is the
     * caller-visible consequence of the transport actually yielding data.
     */
    public function test_get_details_returns_populated_fields_end_to_end(): void
    {
        $detail = json_encode([
            'id'                       => 1,
            'title'                    => 'Cowboy Bebop',
            'main_picture'             => ['large' => 'https://cdn.myanimelist.net/poster-l.jpg'],
            'alternative_titles'       => ['en' => 'Cowboy Bebop', 'ja' => 'カウボーイビバップ'],
            'start_date'               => '1998-04-03',
            'synopsis'                 => 'In the year 2071...',
            'mean'                     => 8.75,
            'num_scoring_users'        => 900000,
            'genres'                   => [['id' => 1, 'name' => 'Action'], ['id' => 24, 'name' => 'Sci-Fi']],
            'num_episodes'             => 26,
            'media_type'               => 'tv',
            'status'                   => 'finished_airing',
            'studios'                  => [['id' => 14, 'name' => 'Sunrise']],
            'average_episode_duration' => 1440,
        ], JSON_UNESCAPED_UNICODE) ?: '{}';

        $provider = $this->makeProvider([
            '/v2/anime/1?' => new Response(200, [], $detail),
        ]);

        $result = $provider->getDetails('1');

        $this->assertNotSame([], $result, 'getDetails() returned empty — transport did not yield data');
        $this->assertSame('Cowboy Bebop', $result['title']);
        $this->assertSame('In the year 2071...', $result['overview']);
        $this->assertSame(1998, $result['year']);
        $this->assertSame(8.75, $result['rating']);
        $this->assertSame(900000, $result['vote_count']);
        $this->assertSame(['Action', 'Sci-Fi'], $result['genres']);
        $this->assertSame(26, $result['episodes']);
        $this->assertSame('Sunrise', $result['studio']);
        $this->assertSame('https://cdn.myanimelist.net/poster-l.jpg', $result['poster_url']);
        $this->assertSame(1, $result['mal_id']);
    }

    /**
     * End-to-end through search(): resolve a title to a MAL id (search endpoint)
     * then enrich it (details endpoint). Exercises two sequential transport
     * calls in one flow.
     */
    public function test_search_resolves_and_enriches_end_to_end(): void
    {
        $search = '{"data":[{"node":{"id":1,"title":"Cowboy Bebop","alternative_titles":{"synonyms":[]}}}]}';
        $detail = json_encode([
            'id'           => 1,
            'title'        => 'Cowboy Bebop',
            'main_picture' => ['large' => 'https://cdn.myanimelist.net/poster-l.jpg'],
            'synopsis'     => 'In the year 2071...',
            'media_type'   => 'tv',
        ]) ?: '{}';

        $provider = $this->makeProvider([
            '/v2/anime?q=' => new Response(200, [], $search),
            '/v2/anime/1?' => new Response(200, [], $detail),
        ]);

        $results = $provider->search('Cowboy Bebop');

        $this->assertCount(1, $results);
        $this->assertSame('1', $results[0]['id']);
        $this->assertSame('Cowboy Bebop', $results[0]['title']);
        $this->assertArrayHasKey('overview', $results[0]);
        $this->assertSame('In the year 2071...', $results[0]['overview']);
        $this->assertArrayHasKey('poster_path', $results[0]);
        $this->assertSame('https://cdn.myanimelist.net/poster-l.jpg', $results[0]['poster_path']);
    }

    /**
     * A 429 response records a Retry-After back-off and returns null (no data
     * from the throttle body).
     */
    public function test_http_get_json_records_back_off_on_429(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => '2'], '{}'),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');
        $this->assertNull($result);

        $ref = new \ReflectionProperty(MyanimelistTransport::class, 'retryAfterUntil');
        $ref->setAccessible(true);
        $this->assertGreaterThan(0.0, $ref->getValue($this->transportOf($provider)), 'Retry-After back-off was not recorded');
    }

    /**
     * The error callback receives a non-Throwable and creates a RuntimeException.
     * This exercises lines 586-590.
     */
    public function test_request_and_wait_error_callback_with_non_throwable(): void
    {
        $fakeClient = new class extends Client {
            public function request(string $url, array $options = []): mixed
            {
                if (isset($options['error'])) {
                    // Pass a non-Throwable value - should be wrapped in RuntimeException
                    ($options['error'])('connection refused');
                }
                return null;
            }
        };

        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $result = $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

        // Should return null because error was recorded
        $this->assertNull($result);
    }

    /**
     * The HTTP request throws an exception - should be caught and return null.
     * This exercises lines 593-598.
     */
    public function test_request_and_wait_returns_null_on_request_exception(): void
    {
        $fakeClient = new class extends Client {
            public function request(string $url, array $options = []): mixed
            {
                throw new \RuntimeException('Connection refused');
            }
        };

        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $result = $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

        $this->assertNull($result);
    }

    /**
     * The cooperative wait loop runs until its WALL-CLOCK budget is exhausted
     * when a callback never fires. This exercises the lost-callback guard and
     * pins that the bound is measured in real seconds (injected stepping
     * clock), not tick counts: a runtime that coalesces or fast-forwards
     * ticks must never stretch the wedge-protection window.
     */
    public function test_request_and_wait_cooperative_wait_loop_timeout(): void
    {
        // A client that NEVER fires any callback - simulates a lost response
        $fakeClient = new class extends Client {
            public function request(string $url, array $options = []): mixed
            {
                // Simply do nothing - no success, no error callback
                return null;
            }
        };

        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        // Timing closures go through the visible test seams (PG-178);
        // httpClient stays reflection-injected — it is not a timing closure.
        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        // Stepping monotonic clock: every tick advances injected "reality"
        // by 2s, so the HTTP_TIMEOUT_SEC + 1 budget (11s) expires after a
        // pinned, deterministic number of ticks — with ZERO real waiting.
        $now = 0.0;
        $ticks = 0;

        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $provider->setWaitTickForTest(static function () use (&$now, &$ticks): void {
            $ticks++;
            $now += 2.0;
        });

        $result = $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

        // Should return null after timeout
        $this->assertNull($result);
        // ceil(11 / 2) = 6 ticks: budget is monotonic seconds, not tick counts.
        $this->assertSame(6, $ticks, 'wait loop must stop exactly at the monotonic deadline');
    }

    /**
     * C32 anti-phantom law: request options must NEVER carry a `verify_ssl`
     * key, with the toggle either way.
     *
     * The old code wrote `$options['verify_ssl'] = false` when
     * `use_ssl_verification` was false — a key the vendored
     * workerman/http-client never reads anywhere (see
     * {@see test_vendored_transport_consumes_context_and_never_verify_ssl}),
     * making the advertised control inert. The toggle is now honored at the
     * client/pool layer via the TLS stream context, so the phantom request
     * option is gone on BOTH paths; this pins that it can never return.
     */
    public function test_request_and_wait_never_carries_phantom_verify_ssl_option(): void
    {
        foreach ([[], ['use_ssl_verification' => false], ['use_ssl_verification' => true]] as $extra) {
            $provider = $this->makeDriver(['client_id' => 'test-id'] + $extra);

            $ref = new \ReflectionClass(MyanimelistTransport::class);
            $httpClient = $ref->getProperty('httpClient');
            $httpClient->setAccessible(true);

            // Track the options that get passed to request()
            $fakeClient = new class extends Client {
                private array $capturedOptions = [];

                public function request(string $url, array $options = []): mixed
                {
                    $this->capturedOptions = $options;
                    if (isset($options['success'])) {
                        ($options['success'])(new Response(200, [], '{}'));
                    }
                    return null;
                }

                public function getCapturedOptions(): array
                {
                    return $this->capturedOptions;
                }
            };

            $httpClient->setValue($this->transportOf($provider), $fakeClient);

            $provider->setTimerSleepForTest(static function (float $s): void {
            });

            $provider->setWaitTickForTest(static function (): void {
            });

            $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

            $captured = $fakeClient->getCapturedOptions();
            $this->assertArrayNotHasKey(
                'verify_ssl',
                $captured,
                'verify_ssl is an inert phantom option; TLS posture belongs to the client context'
            );
        }
    }

    /**
     * Test that HTTP request returns null on 503 (service unavailable).
     * This exercises lines 642-648 (handleResponseObject returns null on non-2xx).
     */
    public function test_http_get_json_returns_null_on_503(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(503, [], '{"error":"service_unavailable"}'),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertNull($result);
    }

    /**
     * Test that handleResponseObject caches nothing on non-2xx.
     * After a 503, a subsequent successful call should not return the error body.
     */
    public function test_http_get_json_does_not_cache_error_response(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $callCount = 0;
        $fakeClient = new class ($callCount) extends Client {
            private int $callCount = 0;
            private int $responseIndex = 0;

            public function __construct(int $initialCount)
            {
                $this->callCount = $initialCount;
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->callCount++;
                if ($this->responseIndex === 0) {
                    // First call: 503 error
                    $this->responseIndex++;
                    if (isset($options['error'])) {
                        ($options['error'])(new \RuntimeException('503'));
                    }
                } else {
                    // Second call: success
                    if (isset($options['success'])) {
                        ($options['success'])(new Response(200, [], '{"id":1,"title":"Test"}'));
                    }
                }
                return null;
            }

            public function getCallCount(): int
            {
                return $this->callCount;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        // First call returns 503 -> null
        $result1 = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');
        $this->assertNull($result1);

        // Second call with same URL should make a fresh request (not cached error)
        $result2 = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');
        $this->assertNotNull($result2);
        $this->assertSame(1, $result2['id']);
    }

    /**
     * C1 wire regression: the X-MAL-CLIENT-ID header must reach the serialized
     * request under its REAL name.
     *
     * The vendored client (workerman/http-client v3.1.3 Request::end()) applies
     * `options['headers']` with `foreach ($headers as $key => $value)
     * withHeader($key, $value)`, and walkor/psr7 performs no header-name
     * validation. A LIST-form header array therefore stores integer offsets as
     * the header names, so Workerman\Psr7\str() emits junk lines such as
     * `0: X-MAL-CLIENT-ID: <id>` and MAL never sees the client id at all —
     * every production request shipped unauthenticated while the whole suite
     * stayed green (no prior test exercised request assembly). This test drives
     * the real requestAndWait(), then runs the captured options through the
     * exact serialization path the vendored client uses, pinning the wire bytes.
     */
    public function test_request_and_wait_sends_client_id_header_under_its_real_name(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class extends Client {
            private array $capturedOptions = [];

            public function request(string $url, array $options = []): mixed
            {
                $this->capturedOptions = $options;
                if (isset($options['success'])) {
                    ($options['success'])(new Response(200, [], '{}'));
                }
                return null;
            }

            public function getCapturedOptions(): array
            {
                return $this->capturedOptions;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

        $captured = $fakeClient->getCapturedOptions();

        // Shape law: options['headers'] must be a real-name => value map,
        // never a list of pre-joined "Name: value" strings.
        $this->assertSame([
            'X-MAL-CLIENT-ID' => 'test-id',
            'Accept' => 'application/json',
            'User-Agent' => 'phlix-plugin-myanimelist/0.3.0 (+https://github.com/detain/phlix-plugin-myanimelist)',
        ], $captured['headers']);

        // Wire law: serialize through the same path the vendored client takes
        // (Request::end() withHeader loop + Workerman\Psr7\str()).
        $request = new \Workerman\Psr7\Request('GET', 'https://api.myanimelist.net/v2/anime/1');
        foreach ($captured['headers'] as $key => $value) {
            $request->withHeader($key, $value);
        }
        $wire = \Workerman\Psr7\str($request);

        $this->assertStringContainsString("\r\nX-MAL-CLIENT-ID: test-id\r\n", $wire);
        $this->assertStringContainsString("\r\nAccept: application/json\r\n", $wire);
        $this->assertStringNotContainsString("0: X-MAL-CLIENT-ID", $wire);
        // Attribution law: our User-Agent arrives on the wire and the withHeader
        // overlay REPLACES the vendor's default `workerman/http-client` stamp
        // (Request::__construct seeds the default; same-key application wins).
        $this->assertStringContainsString(
            "\r\nUser-Agent: phlix-plugin-myanimelist/0.3.0 "
            . "(+https://github.com/detain/phlix-plugin-myanimelist)\r\n",
            $wire
        );
        $this->assertStringNotContainsString('workerman/http-client', $wire);
    }

    /**
     * Build the provider's REAL lazily-constructed HTTP client and drive it
     * through the vendored ConnectionPool::create() exactly as a pooled HTTPS
     * dial would, returning the ssl stream context of the connection object
     * the library actually hands to AsyncTcpConnection.
     *
     * This is the "REAL side" of the C32 advertised-vs-real bug class: the
     * toggle no longer merely exists in plugin config, it must alter the
     * context bytes the workerman pool merges over its insecure defaults and
     * dials with. The address is loopback on the discard port (9) so no
     * external network is touched; the async dial result is never awaited —
     * only the constructed connection's context is asserted, then destroyed.
     *
     * @param array<string, mixed> $settings          Provider settings.
     * @param \Psr\Log\LoggerInterface|null $logger   Optional spy, attached
     *     before the client is built so warnings on the insecure path land.
     *
     * @return array<string, mixed> The ssl section of the dial context.
     */
    private function dialedSslContext(array $settings, ?\Psr\Log\LoggerInterface $logger = null): array
    {
        $provider = $this->makeDriver($settings);
        // Client construction is regime-gated (phlix-myanimelist-004): the
        // lazy connect step under test is only reachable under the hooked
        // regime, so declare it through the probe seam.
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);
        if ($logger !== null) {
            $provider->setLogger($logger);
        }

        $client = $this->invoke($provider, 'getHttpClient', []);

        $poolProp = new \ReflectionProperty(Client::class, '_connectionPool');
        $poolProp->setAccessible(true);
        $pool = $poolProp->getValue($client);
        $this->assertIsObject($pool);

        $previousEvent = \Workerman\Worker::$globalEvent;
        \Workerman\Worker::$globalEvent = new \Workerman\Events\Select();
        try {
            $create = new \ReflectionMethod($pool, 'create');
            $create->setAccessible(true);
            $connection = $create->invoke($pool, 'tcp://127.0.0.1:9', true, '');
            $this->assertInstanceOf(\Workerman\Connection\AsyncTcpConnection::class, $connection);

            $contextProp = new \ReflectionProperty(
                \Workerman\Connection\AsyncTcpConnection::class,
                'socketContext'
            );
            $contextProp->setAccessible(true);
            /** @var array<string, mixed> $socketContext */
            $socketContext = $contextProp->getValue($connection);

            $connection->destroy();

            return $socketContext;
        } finally {
            \Workerman\Worker::$globalEvent = $previousEvent;
        }
    }

    /**
     * C32 REAL-side regression pin: by default the dialed pooled connection
     * carries a strict ssl context — certificate verification ON.
     *
     * The vendored ConnectionPool::create() defaults to verify_peer=false,
     * verify_peer_name=false, allow_self_signed=true and only SHALLOW-merges
     * the client constructor's `context` over them (the whole `ssl` section is
     * replaced), so the plugin must supply a COMPLETE strict section for the
     * control to reach the socket. Pre-fix this test is RED: the client was
     * built with no context at all and every pooled MAL HTTPS connection —
     * carrying the client_id credential — dialed unverified.
     */
    public function test_default_tls_setting_reaches_dialed_pooled_connection_as_strict_context(): void
    {
        $ssl = $this->dialedSslContext(['client_id' => 'test-id']);

        $this->assertSame([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'SNI_enabled' => true,
                'peer_name' => 'api.myanimelist.net',
                // TLS 1.2/1.3 floor declared on every dial (see tlsContext
                // docblock for where the declaration binds vs the manual mask).
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                    | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ], $ssl, 'default arm must carry the strict section with the protocol floor');
    }

    /**
     * C32 REAL-side regression pin: with use_ssl_verification=false the
     * INSECURE context reaches the dialed pooled connection (the documented
     * broken-system-CA-store escape hatch — phlix-myanimelist-014 retracted
     * the old "self-hosted proxy" justification: no proxy is wired on this
     * path) and the plugin logs a warning — the
     * silent-inert-toggle class of bug can never return.
     */
    public function test_disabled_tls_setting_reaches_dialed_connection_as_insecure_context_and_warns(): void
    {
        $warnings = [];
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$warnings): void {
                $warnings[] = (string) $message;
            }
        );

        $ssl = $this->dialedSslContext(
            ['client_id' => 'test-id', 'use_ssl_verification' => false],
            $logger
        );

        $this->assertSame([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'SNI_enabled' => true,
                'peer_name' => 'api.myanimelist.net',
                // The escape hatch relaxes peer AUTHENTICATION only — the
                // protocol floor rides the lax arm unchanged.
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                    | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ], $ssl, 'toggle=false must reach the dial as an explicit lax ssl section');

        $this->assertCount(1, $warnings, 'disabling verification must log exactly one warning');
        $this->assertStringContainsString('use_ssl_verification', $warnings[0]);
        // MAL-09 attribution: the channel is still encrypted — what is lost is
        // PEER authentication, so the warning must say so, not claim the
        // credential "crosses the network unauthenticated".
        $this->assertStringContainsString(
            'credential then travels to a peer whose identity is not verified',
            $warnings[0]
        );
        $this->assertStringNotContainsString('unauthenticated', $warnings[0]);
    }

    /**
     * Pool-options pin: the client constructor's timeout budget must reach the
     * vendored ConnectionPool's OWN option array — the sole structure the
     * library actually consults (closeTimeoutConnection() reads
     * $this->options['connect_timeout'] and ['timeout'] and nothing else).
     *
     * This is the REAL-side pin for the connect-timeout and pool-read-timeout
     * config: the vendor ships 30s defaults for both, a triple of the plugin's
     * 10s deadline, so a black-holed endpoint would sit in SYN long
     * after requestAndWait() had given up. A constructor regression (option
     * name drift, dropped key) lands this test red while the request-level
     * mirror — which the vendor never reads — stays silently inert.
     */
    public function test_client_constructor_timeouts_reach_the_pool_options_not_vendor_defaults(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);
        // Construction requires the hooked regime (phlix-myanimelist-004).
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);

        $client = $this->invoke($provider, 'getHttpClient', []);

        $poolProp = new \ReflectionProperty(Client::class, '_connectionPool');
        $poolProp->setAccessible(true);
        $pool = $poolProp->getValue($client);
        $this->assertIsObject($pool);

        $optionsProp = new \ReflectionProperty($pool, 'options');
        $optionsProp->setAccessible(true);
        /** @var array<string, mixed> $poolOptions */
        $poolOptions = $optionsProp->getValue($pool);

        // Our values must WIN over the vendor's 30s defaults.
        $this->assertSame(10, $poolOptions['timeout']);
        $this->assertSame(5, $poolOptions['connect_timeout']);
        // The complete ssl section rides into the pool options too (it is the
        // same `context` the dialed-connection tests read off the socket).
        $this->assertArrayHasKey('context', $poolOptions);

        // Vendor tripwire (same scan style as the insecure-defaults pins):
        // the pool really reads these option names — an upgrade renaming them
        // must redden this before our budget silently evaporates.
        $poolFile = (new \ReflectionClass($pool))->getFileName();
        $this->assertIsString($poolFile);
        $poolSource = (string) file_get_contents($poolFile);
        $this->assertStringContainsString("\$this->options['connect_timeout']", $poolSource);
        $this->assertStringContainsString("\$this->options['timeout']", $poolSource);
    }

    /**
     * Coupling pin: the USER_AGENT constant's version segment must match
     * plugin.json's declared version.
     *
     * Attribution that misstates the release is worse than none — it poisons
     * upstream log analysis. The literal lives in the class (hot-path, no JSON
     * parse per request); this test is the release ritual's tooth: bumping
     * plugin.json without re-deriving the User-Agent goes red here.
     */
    public function test_user_agent_version_is_coupled_to_plugin_json(): void
    {
        $userAgent = (new \ReflectionClass(MyanimelistTransport::class))->getConstant('USER_AGENT');
        $this->assertIsString($userAgent);

        $manifestPath = dirname(__DIR__, 2) . '/plugin.json';
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $version = $manifest['version'] ?? null;
        $this->assertIsString($version);

        // The literal embeds the version as `/<version> ` (slash-delimited,
        // space-closed before the contact URL) — pin exactly that seam.
        $this->assertStringContainsString(
            '/' . $version . ' ',
            $userAgent,
            'User-Agent version segment must equal plugin.json version'
        );
    }

    /**
     * MAL-06 boundary parse: `use_ssl_verification` is resolved ONCE in the
     * constructor into the typed `verifyTls` property, so the constructed
     * provider already carries the posture before any client is built.
     */
    public function test_tls_posture_is_resolved_at_constructor_boundary(): void
    {
        $prop = new \ReflectionProperty(MyanimelistTransport::class, 'verifyTls');
        $prop->setAccessible(true);

        $this->assertTrue($prop->getValue($this->transportOf($this->makeDriver(['client_id' => 'test-id']))));
        $this->assertFalse($prop->getValue($this->transportOf($this->makeDriver(
            ['client_id' => 'test-id', 'use_ssl_verification' => false]
        ))));
        $this->assertFalse(
            (new \ReflectionClass(MyanimelistMetadataProvider::class))->hasProperty('settings'),
            'the raw settings array must not be retained for later re-reads'
        );
    }

    /**
     * Non-bool / ambiguous `use_ssl_verification` values for the fail-safe
     * rows of the constructor coercion table.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function failSafeTlsSettingProvider(): array
    {
        return [
            'null'          => [null],
            'bool true'     => [true],
            'string false'  => ['false'],
            'string 0'      => ['0'],
            'int 0'         => [0],
            'empty string'  => [''],
            'string off'    => ['off'],
            'empty array'   => [[]],
        ];
    }

    /**
     * MAL-06 / MAL-13 fail-safe direction: every value other than a genuine
     * boolean `false` resolves to verification ON — the strict context reaches
     * the dialed pooled connection and no insecure-path warning is logged.
     *
     */
    #[DataProvider('failSafeTlsSettingProvider')]
    public function test_non_false_tls_setting_values_fail_safe_to_strict_context(mixed $value): void
    {
        $warnings = [];
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$warnings): void {
                $warnings[] = (string) $message;
            }
        );

        $ssl = $this->dialedSslContext(
            ['client_id' => 'test-id', 'use_ssl_verification' => $value],
            $logger
        );

        $this->assertTrue($ssl['ssl']['verify_peer'] ?? null);
        $this->assertTrue($ssl['ssl']['verify_peer_name'] ?? null);
        $this->assertFalse($ssl['ssl']['allow_self_signed'] ?? null);
        $this->assertSame([], $warnings, 'a fail-safe (verified) posture must not log the insecure warning');
    }

    /**
     * phlix-myanimelist-013 REAL-side pin: with ca_bundle set, the dialed
     * pooled connection carries the STRICT ssl section plus `cafile` — the
     * trust anchor reaches the socket bytes, and verification stays on.
     */
    public function test_ca_bundle_reaches_dialed_connection_as_strict_context_with_cafile(): void
    {
        $bundle = (string) tempnam(sys_get_temp_dir(), 'malbundle');
        file_put_contents($bundle, "-----BEGIN CERTIFICATE-----\nthrowaway\n");

        try {
            $ssl = $this->dialedSslContext([
                'client_id' => 'test-id',
                'ca_bundle' => $bundle,
            ]);

            $this->assertSame([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                    'SNI_enabled' => true,
                    'peer_name' => 'api.myanimelist.net',
                    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                        | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                    'cafile' => $bundle,
                ],
            ], $ssl, 'ca_bundle must pin cafile on the strict arm');
        } finally {
            unlink($bundle);
        }
    }

    /**
     * phlix-myanimelist-013 precedence law: a ca_bundle is an authentication
     * posture, never a relaxation — the raw verify-off toggle cannot cancel
     * it. The dial carries the strict arm with cafile and the insecure
     * warning must NOT fire: an operator who set both (e.g. toggled off
     * before acquiring their private CA, then pinned the bundle) gets
     * verification, not the escape hatch.
     */
    public function test_ca_bundle_overrides_verify_off_toggle_and_silences_the_insecure_warning(): void
    {
        $bundle = (string) tempnam(sys_get_temp_dir(), 'malbundle');
        file_put_contents($bundle, "-----BEGIN CERTIFICATE-----\nthrowaway\n");

        try {
            $warnings = [];
            $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
            $logger->method('warning')->willReturnCallback(
                static function (string|\Stringable $message) use (&$warnings): void {
                    $warnings[] = (string) $message;
                }
            );

            $ssl = $this->dialedSslContext(
                [
                    'client_id' => 'test-id',
                    'use_ssl_verification' => false,
                    'ca_bundle' => $bundle,
                ],
                $logger
            );

            $this->assertTrue($ssl['ssl']['verify_peer'], 'a pinned trust anchor forces verification on');
            $this->assertTrue($ssl['ssl']['verify_peer_name']);
            $this->assertFalse($ssl['ssl']['allow_self_signed']);
            $this->assertSame($bundle, $ssl['ssl']['cafile'] ?? null);
            $this->assertSame([], $warnings, 'the effective posture is strict, so the verify-off warning must not fire');
        } finally {
            unlink($bundle);
        }
    }

    /**
     * phlix-myanimelist-014: the verify-off warning must state the real
     * accepted use (a broken system CA store) and must no longer advise the
     * nonexistent proxy deployment — an operator following the old text
     * literally got a DIRECT connection with authentication dropped, strictly
     * worse than the failure they were routing around.
     */
    public function test_verify_off_warning_retracts_the_proxy_claim_and_names_the_real_use(): void
    {
        $warnings = [];
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$warnings): void {
                $warnings[] = (string) $message;
            }
        );

        $this->dialedSslContext(
            ['client_id' => 'test-id', 'use_ssl_verification' => false],
            $logger
        );

        $this->assertCount(1, $warnings);
        // The retraction must remove the ADVISORY proxy sentence — the old
        // text told operators to run this "behind a trusted self-hosted
        // proxy", a deployment path that does not exist on this transport.
        // The word may still appear in the negating retraction ("no proxy
        // path exists here"); what can never return is the advice itself.
        $this->assertStringNotContainsString('Only use this behind', $warnings[0]);
        $this->assertStringNotContainsString('behind a trusted self-hosted proxy', $warnings[0]);
        $this->assertStringContainsString('CA store', $warnings[0], 'the warning must name the real accepted use (broken system CA store)');
        $this->assertStringContainsString('ca_bundle', $warnings[0], 'the warning must point at the middle rung that repairs the posture');
    }

    /**
     * phlix-myanimelist-013 acceptance handshake: a throwaway CA signs a
     * server cert whose SAN is the pinned MAL host; a local TLS server holds
     * it; the plugin's REAL dialed ssl context (built through the vendored
     * ConnectionPool exactly as a production dial would) must complete a
     * handshake against it when ca_bundle pins that CA — and the same
     * context WITHOUT the pin must be refused by the system store. Together
     * the two legs prove the cafile injection is operative, not decorative:
     * verification stays ON and the anchor is what makes it pass.
     */
    public function test_ca_bundle_pin_completes_a_real_handshake_against_a_throwaway_ca(): void
    {
        $openssl = '/usr/bin/openssl';
        if (!is_executable($openssl)) {
            $this->markTestSkipped('no system openssl at /usr/bin/openssl to mint the throwaway CA');
        }

        $dir = (string) (sys_get_temp_dir() . '/mal-ca-' . bin2hex(random_bytes(4)));
        $this->assertTrue(mkdir($dir, 0700, true));

        try {
            $run = static function (string $args) use ($openssl): void {
                exec($openssl . ' ' . $args . ' 2>/dev/null', $out, $rc);
                if ($rc !== 0) {
                    self::markTestSkipped('openssl ' . $args . ' failed (rc=' . $rc . '); throwaway CA unavailable');
                }
            };

            $run('req -x509 -newkey rsa:2048 -keyout ' . $dir . '/ca.key -out ' . $dir . '/ca.pem'
                . ' -days 2 -nodes -subj "/CN=phlix-mal-throwaway-ca"'
                . ' -addext "basicConstraints=critical,CA:TRUE"'
                . ' -addext "keyUsage=critical,keyCertSign,cRLSign"');
            $run('req -newkey rsa:2048 -keyout ' . $dir . '/server.key -out ' . $dir . '/server.csr'
                . ' -nodes -subj "/CN=api.myanimelist.net"');
            $run('x509 -req -in ' . $dir . '/server.csr -CA ' . $dir . '/ca.pem -CAkey ' . $dir . '/ca.key'
                . ' -out ' . $dir . '/server.pem -days 2 -copy_extensions copy');

            // Loopback TLS server on a free port; the cert it serves is signed
            // ONLY by the throwaway CA, so the system store cannot verify it.
            $server = null;
            $port = 0;
            for ($attempt = 0; $attempt < 3 && $server === null; $attempt++) {
                $candidate = random_int(21000, 60000);
                $probe = @stream_socket_server('tcp://127.0.0.1:' . $candidate, $pe, $ps);
                if ($probe === false) {
                    continue;
                }
                fclose($probe);

                $proc = proc_open(
                    [$openssl, 's_server', '-accept', (string) $candidate,
                        '-cert', $dir . '/server.pem', '-key', $dir . '/server.key', '-www'],
                    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $pipes
                );
                if (!is_resource($proc)) {
                    continue;
                }

                $deadline = microtime(true) + 5.0;
                while (microtime(true) < $deadline) {
                    $c = @stream_socket_client('tcp://127.0.0.1:' . $candidate, $ce, $cs, 0.3);
                    if (is_resource($c)) {
                        fclose($c);
                        $server = $proc;
                        $port = $candidate;
                        break;
                    }
                    usleep(100000);
                }
                if ($server === null) {
                    proc_terminate($proc);
                    proc_close($proc);
                }
            }

            if ($server === null) {
                $this->markTestSkipped('could not start a loopback openssl s_server');
            }

            try {
                // Leg 1: the plugin's REAL dialed context with the bundle
                // pinned — verification ON, anchor = throwaway CA.
                $pinned = $this->dialedSslContext([
                    'client_id' => 'test-id',
                    'ca_bundle' => $dir . '/ca.pem',
                ]);
                $ctxPinned = stream_context_create($pinned);
                $conn = @stream_socket_client(
                    'ssl://127.0.0.1:' . $port,
                    $en,
                    $es,
                    5.0,
                    STREAM_CLIENT_CONNECT,
                    $ctxPinned
                );
                $this->assertIsResource(
                    $conn,
                    'the ca_bundle-pinned strict context must complete a real handshake: ' . $es
                );
                if (is_resource($conn)) {
                    fclose($conn);
                }

                // Leg 2 (control): the same strict arm WITHOUT the pin is
                // refused — the throwaway CA is in no system store, so Leg 1
                // passing is attributable to the injected cafile, not to a
                // lax default that crept in.
                $unpinned = $this->dialedSslContext(['client_id' => 'test-id']);
                $ctxUnpinned = stream_context_create($unpinned);
                $conn2 = @stream_socket_client(
                    'ssl://127.0.0.1:' . $port,
                    $en2,
                    $es2,
                    5.0,
                    STREAM_CLIENT_CONNECT,
                    $ctxUnpinned
                );
                $this->assertIsNotResource(
                    $conn2,
                    'verification must stay ON: the system store cannot verify the throwaway chain, '
                    . 'and a ca_bundle-less dial must fail it'
                );
                if (is_resource($conn2)) {
                    fclose($conn2);
                }
            } finally {
                proc_terminate($server);
                $status = proc_get_status($server);
                $grace = microtime(true) + 2.0;
                while (($status['running'] ?? false) && microtime(true) < $grace) {
                    usleep(50000);
                    $status = proc_get_status($server);
                }
                if ($status['running'] ?? false) {
                    proc_terminate($server, SIGKILL);
                }
                proc_close($server);
            }
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($dir);
        }
    }

    /**
     * C32 root-cause tripwire over the locked vendor package: the string
     * `verify_ssl` appears nowhere in workerman/http-client (why the old
     * request option was inert), while the client-constructor `context` the
     * fix now uses is genuinely consumed by ConnectionPool::create().
     * If a future vendor bump introduces `verify_ssl`, this reddens on
     * purpose to force a re-review of where the toggle belongs.
     */
    public function test_vendored_transport_consumes_context_and_never_verify_ssl(): void
    {
        $srcDir = dirname(__DIR__, 2) . '/vendor/workerman/http-client/src';
        $this->assertDirectoryIsReadable($srcDir);

        $files = glob($srcDir . '/*.php');
        $this->assertIsArray($files);
        $this->assertNotEmpty($files, 'no workerman/http-client sources found to scan');

        $poolSeen = false;
        foreach ($files as $file) {
            $source = file_get_contents($file);
            $this->assertIsString($source);
            $this->assertStringNotContainsString(
                'verify_ssl',
                $source,
                "library read-path changed: $file now mentions verify_ssl"
            );
            if (basename($file) === 'ConnectionPool.php') {
                $poolSeen = true;
                $this->assertStringContainsString(
                    "\$this->options['context']",
                    $source,
                    'ConnectionPool must still consume the client-constructor context option'
                );
                $this->assertStringContainsString(
                    "'verify_peer' => false",
                    $source,
                    'ConnectionPool insecure default moved - re-verify the plugin strict override'
                );
            }
        }
        $this->assertTrue($poolSeen, 'ConnectionPool.php missing from the scan set');
    }

    /**
     * M-MYANIMELIST-07 law: the credential header must never be re-issued on a
     * redirect. The vendored workerman/http-client v3.1.3 defaults to
     * `allow_redirects => ['max' => 5]` and Request::redirect() re-issues the
     * SAME options array — including our `headers` with X-MAL-CLIENT-ID — to
     * whatever Location the server named, cross-origin included (Client.php
     * queues the follow-up; Request::end() then applies options['headers'] on
     * the NEW host). The provider must explicitly refuse redirects.
     *
     * RED before the fix: the captured options carry no allow_redirects, so the
     * library default follows the 3xx and the follow-up request arrives at the
     * hostile host still holding the credential.
     */
    public function test_request_and_wait_refuses_redirects_so_the_client_id_never_leaves_the_api_host(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class extends Client {
            private array $capturedOptions = [];

            public function request(string $url, array $options = []): mixed
            {
                $this->capturedOptions = $options;
                if (isset($options['success'])) {
                    ($options['success'])(new Response(200, [], '{}'));
                }
                return null;
            }

            public function getCapturedOptions(): array
            {
                return $this->capturedOptions;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);

        $captured = $fakeClient->getCapturedOptions();

        // Option pin: the provider states the refusal explicitly.
        $this->assertSame(
            ['max' => 0],
            $captured['allow_redirects'] ?? null,
            'requestAndWait must send allow_redirects => [max => 0]; the library default (max 5)'
                . ' re-issues X-MAL-CLIENT-ID to any redirect target, cross-origin included'
        );

        // REAL-library pin: with the captured options, the FIRST 3xx must make
        // Workerman\Http\Request::redirect() refuse (false) — the follow-up
        // request object is never even constructed, and the 3xx response then
        // surfaces to the success callback (Client.php `!$new_request` branch),
        // where handleResponseObject() treats it as a non-2xx failure.
        $request = (new \Workerman\Http\Request('https://api.myanimelist.net/v2/anime/1'))
            ->setOptions($captured);
        $this->assertFalse(
            \Workerman\Http\Request::redirect(
                $request,
                new Response(302, ['Location' => 'https://evil.example.test/steal'], '')
            ),
            'A 3xx must not produce a follow-up request under the provider options'
        );

        // Control pinning the vulnerability itself (documented leak vector):
        // with only the library default options, redirect() DOES build the
        // follow-up aimed at the hostile host, and its options still carry the
        // credential header — which Request::end() applies there before send.
        // If this ever returns false, the vendor changed its default and the
        // explicit refusal above should be re-examined, so fail loudly.
        $naive = (new \Workerman\Http\Request('https://api.myanimelist.net/v2/anime/1'))
            ->setOptions(['headers' => ['X-MAL-CLIENT-ID' => 'test-id']]);
        $leak = \Workerman\Http\Request::redirect(
            $naive,
            new Response(302, ['Location' => 'https://evil.example.test/steal'], '')
        );
        $this->assertInstanceOf(
            \Workerman\Http\Request::class,
            $leak,
            'vendored redirect defaults changed — re-verify the allow_redirects law above'
        );
        $this->assertSame('evil.example.test', $leak->getUri()->getHost());
        $this->assertSame(
            'test-id',
            $leak->getOptions()['headers']['X-MAL-CLIENT-ID'] ?? '(absent)',
            'the follow-up options no longer carry the credential — vendor behavior changed'
        );
    }

    /**
     * Consequence guard for the refusal above: when the transport hands a bare
     * 3xx to the success callback (exactly what happens with redirects
     * refused), httpGetJson() must treat it as a failure — null, uncached —
     * never decoding a redirect body as data.
     */
    public function test_http_get_json_returns_null_on_3xx(): void
    {
        $provider = $this->makeProvider([
            '/anime/1' => new Response(302, ['Location' => 'https://evil.example.test/x'], '{"id":1}'),
        ]);

        $this->assertNull(
            $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1')
        );
    }

    /**
     * Resident-worker cache freshness law (M-MYANIMELIST-08): a cached body is
     * served only inside the TTL window; past it the URL is refetched and the
     * entry replaced. The clock is injected via a by-reference `use (&$now)`
     * closure so no test ever sleeps.
     */
    public function test_cache_entry_is_fresh_within_the_ttl_and_refetched_after(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $now = 1_760_000_000.0;

        $fakeClient = new class () extends Client {
            public int $requests = 0;

            public function __construct()
            {
                // Skip the parent ctor: it builds a ConnectionPool + coroutine
                // Channel that need a running event loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->requests++;
                ($options['success'])(new Response(200, [], '{"id":1,"title":"Generation ' . $this->requests . '"}'));

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $url = 'https://api.myanimelist.net/v2/anime/1';

        $first = $provider->httpGetJson($url);
        $this->assertSame('Generation 1', $first['title']);
        $this->assertSame(1, $fakeClient->requests);

        // +3540s: still inside the 3600s window — served from cache, zero requests.
        $now += 3540.0;
        $cached = $provider->httpGetJson($url);
        $this->assertSame('Generation 1', $cached['title']);
        $this->assertSame(1, $fakeClient->requests);

        // +60s more: past the window — refetched, and the fresh body replaces the entry.
        $now += 60.0;
        $refetched = $provider->httpGetJson($url);
        $this->assertSame('Generation 2', $refetched['title']);
        $this->assertSame(2, $fakeClient->requests);

        // And the replacement is cached again: a third call at the same time is free.
        $again = $provider->httpGetJson($url);
        $this->assertSame('Generation 2', $again['title']);
        $this->assertSame(2, $fakeClient->requests);
    }

    /**
     * The cache is capped: a write beyond CACHE_MAX_ENTRIES (512 — literal pin,
     * rotate with the constant) evicts the oldest-inserted entry.
     */
    public function test_cache_is_capped_with_oldest_entry_evicted(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":7,"title":"Fresh"}'),
        ]);
        // Constant fake monotonic base; seed stamps share it, so every entry
        // is exactly 0s old (freshness needs no wall clock — S-myanimelist-03).
        $provider->setClockForTest(static fn(): float => 1000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $cacheProp = $ref->getProperty('cache');
        $cacheProp->setAccessible(true);

        $seed = [];
        for ($i = 0; $i < 512; $i++) {
            $seed['seed-' . $i] = [['seed' => $i], 1000.0];
        }
        $cacheProp->setValue($this->transportOf($provider), $seed);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/7');

        /** @var array<string, array{0: array<string, mixed>, 1: float}> $cache */
        $cache = $cacheProp->getValue($this->transportOf($provider));
        $this->assertCount(512, $cache);
        $this->assertArrayNotHasKey('seed-0', $cache);
        $this->assertArrayHasKey('seed-511', $cache);
        $this->assertArrayHasKey(md5('https://api.myanimelist.net/v2/anime/7'), $cache);
    }

    /**
     * phlix-myanimelist-022 (S-mal-016): each cache write sweeps expired
     * entries from a bounded head sample (EXPIRY_SWEEP_SAMPLE=32 — literal
     * pin, rotate with the constant). Seeded 40 fully-lapsed entries: the
     * first 32 leave residency with the write, the 8 past the sample bound
     * survive it — the sweep is opportunistic, not a full pass.
     */
    public function test_write_leg_sweeps_expired_entries_from_the_bounded_head_sample(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":7,"title":"Fresh"}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $cacheProp = $ref->getProperty('cache');
        $cacheProp->setAccessible(true);

        $seed = [];
        for ($i = 0; $i < 40; $i++) {
            // Stamp one full TTL back: lapsed under the read-leg rule
            // (now - stamp >= CACHE_TTL_SEC), so the sweep must see them dead.
            $seed['seed-' . $i] = [['seed' => $i], 1000.0 - 3600.0];
        }
        $cacheProp->setValue($this->transportOf($provider), $seed);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/7');

        /** @var array<string, array{0: array<string, mixed>, 1: float}> $cache */
        $cache = $cacheProp->getValue($this->transportOf($provider));
        for ($i = 0; $i < 32; $i++) {
            $this->assertArrayNotHasKey('seed-' . $i, $cache, 'expired entry ' . $i . ' inside the sample must be swept');
        }
        for ($i = 32; $i < 40; $i++) {
            $this->assertArrayHasKey('seed-' . $i, $cache, 'entry past the 32-wide sample bound must survive this write');
        }
        $this->assertArrayHasKey(md5('https://api.myanimelist.net/v2/anime/7'), $cache);
        $this->assertCount(9, $cache);
    }

    /**
     * The acceptance law for phlix-myanimelist-022: a hot keyspace whose
     * TTLs have all lapsed converges to bounded LIVE residency through
     * ordinary writes alone — no disable cycle. A full 512-entry map of dead
     * stamps plus 20 fresh lookups must end holding exactly those 20, where
     * the old lazy-drop/one-LRU-evict-per-write posture would have left 492
     * stale-but-retained structures parked behind the cap.
     */
    public function test_lapsed_hot_keyspace_converges_to_bounded_live_residency_without_a_disable_cycle(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":7,"title":"Fresh"}'),
        ]);
        $now = 1000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });
        // Realistic park semantics (S-mal-013): a sleep that ran advances the
        // monotonic base, so the limiter's reserve-before-yield never drifts
        // the owed wait past the bounded-park envelope on a fixed base.
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$now): void {
            $now += $seconds;
        });

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $cacheProp = $ref->getProperty('cache');
        $cacheProp->setAccessible(true);

        $seed = [];
        for ($i = 0; $i < 512; $i++) {
            $seed['seed-' . $i] = [['seed' => $i], 1000.0 - 3600.0];
        }
        $cacheProp->setValue($this->transportOf($provider), $seed);

        for ($i = 1; $i <= 20; $i++) {
            $provider->httpGetJson('https://api.myanimelist.net/v2/anime/' . $i);
        }

        /** @var array<string, array{0: array<string, mixed>, 1: float}> $cache */
        $cache = $cacheProp->getValue($this->transportOf($provider));
        $this->assertCount(20, $cache, 'residency must converge to the live writes: 16 sweeps drain all 512 dead seeds');
        foreach ($cache as $key => $entry) {
            $this->assertStringNotContainsString('seed-', (string) $key);
            $this->assertLessThan(3600.0, 1000.0 - $entry[1], 'every resident entry is fresh');
        }
    }

    /**
     * phlix-myanimelist-022 (S-mal-016) on the tombstone leg: a 404 write
     * sweeps aged stamps from the same bounded head sample. FIFO order means
     * the head holds the first-to-lapse entries; fresh future stamps inside
     * the sample are never touched.
     */
    public function test_tombstone_write_sweeps_aged_stamps_from_the_bounded_head_sample(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(404, [], '{"error":"not_found"}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $negProp = $ref->getProperty('negativeCache');
        $negProp->setAccessible(true);

        $seed = [];
        for ($i = 0; $i < 40; $i++) {
            // Expiry at or before "now": lapsed under the read-leg rule
            // (now >= stamp), so the sweep must drop them.
            $seed['seed-' . $i] = 1000.0;
        }
        $negProp->setValue($this->transportOf($provider), $seed);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/999999');

        /** @var array<string, float> $negative */
        $negative = $negProp->getValue($this->transportOf($provider));
        for ($i = 0; $i < 32; $i++) {
            $this->assertArrayNotHasKey('seed-' . $i, $negative, 'aged tombstone ' . $i . ' inside the sample must be swept');
        }
        for ($i = 32; $i < 40; $i++) {
            $this->assertArrayHasKey('seed-' . $i, $negative, 'tombstone past the sample bound must survive this write');
        }
        $this->assertArrayHasKey(md5('https://api.myanimelist.net/v2/anime/999999'), $negative);
        $this->assertCount(9, $negative);
    }

    /**
     * Fresh tombstones inside the sample window are never swept: the sweep
     * shares the read leg's expiry rule exactly, so a live suppression stamp
     * keeps answering at zero transport cost.
     */
    public function test_tombstone_sweep_never_drops_fresh_stamps(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(404, [], '{"error":"not_found"}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $negProp = $ref->getProperty('negativeCache');
        $negProp->setAccessible(true);

        $seed = [];
        for ($i = 0; $i < 32; $i++) {
            $seed['seed-' . $i] = 1060.0; // fresh: expires 60 s ahead
        }
        $negProp->setValue($this->transportOf($provider), $seed);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/999999');

        /** @var array<string, float> $negative */
        $negative = $negProp->getValue($this->transportOf($provider));
        $this->assertCount(33, $negative, '32 fresh seeds + the new tombstone');
    }

    /**
     * NSFW default-deny posture (M-MYANIMELIST-08): the plugin never sends the
     * `nsfw`/`nsfw_all` search parameters, so MAL's API-side default omits
     * adult entries from results. Pinned at the wire: the actual request URL
     * carries no nsfw parameter at all.
     */
    public function test_search_request_omits_nsfw_parameters(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class () extends Client {
            public ?string $lastUrl = null;

            public function __construct()
            {
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->lastUrl = $url;
                ($options['success'])(new Response(200, [], '{"data":[]}'));

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setTimerSleepForTest(static function (float $s): void {
        });

        $provider->setWaitTickForTest(static function (): void {
        });

        $this->assertNull($this->invoke($provider, 'findIdByTitleInternal', ['Some Title']));

        $this->assertNotNull($fakeClient->lastUrl);
        $this->assertStringNotContainsString('nsfw', (string) $fakeClient->lastUrl);
        $this->assertStringContainsString('q=', (string) $fakeClient->lastUrl);
    }

    /**
     * M-16 (minors lane W-min70): every non-2xx failure must leave a log
     * trace naming the STATUS CODE. A rejected credential (401/403) escalates
     * to warning — the operator-error case that otherwise lives forever as an
     * invisible "no results" — and other failures land at debug. The logged
     * line must never carry the response body (remote-controlled bytes).
     * A 2xx is the zero-log control.
     */
    public function test_non_2xx_failures_log_the_status_code_never_the_body(): void
    {
        $cases = [
            [401, 'warning', '{"error":"invalid_client","note":"SECRET-BODY-MARKER"}'],
            [403, 'warning', '{"error":"forbidden","note":"SECRET-BODY-MARKER"}'],
            [404, 'debug', '{"error":"not_found","note":"SECRET-BODY-MARKER"}'],
            [500, 'debug', 'INTERNAL-Secret-body-marker'],
            [503, 'debug', '{"error":"unavailable","note":"SECRET-BODY-MARKER"}'],
            [200, null, '{"id":1,"note":"SECRET-BODY-MARKER"}'],
        ];

        foreach ($cases as [$status, $level, $body]) {
            /** @var list<array{0: string, 1: string}> $records */
            $records = [];

            $capture = static function (string $lvl) use (&$records): callable {
                return static function ($message) use (&$records, $lvl): void {
                    $records[] = [$lvl, (string) $message];
                };
            };

            $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
            $logger->method('warning')->willReturnCallback($capture('warning'));
            $logger->method('debug')->willReturnCallback($capture('debug'));

            $provider = $this->makeProvider([
                'api.myanimelist.net' => new Response($status, ['X-Err' => 'SECRET-HEADER-MARKER'], $body),
            ]);
            $provider->setLogger($logger);

            $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

            if ($level === null) {
                $this->assertIsArray($result, 'the 2xx control must succeed');
                $this->assertSame([], $records, 'a 2xx must not log anything');
                continue;
            }

            $this->assertNull($result, "HTTP $status must stay null");

            $this->assertCount(1, $records, "HTTP $status must log exactly one line");
            $this->assertSame($level, $records[0][0], "HTTP $status log level");
            $this->assertStringContainsString((string) $status, $records[0][1], 'the line names the status code');
            $this->assertStringNotContainsString('SECRET-BODY-MARKER', $records[0][1], 'body bytes never reach the log');
            $this->assertStringNotContainsString('SECRET-HEADER-MARKER', $records[0][1], 'header values never reach the log');
        }
    }

    /**
     * myanimelist-063 (S-mal-026): the credential class (401/403) names
     * itself ONCE per dedup window. The first rejection inside a window
     * logs the distinct 'credential rejected by MAL — verify client_id'
     * class warning; every repeat inside the SAME window — whatever its
     * status — stays per-request debug, and a rejection once the window
     * lapses re-announces the class line. The REQUESTS remain unbudgeted
     * (no tombstone on 401/403): only the log line is deduped, so an auth
     * repair still takes effect immediately. Stepping fake clock with the
     * park advancing it (shared-clock harness idiom) — no test sleeps.
     */
    public function test_credential_class_warning_is_deduplicated_per_window(): void
    {
        /** @var list<array{0: string, 1: string}> $records */
        $records = [];

        $capture = static function (string $lvl) use (&$records): callable {
            return static function ($message) use (&$records, $lvl): void {
                $records[] = [$lvl, (string) $message];
            };
        };

        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback($capture('warning'));
        $logger->method('debug')->willReturnCallback($capture('debug'));

        $provider = $this->makeProvider([
            'anime/1' => new Response(401, [], '{"error":"invalid_client","note":"SECRET-BODY-MARKER"}'),
            'anime/2' => new Response(403, [], '{"error":"forbidden","note":"SECRET-BODY-MARKER"}'),
        ]);
        $provider->setLogger($logger);

        $now = 1000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });
        // The fake park advances the fake clock by exactly the wait it owed,
        // so the limiter's slot maths terminates against the same base.
        $provider->setTimerSleepForTest(static function (float $s) use (&$now): void {
            $now += $s;
        });

        /** @return list<array{0: string, 1: string}> */
        $classWarnings = static function (array $records): array {
            return array_values(array_filter(
                $records,
                static fn (array $r): bool => str_contains($r[1], 'credential rejected by MAL — verify client_id')
            ));
        };

        // One window, three rejections across BOTH credential statuses.
        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/2'));
        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));

        $classLines = $classWarnings($records);
        $this->assertCount(1, $classLines, 'exactly one class warning per window, whatever the repeat count');
        $this->assertSame('warning', $classLines[0][0], 'the class line logs at warning level');
        $this->assertStringContainsString('401', $classLines[0][1], 'the class line names the status');
        $this->assertStringNotContainsString('SECRET-BODY-MARKER', $classLines[0][1], 'body bytes never reach the log');

        $repeatDebug = array_values(array_filter(
            $records,
            static fn (array $r): bool => $r[0] === 'debug' && str_contains($r[1], 'MAL API returned HTTP')
        ));
        $this->assertCount(2, $repeatDebug, 'repeated 401/403s stay per-request debug');
        $this->assertStringContainsString('403', $repeatDebug[0][1], 'the debug line names the status');

        // Window lapse (CREDENTIAL_WARN_WINDOW_SEC = 60 s from the first
        // rejection at 1000.0): the class line re-announces itself.
        $now = 1060.0;
        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/2'));

        $classLines = $classWarnings($records);
        $this->assertCount(2, $classLines, 'a rejection past the window opens a fresh class warning');
        $this->assertStringContainsString('403', $classLines[1][1], 'the fresh class line names the new status');
    }

    /**
     * M-08 (minors lane W-min73): transport exception messages are composed
     * from REMOTE bytes — the vendored Request::onMessage throws
     * `Invalid response string: <start-line>` and unexpected-close errors
     * embed the peer address. Their getMessage() must never enter the log raw:
     * control characters (NUL, ESC sequences, CR/LF beyond the logger's own
     * line break) would enable terminal/log injection for whoever tails the
     * file. Scrub to printable ASCII, cap the length, keep the diagnosis.
     *
     */
    #[DataProvider('dirtyTransportExceptionProvider')]
    public function test_transport_exception_messages_are_scrubbed_before_logging(string $dirty, string $marker): void
    {
        /** @var list<array{0: string, 1: string}> $records */
        $records = [];

        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(
            /** @param mixed $message */
            static function ($message) use (&$records): void {
                $records[] = ['debug', (string) $message];
            }
        );

        $provider = $this->makeDriver(['client_id' => 'test-id']);

        // Two failure vectors reach requestAndWait(): an exception thrown
        // synchronously out of Client::request(), and the async `error`
        // callback the transport fires on a broken connection. Both must scrub.
        $fakeClient = new class ($dirty) extends Client {
            public bool $resolveError = false;

            public function __construct(private string $dirty)
            {
            }

            public function request(string $url, array $options = []): mixed
            {
                if ($this->resolveError) {
                    ($options['error'])(new \RuntimeException($this->dirty));

                    return null;
                }

                throw new \RuntimeException($this->dirty);
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        // Vector 1: synchronous throw from request().
        $provider->setLogger($logger);
        $this->assertNull($this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']));

        // Vector 2: the transport fires the installed `error` callback.
        $fakeClient->resolveError = true;
        $recordsBefore = count($records);
        $this->assertNull($this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']));

        $this->assertGreaterThan($recordsBefore, $records, 'the error vector must also log');

        foreach ($records as [$level, $message]) {
            $this->assertSame('debug', $level);
            $this->assertStringContainsString($marker, $message, 'the diagnosis text survives the scrub');
            $this->assertSame(
                0,
                preg_match('/[^\x20-\x7E]/', $message),
                'no control/ESC/NUL/CR/LF bytes may reach the log'
            );
            $this->assertLessThanOrEqual(
                // Whichever of the two failure vectors logged, the scrubbed
                // payload is capped at 200; add the LONGER of the two prefixes.
                max(strlen('MAL API request threw: '), strlen('MAL API transport error: ')) + 200,
                strlen($message),
                'the scrubbed message must be length-capped'
            );
        }

        // The two vectors must be distinguishable at the prefix.
        $this->assertStringContainsString('MAL API request threw: ', $records[0][1]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dirtyTransportExceptionProvider(): array
    {
        return [
            'malformed start-line' => [
                "Invalid response string: HTTP/1.1\x1b[31m\x00\r\nMARKER-OK" . str_repeat('Y', 300),
                'MARKER-OK',
            ],
            'peer-address close' => [
                "connection closed by 10.9.8.7:9999\x1b[J\x00 PEER-CLOSE-MARKER",
                'PEER-CLOSE-MARKER',
            ],
        ];
    }

    /**
     * M-17 (minors lane W-min73): RFC 9110 allows Retry-After as either delta
     * seconds OR an HTTP-date. The delta branch was pinned by the majors era;
     * the date branch must record the DISTANCE from now to the named instant
     * (never the raw epoch timestamp), clamp into [0, MAX_RETRY_AFTER_SEC],
     * and fall back to the safe 1.0s default for past dates and garbage.
     * S-myanimelist-03: the assertions run on an injected monotonic base of
     * exactly 1000.0, so every expectation is an exact constant (or a tight
     * window where the header's second-truncation leaves genuine slack).
     */
    public function test_retry_after_http_date_records_distance_to_named_instant(): void
    {
        $when = (new \DateTimeImmutable('now +90 seconds', new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::RFC7231);
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => $when], '{}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));

        $until = $this->retryAfterUntil($provider);

        // The distance (epoch-to-epoch at parse, ~90s with sub-second and
        // header-truncation slack) is bridged onto the monotonic base:
        // 1000.0 + ~90. Pre-fix the epoch header minus the fake reading
        // scored ~1.8e9, clamped to 300 -> exactly 1300.0, convicted here.
        $this->assertGreaterThan(1087.5, $until, 'the ~90s distance must be honored');
        $this->assertLessThan(1091.5, $until, 'never the raw epoch timestamp (that would be ~1.8e9)');
    }

    public function test_retry_after_http_date_in_the_past_uses_default_interval(): void
    {
        $when = (new \DateTimeImmutable('now -3600 seconds', new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::RFC7231);
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => $when], '{}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $until = $this->retryAfterUntil($provider);

        // A released window clamps to 0 distance -> the safe default 1.0s
        // back-off, armed on the monotonic base.
        $this->assertSame(1001.0, $until, 'a past date must park exactly one default interval');
    }

    public function test_retry_after_http_date_far_future_is_clamped_to_the_cap(): void
    {
        $when = (new \DateTimeImmutable('now +99999 seconds', new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::RFC7231);
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => $when], '{}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $until = $this->retryAfterUntil($provider);

        $this->assertSame(
            1300.0,
            $until,
            'hostile far-future dates cannot park the worker past the 300s cap'
        );
    }

    public function test_retry_after_unparseable_value_uses_default_interval(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => 'notadate'], '{}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $until = $this->retryAfterUntil($provider);

        $this->assertSame(1001.0, $until, 'garbage falls back to exactly one default interval');
    }

    /**
     * PG-060 (review plugin-mal__srphp #13[i]): the docblock claims the
     * HTTP-date branch parses STRICTLY against the RFC 7231 fixed shape, but
     * createFromFormat resolves a contradictory weekday by silently shifting
     * the day forward until it matches (reproduced: "Sat" against a Friday
     * date parsed one day ahead, delta ~86400s — clamped, that parks the
     * resident worker for the full 300s cap on a malformed header). Strict
     * means canonical: a contradictory HTTP-date falls back to the default
     * interval, never to the parser-shifted instant.
     */
    public function test_retry_after_http_date_with_contradictory_weekday_uses_default_interval(): void
    {
        $weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $header = (new \DateTimeImmutable('now + 90 seconds', new \DateTimeZone('UTC')))
            ->format(\DateTimeInterface::RFC7231);
        $trueWeekday = substr($header, 0, 3);
        // Name the FOLLOWING weekday for the same date — the header is
        // self-contradictory whatever day the suite runs on.
        $corrupt = $weekdays[(array_search($trueWeekday, $weekdays, true) + 1) % 7] . substr($header, 3);

        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => $corrupt], '{}'),
        ]);
        $provider->setClockForTest(static fn(): float => 1000.0);

        $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $until = $this->retryAfterUntil($provider);

        $this->assertSame(
            1001.0,
            $until,
            'a contradictory HTTP-date must not park the worker ~300s on the parser-shifted instant'
        );
    }

    // -------------------------------------------------------------------------
    // PG-173: response body size cap (bounds decode + cache amplification)
    // -------------------------------------------------------------------------

    /**
     * Read the declared cap from the class constant — the pin follows the
     * constant instead of restating a magic number.
     */
    private function maxResponseBytes(): int
    {
        $cap = (new \ReflectionClass(MyanimelistTransport::class))
            ->getConstant('MAX_RESPONSE_BYTES');
        $this->assertIsInt($cap, 'the provider must declare an int MAX_RESPONSE_BYTES cap');

        return $cap;
    }

    /**
     * The live response cache, read through the parent class (private parent
     * properties are not visible through the driver child's reflection).
     *
     * @return array<string, mixed>
     */
    private function cacheOf(MyanimelistMetadataProvider $provider): array
    {
        $prop = new \ReflectionProperty(MyanimelistTransport::class, 'cache');
        $prop->setAccessible(true);

        /** @var array<string, mixed> $cache */
        $cache = $prop->getValue($this->transportOf($provider));

        return $cache;
    }

    /**
     * PG-173a: a 2xx whose DECLARED Content-Length exceeds the cap is rejected
     * up front — decoded body bytes never enter json_decode() or the cache.
     */
    public function test_oversized_declared_content_length_is_rejected(): void
    {
        $cap = $this->maxResponseBytes();
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, ['Content-Length' => (string) ($cap + 1)], '{"id":1}'),
        ]);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertSame([], $this->cacheOf($provider), 'a rejected body must never enter the cache');
    }

    /**
     * PG-173b: with no Content-Length header to lean on, the ACTUAL body
     * size decides — over the cap is rejected and stays uncached.
     */
    public function test_oversized_actual_body_is_rejected(): void
    {
        $cap = $this->maxResponseBytes();
        $prefix = '{"id":1,"pad":"';
        $pad = $cap - strlen($prefix) - 2;
        $oversize = $prefix . str_repeat('x', $pad + 1) . '"}';
        $this->assertSame($cap + 1, strlen($oversize), 'fixture must be exactly one byte over the cap');

        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], $oversize),
        ]);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertSame([], $this->cacheOf($provider));
    }

    /**
     * PG-173c: the cap is inclusive at the boundary — a valid JSON object of
     * exactly MAX_RESPONSE_BYTES bytes is decoded and cached normally.
     */
    public function test_body_exactly_at_the_cap_is_accepted(): void
    {
        $cap = $this->maxResponseBytes();
        $prefix = '{"id":1,"pad":"';
        $exact = $prefix . str_repeat('x', $cap - strlen($prefix) - 2) . '"}';
        $this->assertSame($cap, strlen($exact), 'fixture must be exactly at the cap');

        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], $exact),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['id']);
    }

    /**
     * Drive one oversized response through a provider with a warning spy
     * attached and return the warnings it logged.
     *
     * @return list<string>
     */
    private function capWarningsFor(Response $response): array
    {
        $warnings = [];
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$warnings): void {
                $warnings[] = (string) $message;
            }
        );

        $provider = $this->makeProvider(['api.myanimelist.net' => $response]);
        $provider->setLogger($logger);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertSame([], $this->cacheOf($provider));

        return $warnings;
    }

    /**
     * MAL-15: the three body-cap checks keep distinct phrasings (declared
     * Content-Length vs stream size vs bytes read) and render both the
     * observed size and the cap as 'N,NNN,NNN-byte (M MiB)' instead of a raw
     * digit run. RED before the fix: the warnings interpolated bare integers
     * ('8388609-byte … 8388608-byte response cap') and the bytes-read check
     * named no observed size at all.
     */
    public function test_body_cap_warnings_render_human_readable_sizes(): void
    {
        $cap = $this->maxResponseBytes();
        $this->assertSame(8 * 1024 * 1024, $cap, 'pinned strings below assume the 8 MiB cap');
        $capText = '8,388,608-byte (8 MiB) response cap; response rejected, not cached.';

        // 1. Declared Content-Length over the cap (header alone decides).
        $this->assertSame(
            ['MAL API declared Content-Length: 9,000,000-byte (~8.58 MiB) body, over the ' . $capText],
            $this->capWarningsFor(new Response(200, ['Content-Length' => '9000000'], '{"id":1}'))
        );

        // 2. No header, but the stream reports its size up front.
        $oversize = '{"id":1,"pad":"' . str_repeat('x', $cap - 17 + 1) . '"}';
        $this->assertSame($cap + 1, strlen($oversize));
        $this->assertSame(
            ['MAL API stream size: 8,388,609-byte (~8 MiB) body, over the ' . $capText],
            $this->capWarningsFor(new Response(200, [], $oversize))
        );

        // 3. Unknown stream size (null getSize): the bytes actually read decide.
        $pumped = false;
        $unsized = new \Workerman\Psr7\PumpStream(
            static function () use (&$pumped, $cap): string|false {
                if ($pumped) {
                    return false;
                }
                $pumped = true;

                return str_repeat('x', $cap + 1048576);
            }
        );
        $this->assertNull($unsized->getSize(), 'fixture must hide its size from the stream-size check');
        $this->assertSame(
            ['MAL API bytes read: 9,437,184-byte (9 MiB) body, over the ' . $capText],
            $this->capWarningsFor(new Response(200, [], $unsized))
        );
    }

    // -------------------------------------------------------------------------
    // PG-174: only JSON objects are cacheable responses
    // -------------------------------------------------------------------------

    /**
     * PG-174a: a top-level JSON LIST decodes to an array and used to pass the
     * is_array gate, get stamped array<string,mixed>, and be cached. It is
     * now the failure path: null, uncached.
     */
    public function test_top_level_json_list_is_rejected(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '[{"id":1},{"id":2}]'),
        ]);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertSame([], $this->cacheOf($provider), 'a list body must never be cached or stamped as an object');
    }

    /**
     * PG-174b (disclosed behavior change): '{}' decodes to the empty array,
     * which is list-shaped — an empty body now takes the failure path
     * (null, uncached) instead of caching an empty object. Real MAL bodies
     * are never '{}' (see the {"data":[]} control below).
     */
    public function test_empty_object_takes_the_failure_path(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '{}'),
        ]);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertSame([], $this->cacheOf($provider));
    }

    /**
     * PG-174 control: the real zero-results MAL shape — an OBJECT holding an
     * empty list — must stay cacheable: json_decode gives a non-list array,
     * untouched by the list rejection.
     */
    public function test_search_no_results_object_is_still_cacheable(): void
    {
        $provider = $this->makeProvider([
            'api.myanimelist.net' => new Response(200, [], '{"data":[]}'),
        ]);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertIsArray($result);
        $this->assertSame([], $result['data']);
        $this->assertArrayHasKey(md5('https://api.myanimelist.net/v2/anime/1'), $this->cacheOf($provider));
    }

    private function retryAfterUntil(MyanimelistMetadataProvider $provider): float
    {
        $prop = new \ReflectionProperty(MyanimelistTransport::class, 'retryAfterUntil');
        $prop->setAccessible(true);

        /** @var float $value */
        $value = $prop->getValue($this->transportOf($provider));

        return $value;
    }
    /**
     * Build a transport driver: an anonymous subclass that overrides the
     * protected httpGetJson seam IN PLACE, delegating to the parent's real
     * implementation — the anonymous-subclass idiom the testing rules
     * prescribe, with no named visibility-widening wrapper class (PG-177).
     * Tests call httpGetJson() directly on the returned instance to drive
     * the genuine transport path without reflection-by-string.
     *
     * @param array<string, mixed> $settings Provider settings.
     */
    private function makeDriver(array $settings): MyanimelistMetadataProvider
    {
        return new class($settings) extends MyanimelistMetadataProvider {
            /**
             * @return array<string, mixed>|null
             */
            public function httpGetJson(string $url): ?array
            {
                return parent::httpGetJson($url);
            }
        };
    }

    /**
     * phlix-myanimelist-005/-050 single-flight harness: a driver wired for
     * cooperative concurrency.
     *
     * The fake clock, rate-limit sleep and cooperative tick all read/advance a
     * shared fake time ($counters->now) and YIELD the current Fiber, so two
     * lookups genuinely interleave at the provider's wait legs — the hermetic
     * stand-in for the Swoole coroutine regime the provider runs under in
     * production. Unlike {@see self::makeProvider()}'s synchronous fake, this
     * client DEFERS resolution: a response never arrives in the same
     * instruction that issued the request (no real socket does), so the test
     * scheduler can prove both lookups reached the same flight before any of
     * them completes. Counters (all on $counters):
     *
     *  ->requests  transport requests actually issued (one per flight);
     *  ->slots     rate-limit SLEEPS taken (sleep-less reservations are read
     *              from the limiter state via {@see self::lastRequestTimestampOf()}).
     */
    private function makeFiberProvider(array $responses, \stdClass $counters): MyanimelistMetadataProvider
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class ($responses, $counters) extends Client {
            /** @var array<int, array{0: Response, 1: array<string, mixed>}> */
            public array $pending = [];

            /** @param array<string, Response> $responses */
            public function __construct(private array $responses, private \stdClass $counters)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->counters->requests++;

                foreach ($this->responses as $needle => $response) {
                    if (str_contains($url, $needle)) {
                        $this->pending[] = [$response, $options];

                        return null;
                    }
                }

                if (isset($options['error'])) {
                    ($options['error'])(new \RuntimeException('no stub for ' . $url));
                }

                return null;
            }

            /** Deliver every stored response — the event loop's role. */
            public function firePending(): void
            {
                while ($this->pending !== []) {
                    [$response, $options] = array_shift($this->pending);
                    ($options['success'])($response);
                }
            }
        };

        $counters->requests = 0;
        $counters->slots = 0;
        $counters->transport = $fakeClient;

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setClockForTest(static function () use ($counters): float {
            return $counters->now;
        });

        $provider->setTimerSleepForTest(static function (float $seconds) use ($counters): void {
            $counters->slots++;
            $counters->now += $seconds;

            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }
        });

        $provider->setWaitTickForTest(static function () use ($counters): void {
            // Same step as the provider's WAIT_INTERVAL_SEC (private const;
            // the literal is the value, and only the fake clock sees it).
            $counters->now += 0.001;

            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }
        });

        return $provider;
    }

    /**
     * Round-robin the fibers till rest, delivering deferred transport responses
     * between rounds — the scheduler role the event loop plays in production.
     *
     * @param array<int, \Fiber> $fibers
     */
    private function driveUntilDone(array $fibers, \stdClass $counters): void
    {
        for ($round = 0; $round < 100; $round++) {
            $counters->transport->firePending();

            $live = false;
            foreach ($fibers as $fiber) {
                if ($fiber->isSuspended()) {
                    $fiber->resume();
                    $live = true;
                } elseif (!$fiber->isTerminated()) {
                    $fiber->start();
                    $live = true;
                }
            }

            if (!$live) {
                return;
            }
        }

        $this->fail('single-flight fiber driver did not quiesce within 100 rounds');
    }

    /**
     * The limiter's reserved-slot state, read from the private property. Each
     * reservation pushes the next-free-slot instant to at least
     * last + RATE_LIMIT_INTERVAL_SEC, so the value reveals how many
     * reservations a sequence of lookups actually made under a controlled
     * fake clock.
     */
    private function lastRequestTimestampOf(MyanimelistMetadataProvider $provider): float
    {
        $prop = new \ReflectionProperty(MyanimelistTransport::class, 'lastRequestTimestamp');
        $prop->setAccessible(true);

        /** @var float $value */
        $value = $prop->getValue($this->transportOf($provider));

        return $value;
    }

    /**
     * phlix-myanimelist-005/-050: two CONCURRENT lookups of one cold URL must
     * collapse into a single in-flight flight — the second lookup joins the
     * first's pending entry instead of burning its own rate-limiter slot and
     * its own round trip, and both callers receive the same body.
     *
     * PRE-FIX THIS IS RED BY DESIGN (measure-from-red): both fibers pass the
     * cold cache check, reserve their own limiter slot and issue their own
     * request — 2 requests, the limiter advanced by a second interval.
     */
    public function test_two_concurrent_lookups_of_one_cold_url_collapse_to_one_request_and_one_slot(): void
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;
        $base = $counters->now;

        $provider = $this->makeFiberProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":1,"title":"Cowboy Bebop","mean":8.75}'),
        ], $counters);

        $url = 'https://api.myanimelist.net/v2/anime/1';

        $first = new \Fiber(static fn (): ?array => $provider->httpGetJson($url));
        $second = new \Fiber(static fn (): ?array => $provider->httpGetJson($url));

        // Both lookups start before ANY response is delivered: the first parks
        // mid-flight with its pending entry registered, the second must find
        // it there — that is the single-flight join this step funds.
        $this->driveUntilDone([$first, $second], $counters);

        $this->assertSame(1, $counters->requests, 'concurrent lookups of one cold URL must cost exactly ONE transport request');
        $this->assertSame($base, $this->lastRequestTimestampOf($provider), 'the follower must not reserve a second rate-limiter slot behind the in-flight leader (each reservation pushes the reserved-slot state a full interval)');
        $this->assertSame(0, $counters->slots, 'no rate-limit sleep belongs to the merged flight beyond the leader itself');

        $result = $first->getReturn();
        $this->assertIsArray($result);
        $this->assertSame(1, $result['id']);
        $this->assertSame($result, $second->getReturn(), 'the follower receives the leader flight\'s answer unchanged');
    }

    /**
     * phlix-myanimelist-050: search() is a TWO-HOP path — findIdByTitle then
     * fetchAnimeMetadata — so one title lookup costs two sequential
     * rate-limited requests (the README's effective 2×1/s). Two CONCURRENT
     * searches of one title must coalesce BOTH hops through the in-flight
     * map: one search-URL request + one details-URL request in total.
     *
     * The follower's details hop is served from the in-flight join plus the
     * just-populated cache — pre-fix code issues all FOUR requests
     * (measure-from-red).
     */
    public function test_concurrent_searches_coalesce_both_hops_of_the_two_hop_path(): void
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;
        $base = $counters->now;

        $search = '{"data":[{"node":{"id":1,"title":"Cowboy Bebop","alternative_titles":{"synonyms":[]}}}]}';
        $detail = json_encode([
            'id'           => 1,
            'title'        => 'Cowboy Bebop',
            'main_picture' => ['large' => 'https://cdn.myanimelist.net/poster-l.jpg'],
            'synopsis'     => 'In the year 2071...',
            'media_type'   => 'tv',
        ]) ?: '{}';

        $provider = $this->makeFiberProvider([
            '/v2/anime?q=' => new Response(200, [], $search),
            '/v2/anime/1?' => new Response(200, [], $detail),
        ], $counters);

        $first = new \Fiber(static fn (): array => $provider->search('Cowboy Bebop'));
        $second = new \Fiber(static fn (): array => $provider->search('Cowboy Bebop'));

        $this->driveUntilDone([$first, $second], $counters);

        $this->assertSame(2, $counters->requests, 'two concurrent 2-hop searches must cost ONE search request + ONE details request, not four');
        $this->assertSame($base + 1.0, $this->lastRequestTimestampOf($provider), 'exactly two limiter reservations for the merged 2-hop flow (pre-fix: four)');
        $this->assertSame(1, $counters->slots, 'the only limiter sleep is the leader\'s second hop behind the first hop\'s interval');

        $result = $first->getReturn();
        $this->assertCount(1, $result);
        $this->assertSame('Cowboy Bebop', $result[0]['title']);
        $this->assertSame('In the year 2071...', $result[0]['overview'], 'the details hop must have enriched the merged result');
        $this->assertSame($result, $second->getReturn(), 'the follower search must receive the leader flight\'s answer unchanged');
    }

    /**
     * phlix-myanimelist-025: on the hook-able regime WITH a native-coroutine
     * calling context, requestAndWait() must take the vendor's own
     * direct-return suspend leg — a callback-LESS request handed to the
     * client, its Response consumed from the return value, and ZERO poll
     * ticks. The fake below plays the vendor's coroutine branch: it records
     * the options and returns the Response directly instead of firing a
     * callback.
     */
    public function test_native_await_leg_returns_the_direct_response_with_zero_poll_ticks(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $observed = new \stdClass();
        $observed->options = null;

        $fakeClient = new class ($observed) extends Client {
            public function __construct(private \stdClass $observed)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->observed->options = $options;

                return new Response(200, [], '{"id":1,"title":"Cowboy Bebop","mean":8.75}');
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $ticks = 0;
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);
        $provider->setCoroutineContextProbeForTest(static fn (): bool => true);
        $provider->setTimerSleepForTest(static function (float $seconds): void {
        });
        $provider->setWaitTickForTest(static function () use (&$ticks): void {
            $ticks++;
        });

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['id'], 'the awaited Response must serve THIS caller on THIS call');
        $this->assertSame(0, $ticks, 'the native await must consume zero poll ticks (phlix-myanimelist-025 acceptance)');
        $this->assertIsArray($observed->options);
        $this->assertArrayNotHasKey('success', $observed->options, 'a `success` option would steer the vendor off its coroutine branch into the callback leg');
        $this->assertArrayNotHasKey('error', $observed->options);

        // The guard options survive on the new leg: Client-ID attribution,
        // honest User-Agent, refused redirects, and no fake TLS knob the
        // vendor ignores (belt mirroring the fallback-leg guard tests).
        $this->assertSame('test-id', $observed->options['headers']['X-MAL-CLIENT-ID']);
        $this->assertArrayHasKey('User-Agent', $observed->options['headers']);
        $this->assertSame(['max' => 0], $observed->options['allow_redirects']);
        $this->assertArrayNotHasKey('verify_ssl', $observed->options);
    }

    /**
     * phlix-myanimelist-025: the vendor's coroutine branch surfaces transport
     * failure by THROWING after resume (vendor Client::request() re-throws
     * the captured exception) — the await leg must convert that into the same
     * no-result answer the fallback gives, log the scrubbed reason, and never
     * fall into the poll loop.
     */
    public function test_native_await_transport_throw_answers_no_result_and_logs(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class extends Client {
            public function __construct()
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                throw new \RuntimeException('connect failed for ' . $url);
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $ticks = 0;
        $logger = new class extends AbstractLogger {
            /** @var array<int, string> */
            public array $rows = [];

            /** @var array<int, array<string, mixed>> */
            public array $contexts = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->rows[] = (string) $message;
                $this->contexts[] = $context;
            }
        };
        $provider->setLogger($logger);
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);
        $provider->setCoroutineContextProbeForTest(static fn (): bool => true);
        $provider->setTimerSleepForTest(static function (float $seconds): void {
        });
        $provider->setWaitTickForTest(static function () use (&$ticks): void {
            $ticks++;
        });

        // phlix-myanimelist-034: pin the net itself — the double must record
        // PSR-3 context, or the leak assertion below would pass vacuously.
        $logger->debug('context-capture-probe', ['canary' => 'ctx-canary']);
        $this->assertContains(['canary' => 'ctx-canary'], $logger->contexts, 'the logger double must capture the context array, not just the message');

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'), 'a transport throw on the awaited leg answers no-result like every other failure');
        $this->assertSame(0, $ticks, 'the throw leg returns from the await branch — it must never reach the poll loop');
        $this->assertNotEmpty(array_filter(
            $logger->rows,
            static fn (string $row): bool => str_starts_with($row, 'MAL API transport error:')
        ), 'the scrubbed transport reason must be logged for operators');
        $this->assertNoLogRecordLeaks($logger->rows, $logger->contexts, 'test-id');
    }

    /**
     * phlix-myanimelist-034 (S-mal-018): the log-leak net. The client_id is
     * classified secret in the README settings table, and header values are
     * exactly what lands in PSR-3 context arrays — so the net must read BOTH
     * halves of every record. A future `->debug('…', ['client_id' =>
     * $this->clientId])` reddens this assertion in every test that wires a
     * context-capturing double.
     *
     * @param array<int, string>               $rows     Captured messages.
     * @param array<int, array<string, mixed>> $contexts Captured PSR-3 contexts.
     */
    private function assertNoLogRecordLeaks(array $rows, array $contexts, string $secret): void
    {
        $this->assertNotSame('', $secret, 'the leak net is vacuous without a planted secret');

        foreach ($rows as $row) {
            $this->assertStringNotContainsString(
                $secret,
                $row,
                'a log message must never embed the client_id secret'
            );
        }

        foreach ($contexts as $context) {
            $this->assertStringNotContainsString(
                $secret,
                print_r($context, true),
                'a PSR-3 context array must never carry the client_id secret'
            );
        }
    }

    /**
     * phlix-myanimelist-025 belt: if the probes said "await" but the client
     * returned something other than a Response (a vendor whose branch
     * diverged from its documented shape), the caller answered no-result on
     * THIS call rather than waiting on a response that lands nowhere — no
     * callback was attached, so a silent drop must not become a wedge.
     */
    public function test_native_await_non_response_return_answers_no_result_without_polling(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $observed = new \stdClass();
        $observed->requests = 0;

        $fakeClient = new class ($observed) extends Client {
            public function __construct(private \stdClass $observed)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->observed->requests++;

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $ticks = 0;
        $logger = new class extends AbstractLogger {
            /** @var array<int, string> */
            public array $rows = [];

            /** @var array<int, array<string, mixed>> */
            public array $contexts = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->rows[] = (string) $message;
                $this->contexts[] = $context;
            }
        };
        $provider->setLogger($logger);
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);
        $provider->setCoroutineContextProbeForTest(static fn (): bool => true);
        $provider->setTimerSleepForTest(static function (float $seconds): void {
        });
        $provider->setWaitTickForTest(static function () use (&$ticks): void {
            $ticks++;
        });

        // phlix-myanimelist-034: pin the net itself — the double must record
        // PSR-3 context, or the leak assertion below would pass vacuously.
        $logger->debug('context-capture-probe', ['canary' => 'ctx-canary']);
        $this->assertContains(['canary' => 'ctx-canary'], $logger->contexts, 'the logger double must capture the context array, not just the message');

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));
        $this->assertSame(1, $observed->requests, 'exactly one request issued — the belt fires once, not a retry storm');
        $this->assertSame(0, $ticks, 'a divergent vendor return must not drop the caller into the poll loop');
        $this->assertNotEmpty(array_filter(
            $logger->rows,
            static fn (string $row): bool => str_starts_with($row, 'MAL API native await resolved without a Response')
        ));
        $this->assertNoLogRecordLeaks($logger->rows, $logger->contexts, 'test-id');
    }

    /**
     * phlix-myanimelist-025: a hooked worker calling OUTSIDE a native
     * coroutine keeps the canonical callback+poll fallback byte-for-byte —
     * the request IS issued with `success`/`error`, a deferred response
     * surfaces through the tick seam, and the body still serves THIS caller.
     * Proves the await branch is a conjunction, not a regime-only flip.
     */
    public function test_hooked_worker_without_coroutine_context_still_polls_the_fallback(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $observed = new \stdClass();
        $observed->requests = 0;
        $observed->options = null;
        $observed->pending = null;

        $fakeClient = new class ($observed) extends Client {
            public function __construct(private \stdClass $observed)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->observed->requests++;
                $this->observed->options = $options;
                $this->observed->pending = $options;

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $ticks = 0;
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);
        $provider->setCoroutineContextProbeForTest(static fn (): bool => false);
        $provider->setTimerSleepForTest(static function (float $seconds): void {
        });
        $provider->setWaitTickForTest(static function () use (&$ticks, $observed): void {
            $ticks++;
            if (is_array($observed->pending)) {
                $options = $observed->pending;
                $observed->pending = null;
                ($options['success'])(new Response(200, [], '{"id":1,"title":"Cowboy Bebop","mean":8.75}'));
            }
        });

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['id']);
        $this->assertSame(1, $observed->requests, 'the fallback still issues exactly one transport request');
        $this->assertGreaterThanOrEqual(1, $ticks, 'the deferred response must have surfaced through the poll tick, not a direct return');
        $this->assertIsArray($observed->options);
        $this->assertArrayHasKey('success', $observed->options, 'outside a coroutine the request must carry its callbacks (phlix-myanimelist-001 fallback posture)');
        $this->assertArrayHasKey('error', $observed->options);
    }

    // -------------------------------------------------------------------------
    // phlix-myanimelist-012: search window (limit=100), paging.next walk,
    // page budget, and the scored candidates seam
    // -------------------------------------------------------------------------

    /**
     * Wire-faithful page-turn harness: a synchronous fake client that records
     * every requested URL and serves decoded page bodies keyed by URL needle
     * (first insertion-order match wins, like {@see self::makeProvider()}).
     *
     * The window simulation is what makes these fixtures PROVE the old miss:
     * MAL truncates `data` to the requested `limit` ON THE WIRE, so under the
     * old limit=10 request an 11th-ranked row never reached the scorer at all
     * — the slice happens here, in the transport stand-in, not in the code
     * under test. The fake clock is fixed at 1000.0 with no-op sleeps, so the
     * limiter's reserved-slot state ({@see self::lastRequestTimestampOf()})
     * counts page turns deterministically.
     *
     * @param array<string, array<string, mixed>> $pages    bodies keyed by URL needle
     * @param \stdClass                           $counters ->requests (int), ->urls (list<string>)
     */
    private function makePagingProvider(array $pages, \stdClass $counters): MyanimelistMetadataProvider
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $fakeClient = new class ($pages, $counters) extends Client {
            /** @param array<string, array<string, mixed>> $pages */
            public function __construct(private array $pages, private \stdClass $counters)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->counters->requests++;
                $this->counters->urls[] = $url;

                foreach ($this->pages as $needle => $body) {
                    if (str_contains($url, $needle)) {
                        $json = json_encode($this->window($body, $url));
                        ($options['success'])(new Response(200, [], $json === false ? '{}' : $json));
                        return null;
                    }
                }

                if (isset($options['error'])) {
                    ($options['error'])(new \RuntimeException('no stub for ' . $url));
                }

                return null;
            }

            /**
             * MAL's real limit semantics: only the first `limit` data rows are
             * ever present in the response body.
             *
             * @param array<string, mixed> $body
             * @return array<string, mixed>
             */
            private function window(array $body, string $url): array
            {
                if (preg_match('/[&?]limit=(\d+)/', $url, $m) === 1 && is_array($body['data'] ?? null)) {
                    $body['data'] = array_slice($body['data'], 0, max(0, (int) $m[1]));
                }

                return $body;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setClockForTest(static fn (): float => 1000.0);
        $provider->setTimerSleepForTest(static function (float $s): void {
        });
        $provider->setWaitTickForTest(static function (): void {
        });

        return $provider;
    }

    /**
     * Read the declared page budget from the class constant — the pin follows
     * the constant instead of restating a magic number (PG-173 pattern).
     */
    private function searchMaxPages(): int
    {
        $cap = (new \ReflectionClass(MyanimelistScorer::class))
            ->getConstant('SEARCH_MAX_PAGES');
        $this->assertIsInt($cap, 'the scorer must declare an int SEARCH_MAX_PAGES budget');

        return $cap;
    }

    /**
     * A row the floor rejects: 'ghost' matches only by deep contains and the
     * length delta pushes the score under MIN_MATCH_SCORE (561). It must not
     * START with the query, or the prefix band would clear the floor.
     */
    private function junkNode(int $id, string $title = 'Marathon Ghost Broadcast Schedule Extra Long'): array
    {
        return ['node' => ['id' => $id, 'title' => $title]];
    }

    /**
     * The wire window (phlix-myanimelist-012): a lookup must request MAL's
     * full 100-row page, and an exact match sitting at rank 11 — a row the
     * old limit=10 request truncated away ON THE WIRE before the scorer ever
     * ran — must be found by the default single-winner door.
     */
    public function test_search_window_requests_the_full_hundred_row_page(): void
    {
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $nodes = [];
        for ($i = 1; $i <= 10; $i++) {
            $nodes[] = $this->junkNode(900 + $i, 'Popular Long-Running Franchise Season ' . $i . ' Extra');
        }
        $nodes[] = ['node' => ['id' => 1011, 'title' => 'Ghost']];

        $provider = $this->makePagingProvider(
            ['q=Ghost' => ['data' => $nodes]],
            $counters
        );

        $this->assertSame(1011, $provider->findIdByTitle('Ghost'));
        $this->assertSame(1, $counters->requests, 'a single-window answer must not page further');
        $this->assertStringContainsString('&limit=100&', $counters->urls[0]);
    }

    /**
     * An exact match beyond the first window is reached by following the
     * server-advertised paging.next link — the old code stopped at page 1 and
     * returned null (every page-1 row failed the floor), so this is RED
     * before the fix by construction.
     */
    public function test_exact_match_beyond_the_first_window_is_found_via_paging_next(): void
    {
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $next = 'https://api.myanimelist.net/v2/anime?q=Ghost&limit=100&offset=100&fields=id,title,alternative_titles';

        $provider = $this->makePagingProvider([
            'offset=100' => ['data' => [['node' => ['id' => 1011, 'title' => 'Ghost']]]],
            'q=Ghost' => [
                'data' => [$this->junkNode(901), $this->junkNode(902)],
                'paging' => ['next' => $next],
            ],
        ], $counters);

        $this->assertSame(1011, $provider->findIdByTitle('Ghost'));
        $this->assertSame(2, $counters->requests);
        $this->assertSame($next, $counters->urls[1], 'the follow must be the advertised URL verbatim');
    }

    /** The paging.next chain shape shared by the budget walks. */
    private function loopPageUrl(int $offset): string
    {
        return 'https://api.myanimelist.net/v2/anime?q=Loop&limit=100&offset='
            . $offset . '&fields=id';
    }

    /**
     * A forever-fresh paging chain must stop at the declared page budget —
     * never burn slots chasing a hostile (or simply deep) pagination walk.
     */
    public function test_paging_walk_stops_at_the_declared_page_budget(): void
    {
        $cap = $this->searchMaxPages();
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $pages = [];
        for ($i = 1; $i <= $cap; $i++) {
            $offset = $i * 100;
            $pages['offset=' . $offset] = [
                'data' => [$this->junkNode(900 + $i)],
                'paging' => ['next' => $this->loopPageUrl($offset + 100)],
            ];
        }
        // Insertion order matters: the offset needles must win before the
        // q=Loop needle, whose match text also appears in every follow URL.
        $pages['q=Loop'] = [
            'data' => [$this->junkNode(901)],
            'paging' => ['next' => $this->loopPageUrl(100)],
        ];

        $provider = $this->makePagingProvider($pages, $counters);

        $this->assertNull($provider->findIdByTitle('Loop'), 'junk floors to null like always');
        $this->assertSame($cap, $counters->requests, 'exactly the declared page budget may be walked');
        foreach ($counters->urls as $url) {
            $this->assertStringNotContainsString(
                'offset=' . ($cap * 100),
                $url,
                'the budget must not be exceeded by even one page'
            );
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostileNextUrls(): array
    {
        return [
            'foreign host' => ['https://evil.example.com/v2/anime?q=Ghost&limit=100&offset=100'],
            'https downgrade' => ['http://api.myanimelist.net/v2/anime?q=Ghost&limit=100&offset=100'],
            'relative url' => ['/v2/anime?q=Ghost&limit=100&offset=100'],
            // phlix-myanimelist-019: same host, attacker-chosen port is a
            // different origin — the follow would carry X-MAL-CLIENT-ID there.
            'explicit off-port' => ['https://api.myanimelist.net:2083/v2/anime?q=Ghost&limit=100&offset=100'],
            // phlix-myanimelist-020: parse_url keeps the raw control bytes in
            // the parts, and the OLD code forwarded the advertised string
            // verbatim into the request line — CRLF first, then a tab.
            'CRLF injection in path' => ["https://api.myanimelist.net/v2/anime\r\nX-Injected: 1?q=Ghost&limit=100&offset=100"],
            'tab in query' => ["https://api.myanimelist.net/v2/anime?q=Ghost&limit=100&offset=100\tX"],
        ];
    }

    /**
     * paging.next is remote-controlled bytes and every follow carries the
     * X-MAL-CLIENT-ID header: off-host, scheme-downgraded, relative,
     * explicit-off-port, or control-character-bearing links must never be
     * requested (mirrors the allow_redirects=0 and phlix-myanimelist-022
     * scheme postures; port pin phlix-myanimelist-019, printable-ASCII gate
     * phlix-myanimelist-020).
     */
    #[DataProvider('hostileNextUrls')]
    public function test_hostile_paging_next_is_never_followed(string $next): void
    {
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $provider = $this->makePagingProvider([
            'q=Ghost' => [
                'data' => [$this->junkNode(901)],
                'paging' => ['next' => $next],
            ],
        ], $counters);

        $this->assertNull($provider->findIdByTitle('Ghost'));
        $this->assertSame(1, $counters->requests, 'a refused next must not touch the wire');
        $this->assertStringNotContainsString('evil.example.com', implode('|', $counters->urls));
        $this->assertStringNotContainsString('http://', $counters->urls[0]);
    }

    /**
     * Direct pin on the nextPageUrl seam (phlix-myanimelist-019/020): the
     * port arm accepts only the port the pinned https scheme implies — a
     * portless URL and an explicit :443 stay walkable, :2083 is a different
     * origin and is refused — and the printable-ASCII gate refuses the raw
     * CR/LF/tab bytes parse_url otherwise keeps inside an on-host URL, so
     * whatever is returned verbatim can never carry them into a request line.
     */
    public function test_nextPageUrl_pins_the_port_and_gates_printable_ascii(): void
    {
        $scorer = new MyanimelistScorer(static fn (): ?\Psr\Log\LoggerInterface => null);

        $portless = 'https://api.myanimelist.net/v2/anime?q=Ghost&limit=100&offset=100';
        $this->assertSame(
            $portless,
            $scorer->nextPageUrl(['paging' => ['next' => $portless]]),
            'a portless on-host https url stays accepted (scheme-implied default)'
        );

        $explicit443 = 'https://api.myanimelist.net:443/v2/anime?q=Ghost&limit=100&offset=100';
        $this->assertSame(
            $explicit443,
            $scorer->nextPageUrl(['paging' => ['next' => $explicit443]]),
            'the port https already implies is not a second origin'
        );

        $this->assertNull(
            $scorer->nextPageUrl(['paging' => ['next' => 'https://api.myanimelist.net:2083/v2/anime?q=Ghost&limit=100&offset=100']]),
            'an explicit port other than 443 is refused (phlix-myanimelist-019)'
        );

        $this->assertNull(
            $scorer->nextPageUrl(['paging' => ['next' => "https://api.myanimelist.net/v2/anime\r\nX-Injected: 1?q=Ghost"]]),
            'embedded CRLF is refused outright, not scrubbed (phlix-myanimelist-020)'
        );

        $this->assertNull(
            $scorer->nextPageUrl(['paging' => ['next' => "https://api.myanimelist.net/v2/anime?q=Ghost\tX"]]),
            'an embedded tab is refused (phlix-myanimelist-020)'
        );

        $returned = $scorer->nextPageUrl(['paging' => ['next' => $portless]]);
        $this->assertIsString($returned);
        $this->assertSame(
            1,
            preg_match('/^[\x21-\x7E]+\z/', $returned),
            'every accepted url must match the printable-ASCII-only law'
        );
    }

    /**
     * A paging.next that points back at a URL already walked must stop the
     * walk instead of re-requesting (the visited-set guard).
     */
    public function test_self_referential_paging_next_stops_without_re_requesting(): void
    {
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $self = 'https://api.myanimelist.net/v2/anime?q=Ghost&limit=100&fields=id,title,alternative_titles';

        $provider = $this->makePagingProvider([
            'q=Ghost' => [
                'data' => [$this->junkNode(901)],
                'paging' => ['next' => $self],
            ],
        ], $counters);

        $this->assertNull($provider->findIdByTitle('Ghost'));
        $this->assertSame(1, $counters->requests);
        $this->assertSame($self, $counters->urls[0]);
    }

    /**
     * Every page turn is a real httpGetJson call: the 1/s limiter must charge
     * one reserved slot per page (the budget walk must NOT look free).
     */
    public function test_every_page_turn_reserves_its_rate_limiter_slot(): void
    {
        $cap = $this->searchMaxPages();
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $pages = [];
        for ($i = 1; $i <= $cap; $i++) {
            $pages['offset=' . ($i * 100)] = [
                'data' => [$this->junkNode(900 + $i)],
                'paging' => ['next' => $this->loopPageUrl(($i + 1) * 100)],
            ];
        }
        $pages['q=Loop'] = [
            'data' => [$this->junkNode(901)],
            'paging' => ['next' => $this->loopPageUrl(100)],
        ];

        $provider = $this->makePagingProvider($pages, $counters);
        $provider->findIdByTitle('Loop');

        $interval = (new \ReflectionClass(MyanimelistTransport::class))
            ->getConstant('RATE_LIMIT_INTERVAL_SEC');
        $this->assertIsFloat($interval);

        $this->assertSame($cap, $counters->requests);
        $this->assertEqualsWithDelta(
            1000.0 + ($cap - 1) * $interval,
            $this->lastRequestTimestampOf($provider),
            0.001,
            'each page turn must push the reserved-slot deadline by one interval'
        );
    }

    /**
     * The candidates seam: every floor-clearing row, ranked best-first with
     * its score — exact (1000) > prefix (787) > contains (591) — while the
     * below-floor junk row is absent. The old zero-or-one contract made this
     * choice set unobservable; default callers keep the single-result shape.
     */
    public function test_candidates_seam_returns_ranked_scored_candidates(): void
    {
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $provider = $this->makePagingProvider(['q=Ghost' => ['data' => [
            ['node' => ['id' => 1, 'title' => 'Ghost']],
            ['node' => ['id' => 2, 'title' => 'Ghost in the Shell']],
            ['node' => ['id' => 3, 'title' => 'The Ghost Room']],
            $this->junkNode(4),
        ]]], $counters);

        $candidates = $provider->findCandidatesByTitle('Ghost', 10);

        $this->assertSame(
            [
                ['id' => 1, 'title' => 'Ghost', 'score' => 1000],
                ['id' => 2, 'title' => 'Ghost in the Shell', 'score' => 787],
                ['id' => 3, 'title' => 'The Ghost Room', 'score' => 591],
            ],
            $candidates
        );
        $this->assertCount(2, $provider->findCandidatesByTitle('Ghost', 2), 'the slice binds');
        $this->assertSame(
            1,
            $counters->requests,
            'an exact match short-circuits paging; the repeat reads the transport cache'
        );
    }

    /**
     * Seam guards: the maxResults slice binds, and every door guard of
     * findIdByTitle() mirrors (sub-floor count, empty, sub-floor length,
     * disabled latch) — the guards all fire without touching transport.
     */
    public function test_candidates_seam_honours_door_guards(): void
    {
        $counters = new \stdClass();
        $counters->requests = 0;
        $counters->urls = [];

        $provider = $this->makePagingProvider(['q=Ghost' => ['data' => [
            ['node' => ['id' => 1, 'title' => 'Ghost']],
        ]]], $counters);

        $this->assertSame([], $provider->findCandidatesByTitle('Ghost', 0));
        $this->assertSame([], $provider->findCandidatesByTitle('', 5));
        $this->assertSame([], $provider->findCandidatesByTitle(' g ', 5));

        $provider->onDisable();
        $this->assertSame([], $provider->findCandidatesByTitle('Ghost', 5));
        $this->assertSame(0, $counters->requests, 'guarded seam calls must not touch transport');
    }

    /**
     * Default callers see today's shape (one row, no score key); candidates
     * mode returns the ranked rows through the SAME adapter path with the
     * head enriched exactly like the default result — the runner-up rows
     * carry MAL's advertised title plus the scorer's score and nothing else.
     * Non-opt-in values (false, 1, junk) keep the default path.
     */
    public function test_candidates_option_flows_through_search_and_defaults_stay_untouched(): void
    {
        $detail = json_encode([
            'id' => 1,
            'title' => 'Ghost',
            'main_picture' => ['large' => 'https://cdn.myanimelist.net/poster-l.jpg'],
            'synopsis' => 'A haunted shell.',
            'media_type' => 'tv',
        ]) ?: '{}';

        $pages = ['q=Ghost' => ['data' => [
            ['node' => ['id' => 1, 'title' => 'Ghost']],
            ['node' => ['id' => 2, 'title' => 'Ghost in the Shell']],
            ['node' => ['id' => 3, 'title' => 'The Ghost Room']],
        ]], '/anime/1?' => json_decode($detail, true) ?: []];

        // The default path and the seam share one fixture set; separate
        // provider instances keep the transport cache from shortening the
        // second flow's request count.
        $defaultCounters = new \stdClass();
        $defaultCounters->requests = 0;
        $defaultCounters->urls = [];
        $defaultProvider = $this->makePagingProvider($pages, $defaultCounters);

        $default = $defaultProvider->search('Ghost');
        $this->assertCount(1, $default);
        $this->assertSame(
            ['id', 'title', 'overview', 'poster_path'],
            array_keys($default[0]),
            'the default row shape is frozen'
        );
        $this->assertSame('1', $default[0]['id']);

        $candidateCounters = new \stdClass();
        $candidateCounters->requests = 0;
        $candidateCounters->urls = [];
        $candidateProvider = $this->makePagingProvider($pages, $candidateCounters);

        $candidates = $candidateProvider->search('Ghost', ['candidates' => true]);
        $this->assertCount(3, $candidates);
        $this->assertSame(['id', 'title', 'overview', 'poster_path', 'score'], array_keys($candidates[0]));
        $this->assertSame(1000, $candidates[0]['score']);
        $this->assertSame('Ghost', $candidates[0]['title']);
        $this->assertSame('A haunted shell.', $candidates[0]['overview']);
        $this->assertSame(['id', 'title', 'score'], array_keys($candidates[1]));
        $this->assertSame('2', $candidates[1]['id']);
        $this->assertSame(787, $candidates[1]['score']);
        $this->assertSame(591, $candidates[2]['score']);
        $this->assertSame(2, $candidateCounters->requests, 'candidates add zero extra hops: one search + one details');

        $notOptInCounters = new \stdClass();
        $notOptInCounters->requests = 0;
        $notOptInCounters->urls = [];
        $notOptInProvider = $this->makePagingProvider($pages, $notOptInCounters);

        foreach ([['candidates' => false], ['candidates' => 1], ['candidates' => 'yes'], []] as $options) {
            $rows = $notOptInProvider->search('Ghost', $options);
            $this->assertCount(1, $rows, 'non-opt-in candidates values keep the single-result contract');
            $this->assertArrayNotHasKey('score', $rows[0]);
        }
    }

    /**
     * phlix-myanimelist-004 acceptance (a): requestAndWait() is public and
     * $url is caller-supplied — an off-origin URL must be refused BEFORE the
     * X-MAL-CLIENT-ID header is composed, so the credential can never ride
     * to a foreign origin. The recording fake client proves the client was
     * never consulted (no options array was ever built — the header is
     * absent because nothing carrying it exists). The arms mirror the
     * nextPageUrl doctrine: foreign host, scheme downgrade, off-port
     * same-host, and a hostless relative URL are all refused; the pinned
     * origin (and the explicit :443 https already implies) still rides with
     * the credential attached. Refused URLs are caller bytes and must never
     * be echoed to the log.
     */
    public function test_request_and_wait_refuses_off_origin_urls_before_attaching_credential(): void
    {
        $observed = new \stdClass();
        $observed->urls = [];
        $observed->options = [];

        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $provider->setClockForTest(static fn (): float => 1000.0);
        $provider->setWaitTickForTest(static function (): void {
        });
        // Hooked regime: the refusals under test must come from the origin
        // pin itself, not from the construction-point gate (below).
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => true);

        $fakeClient = new class ($observed) extends Client {
            public function __construct(private \stdClass $observed)
            {
                // Deliberately skip parent::__construct(): no pool/Channel.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->observed->urls[] = $url;
                $this->observed->options = $options;
                ($options['success'])(new Response(200, [], '{}'));

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ((string) $level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $provider->setLogger($logger);

        $refused = [
            'foreign host' => 'https://evil.example.com/steal?id=1',
            'scheme downgrade' => 'http://api.myanimelist.net/v2/anime/1',
            'off-port same host' => 'https://api.myanimelist.net:2083/v2/anime/1',
            'relative url' => '/v2/anime/1',
        ];
        foreach ($refused as $label => $url) {
            $this->assertNull(
                $this->invoke($provider, 'requestAndWait', [$url]),
                $label . ' must be refused by the origin pin'
            );
        }

        $this->assertSame(
            [],
            $observed->urls,
            'a refused URL must never reach the client: no options carrying X-MAL-CLIENT-ID were ever built'
        );
        $this->assertCount(4, $logger->warnings, 'each refusal logs exactly one warning');
        foreach ($logger->warnings as $warning) {
            $this->assertStringNotContainsString('evil.example.com', $warning, 'the refused URL stays out of the log');
        }

        // Control: the pinned origin still rides, credential attached — the
        // pin refuses off-origin URLs, not the transport itself.
        $response = $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1']);
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(
            'test-id',
            $observed->options['headers']['X-MAL-CLIENT-ID'] ?? '(absent)',
            'the on-origin control request must carry the credential'
        );

        // The port https already implies is not a second origin.
        $this->assertInstanceOf(
            Response::class,
            $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net:443/v2/anime/2'])
        );
    }

    /**
     * phlix-myanimelist-004 acceptance (b): getHttpClient() enforces the
     * coroutine-regime check at the construction point — an unhooked worker
     * must never hold a lazily-built blocking pool, whichever caller reaches
     * the "connect" step. The refusal throws and leaves no client behind;
     * the injected-double topology stays untouched (early return above the
     * gate — every other suite here relies on it).
     */
    public function test_get_http_client_refuses_construction_under_unhooked_regime(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => false);

        try {
            $this->invoke($provider, 'getHttpClient', []);
            $this->fail('construction under the unhooked regime must throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refuses to construct its HTTP client', $e->getMessage());
            $this->assertStringContainsString('coroutine runtime', $e->getMessage());
        }

        $prop = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $prop->setAccessible(true);
        $this->assertNull(
            $prop->getValue($this->transportOf($provider)),
            'the refusal must not leave a built pool behind'
        );
    }

    /**
     * phlix-myanimelist-004: the direct-call topology the httpGetJson()
     * gate never covered — requestAndWait() on an unhooked worker with no
     * client built yet. The construction-point throw is contained by the
     * method's own try/catch (answered no-result, logged as a transport
     * error) and the lazy client stays null: a direct caller can neither
     * block the resident worker on a pool nor exfiltrate through one.
     */
    public function test_direct_request_and_wait_under_unhooked_regime_never_builds_a_client(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $provider->setClockForTest(static fn (): float => 1000.0);
        $provider->setWaitTickForTest(static function (): void {
        });
        $provider->setCoroutineHooksProbeForTest(static fn (): bool => false);

        $this->assertNull(
            $this->invoke($provider, 'requestAndWait', ['https://api.myanimelist.net/v2/anime/1'])
        );

        $prop = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $prop->setAccessible(true);
        $this->assertNull(
            $prop->getValue($this->transportOf($provider)),
            'a direct unhooked requestAndWait must never build the transport'
        );
    }

    // -------------------------------------------------------------------------
    // S-mal-005 (phlix-myanimelist-006/-007): generation seal of the
    // disable/re-enable cycle
    // -------------------------------------------------------------------------

    /**
     * Read a private MyanimelistTransport property through the parent class —
     * the harness drivers are anonymous subclasses and cannot see private
     * parent declarations.
     */
    private function readTransportProp(MyanimelistMetadataProvider $provider, string $name): mixed
    {
        $prop = (new \ReflectionClass(MyanimelistTransport::class))->getProperty($name);
        $prop->setAccessible(true);

        return $prop->getValue($this->transportOf($provider));
    }

    /**
     * Start one leader fiber for $url through the real fiber harness, then run
     * the disable/re-enable cycle while it is parked mid-flight: onDisable()
     * drops transport state (and, since S-mal-005, bumps the enable
     * generation that seals this leader's remaining writes), and the pooled
     * client is re-armed the way the existing re-enable test does —
     * dropState() nulls it (phlix-myanimelist-027).
     *
     * @return \Fiber The still-parked leader from the previous generation.
     */
    private function runLeaderAcrossDisable(
        MyanimelistMetadataProvider $provider,
        \stdClass $counters,
        string $url
    ): \Fiber {
        $leader = new \Fiber(static fn (): ?array => $provider->httpGetJson($url));
        $leader->start();

        $this->assertTrue($leader->isSuspended(), 'the leader must be parked awaiting its transport response');
        $this->assertSame(1, $counters->requests, 'the leader must have issued its request before the disable cycle');

        $provider->onDisable();

        $prop = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('httpClient');
        $prop->setAccessible(true);
        $prop->setValue($this->transportOf($provider), $counters->transport);

        return $leader;
    }

    /**
     * Deliver the oldest pending transport response — the event loop's role,
     * one delivery at a time so a test can interleave one flight's completion
     * with another still running.
     */
    private function deliverNextResponse(\stdClass $counters): void
    {
        $this->assertNotEmpty($counters->transport->pending, 'expected a pending transport response to deliver');
        [$response, $options] = array_shift($counters->transport->pending);
        ($options['success'])($response);
    }

    /**
     * phlix-myanimelist-006: a leader in flight across a disable/re-enable
     * cycle must not let its finally-unset kill the NEW generation's
     * re-registered flight for the same URL.
     *
     * PRE-FIX THIS IS RED BY DESIGN (measure-from-red): the stale finally
     * unset the key unconditionally, so the fresh leader's flight entry died
     * with the old leader's completion and later waiters would double-book
     * the transport for that URL.
     */
    public function test_a_stale_finally_cannot_kill_the_re_registered_flight(): void
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;

        $provider = $this->makeFiberProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":1,"title":"Cowboy Bebop"}'),
        ], $counters);

        $url = 'https://api.myanimelist.net/v2/anime/1';
        $key = md5($url);

        $leader = $this->runLeaderAcrossDisable($provider, $counters, $url);

        // The re-enabled provider starts a fresh lookup of the same URL: the
        // map dropState() cleared makes it the new generation's leader, and
        // it registers the key before parking in its rate-limit sleep.
        $fresh = new \Fiber(static fn (): ?array => $provider->httpGetJson($url));
        $fresh->start();
        $this->assertTrue($fresh->isSuspended());
        $this->assertArrayHasKey($key, $this->readTransportProp($provider, 'inFlight'), 'the fresh leader must have registered its flight');

        // Deliver ONLY the old leader's response and run it to completion:
        // its finally leg executes while the new generation's entry is live.
        $this->deliverNextResponse($counters);
        $leader->resume();
        $this->assertTrue($leader->isTerminated());

        $this->assertArrayHasKey(
            $key,
            $this->readTransportProp($provider, 'inFlight'),
            'a stale leader\'s finally must not unset the new generation\'s re-registered flight'
        );

        // The fresh leader runs out normally and clears its own flight.
        $fresh->resume();
        $this->assertSame(2, $counters->requests, 'the fresh leader proceeds to its own request after the limiter sleep');
        $this->deliverNextResponse($counters);
        $fresh->resume();
        $this->assertTrue($fresh->isTerminated());

        $this->assertSame(['id' => 1, 'title' => 'Cowboy Bebop'], $fresh->getReturn());
        $this->assertSame([], $this->readTransportProp($provider, 'inFlight'), 'the fresh generation\'s own finally clears its flight');
        $this->assertArrayHasKey($key, $this->cacheOf($provider), 'the fresh leader parks its answer in the new generation');
    }

    /**
     * phlix-myanimelist-007: a leader whose 2xx answer arrives after a
     * disable/re-enable cycle must not park it in the new generation's cache
     * — the answer was earned under the previous enable.
     *
     * PRE-FIX THIS IS RED BY DESIGN: the response landed in the fresh cache.
     */
    public function test_a_post_disable_leader_cannot_write_the_new_generations_cache(): void
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;

        $provider = $this->makeFiberProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":42,"title":"Stale Answer"}'),
        ], $counters);

        $leader = $this->runLeaderAcrossDisable($provider, $counters, 'https://api.myanimelist.net/v2/anime/42');

        $this->deliverNextResponse($counters);
        $leader->resume();

        $this->assertSame(
            ['id' => 42, 'title' => 'Stale Answer'],
            $leader->getReturn(),
            'the seal refuses the cache write, not the answer to the flight\'s own caller'
        );
        $this->assertSame([], $this->cacheOf($provider), 'a post-disable leader must not populate the new generation\'s cache');
    }

    /**
     * phlix-myanimelist-007: the second guarded write — a 404 answered across
     * the disable cycle must not tombstone the new generation's negative
     * cache; the dead-id verdict belongs to the previous enable.
     *
     * PRE-FIX THIS IS RED BY DESIGN: the tombstone parked at now + 60s.
     */
    public function test_a_post_disable_leader_cannot_park_a_tombstone_in_the_new_generation(): void
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;

        $provider = $this->makeFiberProvider([
            'api.myanimelist.net' => new Response(404, [], '{"error":"not_found"}'),
        ], $counters);

        $leader = $this->runLeaderAcrossDisable($provider, $counters, 'https://api.myanimelist.net/v2/anime/999999');

        $this->deliverNextResponse($counters);
        $leader->resume();

        $this->assertNull($leader->getReturn());
        $this->assertSame(
            [],
            $this->readTransportProp($provider, 'negativeCache'),
            'a 404 answered across the disable cycle must not tombstone the new generation'
        );
    }

    /**
     * phlix-myanimelist-007: the third guarded write — a 429 answered across
     * the disable cycle must not record its Retry-After back-off into the new
     * generation's limiter; a stale deadline must never pace fresh lookups.
     *
     * PRE-FIX THIS IS RED BY DESIGN: retryAfterUntil became 1_760_000_002.0.
     */
    public function test_a_post_disable_leader_cannot_record_retry_after_into_the_new_generation(): void
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;

        $provider = $this->makeFiberProvider([
            'api.myanimelist.net' => new Response(429, ['Retry-After' => '2'], '{"error":"throttled"}'),
        ], $counters);

        $leader = $this->runLeaderAcrossDisable($provider, $counters, 'https://api.myanimelist.net/v2/anime/7');

        $this->deliverNextResponse($counters);
        $leader->resume();

        $this->assertNull($leader->getReturn());
        $this->assertSame(
            0.0,
            $this->readTransportProp($provider, 'retryAfterUntil'),
            'a 429 answered across the disable cycle must not pace the new generation\'s limiter'
        );
    }

    // -------------------------------------------------------------------------
    // S-mal-013 rate-limiter enforcement: bounded park, wake re-check,
    // fail-safe sleep (phlix-myanimelist-016/-017/-023)
    // -------------------------------------------------------------------------

    /**
     * phlix-myanimelist-017: the leader leg's inline park is capped to the
     * request deadline envelope (HTTP_TIMEOUT_SEC + 1). A recorded back-off
     * that outlasts the window answers null — 'deferred by back-off' —
     * instead of parking every distinct miss for the full Retry-After, and
     * the deferral is clean: no park burned on a window the caller will
     * defer anyway, no request issued, the deferring caller's OWN slot
     * reservation RELEASED (r1: it never issues, so it owes no pacing),
     * and the deadline surviving for whoever comes after the window (this
     * caller never waited it out).
     */
    public function test_leader_defers_a_back_off_past_the_envelope_without_parking_or_issuing(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $counters = new \stdClass();
        $counters->requests = 0;

        $fakeClient = new class ($counters) extends Client {
            public function __construct(private \stdClass $counters)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->counters->requests++;

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setClockForTest(static fn (): float => 1_000.0);

        /** @var list<float> $sleeps */
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $provider->setWaitTickForTest(static function (): void {
        });

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $debugs = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ((string) $level === 'debug') {
                    $this->debugs[] = (string) $message;
                }
            }
        };
        $provider->setLogger($logger);

        // 15 s recorded window against the 11 s envelope.
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), 1_015.0);

        $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/1'));

        $this->assertSame(0, $counters->requests, 'a deferred leader must not touch the transport');
        $this->assertSame([], $sleeps, 'deferral must not burn budget on a park that ends in the same no-result answer');
        $deferred = array_values(array_filter($logger->debugs, static fn (string $m): bool => \str_starts_with($m, 'MAL lookup deferred by back-off')));
        $this->assertCount(1, $deferred, "the deferral emits the documented 'deferred by back-off' answer (r1 info: the phrase was pinned only by prose)");
        $this->assertStringContainsString('15.000s', $deferred[0], 'the owed wait is named in the deferral log');
        $this->assertStringContainsString('Retry-After window open for a further 15.000s', $deferred[0], 'the in-force window is attributed');
        $this->assertSame(
            0.0,
            $this->lastRequestTimestampOf($provider),
            'the deferring lookup releases its own reservation — it never issues, so it owes no pacing; '
                . 'billing an interval per deferred miss is the compounding lockout (S-mal-013 r1)'
        );
        $this->assertSame(
            1_015.0,
            $this->retryAfterUntil($provider),
            'the deadline survives: the recorded window, not the reservation, gates whoever comes next'
        );
    }

    /**
     * S-mal-013 r1 (major): the deferral must not COMPOUND. One recorded
     * 429 naming the documented maximum (MAX_RETRY_AFTER_SEC = 300 s) plus a
     * run of distinct misses: every miss defers, and none of them may push
     * the pacing ledger ahead of the window they are deferring to. Before
     * the fix each deferred lookup published a slot and returned, so N
     * misses added N seconds of owed pacing for N requests that never
     * happened — the ledger ran traffic-scaled ahead of the clock and the
     * lockout outlived the window the header named by roughly one second
     * per miss.
     */
    public function test_repeated_deferrals_do_not_compound_owed_pacing(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $counters = new \stdClass();
        $counters->requests = 0;

        $ok = new Response(200, [], '{"id":1,"title":"Cowboy Bebop"}');
        $fakeClient = new class ($counters, $ok) extends Client {
            public function __construct(private \stdClass $counters, private Response $ok)
            {
                // Deliberately skip parent::__construct(): the real ctor builds
                // a ConnectionPool + coroutine Channel that need a running loop.
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->counters->requests++;
                ($options['success'])($this->ok);

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        // Clock advances 0.1 s per lookup — arrivals at 10/s, the shape the
        // r1 repro measured.
        $now = 1_000.0;
        $provider->setClockForTest(static function () use (&$now): float {
            return $now;
        });

        /** @var list<float> $sleeps */
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $provider->setWaitTickForTest(static function (): void {
        });

        // One 429 naming the documented maximum window: 300 s from now.
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), 1_300.0);

        $distinctMisses = 20;
        for ($i = 0; $i < $distinctMisses; $i++) {
            $this->assertNull($provider->httpGetJson('https://api.myanimelist.net/v2/anime/' . (1_000 + $i)));
            $now += 0.1;
        }

        $this->assertSame(0, $counters->requests, 'every miss inside the window defers');
        $this->assertSame([], $sleeps, 'a deferral never burns a park');
        $this->assertSame(
            0.0,
            $this->lastRequestTimestampOf($provider),
            'the pacing ledger is untouched by ' . $distinctMisses . ' deferred lookups — no compounding debt'
        );
        $this->assertSame(1_300.0, $this->retryAfterUntil($provider), 'the recorded window survives all deferrals');

        // The window then closes and traffic quiets: the next real lookup
        // must be gated only by the WINDOW (which has passed), not by a
        // backlog of owed intervals. A single fresh 429-shaped arrival
        // inside the window still defers; past it, the request issues.
        $until->setValue($this->transportOf($provider), 0.0);
        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/2000');
        $this->assertIsArray($result, 'after the window, one lookup issues immediately — no residual lockout');
        $this->assertSame(1, $counters->requests);
    }

    /**
     * S-mal-013 r1 (minor): arm 1's deferral log must diagnose honestly.
     * The owed wait is max(now, last+1, deadline), so plain inter-request
     * queue depth trips the arm with NO back-off in force — the message may
     * not attribute that to a "recorded window". Pins the emitted text for
     * both shapes: window in force, and queue depth with no window.
     */
    public function test_arm_one_deferral_log_names_the_real_owed_wait_and_window_state(): void
    {
        $collect = static function (): \Psr\Log\LoggerInterface {
            return new class extends AbstractLogger {
                /** @var list<string> */
                public array $debugs = [];

                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    if ((string) $level === 'debug') {
                        $this->debugs[] = (string) $message;
                    }
                }
            };
        };

        // Shape A: a recorded window IS in force and outlasts the envelope.
        $providerA = $this->makeDriver(['client_id' => 'test-id']);
        $loggerA = $collect();
        $providerA->setLogger($loggerA);
        $providerA->setClockForTest(static fn (): float => 1_000.0);
        $providerA->setTimerSleepForTest(static function (float $seconds): void {
        });

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($providerA), 1_030.0);

        $this->assertFalse($this->transportOf($providerA)->enforceRateLimit(11.0), 'a 30 s window outlasts the 11 s envelope');
        $this->assertNotEmpty($loggerA->debugs);
        $message = $loggerA->debugs[0];
        $this->assertStringContainsString('MAL lookup deferred by back-off', $message, 'the documented answer phrase is emitted, not just prose-pinned');
        $this->assertStringContainsString('owed pacing 30.000s', $message, 'the owed wait is named');
        $this->assertStringContainsString('11.000s request deadline envelope', $message, 'the budget is named');
        $this->assertStringContainsString('Retry-After window open for a further 30.000s', $message, 'a window in force is attributed');
        $this->assertStringNotContainsString('no recorded Retry-After window', $message);

        // Shape B: NO window in force — pure inter-request queue depth past
        // the envelope. The old message blamed a "recorded window" here.
        $providerB = $this->makeDriver(['client_id' => 'test-id']);
        $loggerB = $collect();
        $providerB->setLogger($loggerB);
        $providerB->setClockForTest(static fn (): float => 1_000.0);
        $providerB->setTimerSleepForTest(static function (float $seconds): void {
        });

        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $last->setValue($this->transportOf($providerB), 1_030.0);

        $this->assertFalse($this->transportOf($providerB)->enforceRateLimit(11.0), 'queue depth alone can exceed the envelope');
        $message = $loggerB->debugs[0];
        $this->assertStringContainsString('MAL lookup deferred by back-off', $message);
        $this->assertStringContainsString('owed pacing 31.000s', $message, 'the wait includes the interval owed from the last reserved slot');
        $this->assertStringContainsString(
            'no recorded Retry-After window in force',
            $message,
            'the diagnosis must not attribute a queue-depth deferral to a recorded window (r1 minor)'
        );
        // And the release is guarded: shape B's queue depth itself is a
        // published slot that a real caller owes, so the deferred lookup
        // must leave it standing rather than rewind another's reservation.
        $this->assertSame(
            1_030.0,
            $this->lastRequestTimestampOf($providerB),
            'the release undoes only this caller\'s own term: the slot already owed by earlier callers stands'
        );
    }

    /**
     * The other side of the cap: a window INSIDE the envelope is still
     * honored end-to-end through the real leader leg — parked, issued,
     * consumed. (The isolated seam drive lives in the provider suite's
     * 503 end-to-end pin; this proves the httpGetJson wiring passes the
     * budget through and proceeds on a permitted park.)
     */
    public function test_leader_parks_a_window_inside_the_envelope_and_issues(): void
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);

        $counters = new \stdClass();
        $counters->requests = 0;

        $response = new Response(200, [], '{"id":1,"title":"Cowboy Bebop"}');
        $fakeClient = new class ($counters, $response) extends Client {
            public function __construct(private \stdClass $counters, private Response $response)
            {
                // Deliberately skip parent::__construct().
            }

            public function request(string $url, array $options = []): mixed
            {
                $this->counters->requests++;
                ($options['success'])($this->response);

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $provider->setClockForTest(static fn (): float => 1_000.0);

        /** @var list<float> $sleeps */
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $provider->setWaitTickForTest(static function (): void {
        });

        // 8 s recorded window — inside the 11 s envelope.
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), 1_008.0);

        $result = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/1');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['id'], 'a window inside the envelope is waited out, then the request issues');
        $this->assertSame([8.0], $sleeps, 'the full recorded window is slept, exactly');
        $this->assertSame(1, $counters->requests);
        $this->assertSame(0.0, $this->retryAfterUntil($provider), 'the caller that waited the deadline out consumes it');
    }

    /**
     * phlix-myanimelist-016: a caller waking into a NEWER recorded back-off
     * (another request earned a 429 while it slept) re-anchors its slot and
     * re-parks against the newer deadline — bounded — instead of issuing
     * one self-inflicted request into a window the server just re-opened.
     */
    public function test_caller_waking_into_a_newer_back_off_re_parks_instead_of_issuing(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            public function enforceRateLimit(): bool
            {
                return parent::enforceRateLimit();
            }
        };

        $provider->setClockForTest(static fn (): float => 1_000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), 1_002.0);
        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $last->setValue($this->transportOf($provider), 0.0);

        /** @var list<float> $sleeps */
        $sleeps = [];
        $bumped = false;
        $self = $this;
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps, &$bumped, $until, $self, $provider): void {
            $sleeps[] = $seconds;
            if (!$bumped) {
                $bumped = true;
                // A different request's 429 re-opens the window while this
                // caller is parked.
                $until->setValue($self->transportOf($provider), 1_010.0);
            }
        });

        $this->assertTrue($provider->enforceRateLimit());

        $this->assertSame([2.0, 10.0], $sleeps, 'wake into a newer deadline must re-park against it, not issue through it');
        $this->assertSame(1_010.0, $this->lastRequestTimestampOf($provider), 'the slot re-anchors to the newer deadline');
        $this->assertSame(0.0, $this->retryAfterUntil($provider), 'the caller that waited the newer deadline out consumes it');
    }

    /**
     * The bound on arm 2: a window that keeps re-opening under the caller
     * (each wake sees a newer deadline) is given RATE_LIMIT_MAX_PARK_ROUNDS
     * re-anchors, then the caller defers with the deadline intact rather
     * than parking forever or issuing unpaced.
     */
    public function test_bounded_park_gives_up_when_the_window_keeps_re_opening(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            public function enforceRateLimit(): bool
            {
                return parent::enforceRateLimit();
            }
        };

        $provider->setClockForTest(static fn (): float => 1_000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), 1_001.0);
        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $last->setValue($this->transportOf($provider), 0.0);

        /** @var list<float> $sleeps */
        $sleeps = [];
        $self = $this;
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps, $until, $self, $provider): void {
            $sleeps[] = $seconds;
            // Every wake sees a strictly newer deadline: a hostile churn of
            // 429s keeps re-opening the window.
            $until->setValue($self->transportOf($provider), $until->getValue($self->transportOf($provider)) + 1.0);
        });

        $this->assertFalse($provider->enforceRateLimit(), 'the park is bounded: past the round cap the caller defers');
        $this->assertCount(5, $sleeps, 'one initial park plus RATE_LIMIT_MAX_PARK_ROUNDS re-anchored parks');
        $this->assertSame(1_006.0, $this->retryAfterUntil($provider), 'the surviving deadline is left intact for the next caller');
    }

    /**
     * phlix-myanimelist-023: consecutive timerSleep throws are COUNTED.
     * A lone throw keeps the never-throw posture (contained, request
     * proceeds); the third consecutive throw refuses the request instead
     * of fail-open issuing with zero spacing, and refusal persists while
     * the timer stays dead. Any park that actually runs resets the streak
     * — a transient thrower (teardown race) self-heals.
     */
    public function test_consecutive_sleep_throws_degrade_the_limiter_to_refusal_not_fail_open(): void
    {
        $provider = new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
            public function enforceRateLimit(): bool
            {
                return parent::enforceRateLimit();
            }
        };

        $provider->setClockForTest(static fn (): float => 1_000.0);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $last->setValue($this->transportOf($provider), 1_000.0);

        $throws = 0;
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$throws): void {
            $throws++;

            throw new \RuntimeException('timer dead');
        });

        $this->assertTrue($provider->enforceRateLimit(), 'throw 1: contained, never-throw posture kept');
        $this->assertTrue($provider->enforceRateLimit(), 'throw 2: still under the degradation cap');
        $this->assertFalse($provider->enforceRateLimit(), 'throw 3: the limiter degrades to refusal, not fail-open');
        $this->assertFalse($provider->enforceRateLimit(), 'the refusal persists while the timer stays dead');
        $this->assertSame(4, $throws);

        // Self-heal: one park that actually runs clears the streak.
        /** @var list<float> $sleeps */
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $this->assertTrue($provider->enforceRateLimit(), 'a live timer resumes issue — the degradation self-heals');
        $this->assertSame(
            [3.0],
            $sleeps,
            'pacing resumes from the last slot a REAL request owes (the two contained throws did issue, '
                . 'so their slots stand) — the refused lookups released their own reservations (S-mal-013 r1)'
        );

        // And a fresh streak must be counted before refusal again.
        $provider->setTimerSleepForTest(static function (float $seconds): void {
            throw new \RuntimeException('timer dead');
        });
        $this->assertTrue($provider->enforceRateLimit(), 'one contained throw after healing must not re-refuse');
    }

    // -------------------------------------------------------------------------
    // S-mal-014 joiner deadline alignment + abandonment-arm regression net
    // (phlix-myanimelist-018/-033)
    // -------------------------------------------------------------------------

    /**
     * Park a leader flight on the fiber harness's transport with a recorded
     * back-off horizon, and a wait tick that advances the fake clock a full
     * second per yield. No fiber is involved: called outside a coroutine,
     * awaitFlight's deadline loop runs synchronously against the seams, so
     * the test drives the joiner's whole wait by fake time only.
     *
     * @return array{0: MyanimelistMetadataProvider, 1: \stdClass, 2: string}
     *     provider, counters (->now on the fake clock), cache key of the
     *     registered in-flight entry
     */
    private function makeParkedFlightHarness(float $retryAfterUntil): array
    {
        $counters = new \stdClass();
        $counters->now = 1_760_000_000.0;

        $provider = $this->makeFiberProvider([
            'api.myanimelist.net' => new Response(200, [], '{"id":1,"title":"Cowboy Bebop"}'),
        ], $counters);

        $key = md5('https://api.myanimelist.net/v2/anime/1');

        $ref = new \ReflectionClass(MyanimelistTransport::class);

        $flight = $ref->getProperty('inFlight');
        $flight->setAccessible(true);
        $flight->setValue($this->transportOf($provider), [$key => true]);

        $until = $ref->getProperty('retryAfterUntil');
        $until->setAccessible(true);
        $until->setValue($this->transportOf($provider), $retryAfterUntil);

        $provider->setWaitTickForTest(static function () use ($counters): void {
            $counters->now += 1.0;
        });

        return [$provider, $counters, $key];
    }

    /**
     * phlix-myanimelist-018: a 30 s window open at entry puts the joiner's
     * bound at min(30, 11 s park cap) + 10 s request + 1 s grace = 22 s —
     * the leader's own worst legitimate flight (capped park + request
     * envelope, the S-mal-013 posture). A leader that lands at t+15 is one
     * the joiner used to abandon at t+11 and then re-walk the chain against.
     *
     * PRE-FIX THIS IS RED BY DESIGN: the plain-envelope bound abandoned at
     * t+11 with the flight still registered, answering no-result.
     */
    public function test_a_joiner_waits_the_recorded_window_past_the_plain_envelope(): void
    {
        [$provider, $counters, $key] = $this->makeParkedFlightHarness(1_760_000_030.0);

        $transport = $this->transportOf($provider);
        $base = $counters->now;

        $flight = new \ReflectionProperty(MyanimelistTransport::class, 'inFlight');
        $flight->setAccessible(true);

        // The leader completes at t+15 — inside the aligned bound, past the
        // old 11 s one.
        $provider->setWaitTickForTest(static function () use ($counters, $flight, $transport, $base, $key): void {
            $counters->now += 1.0;

            if ($counters->now >= $base + 15.0) {
                $current = $flight->getValue($transport);
                unset($current[$key]);
                $flight->setValue($transport, $current);
            }
        });

        $this->assertTrue(
            $transport->awaitFlight($key),
            'a joiner of a leader parked behind a recorded window must still be waiting when that flight lands at 15 s'
        );
        $this->assertSame($base + 15.0, $counters->now, 'the wait ran past the plain 11 s envelope to the leader\'s landing');
    }

    /**
     * phlix-myanimelist-018 cap arm: a 300 s recorded window is one the
     * leader itself defers rather than parks (S-mal-013), so the joiner must
     * not wait it out. The bound saturates at the park cap: 11 + 10 + 1 =
     * 22 s, not 311.
     */
    public function test_the_joiner_bound_is_capped_at_the_leader_park_envelope(): void
    {
        [$provider, $counters, $key] = $this->makeParkedFlightHarness(1_760_000_300.0);

        $transport = $this->transportOf($provider);
        $base = $counters->now;

        $this->assertFalse($transport->awaitFlight($key), 'a window past the cap must not strand the joiner behind a leader that would defer it anyway');
        $this->assertSame($base + 22.0, $counters->now, 'the bound is the capped horizon plus the request envelope, not the full recorded window');
        $this->assertArrayHasKey(
            $key,
            $this->readTransportProp($provider, 'inFlight'),
            'the leader is still in flight at the abandon — the caller answers no-result rather than double-booking MAL'
        );
    }

    /**
     * phlix-myanimelist-033 (mutation-proven pin): with no window in force
     * the bound stays the plain request envelope (10 + 1 = 11 s) and a
     * joiner that outruns it must return FALSE while the leader's entry is
     * still registered. Mutating the abandon arm's `return !isset(...)` to
     * `return true` (fly anyway) reddens this test.
     */
    public function test_the_abandon_arm_answers_no_result_while_the_leader_is_still_in_flight(): void
    {
        [$provider, $counters, $key] = $this->makeParkedFlightHarness(0.0);

        $transport = $this->transportOf($provider);
        $base = $counters->now;

        $this->assertFalse(
            $transport->awaitFlight($key),
            'a joiner that outruns its bound must not fly anyway behind a request the leader may still be sending'
        );
        $this->assertSame($base + 11.0, $counters->now, 'no window in force: the bound is the plain request envelope');
        $this->assertArrayHasKey($key, $this->readTransportProp($provider, 'inFlight'));
    }

    /**
     * phlix-myanimelist-018: the horizon term is the window STILL OPEN at
     * entry — an already-elapsed recorded deadline contributes nothing and
     * must never shorten the envelope below it (the max(0, ...) guard).
     */
    public function test_a_stale_recorded_window_does_not_shorten_the_joiner_envelope(): void
    {
        [$provider, $counters, $key] = $this->makeParkedFlightHarness(1_759_999_995.0);

        $transport = $this->transportOf($provider);
        $base = $counters->now;

        $this->assertFalse($transport->awaitFlight($key));
        $this->assertSame($base + 11.0, $counters->now, 'an expired window extends the bound by 0 s, never by a negative amount');
    }

    /**
     * phlix-myanimelist-018: a window shorter than the park cap extends the
     * bound by exactly its open time: 5 s window + 10 s request + 1 s grace
     * = 16 s. This pins the follow-the-horizon arithmetic itself, not just
     * the saturated cap.
     */
    public function test_a_window_shorter_than_the_cap_extends_the_bound_by_exactly_its_open_time(): void
    {
        [$provider, $counters, $key] = $this->makeParkedFlightHarness(1_760_000_005.0);

        $transport = $this->transportOf($provider);
        $base = $counters->now;

        $this->assertFalse($transport->awaitFlight($key));
        $this->assertSame($base + 16.0, $counters->now, 'the joiner bound follows the current retryAfterUntil horizon exactly');
    }

    // -------------------------------------------------------------------------
    // myanimelist-024 (S-mal-015): cross-worker limiter posture — the shared
    // token bucket wired into enforceRateLimit().
    // -------------------------------------------------------------------------

    /**
     * Scratch ledger pointed at a private file (never the machine-wide
     * venue default; the suite bootstrap pins that to `off` anyway).
     */
    private function makeScratchLedger(): \Phlix\Myanimelist\MyanimelistRateLedger
    {
        $path = sys_get_temp_dir() . '/mal-rate-suite-' . bin2hex(random_bytes(6)) . '.json';

        return new \Phlix\Myanimelist\MyanimelistRateLedger($path);
    }

    /**
     * A driver whose transport shares $ledger and times everything on a
     * FROZEN fake clock at $now — one "resident worker" of the simulated
     * fleet. Sleeps are recorded, never run.
     *
     * @param list<float> $sleeps
     */
    private function makeFleetWorker(\Phlix\Myanimelist\MyanimelistRateLedger $ledger, float $now, array &$sleeps): MyanimelistMetadataProvider
    {
        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $provider->setClockForTest(static fn (): float => $now);
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $this->transportOf($provider)->setRateLedgerForTest($ledger);

        return $provider;
    }

    /**
     * THE finding's fix: three workers that wake at the SAME instant against
     * one shared bucket are awarded slots stacked one interval APART —
     * de-synchronized reservation windows, never a synchronized 3-deep
     * burst (the estate-default pool is ~14 deep; the mechanism is the same
     * whatever N). PRE-FIX this is red by design: every worker's private
     * ledger licensed its own now, so all three were awarded slot 1000.0 and
     * all three slept 0.
     */
    public function test_fleet_wake_stacks_reservation_windows_one_interval_apart(): void
    {
        $ledger = $this->makeScratchLedger();

        $sleepsA = $sleepsB = $sleepsC = [];
        $workerA = $this->makeFleetWorker($ledger, 1000.0, $sleepsA);
        $workerB = $this->makeFleetWorker($ledger, 1000.0, $sleepsB);
        $workerC = $this->makeFleetWorker($ledger, 1000.0, $sleepsC);

        $this->assertTrue($this->transportOf($workerA)->enforceRateLimit());
        $this->assertTrue($this->transportOf($workerB)->enforceRateLimit());
        $this->assertTrue($this->transportOf($workerC)->enforceRateLimit());

        $this->assertSame([], $sleepsA, 'the first awake worker pays only its own instant');
        $this->assertSame([1.0], $sleepsB, 'the second worker is awarded one interval later, across the process boundary');
        $this->assertSame([2.0], $sleepsC, 'the third worker queues two intervals behind the wake instant');

        // Each worker's LOCAL ledger now carries its shared award, so the
        // per-process law and the fleet law agree on the next-permitted
        // instant (a later same-worker lookup never re-asks the file for
        // pacing the worker already owes).
        $this->assertSame(1000.0, $this->lastRequestTimestampOf($workerA));
        $this->assertSame(1001.0, $this->lastRequestTimestampOf($workerB));
        $this->assertSame(1002.0, $this->lastRequestTimestampOf($workerC));

        @unlink($ledger->statePath());
    }

    /**
     * A fleet floor further out than this caller's envelope takes the same
     * honest answer as Arm 1: defer, log the diagnosis NAMING the fleet
     * floor, consume nothing — neither the local ledger nor the shared file
     * may advance for a request that never happens.
     */
    public function test_a_fleet_refusal_defers_without_billing_either_ledger(): void
    {
        $ledger = $this->makeScratchLedger();

        // Another worker already owns the fleet floor until 1031.
        $foreignSleeps = [];
        $other = $this->makeFleetWorker($ledger, 1000.0, $foreignSleeps);
        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $last->setValue($this->transportOf($other), 1030.0);
        $this->assertTrue($this->transportOf($other)->enforceRateLimit());
        $this->assertSame([31.0], $foreignSleeps, 'the other worker parks to its own local floor');
        // Its award: slot 1031, fleet floor now 1032.

        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $debugs = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ((string) $level === 'debug') {
                    $this->debugs[] = (string) $message;
                }
            }
        };
        $provider->setLogger($logger);
        $provider->setClockForTest(static fn (): float => 1000.0);
        $provider->setTimerSleepForTest(static function (float $seconds): void {
        });
        $this->transportOf($provider)->setRateLedgerForTest($ledger);

        $this->assertFalse(
            $this->transportOf($provider)->enforceRateLimit(11.0),
            'a fleet floor 32 s out does not fit an 11 s envelope'
        );
        $this->assertSame(
            0.0,
            $this->lastRequestTimestampOf($provider),
            'the refused caller must never publish to its own local ledger — it never issues, and the early return precedes the publication'
        );
        $this->assertNotEmpty($logger->debugs);
        $this->assertStringContainsString('MAL lookup deferred by back-off', $logger->debugs[0]);
        $this->assertStringContainsString('shared fleet floor at 1,032.000s', $logger->debugs[0], 'the refusal names the machine-wide term that owed the wait');

        @unlink($ledger->statePath());
    }

    /**
     * The sleep-failure refusal (S-mal-013 arm 3) must hand back the SHARED
     * award too: a worker that degrades to refusal never issues, and with N
     * workers retrying, an unreleased award would compound pacing against
     * the whole machine, not just the failing process.
     */
    public function test_the_degradation_refusal_releases_its_shared_award(): void
    {
        $ledger = $this->makeScratchLedger();
        $path = $ledger->statePath();

        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $provider->setClockForTest(static fn (): float => 1000.0);
        $provider->setTimerSleepForTest(static function (float $seconds): void {
            throw new \RuntimeException('timer dead');
        });
        $this->transportOf($provider)->setRateLedgerForTest($ledger);

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $last = $ref->getProperty('lastRequestTimestamp');
        $last->setAccessible(true);
        $last->setValue($this->transportOf($provider), 1005.0);

        $this->assertTrue($this->transportOf($provider)->enforceRateLimit(), 'throw 1: contained');
        $this->assertTrue($this->transportOf($provider)->enforceRateLimit(), 'throw 2: under the cap');
        $this->assertFalse($this->transportOf($provider)->enforceRateLimit(), 'throw 3: refuses');

        // Awards so far stacked the floor to 1009; the refusal hands its own
        // award back to 1008 (the prior floor) — guarded, exact.
        /** @var array{floorUs: int} $state */
        $state = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1008000000, $state['floorUs'], 'the refused lookup must not leave an unspent interval billed against every worker on the machine');
        $this->assertSame(1007.0, $this->lastRequestTimestampOf($provider), 'and the local release stands beside it');

        @unlink($path);
    }

    /**
     * Degradation law: an untransactable state file falls back to the
     * per-process floor — the pre-024 posture — with ONE warning naming the
     * path, never unpaced issuing and never a throw.
     */
    public function test_an_unavailable_ledger_degrades_to_per_process_pacing_with_one_warning(): void
    {
        $ledger = new \Phlix\Myanimelist\MyanimelistRateLedger(
            sys_get_temp_dir() . '/mal-rate-no-such-dir-' . bin2hex(random_bytes(6)) . '/state.json'
        );

        $provider = $this->makeDriver(['client_id' => 'test-id']);
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ((string) $level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $provider->setLogger($logger);
        $provider->setClockForTest(static fn (): float => 1000.0);
        $sleeps = [];
        $provider->setTimerSleepForTest(static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $this->transportOf($provider)->setRateLedgerForTest($ledger);

        $this->assertTrue($this->transportOf($provider)->enforceRateLimit(), 'unavailable must not fail the lookup');
        $this->assertSame(1000.0, $this->lastRequestTimestampOf($provider), 'the per-process floor carries the pacing');
        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('degraded to per-process pacing', $logger->warnings[0]);
        $this->assertStringContainsString($ledger->statePath(), $logger->warnings[0], 'the path is the diagnosis and must be named');

        $this->assertTrue($this->transportOf($provider)->enforceRateLimit());
        $this->assertCount(1, $logger->warnings, 'warn-once: a permanently dead file must not add a line per lookup');
    }
}
