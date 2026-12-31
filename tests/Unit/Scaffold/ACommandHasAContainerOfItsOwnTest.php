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
                ' info '*) [ -z "$DOCKER_MEMORY" ] || printf '%s ["name=seccomp"]\n' "$DOCKER_MEMORY" ;;
                *' ps -q app '*) echo 0123456789abcdef ;;
                *' ps '*) env | grep '^HTTP_\|^WORKER_[MC]' | sort > "$CALLS.ps"; [ -z "$PS_FAILS" ] || { echo "$PS_FAILS" >&2; exit 1; }
                    echo "${STATE:-running} 0123456789abcdef" ;;
                *' down '*) env | grep '^HTTP_\|^WORKER_[MC]\|^COMPOSE_PROJECT' | sort > "$CALLS.down" ;;
                *' --entrypoint true '*)
                    [ -z "$ONLY_ONCE" ] || [ ! -e "$CALLS.probe" ] || NOT_TAKEN=
                    env > "$CALLS.probe"
                    [ -d var/cache/site ] || touch "$CALLS.made-by-docker"
                    case "$HTTP_MEMORY_LIMIT$HTTP_CPUS$WORKER_MEMORY_LIMIT$WORKER_CPUS" in *[1-9]*) ;; *) NOT_TAKEN=$ANYWAY ;; esac
                    [ -z "$NOT_TAKEN" ] || { printf 'Container shop-run-%s Creating\ncontainer 0123456789ab%s: %s\n' $$ $$ "$NOT_TAKEN" >&2; exit 1; }
                    exit 0 ;;
                *' image inspect '*) [ -z "$NO_IMAGE" ] || exit 1; case " $* " in *" ${MISSING:-none} "*) exit 1 ;; esac ;;
                *' events '*) printf '%s' "$OOM" ;;
                *' config --images '*) echo shop-app ;;
                *' config --services '*) printf '%s\n' ${SERVICES:-redis app worker}; exit 0 ;;
                *' config '*) [ -z "$UNREADABLE" ] || { echo "$UNREADABLE" >&2; exit 1; } ;;
            esac
            case " $* " in
                *' config --images '*) ;;
                *' config '*) if [ -n "$CONFIG" ]; then sed "s/@FILE@/${SITE_DOCKERFILE:-Dockerfile}/" "$CONFIG"; else printf 'name: shop\nservices:\n  app:\n    build:\n      context: .\n'; fi ;;
                *' run '*)
                    env | grep '^SEMITEXA_APP_\|^SEMITEXA_CLI_\|^HTTP_\|^CLI_\|^WORKER_[MC]' | sort > "$CALLS.env"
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
        self::assertMatchesRegularExpression('/ -f docker-compose\.command\.yml -f docker-compose\.command-limits\.yml run --rm --no-deps --label semitexa\.command=\S+ .*-T app php vendor\/bin\/semitexa orm:status --json$/m', $calls);
        self::assertSame([
            'CLI_CPUS=1.5',
            'CLI_MEMORY_LIMIT=512m',
            'HTTP_CPUS=0',
            'HTTP_MEMORY_LIMIT=0',
            'SEMITEXA_APP_CONTAINER=' . self::APP,
            'SEMITEXA_APP_CPU_SHARES=256',
            'SEMITEXA_APP_OOM_SCORE=500',
            'SEMITEXA_CLI_CPUS=1.5',
            'SEMITEXA_CLI_MEMORY=512m',
            'WORKER_CPUS=0',
            'WORKER_MEMORY_LIMIT=0',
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

    /**
     * What Compose 5.8 answers to `config app` with the override read.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3?: string}>
     */
    public static function overrides(): iterable
    {
        yield 'a Dockerfile with the stage' => ["services: {app: {build: {dockerfile: Dockerfile.own}}}\n", "    build:\n      context: %s\n      dockerfile: Dockerfile.own\n", true];
        yield 'one without it' => ["services: {app: {build: {dockerfile: Dockerfile.none}}}\n", "    build:\n      context: %s\n      dockerfile: Dockerfile.none\n", false];
        yield 'one without it, named in .env.default' => ["services: {app: {build: {dockerfile: \"\${SITE_DOCKERFILE:-Dockerfile}\"}}}\n", "    build:\n      context: %s\n      dockerfile: @FILE@\n", false];
        yield 'another stage' => ["services: {app: {build: {target: runtime}}}\n", "    build:\n      context: %s\n      dockerfile: Dockerfile\n      target: runtime\n", false];
        yield 'written in the file itself' => ["services: {app: {build: {dockerfile_inline: FROM x}}}\n", "    build:\n      context: %s\n      dockerfile_inline: FROM x\n", false];
        yield 'nothing about the build' => ["services: {app: {environment: {A: b}}}\n", '', true];
        // The project's own docker-compose.yml, and no word of a build in the override.
        yield 'one without it, named in docker-compose.yml' => ["services: {app: {environment: {A: b}}}\n", "    build:\n      context: %s\n      dockerfile: Dockerfile.none\n", false, "build:\n      context: .\n      dockerfile: Dockerfile.none"];
        yield 'one with it, named in docker-compose.yml' => ["services: {app: {environment: {A: b}}}\n", "    build:\n      context: %s\n      dockerfile: Dockerfile.own\n", true, "build:\n      context: .\n      dockerfile: Dockerfile.own"];
    }

    /** docker-compose.http.yml asks for the stage `http` of whatever Dockerfile the override chose. */
    #[Test]
    #[DataProvider('overrides')]
    public function the_sites_image_is_not_taken_where_the_project_builds_another(string $override, string $build, bool $taken, string $own = 'build: .'): void
    {
        $compose = (string) file_get_contents($this->tmp . '/app/docker-compose.yml');
        self::assertStringContainsString("\n    build: .\n", $compose);
        file_put_contents($this->tmp . '/app/docker-compose.yml', str_replace("\n    build: .\n", "\n    {$own}\n", $compose));
        file_put_contents($this->tmp . '/app/docker-compose.override.yml', $override);
        file_put_contents($this->tmp . '/app/Dockerfile.own', "FROM php:8.4-cli AS http\n");
        file_put_contents($this->tmp . '/app/Dockerfile.none', "FROM php:8.4-cli AS runtime\n");
        file_put_contents($this->tmp . '/app/.env.default', "\nSITE_DOCKERFILE=Dockerfile.none\n", FILE_APPEND);
        file_put_contents($this->tmp . '/config', "name: shop\nservices:\n  worker:\n    build:\n      target: runtime\n  app:\n" . sprintf($build, $this->tmp . '/app'));
        [, , , $calls] = $this->launcher('orm:status', "HTTP_IMAGE=http\n", ['CONFIG' => $this->tmp . '/config']);

        self::assertSame($taken, preg_match('/ -f docker-compose\.http\.yml ps /', $calls) === 1, $calls);
        // `config --images` and `config --format json` are other questions.
        self::assertLessThanOrEqual(1, preg_match_all('/ config app$/m', $calls), 'asked once for all the lists of files');
    }

    /**
     * Compose stops at two limits that differ, and compares the memory even where
     * the override names the processors alone. So the file that gives a command
     * its limits takes the override's off, and comes after it.
     */
    #[Test]
    public function a_commands_limits_come_after_the_projects_override_and_replace_it(): void
    {
        file_put_contents($this->tmp . '/app/docker-compose.override.yml', "services: {app: {deploy: {resources: {limits: {cpus: 1.5}}}}}\n");
        foreach (['CLI_MEMORY_LIMIT=75%', 'CLI_CPUS=2', "CLI_MEMORY_LIMIT=0\nCLI_CPUS=2"] as $env) {
            [$exit, , , $calls] = $this->launcher('orm:status', $env . "\n");
            self::assertSame(0, $exit, $env);
            self::assertMatchesRegularExpression('/ -f docker-compose\.override\.yml .*-f docker-compose\.command-limits\.yml run /', $calls, $env);
        }
        self::assertStringContainsString("\n    deploy:\n      resources:\n        limits: !reset null\n        reservations:\n          memory: !reset null\n    mem_reservation: !reset null\n    cpu_quota: !reset null\n    cpu_period: !reset null\n", (string) file_get_contents($this->tmp . '/app/docker-compose.command-limits.yml'));

        [, , , $calls] = $this->launcher('install', "CLI_CPUS=2\n");
        self::assertMatchesRegularExpression('/ -f docker-compose\.command-limits\.yml run .* composer install /', $calls);

        [, , , $calls] = $this->launcher('orm:status', "CLI_MEMORY_LIMIT=0\nCLI_CPUS=0\n");
        self::assertStringContainsString(' run ', $calls);
        self::assertStringNotContainsString('command-limits', $calls, 'no limit of a command: the override\'s holds');

        // A bin/semitexa that came without its compose files.
        unlink($this->tmp . '/app/docker-compose.command-limits.yml');
        [$exit, , , $calls] = $this->launcher('orm:status', "CLI_CPUS=2\n");
        self::assertSame(0, $exit);
        self::assertStringNotContainsString('command-limits', $calls);
    }

    /** What runs a command with a list of files made for the site: the E2E phase. */
    #[Test]
    public function a_list_made_for_the_site_becomes_a_commands(): void
    {
        $sh = 'env_val() { [ "$1" = CLI_MEMORY_LIMIT ] && printf %s "$IMAGE" || printf %s "$2"; }' . "\n" . $this->functions('command_limits_file', 'command_files')
            . "\ncommand_files '-f docker-compose.yml -f docker-compose.site.yml -f a.yml -f docker-compose.http.yml'; echo; command_files ''; echo\n";

        self::assertSame("-f docker-compose.yml -f a.yml -f docker-compose.command-limits.yml\n-f docker-compose.yml -f docker-compose.command-limits.yml\n", $this->sh($sh, '1g'));
        self::assertSame("-f docker-compose.yml -f a.yml\n\n", $this->sh($sh, ''));
    }

    /** `compose run` builds an image that is not there, whatever --pull says. */
    #[Test]
    public function where_nothing_may_be_built_a_missing_image_of_commands_is_refused(): void
    {
        $env = "HTTP_IMAGE=http\nSEMITEXA_IMAGE_BUILD=off\n";
        [$exit, , $said, $calls] = $this->launcher('orm:status', $env, ['NO_IMAGE' => '1']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('SEMITEXA_IMAGE_BUILD=off and the image of commands is not on this host: shop-app.', $said);
        self::assertStringNotContainsString(' run ', $calls);

        // The override names it, and the one it would have had is here.
        file_put_contents($this->tmp . '/config', "name: shop\nservices:\n  app:\n    build:\n      context: .\n    image: shop/tools:3\n");
        [$exit, , $said, $calls] = $this->launcher('orm:status', $env, ['CONFIG' => $this->tmp . '/config', 'MISSING' => 'shop/tools:3']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('the image of commands is not on this host: shop/tools:3.', $said);
        self::assertStringNotContainsString(' run ', $calls);

        [$exit, , , $calls] = $this->launcher('orm:status', $env);
        self::assertSame(0, $exit);
        self::assertStringContainsString(' run --rm --no-deps --pull never ', $calls);
    }

    #[Test]
    public function a_project_that_did_not_ask_for_it_has_one_image_and_no_limits(): void
    {
        [, , $said, $calls] = $this->launcher('orm:status', '');

        self::assertStringContainsString(' run ', $calls);
        self::assertStringNotContainsString('docker-compose.http.yml', $calls);
        self::assertStringNotContainsString('docker-compose.command-limits.yml', $calls, 'what the override allows app holds for commands');
        self::assertSame('', $said);
        foreach (['docker-compose.yml' => ['HTTP_MEMORY_LIMIT:-0', 'HTTP_CPUS:-0'], 'docker-compose.worker.yml' => ['WORKER_MEMORY_LIMIT:-0', 'WORKER_CPUS:-0'], 'docker-compose.command-limits.yml' => ['SEMITEXA_CLI_MEMORY:-0', 'SEMITEXA_CLI_CPUS:-0']] as $file => [$memory, $cpus]) {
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

        // A shell, where the site runs and where it does not.
        foreach (['running', 'exited'] as $state) {
            [$exit, , $said] = $this->launcher('sh -c true', "CLI_MEMORY_LIMIT=300m\n", ['COMMAND_EXIT' => '137', 'OOM' => "oom\n", 'STATE' => $state]);
            self::assertSame(137, $exit, $state);
            self::assertStringContainsString('CLI_MEMORY_LIMIT=300m in .env', $said, $state);
        }

        [, , $said] = $this->launcher('media:work', '', ['COMMAND_EXIT' => '137', 'OOM' => "oom\n"]);
        self::assertStringContainsString("by the limit this project's compose files give app", $said);
        self::assertStringContainsString('Set CLI_MEMORY_LIMIT in .env: commands have that one instead.', $said);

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
        yield 'an amount in full' => ['512MiB', '512MiB', false];
        yield 'a word' => ['lots', '', true];
        yield 'an amount with a point' => ['1.5g', '1.5g', false];
        yield 'no unit of Docker' => ['2x', '', true];
        yield 'two points' => ['1.2.3g', '', true];
        yield 'a unit alone' => ['g', '', true];
        yield 'a point and a unit' => ['.g', '', true];
    }

    /** Compose takes an amount only, so a share becomes one here. */
    #[Test]
    #[DataProvider('shares')]
    public function a_share_of_the_memory_is_read(string $setting, string $expected, bool $refused): void
    {
        [, , $said] = $this->launcher('orm:status', "CLI_MEMORY_LIMIT={$setting}\n");
        self::assertSame(1, preg_match('/^MemTotal:\s+(\d+) kB$/m', (string) file_get_contents('/proc/meminfo'), $total));

        $limit = ctype_digit($expected) ? (string) (intdiv((int) $total[1] * 1024, 100) * (int) $expected) : ($expected === '' ? '0' : $expected);
        self::assertContains('SEMITEXA_CLI_MEMORY=' . $limit, $this->environment());
        self::assertSame($refused ? 1 : 0, substr_count($said, "Not a limit, so commands run without it: CLI_MEMORY_LIMIT={$setting} ("), $said);

        foreach (['0,5', '1.2.3', '.'] as $cpus) {
            [, , $said] = $this->launcher('orm:status', "CLI_CPUS={$cpus}\nCLI_MEMORY_LIMIT={$setting}\n");
            self::assertContains('SEMITEXA_CLI_CPUS=0', $this->environment());
            self::assertStringContainsString("without it: CLI_CPUS={$cpus} (0.5, 2)", $said);
        }
    }

    /** Docker Desktop has a machine of its own, and DOCKER_HOST another one: a share of this one could be more than all of that. */
    #[Test]
    public function the_share_is_of_the_memory_docker_has(): void
    {
        $this->launcher('orm:status', "CLI_MEMORY_LIMIT=75%\n", ['DOCKER_MEMORY' => '8000000000']);

        self::assertContains('SEMITEXA_CLI_MEMORY=6000000000', $this->environment());
    }

    /**
     * `down` reads the files too. It stopped there after the router had let the
     * site go: the site ran on, and nobody could reach it.
     */
    #[Test]
    public function nothing_is_stopped_where_compose_cannot_read_the_files(): void
    {
        foreach ([['server:stop', 'PS_FAILS'], ['server:restart', 'PS_FAILS'], ['server:restart', 'UNREADABLE']] as [$command, $fails]) {
            [$exit, $out, $said, $calls] = $this->launcher($command, "HTTP_MEMORY_LIMIT=1g\n", [$fails => "services.app: can't set distinct values on 'mem_limit' and 'deploy.resources.limits.memory'"]);

            self::assertSame(1, $exit, $command);
            self::assertStringContainsString('Nothing was stopped: Docker Compose cannot read this project\'s files', $out . $said);
            self::assertStringContainsString("can't set distinct values on 'mem_limit'", $said, 'in the words of Compose');
            self::assertSame($fails === 'UNREADABLE', str_contains($said, 'exclude each other: keep one of the two.'));
            self::assertStringContainsString($fails === 'UNREADABLE' ? ' config --quiet' : ' ps ', $calls);
            self::assertDoesNotMatchRegularExpression('/ (down|up|rm|disconnect|build)( |$)/m', $calls, $command);
        }
        // The router has no container here: that it is asked last is read.
        foreach (['cmd_server_stop' => 'down_reads_the_files || exit 1', 'cmd_server_restart' => 'docker_takes_the_limits || exit 1'] as $function => $check) {
            $body = $this->functions($function);
            $at = array_map(static fn (string $line): int|false => strpos($body, $line), [$check, 'router_detach_project', 'compose_with_all_files down']);
            self::assertNotContains(false, $at, $function);
            self::assertSame($at, self::ascending($at), $function);
        }
    }

    /** What stops containers needs no limit, and knows the services of every file: the edge's too, left from another setting. */
    #[Test]
    public function a_stop_reads_all_files_and_no_limit(): void
    {
        [$exit, , , $calls] = $this->launcher('server:stop', "HTTP_MEMORY_LIMIT=75%\nWORKER_CPUS=0,5\nCOMPOSE_PROJECT_NAME=shop\n");

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/ -f docker-compose\.edge\.yml down --remove-orphans$/m', $calls);
        self::assertSame(['COMPOSE_PROJECT_NAME=shop', 'HTTP_CPUS=0', 'HTTP_MEMORY_LIMIT=0', 'WORKER_CPUS=0', 'WORKER_MEMORY_LIMIT=0'], file($this->tmp . '/calls.down', FILE_IGNORE_NEW_LINES));
    }

    /**
     * More processors than the machine has, a limit under a reservation, two that
     * differ: Compose takes them and Docker does not, and by then the old
     * containers were gone. Docker is asked for a container that does nothing.
     */
    #[Test]
    public function a_restart_asks_docker_for_the_limits_before_it_stops_anything(): void
    {
        $refusal = 'range of CPUs is from 0.01 to 2.00, as there are only 2 CPUs available';
        foreach (['HTTP_CPUS=64' => ['app', 'command'], 'WORKER_CPUS=64' => ['worker', 'redis']] as $limit => [$service, $lastFile]) {
            [$exit, $out, $said, $calls] = $this->launcher('server:restart', $limit . "\n", ['NOT_TAKEN' => $refusal]);

            self::assertSame(1, $exit, $limit);
            self::assertStringContainsString("Nothing was stopped: Docker does not take the {$service} with its limits", $out . $said);
            self::assertStringContainsString($refusal, $said, 'in the words of Docker');
            self::assertMatchesRegularExpression('/ -f docker-compose\.' . $lastFile . '\.yml run --rm --no-deps -T --entrypoint true ' . $service . '$/m', $calls);
            $environment = file($this->tmp . '/calls.probe', FILE_IGNORE_NEW_LINES) ?: [];
            self::assertContains($limit, $environment, 'with the limit it is about');
            self::assertContains('SEMITEXA_APP_CONTAINER=0123456789abcdef', $environment, 'docker-compose.command.yml asks for it');
            self::assertStringNotContainsString(' down ', $calls);
            self::assertMatchesRegularExpression('/ build( .*)?\n(.*\n)*.*--entrypoint true/', $calls, 'with the image it will have');
        }

        // Two things are wrong, and Docker names them one at a time.
        [$exit, , $said, $calls] = $this->launcher('server:restart', "WORKER_CPUS=64\n", ['NOT_TAKEN' => $refusal, 'ANYWAY' => 'Address already in use']);
        self::assertSame(1, $exit);
        self::assertStringContainsString($refusal, $said);
        self::assertStringNotContainsString(' down ', $calls);

        // Refused without the limits too: the running worker has the address, the
        // site is just starting over. And refused once: it had been.
        foreach ([['ANYWAY' => 'Address already in use'], ['ONLY_ONCE' => '1']] as $case) {
            [, , , $calls] = $this->launcher('server:restart', "HTTP_CPUS=64\nWORKER_CPUS=64\n", ['NOT_TAKEN' => 'Address already in use'] + $case);
            self::assertMatchesRegularExpression('/--entrypoint true worker\n(.*\n)*.* down /', $calls, 'both asked, then stopped');
        }

        foreach ([
            'without a limit of theirs' => ["CLI_CPUS=64\nHTTP_CPUS=0\n", []],
            'a worker that is switched off' => ["WORKER_CPUS=64\n", ['SERVICES' => 'redis app']],
            'a site that does not run' => ["HTTP_CPUS=64\n", ['STATE' => 'exited']],
        ] as $case => [$env, $with]) {
            [, , , $calls] = $this->launcher('server:restart', $env, ['NOT_TAKEN' => $refusal] + $with);
            self::assertStringContainsString(' down ', $calls, $case);
            self::assertStringNotContainsString('--entrypoint true', $calls, $case . ': nothing is asked, as before');
        }

        [, , , $calls] = $this->launcher('server:restart', "HTTP_CPUS=2\nSEMITEXA_IMAGE_BUILD=off\n");
        self::assertStringContainsString(' run --rm --no-deps -T --pull never --entrypoint true app', $calls);

        [, , , $calls] = $this->launcher('server:restart redis', "HTTP_CPUS=64\n", ['NOT_TAKEN' => $refusal]);
        self::assertStringContainsString(' up ', $calls);
        self::assertStringNotContainsString('--entrypoint true', $calls, 'Compose keeps the container of a service until it has the new one');
    }

    /** Docker makes a missing directory root's, and the site could not write in it. The probe of the limits comes before `up`. */
    #[Test]
    public function the_directories_are_there_before_a_container_and_belong_to_whom_it_runs_as(): void
    {
        // Root, for whom the launcher gives away what it makes.
        file_put_contents($this->tmp . '/bin/id', "#!/bin/sh\n[ \"\$1\" = -u ] || [ \"\$1\" = -g ] || exec /usr/bin/id \"\$@\"\necho 0\n");
        file_put_contents($this->tmp . '/bin/chown', "#!/bin/sh\necho \"\$*\" >> \"\$CALLS.chown\"\n");
        chmod($this->tmp . '/bin/id', 0o755);
        chmod($this->tmp . '/bin/chown', 0o755);

        [$exit, , $said, $calls] = $this->launcher('server:restart', "HTTP_IMAGE=http\nHTTP_MEMORY_LIMIT=300m\nSEMITEXA_UID=1234\nSEMITEXA_GID=1235\n");

        self::assertStringContainsString(' up ', $calls, $said);
        self::assertSame(0, $exit, $said);
        self::assertFileExists($this->tmp . '/calls.probe');
        self::assertFileDoesNotExist($this->tmp . '/calls.made-by-docker');
        $given = (string) file_get_contents($this->tmp . '/calls.chown');
        foreach (['var/cache/site', 'public', 'public/assets', 'public/assets/ssr'] as $place) {
            self::assertStringContainsString('1234:1235 ' . $this->tmp . '/app/' . $place . "\n", $given);
        }
    }

    /** A project the services write in through its group (setgid): what the launcher makes there is theirs to write too. */
    #[Test]
    public function a_new_directory_can_be_written_by_the_group_its_parent_can(): void
    {
        mkdir($this->tmp . '/app/var/cache', recursive: true);
        chmod($this->tmp . '/app/var/cache', 0o2775);
        chmod($this->tmp . '/app', 0o755);

        $before = umask(0o077);
        try {
            [$exit, , $said] = $this->launcher('server:restart', "HTTP_IMAGE=http\n");
        } finally {
            umask($before);
        }

        self::assertSame(0, $exit, $said);
        // verify:accept-test-change the whole mode is compared now, public's too, so assertDirectoryIsWritable() has nothing to add
        self::assertSame(0o770, (int) fileperms($this->tmp . '/app/var/cache/site') & 0o777);
        self::assertSame(0o700, (int) fileperms($this->tmp . '/app/public') & 0o777, 'and only by its owner where the parent is not');
    }

    /** Docker mounts no file over a directory, and by then the old containers were gone. */
    #[Test]
    public function something_else_in_the_place_of_a_directory_stops_the_restart_before_the_site(): void
    {
        mkdir($this->tmp . '/app/var/cache', recursive: true);
        $site = $this->tmp . '/app/var/cache/site';

        self::assertTrue(touch($site));
        [$exit, $out, $said, $calls] = $this->launcher('server:restart', "HTTP_IMAGE=http\n");
        self::assertSame(1, $exit);
        self::assertStringContainsString('The site needs a directory var/cache/site', $out . $said);
        self::assertStringContainsString(' ps ', $calls);
        self::assertStringNotContainsString(' down ', $calls);

        unlink($site);
        self::assertTrue(symlink('/nowhere', $site));
        [$exit, $out, $said, $calls] = $this->launcher('server:restart', "HTTP_IMAGE=http\n");
        self::assertSame(1, $exit);
        self::assertStringContainsString('The site needs a directory var/cache/site', $out . $said);
        self::assertStringContainsString(' ps ', $calls);
        self::assertStringNotContainsString(' down ', $calls);
    }

    /** Its code is mounted for reading only, and Docker makes a missing directory root's. */
    #[Test]
    public function a_site_with_an_image_of_its_own_finds_the_directories_it_writes_in(): void
    {
        file_put_contents($this->tmp . '/app/docker-compose.override.yml', "services: {app: {hostname: here}}\n");
        foreach (['HTTP_IMAGE=http' => true, 'HTTP_IMAGE=' => false] as $env => $there) {
            foreach (['server:restart app', 'server:restart'] as $command) {
                exec('rm -rf ' . escapeshellarg($this->tmp . '/app/public') . ' ' . escapeshellarg($this->tmp . '/app/var/cache'));
                [, , , $calls] = $this->launcher($command, $env . "\n");
                self::assertStringContainsString(' up ', $calls, $command);
                self::assertSame($there, is_dir($this->tmp . '/app/public/assets/ssr'), "{$env}, {$command}");
                self::assertSame($there, is_dir($this->tmp . '/app/var/cache/site'), "{$env}, {$command}");
                // The project's override comes after what the site may do and before the image.
                self::assertSame($there ? 1 : 0, preg_match('/ -f docker-compose\.site\.yml (?:-f \S+ )*?-f docker-compose\.override\.yml (?:-f \S+ )*?-f docker-compose\.http\.yml .*\bup /', $calls), $calls);
            }
        }
    }

    /** Compose reads every service before it answers about one. */
    #[Test]
    public function a_limit_of_the_site_or_the_worker_that_cannot_be_read_stops_no_command(): void
    {
        [$exit, , $said, $calls] = $this->launcher('orm:status', "HTTP_MEMORY_LIMIT=75%\nHTTP_CPUS=0,5\nWORKER_MEMORY_LIMIT=lots\nWORKER_CPUS=two\n");

        self::assertSame([0, ''], [$exit, $said]);
        self::assertStringContainsString(' run ', $calls);
        $aside = ['HTTP_CPUS=0', 'HTTP_MEMORY_LIMIT=0', 'WORKER_CPUS=0', 'WORKER_MEMORY_LIMIT=0'];
        self::assertSame($aside, file($this->tmp . '/calls.ps', FILE_IGNORE_NEW_LINES), 'where the site is looked for');
        self::assertSame($aside, array_values(preg_grep('/^(HTTP|WORKER)_/', $this->environment()) ?: []), 'and where the command runs');
    }

    /** `ps` that fails looked like a site that is not running, and nothing said why. */
    #[Test]
    public function a_file_compose_cannot_read_is_named_when_a_command_looks_for_the_site(): void
    {
        [, , $said] = $this->launcher('orm:status', "HTTP_CPUS=0,5\n", ['PS_FAILS' => 'invalid syntax: 0,5']);

        self::assertStringContainsString('invalid syntax: 0,5', $said);
    }

    /** `bin/semitexa update` leaves a compose file alone that the project changed. */
    #[Test]
    public function a_limit_the_projects_own_compose_file_does_not_know_is_named(): void
    {
        $env = "HTTP_MEMORY_LIMIT=1g\nCLI_MEMORY_LIMIT=75%\nWORKER_MEMORY_LIMIT=1g\n";
        self::assertSame('', $this->unread($env));

        file_put_contents($this->tmp . '/app/docker-compose.yml', "services:\n  app:\n    image: x\n");
        $said = $this->unread($env);
        self::assertStringContainsString("WARN HTTP_MEMORY_LIMIT and HTTP_CPUS limit nothing here: this project's docker-compose.yml is its own", $said);
        self::assertSame(1, substr_count($said, 'WARN '), 'the worker has the new file, and a command a file of its own: ' . $said);
    }

    /**
     * @param array<int, int|false> $numbers
     * @return array<int, int|false>
     */
    private static function ascending(array $numbers): array
    {
        sort($numbers);

        return $numbers;
    }

    private function unread(string $env): string
    {
        return $this->sh('warn() { echo "WARN $*"; }; env_val() { _v="$(printf "%s\n" "$LINES_OF_ENV" | sed -n "s/^$1=//p")"; printf %s "${_v:-$2}"; }' . "\n" . $this->functions('site_limits_unread') . "\nsite_limits_unread\n", '', trim($env));
    }

    /** A proxy that reads labels (Traefik, the local router's checks) would send visitors to a command. */
    #[Test]
    public function a_command_carries_none_of_the_sites_labels(): void
    {
        self::assertStringContainsString("\n    labels: !reset {}\n", (string) file_get_contents($this->tmp . '/app/docker-compose.command.yml'));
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
        $functions = $this->functions('own_build_of_app', 'site_image_is_its_own', 'site_has_its_own_image', 'command_image_build', 'images_built_here', 'server_restart_build_or_warn', 'run_compose_for_a_command');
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
            . $this->functions('container_limits_aside', 'command_limits_export', 'env_export_compose_context', 'env_val')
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
        // What an earlier launch left would answer for one that never got to Compose.
        @unlink($this->tmp . '/calls.env');
        @unlink($this->tmp . '/calls.probe');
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
