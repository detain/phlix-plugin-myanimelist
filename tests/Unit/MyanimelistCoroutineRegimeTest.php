<?php

/**
 * Unit tests for the coroutine-regime gate (phlix-myanimelist-001).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use Phlix\Myanimelist\MyanimelistMetadataProvider;
use Phlix\Myanimelist\MyanimelistTransport;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Workerman\Http\Client;
use Workerman\Http\Response;

/**
 * Consequence tests for the unhooked-runtime refusal.
 *
 * The whole async model (the deadline-loop `waitTick` usleep and the rate
 * limiter's `Timer::sleep`) is only non-blocking under Swoole runtime hooks.
 * Both documented UNHOOKED server regimes (ext-swoole absent; hooks never
 * installed) turn every lookup into an 11-second worker park and every
 * recorded 429 back-off into a sleep of up to MAX_RETRY_AFTER_SEC on the
 * worker's own thread. The gate inside httpGetJson() must refuse that
 * regime fail-fast — one warning, zero ticks, zero sleeps, no transport —
 * while the hooked regime and the existing hermetic doubles (which replace
 * the blocking primitives or inject a client) stay byte-identical.
 *
 * The probe is driven through the visible seam added for this finding
 * (setCoroutineHooksProbeForTest, PG-178 idiom); the counting seams prove
 * the refusal happens BEFORE any wait leg runs.
 */
