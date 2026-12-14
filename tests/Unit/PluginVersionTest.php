<?php

declare(strict_types=1);

namespace Orchestra\Email\Tests\Unit;

use Orchestra\Email\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the versions of orchestra-core's dependency check in line with the plugin header and with
 * composer.json (see orchestra-core's docs/development-guidelines.md).
 */
final class PluginVersionTest extends TestCase
{
    public function testVersionMatchesThePluginHeader(): void
    {
        $header = (string) \file_get_contents(__DIR__ . '/../../orchestra-email.php');
        $this->assertSame(1, \preg_match('/^ \* Version:\s+(\S+)$/m', $header, $match));
        $this->assertSame($match[1], Plugin::VERSION, 'bump Plugin::VERSION together with the header');
    }

    public function testRequiredVersionsMatchComposer(): void
    {
        $composer = \json_decode((string) \file_get_contents(__DIR__ . '/../../composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertIsArray($composer['require-dev'] ?? null);
        $constraints = [];
        foreach ($composer['require-dev'] as $package => $constraint) {
            if (\is_string($package) && \str_starts_with($package, 'orchestra/') && \is_string($constraint)) {
                $constraints[$package] = $constraint;
            }
        }

        $declared = [];
        foreach (['REQUIRES', 'SUPPORTS'] as $name) {
            $value = \defined(Plugin::class . '::' . $name) ? \constant(Plugin::class . '::' . $name) : [];
            $this->assertIsArray($value);
            foreach ($value as $class => $version) {
                $this->assertIsString($class);
                $this->assertIsString($version);
                $package = 'orchestra/' . \strtolower(\explode('\\', $class)[1] ?? '');
                $declared[$package] = $version;
                $this->assertSame(
                    $version,
                    self::minimum($constraints[$package] ?? ''),
                    "Plugin::$name and composer.json differ for $package"
                );
            }
        }
        \ksort($declared);
        \ksort($constraints);
        $this->assertSame(\array_keys($constraints), \array_keys($declared), 'every orchestra/* package is declared');
    }

    /**
     * "0.17.0" for "^0.17".
     */
    private static function minimum(string $constraint): string
    {
        $parts = \explode('.', \ltrim($constraint, '^~'));

        return \implode('.', \array_pad($parts, 3, '0'));
    }
}
