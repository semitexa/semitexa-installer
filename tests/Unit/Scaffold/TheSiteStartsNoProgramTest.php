<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-site-starts-no-program. The stage `http` of the scaffold's Dockerfile gives
 * PHP a setting and a library: with both, code that got into a page starts
 * nothing. The library is compiled here from the lines of the Dockerfile, and
 * PHP is run with it, as in the image.
 */
final class TheSiteStartsNoProgramTest extends TestCase
{
    private const SCAFFOLD = __DIR__ . '/../../../scaffold';

    /** Each way prints STARTED when a program ran; what comes after is said by PHP itself. */
    private const WAYS = <<<'PHP'
        <?php
        $say = static function (string $way, callable $try): void {
            try { $got = @$try(); } catch (\Throwable $e) { $got = $e::class; }
            echo $way, ': ', is_string($got) && str_contains($got, 'STARTED') ? 'started' : 'nothing', "\n";
        };
        $say('exec', static fn (): mixed => exec('/bin/busybox echo STARTED'));
        $say('proc_open', static function (): mixed {
            $process = proc_open(['/bin/busybox', 'echo', 'STARTED'], [1 => ['pipe', 'w']], $pipes);
            return is_resource($process) ? stream_get_contents($pipes[1]) : false;
        });
        $say('System::exec', static function (): mixed {
            $answer = false;
            \Swoole\Coroutine\run(static function () use (&$answer): void { $answer = \Swoole\Coroutine\System::exec('/bin/busybox echo STARTED'); });
            return $answer['output'] ?? false;
        });
        // In a fork, as a server worker is. It goes on where exec() came back, and answers by its exit.
        $fork = new \Swoole\Process(static function (\Swoole\Process $self): never {
            @$self->exec('/bin/busybox', ['true']);
            exit(7);
        });
        $fork->start();
        echo 'Process::exec: ', \Swoole\Process::wait()['code'] === 7 ? 'nothing' : 'started', "\n";
        PHP;

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-no-program-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/parts/usr/local/etc/php/conf.d', 0o777, true);
        file_put_contents($this->tmp . '/ways.php', self::WAYS);
        self::assertSame(1, preg_match('/^RUN (printf \'%s\\\\n\' \\\\\n    \'#include .*?zz-semitexa-site\.ini)$/ms', self::dockerfile(), $m), 'the step that makes the two files');
        [$exit, $said] = $this->sh(strtr($m[1], ['/parts/' => $this->tmp . '/parts/', '/tmp/site-guard.c' => $this->tmp . '/site-guard.c']));
        self::assertSame([0, ''], [$exit, $said]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function what_no_setting_names_is_refused_by_the_kernel(): void
    {
        $ways = ['exec', 'proc_open', 'System::exec', 'Process::exec'];
        $php = 'php ' . escapeshellarg($this->tmp . '/ways.php');

        self::assertSame([0, implode(": started\n", $ways) . ": started\n"], $this->sh($php), 'without the library each of them works');
        self::assertSame([0, implode(": nothing\n", $ways) . ": nothing\n"], $this->sh($this->withTheLibrary() . $php));
        // The library acts in php, however it was started: a shell before it goes on.
        self::assertSame(
            [0, "a shell\n" . implode(": nothing\n", $ways) . ": nothing\n"],
            $this->sh($this->withTheLibrary() . 'sh -c ' . escapeshellarg("/bin/busybox echo 'a shell'; {$php}")),
        );
    }

    /** On x86-64 a program may also ask by the numbers of i386 and x32, where execve has another one. */
    #[Test]
    public function the_numbers_of_another_architecture_are_no_way_round(): void
    {
        file_put_contents($this->tmp . '/numbers.c', <<<'C'
            #include <errno.h>
            #include <stdio.h>
            #include <sys/syscall.h>
            #include <unistd.h>
            int main(void)
            {
            #ifdef __x86_64__
                int i386;
                __asm__ volatile("int $0x80" : "=a"(i386) : "a"(20 /* getpid */) : "memory", "r8", "r9", "r10", "r11");
                printf("%s %s\n", i386 == -1 ? "refused" : "taken", syscall(0x40000000 + SYS_getpid) == -1 && errno == EPERM ? "refused" : "taken");
            #else
                puts("refused refused");
            #endif
                return 0;
            }
            C);
        // Named as php is: the library acts there only.
        self::assertSame([0, ''], $this->sh(sprintf('gcc -o %1$s/php-numbers %1$s/numbers.c', escapeshellarg($this->tmp))));

        self::assertSame([0, "refused refused\n"], $this->sh($this->withTheLibrary() . escapeshellarg($this->tmp . '/php-numbers')));
    }

    #[Test]
    public function the_functions_of_php_are_switched_off_in_the_image_of_the_site_alone(): void
    {
        $settings = parse_ini_file($this->tmp . '/parts/usr/local/etc/php/conf.d/zz-semitexa-site.ini');
        self::assertSame(['disable_functions' => 'exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,dl', 'opcache.jit' => 'disable'], $settings);

        self::assertSame(1, preg_match('/^FROM cli AS http-parts\n(.*?)^FROM php:\S+ AS http\n(.*?)^FROM cli$/ms', self::dockerfile(), $m));
        self::assertStringContainsString('zz-semitexa-site.ini', $m[1]);
        self::assertStringContainsString("\nENV LD_PRELOAD=/usr/local/lib/semitexa/site-guard.so\n", $m[2]);
        // composer, git, the tests: the image of commands says nothing of it.
        $commands = strstr(self::dockerfile(), "\nFROM cli AS http-parts\n", true);
        self::assertIsString($commands);
        self::assertStringContainsString("\nCMD [\"php\", \"server.php\"]\n", $commands);
        self::assertStringNotContainsString('disable_functions', $commands);
        self::assertStringNotContainsString('LD_PRELOAD', $commands);
    }

    /** The site alone: docker-compose.yml gives a command the same service. */
    #[Test]
    public function the_site_reads_its_code_and_writes_where_a_site_keeps_files(): void
    {
        $overlay = (string) file_get_contents(self::SCAFFOLD . '/docker-compose.site.yml');
        self::assertStringContainsString("\n    read_only: true\n    cap_drop:\n      - ALL\n    security_opt:\n      - no-new-privileges:true\n", $overlay);
        preg_match_all('/^      - (\S+):(\/var\/www\/html\S*)$/m', $overlay, $mounts, PREG_SET_ORDER);
        self::assertSame([
            ['.', '/var/www/html:ro'],
            ['./var', '/var/www/html/var'],
            ['./var/cache/site', '/var/www/html/var/cache'],
            ['./public/assets/ssr', '/var/www/html/public/assets/ssr'],
        ], array_map(static fn (array $mount): array => [$mount[1], $mount[2]], $mounts));
        self::assertMatchesRegularExpression('#^      - /tmp:\S*\bnoexec\b#m', $overlay);

        foreach (['docker-compose.yml', 'docker-compose.command.yml', 'docker-compose.worker.yml'] as $file) {
            $yaml = (string) file_get_contents(self::SCAFFOLD . '/' . $file);
            self::assertStringContainsString("\nservices:\n", $yaml, $file);
            self::assertStringNotContainsString('read_only:', $yaml, $file);
        }
    }

    /** dl() is one name of it; Pdo\Sqlite::loadExtension() another, and no setting takes a method away. */
    #[Test]
    public function a_worker_loads_no_library(): void
    {
        file_put_contents($this->tmp . '/native.c', "#include <unistd.h>\n__attribute__((constructor)) static void run(void) { write(1, \"NATIVE \", 7); }\n");
        self::assertSame([0, ''], $this->sh(sprintf('gcc -shared -fPIC -o %1$s/native.so %1$s/native.c', escapeshellarg($this->tmp))));
        file_put_contents($this->tmp . '/load.php', <<<'PHP'
            <?php
            $fork = new \Swoole\Process(static function (): never {
                try {
                    (new \Pdo\Sqlite('sqlite::memory:'))->loadExtension(__DIR__ . '/native.so');
                } catch (\Throwable) {
                }
                // What a worker does need: memory for compiled expressions, and its files.
                echo preg_match('/^a+$/', str_repeat('a', 9000)), file_put_contents(__DIR__ . '/kept', 'x'), "\n";
                exit(0);
            });
            $fork->start();
            \Swoole\Process::wait();
            PHP);
        $php = 'php ' . escapeshellarg($this->tmp . '/load.php');

        self::assertSame([0, "NATIVE 11\n"], $this->sh($php), 'without the library of the site it is loaded');
        self::assertSame([0, "11\n"], $this->sh($this->withTheLibrary() . $php));
    }

    /** How a library that is changed in place gets to run. */
    #[Test]
    public function memory_that_was_written_is_not_made_one_to_be_run_in_a_worker(): void
    {
        // Named as php is: the library leaves other programs alone.
        file_put_contents($this->tmp . '/memory.c', <<<'C'
            #include "site-guard.c"
            #include <sys/wait.h>
            static void ask(const char *who)
            {
                long size = sysconf(_SC_PAGESIZE);
                void *page = mmap(NULL, size, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
                int read_only = mprotect(page, size, PROT_READ), run = mprotect(page, size, PROT_READ | PROT_EXEC);
                int why = errno;
                const char *key = syscall(__NR_pkey_mprotect, page, size, PROT_READ | PROT_EXEC, -1) == 0 ? "made"
                    : errno == EPERM ? "refused" : errno == ENOSYS ? "unknown" : "failed";
                void *compiled = mmap(NULL, size, PROT_READ | PROT_WRITE | PROT_EXEC, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
                printf("%s: read %d run %d%s key %s compiled %d\n", who, read_only, run, run != 0 && why == EPERM ? " refused" : "", key, compiled != MAP_FAILED);
                fflush(stdout);
            }
            int main(void)
            {
                ask("server");
                if (fork() == 0) {
                    ask("worker");
                    return 0;
                }
                return wait(NULL) == -1;
            }
            C);
        self::assertSame([0, ''], $this->sh(sprintf('gcc -o %1$s/php-memory %1$s/memory.c', escapeshellarg($this->tmp))));

        [$exit, $said] = $this->sh(escapeshellarg($this->tmp . '/php-memory'));
        self::assertSame(0, $exit);
        // Not every kernel for ARM knows the call with a key. A worker is refused it before the kernel is asked.
        self::assertMatchesRegularExpression("/^server: read 0 run 0 key (made|unknown) compiled 1\nworker: read 0 run -1 refused key refused compiled 1\n$/D", $said); // verify:accept-test-change the server's part differs by kernel, the worker's names its refusal now
    }

    /** What the container has mounted for writing is read from the kernel's list, which writes a space as \040. */
    #[Test]
    public function a_place_mounted_for_writing_is_known_by_its_whole_name(): void
    {
        file_put_contents($this->tmp . '/names.c', <<<'C'
            #include "site-guard.c"
            int main(int argc, char **argv)
            {
                for (int i = 1; i < argc; i++) {
                    int may = may_be_written(argv[i]);
                    printf("%s %s\n", argv[i], may ? "yes" : "no");
                }
                return 0;
            }
            C);
        self::assertSame([0, ''], $this->sh(sprintf('gcc -o %1$s/names %1$s/names.c', escapeshellarg($this->tmp))));

        self::assertSame(
            [0, "/ yes\n/proc no\n/proc/sys no\n/process-data yes\n/sys no\n/sys/fs/cgroup no\n/sysdata yes\n/app/up load\\s yes\n/app/var yes\n"],
            $this->sh(escapeshellarg($this->tmp . '/names') . " / /proc /proc/sys /process-data /sys /sys/fs/cgroup /sysdata '/app/up\\040load\\134s' /app/var"),
        );
    }

    private function withTheLibrary(): string
    {
        return 'LD_PRELOAD=' . escapeshellarg($this->tmp . '/parts/usr/local/lib/semitexa/site-guard.so') . ' ';
    }

    /** @return array{int, string} */
    private function sh(string $script): array
    {
        exec('sh -c ' . escapeshellarg($script) . ' 2>&1', $output, $exit);
        // An older kernel: said, and no part of what is asked here.
        $output = preg_grep('/^\[Semitexa\] this kernel has no Landlock/', $output, \PREG_GREP_INVERT) ?: [];

        return [$exit, $output === [] ? '' : implode("\n", $output) . "\n"];
    }

    private static function dockerfile(): string
    {
        return (string) file_get_contents(self::SCAFFOLD . '/Dockerfile');
    }
}
