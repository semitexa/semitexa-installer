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
            // First the server that prepares the volume, then none, then the one that stays; both answer on
            // the socket, and take whatever comes.
            'mysql' => <<<'SH'
                for sql in "$@"; do :; done
                asked=$(grep -c '^asked' calls)
                if [ "$sql" != 'SELECT @@skip_networking' ]; then echo "${sql%%;*}" >> calls; exit 0; fi
                [ "$asked" -lt "$PREPARING" ] && { echo 'asked: preparing' >> calls; echo 1; exit 0; }
                [ "$asked" -lt "$THERE" ] && { echo 'asked: none there' >> calls; exit 1; }
                echo 'asked: here to stay' >> calls; echo 0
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
    private function ensure(int $preparing, int $there): array
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold/bin/semitexa');
        self::assertSame(1, preg_match('/^ensure_test_database\(\) \{\n.*?^\}\n/ms', $script, $function));
        file_put_contents($this->dir . '/harness.sh', "env_export_compose_context() { :; }\nsleep() { :; }\n"
            . "info() { echo \"info: \$*\"; }\nwarn() { echo \"warn: \$*\"; }\n" . $function[0]
            . "ensure_test_database ./compose '-f docker-compose.yml -f docker-compose.mysql.yml' semitexa_test\n");
        $process = proc_open(['sh', 'harness.sh'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->dir, [
            'PATH' => $this->dir . ':/usr/bin:/bin', 'PREPARING' => (string) $preparing, 'THERE' => (string) $there,
            'DB_USERNAME' => 'app', 'MYSQL_PASSWORD' => 'x', 'MYSQL_ROOT_PASSWORD' => 'y',
        ]);
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $said);

        return [$said, (string) file_get_contents($this->dir . '/calls')];
    }

    #[Test]
    public function the_sql_waits_for_the_server_that_takes_the_network(): void
    {
        self::assertSame(
            [
                "info: Test database 'semitexa_test' is ready for 'app'.\n",
                "up\nasked: preparing\nasked: none there\nasked: here to stay\nCREATE DATABASE IF NOT EXISTS semitexa_test\n",
            ],
            $this->ensure(preparing: 1, there: 2),
        );
    }

    #[Test]
    public function a_server_that_never_gets_there_is_given_no_sql_and_the_run_says_so(): void
    {
        self::assertSame(
            [
                "warn: Could not create the test database 'semitexa_test' or grant 'app' on it; the schema sync below will say why.\n",
                "up\n" . str_repeat("asked: preparing\n", 29) . "asked: none there\n",
            ],
            $this->ensure(preparing: 29, there: 30),
        );
    }
}
