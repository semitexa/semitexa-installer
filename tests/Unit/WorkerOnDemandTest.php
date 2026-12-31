<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-worker-container-of-a-small-site, tk-two-images-and-limits. A site whose
 * only background work is its schedule and its pictures kept a php of some 50 MB
 * waiting for it, more than the site itself takes. With WORKER_ON_DEMAND the
 * worker's shell waits, and php comes only to do what is due. The command runs
 * here as the container runs it, with a php that writes down how it was called.
 */
final class WorkerOnDemandTest extends TestCase
{
    private const SCHEDULE_ONLY = '60 scheduler:plan\n5 scheduler:work default\n5 scheduler:work reports\n';
    private const WITH_PICTURES = '60 scheduler:plan\n5 scheduler:work default\n5 media:work\n';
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
        $this->end();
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
        $this->start(self::SCHEDULE_ONLY, '1', "case \"\$*\" in *'work default'*) exec sleep 20 ;; esac");

        $calls = array_count_values($this->calls(8));
        self::assertSame(1, $calls[self::PHP . 'scheduler:work default --until-idle']);
        self::assertGreaterThanOrEqual(3, $calls[self::PHP . 'scheduler:plan']);
        self::assertGreaterThanOrEqual(2, $calls[self::PHP . 'scheduler:work reports --until-idle']);
    }

    /** The upload leaves the file (core's WorkWaits), and nobody waits a minute for a picture. */
    #[Test]
    public function a_picture_left_for_the_worker_cuts_its_pause_short(): void
    {
        $this->mediaKnows("name: 'until-idle'");
        $this->start(self::WITH_PICTURES, '60');
        $calls = $this->calls(4);
        self::assertContains(self::PHP . 'media:work --until-idle', $calls);
        self::assertContains(self::PHP . 'scheduler:work default --until-idle', $calls);
        usleep(1_500_000);
        self::assertCount(4, $this->read(), 'nothing is due for a minute');

        mkdir($this->tmp . '/var/run/work', 0o777, true);
        touch($this->tmp . '/var/run/work/media-work');
        $since = microtime(true);

        self::assertSame(self::PHP . 'media:work --until-idle', $this->calls(5)[4] ?? null);
        self::assertLessThan(5.0, microtime(true) - $since, 'the pause is 60 s');
        self::assertFileDoesNotExist($this->tmp . '/var/run/work/media-work', 'the next picture leaves it anew');
        usleep(1_500_000);
        self::assertCount(5, $this->read(), 'one run for one mark, and only of its own command');
    }

    /** Its mark is taken before the run, so the one that comes meanwhile is still there after it. */
    #[Test]
    public function a_picture_left_while_another_is_drawn_is_drawn_next(): void
    {
        $this->mediaKnows("name: 'until-idle'");
        $this->start(self::WITH_PICTURES, '60', "case \"\$*\" in *media:work*) [ -e drawn ] || { mkdir -p var/run/work; touch drawn var/run/work/media-work; } ;; esac");

        self::assertCount(2, array_keys($this->calls(5), self::PHP . 'media:work --until-idle', true));
    }

    /** Left by a command run as root, say: the pause would end at once, and php start again without a break. */
    #[Test]
    public function a_mark_that_cannot_be_taken_away_does_not_end_the_pause(): void
    {
        $this->mediaKnows("name: 'until-idle'");
        // A directory is refused by rm -f whoever runs the test, root too.
        mkdir($this->tmp . '/var/run/work/media-work', 0o777, true);
        $this->start(self::WITH_PICTURES, '60');
        $this->calls(4);
        usleep(2_500_000);

        self::assertCount(1, array_keys($this->read(), self::PHP . 'media:work --until-idle', true));
    }

    /** It would refuse the option, or never end. */
    #[Test]
    public function a_media_that_does_not_know_until_idle_gets_the_resident_worker(): void
    {
        foreach ([null, ''] as $media) {
            if ($media !== null) {
                $this->mediaKnows($media);
            }
            $this->start(self::WITH_PICTURES, '60');
            self::assertSame(['vendor/bin/semitexa worker:processes', self::PHP . 'worker:run'], $this->calls(2));
            $this->stop();
        }
    }

    #[Test]
    public function a_run_that_failed_is_named_in_the_log(): void
    {
        $this->start(self::SCHEDULE_ONLY, '1', "case \"\$*\" in *'work default'*) exit 23 ;; esac");
        $this->calls(7);

        $said = $this->said('again in 1s');
        self::assertStringContainsString('worker: scheduler:work default --until-idle exited (23); again in 1s', $said);
        self::assertStringNotContainsString('scheduler:plan', $said);
    }

    /** Docker's own count says whether a kill was for the memory; the site is in another container. */
    #[Test]
    public function a_run_that_took_too_much_memory_names_the_line_to_raise(): void
    {
        // cgroup 2 and 1. The count is the container's for its whole life: an earlier kill says nothing of this one.
        foreach (['/memory.oom_control' => "oom_kill_disable 0\nunder_oom 0\noom_kill 2\n", '/memory.events' => "low 0\noom 2\noom_kill 2\noom_group_kill 0\n"] as $file => $counts) {
            foreach (['' => false, "sed -i 's/^oom_kill 2/oom_kill 3/' {$this->tmp}{$file}; " => true] as $first => $named) {
                file_put_contents($this->tmp . $file, $counts);
                $this->start(self::SCHEDULE_ONLY, '60', "case \"\$*\" in *'work default'*) {$first}kill -KILL \$\$ ;; esac");
                $this->calls(4);
                $said = $this->said('again in 60s');

                self::assertStringContainsString('worker: scheduler:work default --until-idle exited (137); again in 60s', $said);
                self::assertSame($named, str_contains($said, 'worker: scheduler:work default --until-idle took more memory than the worker may: raise WORKER_MEMORY_LIMIT in .env'), $file . $said);
                $this->stop();
            }
        }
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

    private function mediaKnows(string $source): void
    {
        $dir = $this->tmp . '/vendor/semitexa/media/src/Application/Console/Command';
        is_dir($dir) || mkdir($dir, 0o777, true);
        file_put_contents($dir . '/MediaWorkCommand.php', '<?php // ' . $source);
    }

    private function start(string $listing, ?string $setting, string $phpDoes = ''): void
    {
        $yaml = (string) file_get_contents(dirname(__DIR__, 2) . '/scaffold/docker-compose.worker.yml');
        self::assertSame(1, preg_match('/^    command:\n      - sh\n      - -c\n      - \|\n((?:        .*\n|\n)+)/m', $yaml, $m), 'the worker command is an inline shell script');
        file_put_contents($this->tmp . '/worker.sh', str_replace(['$$', '${PHP_MEMORY_LIMIT:-512M}', '/sys/fs/cgroup/memory.events', '/sys/fs/cgroup/memory/memory.oom_control'], ['$', '512M', $this->tmp . '/memory.events', $this->tmp . '/memory.oom_control'], (string) preg_replace('/^        /m', '', $m[1])));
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
        $this->end();
        $this->exitCode();
        unlink($this->tmp . '/pid');
        $this->pid = 0;
    }

    /** Its session with it: what it started would go on without it, and hold the output of whoever runs this test. */
    private function end(): void
    {
        $group = $this->pid > 0 ? posix_getpgid($this->pid) : false;
        if ($group !== false && $group !== posix_getpgrp()) {
            posix_kill(-$group, SIGKILL);
            // A php it had just started is in a session of its own, and writes its line first.
            usleep(200_000);
        }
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

    /** What the worker wrote, once $until is in it: the lines come after the php they are about. */
    private function said(string $until): string
    {
        for ($i = 0; $i < 80 && !str_contains((string) @file_get_contents($this->tmp . '/said'), $until); $i++) {
            usleep(100_000);
        }

        return (string) @file_get_contents($this->tmp . '/said');
    }

    /** @return list<string> */
    private function read(): array
    {
        $log = $this->tmp . '/work.log';

        return is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }
}
