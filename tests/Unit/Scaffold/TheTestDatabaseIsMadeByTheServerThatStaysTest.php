<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The first test:run of a new project makes its test database on the MySQL that stays
 * (tk-test-database-is-made-by-the-starting-server).
 *
 * On a new volume MySQL starts a server to prepare it, which answers on the socket alone, stops it,
 * and starts the one that listens on the network. The SQL went by the socket and could be taken by
 * the first. At best the schema sync after it was refused for the seconds between the two (twice on
 * 25.12 in the check of published installs); at worst the image's own CREATE USER came after ours,
 * failed, and ended MySQL with its volume half prepared.
 */
final class TheTestDatabaseIsMadeByTheServerThatStaysTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/semitexa-test-database-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o755);
        foreach ([
            'compose' => <<<'SH'
                case " $* " in *' up -d mysql '*) echo up >> calls; exit 0 ;; esac
                while [ "$1" != mysql ]; do shift; done
                shift; exec "$@"
                SH,
            // Both servers answer on the socket; on the network only the one that stays, once it is there.
            'mysqladmin' => <<<'SH'
                case " $* " in *' -h 127.0.0.1 '*) ;; *) echo 'ping by the socket' >> calls; exit 0 ;; esac
                [ "$(grep -c refused calls)" -lt "$REFUSED" ] && { echo refused >> calls; exit 1; }
                echo answered >> calls
                SH,
            'mysql' => <<<'SH'
                for sql in "$@"; do :; done
                echo "${sql%%;*}" >> calls
                SH,
        ] as $name => $body) {
            file_put_contents($this->dir . '/' . $name, "#!/bin/sh\n" . $body . "\n");
            chmod($this->dir . '/' . $name, 0o755);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{string, string} what it said, and what reached MySQL */
    private function ensure(int $refused): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold/bin/semitexa');
        self::assertSame(1, preg_match('/^ensure_test_database\(\) \{\n.*?^\}\n/ms', $script, $function));
        file_put_contents($this->dir . '/harness.sh', "env_export_compose_context() { :; }\nsleep() { :; }\n"
            . "info() { echo \"info: \$*\"; }\nwarn() { echo \"warn: \$*\"; }\n" . $function[0]
            . "ensure_test_database ./compose '-f docker-compose.yml -f docker-compose.mysql.yml' semitexa_test\n");
        $process = proc_open(['sh', 'harness.sh'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->dir, [
            'PATH' => $this->dir . ':/usr/bin:/bin', 'REFUSED' => (string) $refused,
            'DB_USERNAME' => 'app', 'MYSQL_PASSWORD' => 'x', 'MYSQL_ROOT_PASSWORD' => 'y',
        ]);
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $said);

        return [$said, (string) file_get_contents($this->dir . '/calls')];
    }

    #[Test]
    public function the_sql_waits_for_the_server_that_listens_on_the_network(): void
    {
        self::assertSame(
            ["info: Test database 'semitexa_test' is ready for 'app'.\n", "up\nrefused\nrefused\nanswered\nCREATE DATABASE IF NOT EXISTS semitexa_test\n"],
            $this->ensure(refused: 2),
        );
    }

    #[Test]
    public function a_server_that_never_gets_there_is_given_no_sql_and_the_run_says_so(): void
    {
        self::assertSame(
            [
                "warn: Could not create the test database 'semitexa_test' or grant 'app' on it; the schema sync below will say why.\n",
                "up\n" . str_repeat("refused\n", 30),
            ],
            $this->ensure(refused: 30),
        );
    }
}
