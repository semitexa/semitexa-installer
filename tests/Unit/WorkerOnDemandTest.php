<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-worker-container-of-a-small-site. A site whose only background work is its
 * schedule kept a php of some 50 MB waiting for it, more than the site itself
 * takes. With WORKER_ON_DEMAND the worker's shell waits, and php comes only to
 * plan and run what is due. The command runs here as the container runs it, with
 * a php that writes down how it was called.
 */
final class WorkerOnDemandTest extends TestCase
{
    private const SCHEDULE_ONLY = '60 scheduler:plan\n5 scheduler:work default\n5 scheduler:work reports\n';
    private const PHP = '-d memory_limit=512M vendor/bin/semitexa ';

    private string $tmp = '';
    private int $pid = 0;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-worker-on-demand-' . bin2hex(random_bytes(6));
        foreach (['bin', 'vendor/semitexa/core/src/Application/Console/Command', 'vendor/semitexa/scheduler/src/Application/Console/Command'] as $dir) {
            mkdir($this->tmp . '/' . $dir, 0o777, true);
        }
        file_put_contents($this->tmp . '/vendor/semitexa/core/src/Application/Console/Command/WorkerRunCommand.php', '<?php');
        file_put_contents($this->tmp . '/vendor/semitexa/scheduler/src/Application/Console/Command/SchedulerWorkCommand.php', "<?php // name: 'until-idle'");
    }

    protected function tearDown(): void
    {
        // Its session with it: what it started would go on without it.
        $group = $this->pid > 0 ? posix_getpgid($this->pid) : false;
        if ($group !== false && $group !== posix_getpgrp()) {
            posix_kill(-$group, SIGKILL);
        }
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function every_pool_is_looked_at_again_and_again_and_no_php_waits_between(): void
    {
        $this->start(self::SCHEDULE_ONLY, '1');

        $calls = array_count_values($this->calls(10));
        ksort($calls);
        self::assertSame([self::PHP . 'scheduler:plan', self::PHP . 'scheduler:work default --until-idle', self::PHP . 'scheduler:work reports --until-idle', 'vendor/bin/semitexa worker:processes'], array_keys($calls));
        self::assertSame(1, $calls['vendor/bin/semitexa worker:processes']);
        self::assertGreaterThanOrEqual(2, min($calls[self::PHP . 'scheduler:plan'], $calls[self::PHP . 'scheduler:work default --until-idle'], $calls[self::PHP . 'scheduler:work reports --until-idle']));
    }

    /** A job with misfirePolicy skip is dropped when it is planned two minutes late. */
    #[Test]
    public function a_long_job_holds_up_neither_the_planning_nor_the_other_pools(): void
    {
        $this->start(self::SCHEDULE_ONLY, '1', "case \"\$*\" in *'work default'*) exec sleep 30 ;; esac");

        $calls = array_count_values($this->calls(8));
        self::assertSame(1, $calls[self::PHP . 'scheduler:work default --until-idle']);
        self::assertGreaterThanOrEqual(3, $calls[self::PHP . 'scheduler:plan']);
        self::assertGreaterThanOrEqual(2, $calls[self::PHP . 'scheduler:work reports --until-idle']);
    }

    #[Test]
    public function a_run_that_failed_is_named_in_the_log(): void
    {
        $this->start(self::SCHEDULE_ONLY, '1', "case \"\$*\" in *'work default'*) exit 23 ;; esac");
        $this->calls(7);

        $said = (string) file_get_contents($this->tmp . '/said');
        self::assertStringContainsString('worker: scheduler:work default --until-idle exited (23); again in 1s', $said);
        self::assertStringNotContainsString('scheduler:plan', $said);
    }

    /**
     * Something has to wait for a queue, so the resident worker does all of it.
     * So it does with a scheduler command that is neither of the two known here:
     * its own pause was replaced and it got an option it may not have.
     */
    #[Test]
    public function with_other_work_than_planning_and_running_the_resident_worker_runs(): void
    {
        foreach (['5 mail:work nats mail', '3600 scheduler:prune old', '5 scheduler:worker-stats', '5 scheduler:work'] as $other) {
            $this->start("60 scheduler:plan\\n5 scheduler:work default\\n{$other}\\n", '60');
            self::assertSame(['vendor/bin/semitexa worker:processes', self::PHP . 'worker:run'], $this->calls(2), $other);
            $this->stop();
        }
    }

    #[Test]
    public function a_project_that_did_not_ask_for_it_runs_as_before(): void
    {
        foreach ([null, '', '0', 'yes'] as $setting) {
            $this->start(self::SCHEDULE_ONLY, $setting);
            self::assertSame([self::PHP . 'worker:run'], $this->calls(1), var_export($setting, true));
            $this->stop();
        }
    }

    /** It would refuse the option every minute, and no job would ever run. */
    #[Test]
    public function a_scheduler_that_does_not_know_until_idle_gets_the_resident_worker(): void
    {
        file_put_contents($this->tmp . '/vendor/semitexa/scheduler/src/Application/Console/Command/SchedulerWorkCommand.php', '<?php');
        $this->start(self::SCHEDULE_ONLY, '60');

        self::assertSame([self::PHP . 'worker:run'], $this->calls(1));
    }

    #[Test]
    public function docker_stop_lets_the_job_in_hand_finish_and_starts_nothing_after_it(): void
    {
        $this->start(self::SCHEDULE_ONLY, '60', "case \"\$*\" in *'work default'*) trap 'sleep 1; echo finished >> \"\$WORK_LOG\"; exit 0' TERM; while :; do sleep 0.1; done ;; esac");
        $this->calls(4);
        usleep(300_000);
        posix_kill($this->pid, SIGTERM);

        self::assertSame(0, $this->exitCode(), 'it ends by itself, before docker kills it');
        self::assertSame('finished', $this->read()[4] ?? null);
        self::assertCount(5, $this->read());
    }

    #[Test]
    public function docker_stop_cuts_the_pause_short(): void
    {
        $this->start(self::SCHEDULE_ONLY, '60');
        $this->calls(4);
        usleep(300_000);
        $since = microtime(true);
        posix_kill($this->pid, SIGTERM);

        self::assertSame(0, $this->exitCode());
        self::assertLessThan(5.0, microtime(true) - $since, 'the pause is 60 s');
        self::assertCount(4, $this->read());
    }

    private function start(string $listing, ?string $setting, string $phpDoes = ''): void
    {
        $yaml = (string) file_get_contents(dirname(__DIR__, 2) . '/scaffold/docker-compose.worker.yml');
        self::assertSame(1, preg_match('/^    command:\n      - sh\n      - -c\n      - \|\n((?:        .*\n|\n)+)/m', $yaml, $m), 'the worker command is an inline shell script');
        file_put_contents($this->tmp . '/worker.sh', str_replace(['$$', '${PHP_MEMORY_LIMIT:-512M}'], ['$', '512M'], (string) preg_replace('/^        /m', '', $m[1])));
        file_put_contents($this->tmp . '/bin/php', "#!/bin/sh\necho \"\$*\" >> \"\$WORK_LOG\"\ncase \"\$*\" in *worker:processes) printf '{$listing}'; exit 0 ;; *worker:run) exec sleep 30 ;; esac\n{$phpDoes}\n");
        chmod($this->tmp . '/bin/php', 0o755);
        @unlink($this->tmp . '/work.log');
        @unlink($this->tmp . '/exit');
        // A session of its own, as docker's init gives it: the worker signals its whole group, and all of it can be ended.
        $this->pid = (int) shell_exec(sprintf(
            'cd %s && PATH=%s:$PATH WORK_LOG=%s %s sh -c \'setsid sh worker.sh & echo $! > pid; wait $!; echo $? > exit\' > /dev/null 2> said & echo $!',
            escapeshellarg($this->tmp),
            escapeshellarg($this->tmp . '/bin'),
            escapeshellarg($this->tmp . '/work.log'),
            $setting === null ? 'WORKER_ON_DEMAND= env -u WORKER_ON_DEMAND' : 'WORKER_ON_DEMAND=' . escapeshellarg($setting),
        ));
        for ($i = 0; $i < 50 && (int) @file_get_contents($this->tmp . '/pid') === 0; $i++) {
            usleep(20_000);
        }
        $this->pid = (int) file_get_contents($this->tmp . '/pid');
    }

    private function stop(): void
    {
        exec('kill -KILL ' . $this->pid . ' 2>/dev/null');
        $this->exitCode();
        unlink($this->tmp . '/pid');
        $this->pid = 0;
    }

    private function exitCode(): ?int
    {
        for ($i = 0; $i < 100 && !is_file($this->tmp . '/exit'); $i++) {
            usleep(100_000);
        }

        return is_file($this->tmp . '/exit') ? (int) file_get_contents($this->tmp . '/exit') : null;
    }

    /** @return list<string> the first $count calls of php, in order */
    private function calls(int $count): array
    {
        for ($i = 0; $i < 80 && count($this->read()) < $count; $i++) {
            usleep(100_000);
        }

        return array_slice($this->read(), 0, $count);
    }

    /** @return list<string> */
    private function read(): array
    {
        $log = $this->tmp . '/work.log';

        return is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }
}
