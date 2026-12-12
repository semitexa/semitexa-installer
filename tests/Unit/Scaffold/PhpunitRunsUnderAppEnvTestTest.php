<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PHPUnit container a project's `bin/semitexa test:run` starts runs under
 * APP_ENV=test. RefreshesTables (semitexa/testing, since 2026.12.08.0801)
 * empties tables only in a test run and refuses anything else; the workspace's
 * own docker-compose.test.yml said test, the scaffold said dev, so every
 * consumer test that refreshed a table failed with "APP_ENV is 'dev', not
 * test" while the framework's suite stayed green (tk-scaffold-test-compose-app-env-test).
 */
final class PhpunitRunsUnderAppEnvTestTest extends TestCase
{
    private const FILE = 'scaffold/docker-compose.test.yml';

    #[Test]
    public function the_phpunit_service_sets_app_env_test(): void
    {
        $compose = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::FILE);

        // The phpunit service's own block, comments dropped, so a commented-out
        // line or another service's APP_ENV cannot answer for it.
        self::assertSame(1, preg_match('/^  phpunit:\n((?:(?:    .*|\s*)\n)+)/m', $compose, $block), self::FILE . ' defines the phpunit service');
        $live = (string) preg_replace('/(^|\s)#.*$/m', '', $block[1]);

        self::assertSame(
            1,
            preg_match_all('/^      APP_ENV:\s*(\S+)\s*$/m', $live, $values),
            self::FILE . ': the phpunit service sets APP_ENV exactly once',
        );
        self::assertSame('test', trim($values[1][0], '"\''), self::FILE . ': the phpunit service must run under APP_ENV=test, or RefreshesTables refuses every consumer test');
    }
}
