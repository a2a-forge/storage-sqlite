<?php

declare(strict_types=1);

namespace A2aForge\Storage\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function basename;
use function count;
use function file_get_contents;
use function glob;
use function implode;
use function is_array;
use function json_decode;
use function ltrim;
use function sort;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function token_get_all;

use const JSON_THROW_ON_ERROR;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_STRING;

/**
 * The public SQLite package must stay host-free: no Mona, framework, or PSR
 * references in src/, and production Composer requirements limited to CORE,
 * ext-pdo and ext-pdo_sqlite.
 */
final class PackageBoundaryTest extends TestCase
{
    /** @var list<string> */
    private const FORBIDDEN_PREFIXES = [
        'devflow\\',
        'psr\\',
        'laminas\\',
        'mezzio\\',
        'symfony\\',
        'doctrine\\',
        'guzzlehttp\\',
        'ramsey\\',
    ];

    #[Test]
    public function sourcesReferenceNoForbiddenNamespaces(): void
    {
        $files = glob(__DIR__ . '/../src/*.php');
        self::assertNotEmpty($files);

        foreach ((array) $files as $file) {
            $violations = [];

            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (! is_array($token)) {
                    continue;
                }

                if ($token[0] === T_NAME_QUALIFIED || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_STRING) {
                    $name = strtolower(ltrim($token[1], '\\'));

                    foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                        if (str_starts_with($name, $prefix)) {
                            $violations[] = sprintf('%s matches %s', $token[1], $prefix);
                            break;
                        }
                    }
                }
            }

            self::assertSame([], $violations, basename($file) . ': ' . implode('; ', $violations));
        }
    }

    #[Test]
    public function composerRequireIsCoreAndPdoExtensionsOnly(): void
    {
        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $require  = array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []);

        sort($require);

        self::assertSame(
            ['a2a-forge/core', 'ext-pdo', 'ext-pdo_sqlite', 'php'],
            $require,
            'storage-sqlite runtime requirements must be CORE + PDO extensions only',
        );
        self::assertSame(4, count($require));
    }
}
