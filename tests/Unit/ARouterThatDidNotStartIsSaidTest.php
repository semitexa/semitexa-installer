<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-installer-router-failures-go-unsaid: router_start_for_mode ran `compose up -d` without looking at its answer, and
 * server:start asks it in a test, where set -e stops on nothing. A port that was taken, or an image that could not be
 * pulled, ended in the line for a success, and in dns mode .test names were sent to a listener that was not there.
 * local-router:restart, which `local-domain:mode dns` tells people to run, did not set name resolution up at all.
 */
final class ARouterThatDidNotStartIsSaidTest extends TestCase
{
    private const NOT_STARTED = 'WARN The shared router did not start, so .test names do not answer; Docker says why above. It needs 127.0.0.1:80, '
        . 'and 127.0.0.1:5553 in dns mode, free, and its images here or a registry that answers. Then run: bin/semitexa local-router:start';

    private const NOT_AGAIN = 'WARN The shared router did not restart, so .test names may not answer, or as they did before; Docker says why above. '
        . 'Then run: bin/semitexa local-router:restart';

    /** What the script has around these functions. $UP, $AGAIN and $RENDER are the answers of up, restart and the render. */
    private const AROUND = <<<'SH'
        set -e
        C_BOLD= C_CYAN= C_GREEN= C_YELLOW= C_RESET= UP=0 AGAIN=0 RENDER=0 MODE=dns
        info() { printf 'INFO %s\n' "$*"; }; success() { printf 'OK %s\n' "$*"; }; warn() { printf 'WARN %s\n' "$*"; }; error() { printf 'ERROR %s\n' "$*"; }
        site_has_its_own_image() { false; }; site_limits_unread() { :; }
        router_mode_get() { printf %s "$MODE"; }; router_mode_set() { MODE="$1"; }
        router_check_before_rebind() { :; }; router_ensure_loopback_network() { :; }; router_reconnect_all() { :; }
        router_render() { [ "$RENDER" = 0 ] || echo 'a file was not written'; return "$RENDER"; }; router_generate_proxy_config() { :; }
        router_configure_test_resolver() { echo 'the resolver is set up'; }
        router_hosts_ensure_domain() { echo "hosts + $1"; }; router_hosts_remove_domain() { echo "hosts - $1" >&3; }
        cmd_local_router_init() { :; }
        exec 3>&1
        router_compose() {
            echo "compose $*" >&3
            case "$1" in
                up) [ "$UP" = 0 ] || echo 'Bind for 127.0.0.1:80 failed: port is already allocated' >&2; return "$UP" ;;
                restart) echo 'what Compose says'; return "$AGAIN" ;;
            esac
        }

        SH;

    #[Test]
    public function names_are_sent_to_the_router_once_it_runs_and_a_restart_does_what_a_start_does(): void
    {
        foreach (['start' => 'started', 'restart' => 'restarted'] as $command => $done) {
            $run = "cmd_local_router_{$command}; echo \"status=\$?\"";

            self::assertSame(
                ['compose up -d dns proxy', 'the resolver is set up', 'compose restart dns proxy', "OK Shared local router {$done}.", 'status=0'],
                self::without('INFO', $this->shell($run)),
            );
            self::assertSame(
                ['compose up -d proxy', 'compose stop dns', 'compose restart proxy', "OK Shared local router {$done}.", 'status=0'],
                self::without('INFO', $this->shell('MODE=hosts; ' . $run)),
            );
        }
    }

    /** @return iterable<string, array{string}> */
    public static function commands(): iterable
    {
        yield 'start' => ['cmd_local_router_start'];
        yield 'restart' => ['cmd_local_router_restart'];
    }

    #[Test]
    #[DataProvider('commands')]
    public function a_router_that_did_not_start_is_said_and_no_name_is_sent_to_it(string $command): void
    {
        $refused = 'Bind for 127.0.0.1:80 failed: port is already allocated';

        self::assertSame(['compose up -d dns proxy', $refused, self::NOT_STARTED, 'exit=1'], $this->shell('UP=1; ' . $command));
        self::assertSame(['compose up -d proxy', $refused, self::NOT_STARTED, 'exit=1'], $this->shell('MODE=hosts UP=1; ' . $command));

        // It came up and then did not start again with the files it reads: what Compose said is shown.
        self::assertSame(
            ['compose up -d dns proxy', 'the resolver is set up', 'compose restart dns proxy', 'what Compose says', self::NOT_AGAIN, 'exit=1'],
            $this->shell('AGAIN=1; ' . $command),
        );
        self::assertSame(['a file was not written', 'exit=1'], $this->shell('RENDER=1; ' . $command), 'the render says it by itself');
    }

    #[Test]
    public function a_domain_is_registered_and_its_name_is_sent_to_a_router_that_runs(): void
    {
        $add = 'router_validate_domain() { :; }; env_val() { echo 9501; }; router_registry_write_entry() { echo "entry $1"; }; cmd_local_domain_add shop.test';
        $registered = 'OK Registered shared local domain: shop.test -> http://host.docker.internal:9501';

        self::assertSame(
            ['entry shop.test', 'compose up -d dns proxy', 'the resolver is set up', 'hosts - shop.test', 'compose restart dns proxy', $registered, 'exit=0'],
            $this->shell($add),
        );
        self::assertSame(
            ['entry shop.test', 'hosts + shop.test', 'compose up -d proxy', 'compose stop dns', 'compose restart proxy', $registered, 'exit=0'],
            $this->shell('MODE=hosts; ' . $add),
        );
        self::assertSame(
            ['entry shop.test', 'compose up -d dns proxy', 'Bind for 127.0.0.1:80 failed: port is already allocated', self::NOT_STARTED, 'WARN shop.test is registered. It answers once the shared router runs and this computer sends .test names to it; what failed is said above.', 'exit=1'],
            $this->shell('UP=1; ' . $add),
        );
    }

    /**
     * The app answers on its own port without the router, and a person may have said no when asked to stop what holds
     * port 80: the project starts, and what it says at the end are addresses that answer.
     */
    #[Test]
    public function a_project_starts_without_the_router_and_names_the_address_that_answers(): void
    {
        $start = 'server_start_config_warnings() { :; }; dev_surfaces_public_host_warning() { :; }; project_has_shared_domains() { :; }; router_sync_project_domains() { :; }' . "\n"
            . 'command() { return 1; }; app_image_build_notice() { :; }; project_ownership_reclaim() { :; }; server_start_run_with_port_conflict_fallback() { echo "the app starts"; }' . "\n"
            . 'router_attach_project() { :; }; server_start_wait_for_app() { :; }; env_val() { printf %s "$2"; }; project_localhost_url() { echo "http://shop.localhost:$1"; }' . "\n"
            . 'router_list_project_domains() { echo shop.test; }; local_app_reconcile() { :; }; stack_event() { :; }; compose_args() { :; }; PROJECT_ROOT=$T; : > "$T/docker-compose.yml"; cmd_server_start';

        $without = $this->shell('UP=1; ' . $start);
        self::assertSame([
            self::NOT_STARTED,
            'WARN Starting the project all the same.',
            'INFO Starting containers...',
            'the app starts',
            'OK Semitexa environment started!',
            'INFO App:  http://shop.localhost:8080',
            'WARN Its .test names may not answer because of the shared router (see above). Inspect it with: bin/semitexa local-router:doctor',
        ], array_slice($without, (int) array_search(self::NOT_STARTED, $without, true), 7));
        self::assertStringNotContainsString('http://shop.test', implode("\n", $without));
        self::assertSame('exit=0', $without[count($without) - 1]);

        // It runs, and did not start again: nothing says that it does not run.
        $notAgain = $this->shell('AGAIN=1; ' . $start);
        self::assertSame([self::NOT_AGAIN, 'WARN Starting the project all the same.'], array_slice($notAgain, (int) array_search(self::NOT_AGAIN, $notAgain, true), 2));
        self::assertSame('exit=0', $notAgain[count($notAgain) - 1]);

        $with = implode("\n", $this->shell($start));
        self::assertStringContainsString("INFO App URLs:\n          http://shop.test\n          http://shop.localhost:8080 (direct)\n", $with);
        self::assertStringNotContainsString('WARN', $with);

        // Its files could not be written: the start stops there, as before.
        $stopped = $this->shell('RENDER=1; ' . $start);
        self::assertContains('ERROR Failed to start the shared local router.', $stopped);
        self::assertNotContains('the app starts', $stopped);
        self::assertSame('exit=1', $stopped[count($stopped) - 1]);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function without(string $level, array $lines): array
    {
        return array_values(array_filter($lines, static fn (string $line): bool => !str_starts_with($line, $level . ' ') && !str_starts_with($line, 'exit=')));
    }

    /** @return list<string> the lines printed, titles left out, and the exit status */
    private function shell(string $snippet): array
    {
        $tmp = sys_get_temp_dir() . '/semitexa-router-start-' . bin2hex(random_bytes(6));
        mkdir($tmp);
        $functions = '';
        foreach ([
            'router_start_for_mode', 'router_restart_containers', 'router_say_not_started', 'router_apply_name_resolution',
            'cmd_local_router_start', 'cmd_local_router_restart', 'cmd_local_domain_add', 'cmd_server_start',
        ] as $name) {
            $functions .= self::function($name) . "\n";
        }
        file_put_contents($tmp . '/router.sh', 'T=' . escapeshellarg($tmp) . "\n" . $functions . self::AROUND . $snippet . "\n");
        $raw = (string) shell_exec('env -i PATH=/usr/bin:/bin ' . self::sh() . ' ' . escapeshellarg($tmp . '/router.sh') . ' 2>&1 </dev/null; echo "exit=$?"');
        shell_exec('rm -rf ' . escapeshellarg($tmp));

        return array_values(array_filter(explode("\n", $raw), static fn (string $line): bool => $line !== '' && !str_contains($line, 'Semitexa — ')));
    }

    /** The shell under test: sh, or the one SEMITEXA_TEST_SH names (dash, bash, "busybox sh"). */
    private static function sh(): string
    {
        $sh = getenv('SEMITEXA_TEST_SH');

        return \is_string($sh) && preg_match('/^[a-z]+( sh)?$/', $sh) === 1 ? $sh : 'sh';
    }

    private static function function(string $name): string
    {
        $script = (string) file_get_contents(\dirname(__DIR__, 2) . '/scaffold/bin/semitexa');
        self::assertSame(1, preg_match('/^' . preg_quote($name, '/') . '\(\) \{\n.*?^\}$/ms', $script, $m), $name . ' must still exist in bin/semitexa');

        return $m[0] ?? '';
    }
}
