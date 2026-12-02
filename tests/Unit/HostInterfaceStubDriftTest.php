<?php

/**
 * Tripwire for the host-contract test stub (S-myanimelist-19).
 *
 * Covers findings phlix-myanimelist-034 and phlix-myanimelist-051: this repo's
 * suite loads tests/Stub/MetadataProviderInterface.php (FQCN
 * `Phlix\Media\Metadata\MetadataProviderInterface`) whenever phlix-server is
 * absent, and BOTH the stub header and tests/bootstrap.php promise the stub is
 * kept "byte-for-byte in sync" with the host server's real contract at
 * `phlix-server/src/Media/Metadata/MetadataProviderInterface.php`. Before this
 * test that promise was prose only — nothing executed against it, so upstream
 * drift would have shipped silently until the plugin mis-implemented the real
 * interface inside a resident server process.
 *
 * ## How it guards (two-sided, mutation-convicted)
 *
 * - Drift on EITHER side reddens: the comparison is equality of the parsed
 *   method signatures (names, parameters, defaults, return types) and the
 *   parsed `public const` values; adding, removing, or reshaping a member on
 *   one side only, in either file, fails the matching arm.
 * - The comparison cannot be gutted into a silent pass: the baseline arm pins
 *   that BOTH parses actually yielded the five methods and three constants, so
 *   a stripped scanner (empty parse) fails there even if the diff arms were
 *   deleted.
 * - The skip cannot hide as a pass: without a server checkout every server-side
 *   arm SKIPS loudly (never silently) naming the coordinates it looked for.
 *
 * Formatting/docblock differences are not drift — the signature normalization
 * collapses whitespace and ignores comments, comparing shapes, not bytes of
 * prose. The stub deliberately rewords its headers (license, test-only notes).
 *
 * @see tests/Stub/MetadataProviderInterface.php  the byte-sync target
 * @see tests/bootstrap.php                        the interface_exists() guard
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Compares the test stub of the host metadata-provider contract against the
 * real host interface when a phlix-server checkout sits next to this repo —
 * deliberately absent in CI, where the suite skips, loudly.
 */
final class HostInterfaceStubDriftTest extends TestCase
{
    /**
     * Relative estate coordinate of the host contract inside phlix-server.
     * Contract cite (finding phlix-myanimelist-034): if the server moves this
     * file, update the coordinate here and in the stub header.
     */
    private const HOST_INTERFACE_PATH = 'src/Media/Metadata/MetadataProviderInterface.php';

    /** Expected contract shape; the anti-vacuity baseline of both parses. */
    private const EXPECTED_METHODS = ['getDetails', 'getImages', 'getProviders', 'getSourceName', 'search'];
    private const EXPECTED_CONSTANTS = ['MEDIA_TYPE_ALBUM', 'MEDIA_TYPE_ARTIST', 'MEDIA_TYPE_TRACK'];

    /**
     * Locate the host checkout: env override first (estate convention, e.g.
     * PHLIX_SERVER_REPO=/path/to/phlix-server), else the sibling directory of
     * this repo inside the estate root. Returns null when no server file is
     * readable.
     */
    private function hostInterfaceFile(): ?string
    {
        $env = getenv('PHLIX_SERVER_REPO');
        $root = is_string($env) && $env !== ''
            ? rtrim($env, '/')
            : dirname(__DIR__, 2) . '/../phlix-server';
        $file = $root . '/' . self::HOST_INTERFACE_PATH;

        return is_file($file) ? $file : null;
    }

    private function stubInterfaceFile(): string
    {
        return dirname(__DIR__) . '/Stub/MetadataProviderInterface.php';
    }

    /**
     * Both parses must really have found the contract. Skips loudly, like the
     * diff arms, so CI never sees a silent pass either way.
     *
     * @return array{host: array<string, mixed>, stub: array<string, mixed>}
     */
    private function parseBothSides(): array
    {
        $hostFile = $this->hostInterfaceFile();
        if ($hostFile === null) {
            self::markTestSkipped(
                'HOST-CONTRACT TRIPWIRE INERT: no phlix-server checkout was found (checked env '
                . 'PHLIX_SERVER_REPO and the sibling path ' . dirname(__DIR__, 2) . '/../phlix-server). '
                . 'The stub-vs-host comparison of ' . self::HOST_INTERFACE_PATH . ' against '
                . 'tests/Stub/MetadataProviderInterface.php DID NOT RUN. CI has no server; run this '
                . 'suite next to a phlix-server checkout — that local duty is finding '
                . 'phlix-myanimelist-034, and this test is its enforcement.'
            );
        }

        return [
            'host' => $this->parseInterface($hostFile),
            'stub' => $this->parseInterface($this->stubInterfaceFile()),
        ];
    }

