<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-two-images-and-limits. Until 2026-12-31 a command ran inside the site's
 * container while the site was up (`compose exec`): it took the site's memory,
 * and a limit on the container would have ended the site with the command. The
 * launcher runs here whole, with a docker that writes down what it was asked
 * and what Compose would read.
 */
final class ACommandHasAContainerOfItsOwnTest extends TestCase
{
    private const APP = '0123456789abcdef';

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-own-container-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/bin', 0o777, true);
        mkdir($this->tmp . '/app/vendor/bin', 0o777, true);
        exec(sprintf('cp -R %s/. %s', escapeshellarg(dirname(__DIR__, 3) . '/scaffold'), escapeshellarg($this->tmp . '/app')));
        file_put_contents($this->tmp . '/app/composer.json', '{}');
        file_put_contents($this->tmp . '/app/vendor/bin/semitexa', '');
        file_put_contents($this->tmp . '/bin/docker', <<<'SH'
            #!/bin/sh
            printf '%s\n' "$*" >> "$CALLS"
            case " $* " in
                *' ps -q app '*) echo 0123456789abcdef ;;
                *' ps '*) echo 'running 0123456789abcdef' ;;
                *' image inspect '*) [ -z "$NO_IMAGE" ] || exit 1 ;;
                *' events '*) printf '%s' "$OOM" ;;
                *' config '*) printf 'name: shop\nservices:\n  app:\n    build:\n      context: .\n' ;;
                *' run '*)
                    env | grep '^SEMITEXA_APP_\|^SEMITEXA_CLI_\|^HTTP_\|^CLI_' | sort > "$CALLS.env"
                    echo "the command's answer"
                    exit "${COMMAND_EXIT:-0}" ;;
            esac

            SH);
        chmod($this->tmp . '/bin/docker', 0o755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function beside_a_running_site_a_command_joins_it_from_a_container_of_its_own(): void
    {
        [$exit, $out, , $calls] = $this->launcher('orm:status --json', "HTTP_MEMORY_LIMIT=256m\nCLI_MEMORY_LIMIT=512m\nCLI_CPUS=1.5\n");

        self::assertSame([0, "the command's answer"], [$exit, $out]);
        self::assertStringNotContainsString(' exec ', $calls, 'nothing runs in the site\'s container');
        self::assertMatchesRegularExpression('/ -f docker-compose\.command\.yml run --rm --no-deps --label semitexa\.command=\S+ .*-T app php vendor\/bin\/semitexa orm:status --json$/m', $calls);
        self::assertSame([
            'CLI_CPUS=1.5',
            'CLI_MEMORY_LIMIT=512m',
            'HTTP_MEMORY_LIMIT=256m',
            'SEMITEXA_APP_CONTAINER=' . self::APP,
            'SEMITEXA_APP_CPUS=1.5',
            'SEMITEXA_APP_CPU_SHARES=256',
            'SEMITEXA_APP_MEMORY=512m',
            'SEMITEXA_APP_OOM_SCORE=500',
            'SEMITEXA_CLI_CPUS=1.5',
            'SEMITEXA_CLI_MEMORY=512m',
        ], array_values(preg_grep('/^SEMITEXA_APP_ID=/', $this->environment(), PREG_GREP_INVERT) ?: []));
    }

    /** The project's docker-compose.yml is the older one until bin/semitexa update brings both files. */
    #[Test]
    public function a_project_without_the_file_runs_it_as_before(): void
    {
        unlink($this->tmp . '/app/docker-compose.command.yml');
        [, , , $calls] = $this->launcher('orm:status', "HTTP_IMAGE=http\n");

        self::assertMatchesRegularExpression('/ exec .*-T app php vendor\/bin\/semitexa orm:status$/m', $calls);
        self::assertStringNotContainsString('docker-compose.http.yml', $calls, 'inside the site it would find none of its tools');
    }

    /** The site has the light image, and a command needs what is not in it. */
    #[Test]
    public function a_command_never_gets_the_sites_image(): void
    {
        [, , , $calls] = $this->launcher('orm:status', "HTTP_IMAGE=http\n");

        self::assertMatchesRegularExpression('/ -f docker-compose\.http\.yml ps /', $calls, 'the site is asked for with its own list');
        self::assertCount(1, $runs = preg_grep('/ run /', explode("\n", $calls)) ?: []);
        self::assertStringNotContainsString('docker-compose.http.yml', implode($runs));
    }

    #[Test]
    public function the_sites_image_is_taken_only_where_the_dockerfile_has_one(): void
    {
        file_put_contents($this->tmp . '/app/Dockerfile', "FROM php:8.4-cli\n# FROM x AS http in a comment\n");
        [, , , $calls] = $this->launcher('orm:status', "HTTP_IMAGE=http\n");

        self::assertStringContainsString(' run ', $calls);
        self::assertStringNotContainsString('docker-compose.http.yml', $calls, 'a Dockerfile of the project\'s own');
    }

    #[Test]
    public function a_project_that_did_not_ask_for_it_has_one_image_and_no_limits(): void
    {
        [, , $said, $calls] = $this->launcher('orm:status', '');

        self::assertStringContainsString(' run ', $calls);
        self::assertStringNotContainsString('docker-compose.http.yml', $calls);
        self::assertContains('SEMITEXA_APP_MEMORY=0', $this->environment());
        self::assertContains('SEMITEXA_APP_CPUS=0', $this->environment());
        self::assertSame('', $said);
        foreach (['docker-compose.yml' => ['SEMITEXA_APP_MEMORY:-${HTTP_MEMORY_LIMIT:-0}', 'SEMITEXA_APP_CPUS:-${HTTP_CPUS:-0}'], 'docker-compose.worker.yml' => ['WORKER_MEMORY_LIMIT:-0', 'WORKER_CPUS:-0']] as $file => [$memory, $cpus]) {
            $yaml = (string) file_get_contents($this->tmp . '/app/' . $file);
            // Both: with the memory alone, Docker lets the container swap as much again.
            self::assertStringContainsString("\n    mem_limit: \${{$memory}}\n    memswap_limit: \${{$memory}}\n    cpus: \${{$cpus}}\n", $yaml, $file);
        }
    }

    #[Test]
    public function a_command_over_its_limit_is_told_which_line_to_raise(): void
    {
        [$exit, $out, $said] = $this->launcher('media:work', "CLI_MEMORY_LIMIT=300m\n", ['COMMAND_EXIT' => '137', 'OOM' => "oom\n"]);

        self::assertSame(137, $exit);
        self::assertSame("the command's answer", $out, 'what is said goes to stderr');
        self::assertStringContainsString('CLI_MEMORY_LIMIT=300m in .env', $said);
        self::assertStringContainsString('The site has a container of its own and was not touched', $said);

        [$exit, , $said, $calls] = $this->launcher('media:work', "CLI_MEMORY_LIMIT=300m\n", ['COMMAND_EXIT' => '7']);
        self::assertSame(7, $exit, 'the command\'s own exit code');
        self::assertStringNotContainsString('CLI_MEMORY_LIMIT', $said, 'it failed for another reason');
        self::assertSame(1, preg_match('/ --label (semitexa\.command=\S+) /', $calls, $label));
        self::assertMatchesRegularExpression('/^events --since \d+ --until \d+(\.\d+)? --filter event=oom --filter label=' . preg_quote($label[1], '/') . ' /m', $calls, 'its own container is asked about, and no other');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function shares(): iterable
    {
        yield 'a share' => ['50%', '50', false];
        yield 'all of it' => ['100%', '100', false];
        yield 'more than there is' => ['250%', '100', false];
        yield 'nothing' => ['0%', '', true];
        yield 'no number' => ['half%', '', true];
        yield 'an amount' => ['2g', '2g', false];
    }

    /** Compose takes an amount only, so a share becomes one here. */
    #[Test]
    #[DataProvider('shares')]
    public function a_share_of_the_memory_is_read(string $setting, string $expected, bool $refused): void
    {
        [, , $said] = $this->launcher('orm:status', "CLI_MEMORY_LIMIT={$setting}\n");
        self::assertSame(1, preg_match('/^MemTotal:\s+(\d+) kB$/m', (string) file_get_contents('/proc/meminfo'), $total));

        $limit = ctype_digit($expected) ? (string) (intdiv((int) $total[1] * 1024, 100) * (int) $expected) : ($expected === '' ? '0' : $expected);
        self::assertContains('SEMITEXA_APP_MEMORY=' . $limit, $this->environment());
        self::assertSame($refused, str_contains($said, "CLI_MEMORY_LIMIT={$setting} is no share of the memory"), $said);
    }

    /** `docker compose` by hand, or by a script of the project, reads .env itself and stops at 75%. */
    #[Test]
    public function no_compose_file_reads_the_commands_limits_itself(): void
    {
        $files = glob($this->tmp . '/app/docker-compose*.yml') ?: [];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            self::assertNotSame('', $yaml = (string) file_get_contents($file));
            self::assertDoesNotMatchRegularExpression('/^[^#\n]*\$\{CLI_/m', $yaml, basename($file));
        }
        self::assertStringContainsString('mem_limit: ${SEMITEXA_CLI_MEMORY:-0}', (string) file_get_contents($this->tmp . '/app/docker-compose.test.yml'));
    }

    /** `up` builds what it starts, and commands start from the other image. */
    #[Test]
    public function a_start_builds_the_commands_image_too(): void
    {
        $functions = $this->functions('site_has_its_own_image', 'command_image_build', 'images_built_here', 'server_restart_build_or_warn', 'run_compose_for_a_command');
        $sh = 'warn() { echo "WARN $*"; }; run_compose() { echo "${FOR_A_COMMAND:+for a command: }$*"; }; env_val() { [ "$1" = HTTP_IMAGE ] && printf %s "$IMAGE" || printf %s "$2"; }' . "\n{$functions}\nserver_restart_build_or_warn\necho --\nserver_restart_build_or_warn mysql\n";

        self::assertSame("for a command: build app\nbuild\n--\nbuild mysql\n", $this->sh($sh, 'http'));
        self::assertSame("build\n--\nbuild mysql\n", $this->sh($sh, ''));
        unlink($this->tmp . '/app/docker-compose.http.yml');
        self::assertMatchesRegularExpression('/^WARN HTTP_IMAGE=http, but .* the site runs in the full image\.\nbuild\n--\nbuild mysql\n$/', $this->sh($sh, 'http'));
    }

    /** The lines are read in one pass for Compose, and one by one for the launcher itself: both read the same. */
    #[Test]
    public function compose_gets_each_value_as_the_launcher_reads_it(): void
    {
        $lines = [
            'A=1', 'B = spaced value   ', 'C="quoted # not a comment" # a comment', "D='single # x'   # c", 'E="unfinished', 'F=plain # comment', 'G=a#b', 'H=',
            'I="with \"escaped\" quotes"', 'J=* * * * *', 'K=a=b=c', 'L="$HOME/x"', "M='it''s'", 'N=back\slash \1 & end', '  O=indent', 'P="" # empty', 'Q=last',
        ];
        $sh = 'env_merged_lines() { printf "%s\n" "$LINES_OF_ENV"; }; docker_is_rootless() { false; }; router_collect_project_domains() { :; }' . "\n"
            . $this->functions('command_limits_export', 'env_export_compose_context', 'env_val')
            . "\nenv_export_compose_context\nfor k in A B C D E F G H I J K L M N O P Q; do eval \"printf '%s\\n' \\\"\\\$k=[\\\${\$k-UNSET}]\\\"\"; done; echo --; for k in A B C D E F G H I J K L M N O P Q; do printf '%s\\n' \"\$k=[\$(env_val \$k '')]\"; done\n";
        [$exported, $read] = explode("--\n", $this->sh($sh, '', implode("\n", $lines)), 2) + ['', ''];

        self::assertStringContainsString("A=[1]\nB=[spaced value]\nC=[quoted # not a comment]\n", $exported);
        self::assertStringContainsString("J=[* * * * *]\nK=[a=b=c]\nL=[\$HOME/x]\n", $exported);
        self::assertSame($exported, $read);
    }

    private function sh(string $script, string $image, string $env = ''): string
    {
        return (string) shell_exec(sprintf(
            'cd %s && env -i HOME=/h PATH=/usr/bin:/bin PROJECT_ROOT=. IMAGE=%s LINES_OF_ENV=%s sh -c %s 2>&1',
            escapeshellarg($this->tmp . '/app'),
            escapeshellarg($image),
            escapeshellarg($env),
            escapeshellarg($script),
        ));
    }

    private function functions(string ...$names): string
    {
        $script = (string) file_get_contents($this->tmp . '/app/bin/semitexa');
        $functions = '';
        foreach ($names as $name) {
            self::assertSame(1, preg_match('/^' . $name . '\(\) \{\n.*?^\}$/ms', $script, $m), "{$name} must exist in bin/semitexa");
            $functions .= $m[0] . "\n";
        }

        return $functions;
    }

    /** @return list<string> what Compose had to read when the command was run */
    private function environment(): array
    {
        return file($this->tmp . '/calls.env', FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * @param array<string, string> $with
     * @return array{int, string, string, string} exit code, stdout, stderr, what docker was asked
     */
    private function launcher(string $command, string $env, array $with = []): array
    {
        @unlink($this->tmp . '/calls');
        file_put_contents($this->tmp . '/app/.env', "SEMITEXA_APP_ID=x\n" . $env);
        exec(sprintf(
            'cd %s && env -i HOME=%s CALLS=%s PATH=%s:/usr/bin:/bin %s timeout 60 sh bin/semitexa %s </dev/null 2>%s',
            escapeshellarg($this->tmp . '/app'),
            escapeshellarg($this->tmp),
            escapeshellarg($this->tmp . '/calls'),
            escapeshellarg($this->tmp . '/bin'),
            implode(' ', array_map(static fn (string $name, string $value): string => $name . '=' . escapeshellarg($value), array_keys($with), $with)),
            $command,
            escapeshellarg($this->tmp . '/said'),
        ), $output, $exit);

        return [$exit, implode("\n", $output), trim((string) file_get_contents($this->tmp . '/said')), (string) @file_get_contents($this->tmp . '/calls')];
    }
}
