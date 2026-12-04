<?php

/**
 * Plugin entry-surface smoke test.
 *
 * Asserts the class plugin.json names as the plugin entry still exists and
 * still implements the two host interfaces the loader relies on. This is the
 * cheap guard that a decomposition or rename can never silently break the
 * plugin's wiring (S-myanimelist-23 / phlix-myanimelist-049).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use Phlix\Myanimelist\MyanimelistMetadataProvider;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @coversNothing
 */
final class PluginEntrySurfaceTest extends TestCase
{
    public function test_plugin_json_names_the_provider_entry_class(): void
    {
        $manifestPath = dirname(__DIR__, 2) . '/plugin.json';
        $this->assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($manifest);
        $this->assertArrayHasKey('entry', $manifest);
        $this->assertSame(
            MyanimelistMetadataProvider::class,
            $manifest['entry'],
            'plugin.json must keep naming the provider as the entry class'
        );
    }

    public function test_entry_class_exists_and_carries_the_host_interfaces(): void
    {
        $this->assertTrue(
            class_exists(MyanimelistMetadataProvider::class),
            'the entry class must be autoloadable under its declared name'
        );

        $reflection = new ReflectionClass(MyanimelistMetadataProvider::class);

        $this->assertTrue(
            $reflection->implementsInterface(LifecycleInterface::class),
            'the entry class must implement the plugin lifecycle interface'
        );
        $this->assertTrue(
            $reflection->implementsInterface(MetadataSourceInterface::class),
            'the entry class must implement the metadata source interface'
        );
    }
}