    /**
     * @param string $side 'host' or 'stub'
     * @param array<string, mixed> $parsed
     * @param list<string> $expectedNames
     */
    private function assertBaselineSet(string $side, array $parsed, string $memberKind, array $expectedNames): void
    {
        $found = array_keys($parsed[$memberKind]);
        sort($found);
        self::assertSame(
            $expectedNames,
            $found,
            $side . ' parse did not yield the expected ' . $memberKind . ' set ' . implode(', ', $expectedNames)
            . ' (found: ' . implode(', ', $found) . ') — a scanner regression here would turn every '
            . 'diff arm below into a vacuous empty pass.'
        );
    }

    /**
     * Tokenize an interface file into its FQCN parts, method signature map, and
     * constant value map. Comments are ignored; whitespace is collapsed.
     *
     * @return array{namespace: string, interface: string, methods: array<string,string>, constants: array<string,string>}
     */
    private function parseInterface(string $file): array
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $namespace = '';
        $interface = '';
        $methods = [];
        $constants = [];

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = $this->readName($tokens, $i);
            } elseif ($token[0] === T_INTERFACE) {
                $interface = $this->readName($tokens, $i);
            } elseif ($token[0] === T_CONST) {
                $name = $this->readName($tokens, $i);
                $constants[$name] = $this->normalizeSpan($this->collectUntil($tokens, $i, ';'));
            } elseif ($token[0] === T_FUNCTION) {
                $name = $this->readName($tokens, $i);
                $params = $this->normalizeSpan($this->collectParenthesized($tokens, $i));
                $returnType = $this->normalizeSpan($this->collectReturnType($tokens, $i));
                $methods[$name] = $params . '=>' . $returnType;
            }
        }

        return compact('namespace', 'interface', 'methods', 'constants');
    }

    /**
     * Consume the (optionally qualified) name starting after the token at
     * $start; stops at the first token that is not part of a name.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     */
    private function readName(array $tokens, int $start): string
    {
        $name = '';
        $count = count($tokens);
        for ($j = $start + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            if (is_array($token)) {
                if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $name .= $token[1];
                    continue;
                }
                if ($name === '' && $token[0] === T_WHITESPACE) {
                    continue; // leading whitespace before the name
                }
                break;
            }
            break;
        }

        return $name;
    }

    /**
     * Raw token texts after $start up to (exclusive) the first top-level
     * occurrence of $stop, skipping comments, tracking bracket depth.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     * @return list<string>
     */
    private function collectUntil(array $tokens, int $start, string $stop): array
    {
        $out = [];
        $depth = 0;
        $count = count($tokens);
        for ($j = $start + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if ($depth === 0 && $text === $stop) {
                break;
            }
            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
            }
            if (is_array($token) && in_array($token[0], [T_DOC_COMMENT, T_COMMENT], true)) {
                continue;
            }
            $out[] = $text;
        }

        return $out;
    }

    /**
     * The '(' ... ')' parameter group (inclusive) of the function whose
     * T_FUNCTION token sits at $start, balancing nested parentheses.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     * @return list<string>
     */
    private function collectParenthesized(array $tokens, int $start): array
    {
        $count = count($tokens);
        $out = [];
        $depth = 0;
        $started = false;
        for ($j = $start + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if (!is_array($token) && $depth === 0 && !$started && $text !== '(') {
                break; // reached something that is not the parameter list
            }
            if ($text === '(') {
                $depth++;
                $started = true;
            } elseif ($text === ')') {
                $depth--;
            }
            if (is_array($token) && in_array($token[0], [T_DOC_COMMENT, T_COMMENT], true)) {
                continue;
            }
            $out[] = $text;
            if ($started && $depth === 0) {
                break; // closed the parameter list
            }
        }

        if (!$started || $depth !== 0) {
            $this->fail('No balanced parameter list found after a T_FUNCTION token — parser/shape regression.');
        }

        return $out;
    }

    /**
     * The return type of the function whose T_FUNCTION token sits at
     * $functionStart: everything between the ':' that follows its parameter
     * list and the terminating ';' (interfaces have no bodies). Empty list when
     * the method carries no return type.
     *
     * @param array<int, string|array{0:int,1:string,2:int}> $tokens
     * @return list<string>
     */
    private function collectReturnType(array $tokens, int $functionStart): array
    {
        $count = count($tokens);
        $depth = 0;
        for ($j = $functionStart + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if (!is_array($token) && $text === '(') {
                $depth++;
            } elseif (!is_array($token) && $text === ')') {
                $depth--;
                if ($depth === 0) {
                    for ($k = $j + 1; $k < $count; $k++) {
                        $inner = $tokens[$k];
                        $innerText = is_array($inner) ? $inner[1] : $inner;
                        if (is_array($inner) && in_array($inner[0], [T_WHITESPACE, T_DOC_COMMENT, T_COMMENT], true)) {
                            continue;
                        }
                        if (!is_array($inner) && $innerText === ':') {
                            return $this->collectUntil($tokens, $k, ';');
                        }
                        return []; // no return type on this declaration
                    }
                    return [];
                }
            }
        }

        return [];
    }

    /**
     * @param list<string> $parts
     */
    private function normalizeSpan(array $parts): string
    {
        return preg_replace('/\s+/', '', implode('', $parts)) ?? '';
    }

    public function test_namespace_and_interface_name_match_host(): void
    {
        $sides = $this->parseBothSides();

        self::assertSame('Phlix\Media\Metadata', $sides['host']['namespace'], 'host interface namespace moved — re-cite ' . self::HOST_INTERFACE_PATH);
        self::assertSame($sides['host']['namespace'], $sides['stub']['namespace'], 'stub namespace drifted from the host contract');
        self::assertSame('MetadataProviderInterface', $sides['host']['interface'], 'host interface name changed — the stub FQCN is itself the contract');
        self::assertSame($sides['host']['interface'], $sides['stub']['interface'], 'stub interface name drifted from the host contract');
    }

    public function test_both_parses_actually_found_the_baseline_shape(): void
    {
        $sides = $this->parseBothSides();

        // Anti-vacuity: a gutted/stripped scanner returns empty parses, which
        // would make every diff arm a silent empty-truth pass. Pin that BOTH
        // files really yielded the five-method, three-constant contract.
        $this->assertBaselineSet('host', $sides['host'], 'methods', self::EXPECTED_METHODS);
        $this->assertBaselineSet('stub', $sides['stub'], 'methods', self::EXPECTED_METHODS);
        $this->assertBaselineSet('host', $sides['host'], 'constants', self::EXPECTED_CONSTANTS);
        $this->assertBaselineSet('stub', $sides['stub'], 'constants', self::EXPECTED_CONSTANTS);
    }

    public function test_stub_method_signatures_match_the_host(): void
    {
        $sides = $this->parseBothSides();
        $host = $sides['host']['methods'];
        $stub = $sides['stub']['methods'];

        $missing = array_diff_key($host, $stub);
        $extra = array_diff_key($stub, $host);
        self::assertSame([], $missing, 'host declares method(s) the stub lacks: ' . implode(', ', array_keys($missing))
            . ' — update tests/Stub/MetadataProviderInterface.php to match ' . self::HOST_INTERFACE_PATH);
        self::assertSame([], $extra, 'stub declares method(s) the host no longer has: ' . implode(', ', array_keys($extra))
            . ' — stale stub, the host contract dropped them');

        foreach ($host as $name => $signature) {
            self::assertSame(
                $signature,
                $stub[$name],
                'signature drift on ' . $name . '(): host says ' . $signature . ' but stub says ' . $stub[$name]
            );
        }
    }

    public function test_stub_constants_match_the_host(): void
    {
        $sides = $this->parseBothSides();
        $host = $sides['host']['constants'];
        $stub = $sides['stub']['constants'];

        $missing = array_diff_key($host, $stub);
        $extra = array_diff_key($stub, $host);
        self::assertSame([], $missing, 'host declares constant(s) the stub lacks: ' . implode(', ', array_keys($missing)));
        self::assertSame([], $extra, 'stub declares constant(s) the host no longer has: ' . implode(', ', array_keys($extra)));

        foreach ($host as $name => $value) {
            self::assertSame($value, $stub[$name], 'constant value drift on ' . $name);
        }
    }
}