final class MyanimelistCoroutineRegimeTest extends TestCase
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
     * Build a bare provider with deterministic timing closures, an optional
     * probe, and a recording logger. NO HTTP client is injected by default:
     * exactly the real unhooked-worker topology (the lazy client stays null
     * because the gate precedes getHttpClient()).
     *
     * @param ?\Closure(): bool $probe      Regime probe (null keeps default).
     * @param int|null          $ticks      Receives the waitTick call count.
     * @param int|null          $sleeps     Receives the timerSleep call count.
     * @param int|null          $probeCalls Receives the probe evaluation count.
     */
    private function makeGatedProvider(
        ?\Closure $probe,
        ?int &$ticks,
        ?int &$sleeps,
        ?int &$probeCalls,
        ?\Psr\Log\AbstractLogger &$logger = null
    ): MyanimelistMetadataProvider {
        $provider = new MyanimelistMetadataProvider(['client_id' => 'test-id']);

        $provider->setClockForTest(static fn (): float => 1000.0);

        $provider->setWaitTickForTest(
            /** @param array<int, mixed> $_ */
            function () use (&$ticks): void {
                $ticks++;
            }
        );

        $provider->setTimerSleepForTest(function (float $seconds) use (&$sleeps): void {
            $sleeps++;
        });

        if ($probe !== null) {
            $probeCalls = 0;
            $provider->setCoroutineHooksProbeForTest(
                function () use ($probe, &$probeCalls): bool {
                    $probeCalls++;

                    return $probe();
                }
            );
        }

        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{level: string, message: string}> */
            public array $rows = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->rows[] = ['level' => (string) $level, 'message' => (string) $message];
            }

            /** @return list<string> */
            public function warnings(): array
            {
                $out = [];
                foreach ($this->rows as $row) {
                    if ($row['level'] === 'warning') {
                        $out[] = $row['message'];
                    }
                }

                return $out;
            }
        };

        $provider->setLogger($logger);

        $ticks = 0;
        $sleeps = 0;

        return $provider;
    }

    /**
     * The anonymous-subclass driver (PG-177 idiom, mirrors the transport
     * suite): overrides the protected httpGetJson seam in place, delegating
     * to the REAL parent body, so tests can call it directly.
     */
    private function makeDriver(): MyanimelistMetadataProvider
    {
        return new class(['client_id' => 'test-id']) extends MyanimelistMetadataProvider {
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
     * @param array<string, mixed> $args
     */
    private function invoke(MyanimelistMetadataProvider $provider, string $method, array $args): mixed
    {
        $m = new \ReflectionMethod($provider, $method);
        $m->setAccessible(true);

        return $m->invokeArgs($provider, $args);
    }

    private function readPrivate(MyanimelistMetadataProvider $provider, string $property): mixed
    {
        // Request state lives on the transport collaborator since the
        // S-myanimelist-23 decomposition; read it through transportOf().
        $p = (new \ReflectionClass(MyanimelistTransport::class))->getProperty($property);
        $p->setAccessible(true);

        return $p->getValue($this->transportOf($provider));
    }

    /**
     * Acceptance (a): unhooked regime — the public bridge short-circuits
     * with a single logged warning: zero deadline-loop ticks, zero rate
     * limiter sleeps, and no HTTP client is ever built.
     */
    public function test_unhooked_regime_short_circuits_bridge_with_one_warning(): void
    {
        $provider = $this->makeGatedProvider(static fn (): bool => false, $ticks, $sleeps, $probeCalls, $logger);

        $this->assertNull($provider->findIdByTitle('Naruto'));

        $this->assertSame(0, $ticks, 'the gate must precede the wait loop entirely');
        $this->assertSame(0, $sleeps, 'the gate must precede the rate limiter entirely');
        $this->assertSame(1, $probeCalls, 'the regime probe is one-shot per enable cycle');
        $this->assertCount(1, $logger->warnings());
        $this->assertStringContainsString('coroutine runtime hooks', $logger->warnings()[0]);
        $this->assertNull(
            $this->readPrivate($provider, 'httpClient'),
            'a refused unhooked worker must never build the transport'
        );
    }

    /**
     * Acceptance (a) across every lookup surface: the deprecated bridge and
     * the details path share the SAME refusal — still exactly one warning,
     * still zero ticks/sleeps (the gate sits at their single convergence
     * point, httpGetJson).
     */
    public function test_unhooked_regime_all_lookup_paths_share_one_refusal(): void
    {
        $provider = $this->makeGatedProvider(static fn (): bool => false, $ticks, $sleeps, $probeCalls, $logger);

        $this->assertNull($provider->findIdByTitle('Naruto'));
        $this->assertSame([], $provider->fetchAnimeMetadata(42));
        $this->assertSame([], $provider->lookup('Naruto.S01E01.mkv'));

        $this->assertSame(0, $ticks);
        $this->assertSame(0, $sleeps);
        $this->assertSame(1, $probeCalls);
        $this->assertCount(1, $logger->warnings());
    }

    /**
     * Acceptance (b): with a forced 429 back-off armed (Retry-After 300 —
     * the full cap), an unhooked lookup must REFUSE at the gate instead of
     * taking the sleep: zero timerSleep calls, no wall time burned, and the
     * back-off deadline left armed (never consumed — the limiter never ran).
     */
    public function test_unhooked_regime_forced_429_backoff_refuses_without_sleeping(): void
    {
        $provider = $this->makeGatedProvider(static fn (): bool => false, $ticks, $sleeps, $probeCalls, $logger);

        $this->invoke($provider, 'recordRetryAfterFromResponse', [
            new Response(429, ['Retry-After' => '300'], '{}'),
        ]);

        $this->assertSame(
            1300.0,
            $this->readPrivate($provider, 'retryAfterUntil'),
            'the forced back-off must be armed before the refusal'
        );

        $this->assertNull($provider->findIdByTitle('Naruto'));

        $this->assertSame(0, $sleeps, 'a 300 s back-off must never reach the sleep seam');
        $this->assertSame(0, $ticks);
        $this->assertCount(1, $logger->warnings());
        $this->assertSame(
            1300.0,
            $this->readPrivate($provider, 'retryAfterUntil'),
            'the gate short-circuits before enforceRateLimit can consume the deadline'
        );
    }

    /**
     * The DEFAULT probe (no seam injected) honestly reports the test
     * runtime: PHPUnit runs on a plain CLI, which is one of the two
     * documented unhooked regimes — swoole absent (CI) or hook flags zero
     * (host CLI). So a bare provider with no injected client must refuse
     * here without any probe seam at all.
     */
    public function test_default_probe_refuses_under_the_cli_test_runtime(): void
    {
        $provider = $this->makeGatedProvider(null, $ticks, $sleeps, $probeCalls, $logger);

        $this->assertFalse($this->invoke($provider, 'coroutineHooksActive', []));

        $this->assertNull($provider->findIdByTitle('Naruto'));

        $this->assertSame(0, $ticks);
        $this->assertSame(0, $sleeps);
        $this->assertCount(1, $logger->warnings());
    }

    /**
     * Hooked regime: with the probe reporting hooks active, everything
     * below runs byte-identically to the 249-era posture — cache → limiter
     * → transport via the injected double, no warning, real decoded body.
     */
    public function test_hooked_regime_transport_proceeds_unchanged(): void
    {
        $provider = $this->makeDriver();
        $provider->setClockForTest(static fn (): float => 1000.0);

        $ticks = 0;
        $sleeps = 0;
        $provider->setWaitTickForTest(function () use (&$ticks): void {
            $ticks++;
        });
        $provider->setTimerSleepForTest(function (float $seconds) use (&$sleeps): void {
            $sleeps++;
        });

        $probeCalls = 0;
        $provider->setCoroutineHooksProbeForTest(
            static function () use (&$probeCalls): bool {
                $probeCalls++;

                return true;
            }
        );

        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $provider->setLogger($logger);

        // Fake client (transport-suite shape): fires success synchronously.
        $fakeClient = new class () extends Client {
            public function __construct()
            {
                // Deliberately skip parent::__construct(): the real ctor
                // builds a ConnectionPool + coroutine Channel.
            }

            public function request(string $url, array $options = []): mixed
            {
                ($options['success'])(new Response(200, [], '{"id":42,"title":"Trigun"}'));

                return null;
            }
        };

        $ref = new \ReflectionClass(MyanimelistTransport::class);
        $httpClient = $ref->getProperty('httpClient');
        $httpClient->setAccessible(true);
        $httpClient->setValue($this->transportOf($provider), $fakeClient);

        $body = $provider->httpGetJson('https://api.myanimelist.net/v2/anime/42?fields=id,title');

        $this->assertIsArray($body);
        $this->assertSame(42, $body['id']);
        $this->assertSame('Trigun', $body['title']);
        $this->assertSame(1, $probeCalls);
        $this->assertSame([], $logger->messages);
    }

    /**
     * The one-shot memo: two refused lookups evaluate the probe exactly
     * once (fail-FAST includes not re-reading runtime state per call).
     */
    public function test_probe_is_evaluated_once_across_refusals(): void
    {
        $provider = $this->makeGatedProvider(static fn (): bool => false, $ticks, $sleeps, $probeCalls, $logger);

        $this->assertNull($provider->findIdByTitle('Naruto'));
        $this->assertNull($provider->findIdByTitle('Trigun'));

        $this->assertSame(1, $probeCalls);
        $this->assertCount(1, $logger->warnings());
    }

    /**
     * Cache hits stay served under the unhooked regime: a memory read
     * cannot block, and refusal must not blind an already-cached lookup.
     */
    public function test_unhooked_regime_still_serves_fresh_cache_hits(): void
    {
        $driver = $this->makeDriver();
        $driver->setClockForTest(static fn (): float => 1000.0);

        $ticks = 0;
        $sleeps = 0;
        $driver->setWaitTickForTest(function () use (&$ticks): void {
            $ticks++;
        });
        $driver->setTimerSleepForTest(function (float $seconds) use (&$sleeps): void {
            $sleeps++;
        });

        $driver->setCoroutineHooksProbeForTest(static fn (): bool => false);

        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $driver->setLogger($logger);

        $url = 'https://api.myanimelist.net/v2/anime/7?fields=id';
        $p = (new \ReflectionClass(MyanimelistTransport::class))->getProperty('cache');
        $p->setAccessible(true);
        $p->setValue($this->transportOf($driver), [md5($url) => [['id' => 7], 999.0]]);

        $this->assertSame(['id' => 7], $driver->httpGetJson($url));
        $this->assertSame(0, $ticks);
        $this->assertSame(0, $sleeps);
        $this->assertSame([], $logger->messages);
    }

    /**
     * onEnable() re-arms the gate: a fresh enable cycle gets a re-probe and
     * a second single-warning budget (the one-shot probe memo is per-enable,
     * mirroring the MAL-11 self-healing latch posture).
     */
    public function test_on_enable_resets_the_regime_gate(): void
    {
        $provider = $this->makeGatedProvider(static fn (): bool => false, $ticks, $sleeps, $probeCalls, $logger);

        $this->assertNull($provider->findIdByTitle('Naruto'));
        $this->assertCount(1, $logger->warnings());
        $this->assertSame(1, $probeCalls);

        $container = new class ($logger) implements ContainerInterface {
            public function __construct(private LoggerInterface $logger)
            {
            }

            public function has(string $id): bool
            {
                return $id === LoggerInterface::class;
            }

            public function get(string $id): mixed
            {
                return $id === LoggerInterface::class ? $this->logger : null;
            }
        };

        $provider->onEnable($container);

        $this->assertNull($provider->findIdByTitle('Naruto'));

        $this->assertCount(2, $logger->warnings(), 'each enable cycle earns its own single warning');
        $this->assertSame(2, $probeCalls, 'a re-enable re-measures the (boot-pinned) regime once');
        $this->assertSame(0, $ticks);
        $this->assertSame(0, $sleeps);
    }
}
