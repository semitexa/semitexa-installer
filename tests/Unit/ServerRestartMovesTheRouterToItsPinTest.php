<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-images-never-take-security-releases, PR 3 (Fable's review of
 * installer#141): the router's template pins an nginx patch now, but the
 * shared proxy keeps the image it was created from, and server:restart never
 * rendered or recreated it. router_refresh_image, run by server:restart,
 * creates the proxy again when this project pins a newer nginx, or the
 * running one names no patch; never an older one, since the router is shared.
 */
final class ServerRestartMovesTheRouterToItsPinTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-router-pin-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0o777, true);
    }

    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** @return iterable<string, array{?string, string, bool}> */
    public static function routers(): iterable
    {
        yield 'a floating tag running' => ['nginx:alpine', 'nginx:1.31.10-alpine', true];
        yield 'an older patch running' => ['nginx:1.31.9-alpine', 'nginx:1.31.10-alpine', true];
        yield 'an older minor, compared as numbers' => ['nginx:1.9.20-alpine', 'nginx:1.31.10-alpine', true];
        yield 'the pin running' => ['nginx:1.31.10-alpine', 'nginx:1.31.10-alpine', false];
        yield 'a newer one running, from another project' => ['nginx:1.31.11-alpine', 'nginx:1.31.10-alpine', false];
        yield 'no router running' => [null, 'nginx:1.31.10-alpine', false];
        yield 'this project pins no patch' => ['nginx:1.31.10-alpine', 'nginx:alpine', false];
    }

    #[Test]
    #[DataProvider('routers')]
    public function the_proxy_is_created_again_only_onto_a_newer_pin(?string $running, string $pinned, bool $recreated): void
    {
        $out = $this->shell($running, $pinned, 'router_refresh_image; echo "status=$?"');

        $calls = array_values(array_filter($out, static fn (string $l): bool => str_starts_with($l, 'compose ')));
        self::assertContains('status=0', $out, implode("\n", $out));
        self::assertSame($recreated ? ['compose up -d proxy', 'compose restart proxy'] : [], $calls, implode("\n", $out));
        if ($recreated) {
            self::assertContains('reconnect', $out, 'a new proxy joins the project networks again');
        }
    }

    #[Test]
    public function a_project_without_shared_domains_leaves_the_router_alone(): void
    {
        $out = $this->shell('nginx:alpine', 'nginx:1.31.10-alpine', 'project_has_shared_domains() { return 1; }; router_refresh_image; echo "status=$?"');

        self::assertSame(['status=0'], $out);
    }

    #[Test]
    public function a_render_that_fails_recreates_nothing_and_says_so_by_its_status(): void
    {
        $out = $this->shell('nginx:alpine', 'nginx:1.31.10-alpine', 'router_render() { return 1; }; router_refresh_image; echo "status=$?"');

        self::assertSame(['status=1'], $out);
    }

    #[Test]
    public function server_restart_runs_it_before_the_project_joins_the_router(): void
    {
        $body = self::function('cmd_server_restart');
        $refresh = strpos($body, 'router_refresh_image');
        $attach = strpos($body, "\n    router_attach_project");

        self::assertNotFalse($refresh, 'server:restart moves the router to its pin');
        self::assertNotFalse($attach);
        self::assertLessThan($attach, $refresh, 'the project joins the new proxy, not the one being replaced');
    }

    /** @return list<string> */
    private function shell(?string $running, string $pinned, string $snippet): array
    {
        file_put_contents($this->tmp . '/router.sh', 'T=' . escapeshellarg($this->tmp) . "\n"
            . 'ROUTER_COMPOSE="$T/docker-compose.yml"' . "\n"
            . 'RUNNING=' . escapeshellarg((string) $running) . '; PINNED=' . escapeshellarg($pinned) . "\n"
            . 'docker() { [ -n "$RUNNING" ] || return 1; printf "%s\n" "$RUNNING"; }' . "\n"
            . 'router_render() { printf "services:\n  proxy:\n    image: %s\n    container_name: semitexa-router-proxy\n" "$PINNED" > "$ROUTER_COMPOSE"; }' . "\n"
            . 'project_has_shared_domains() { return 0; }; info() { :; }' . "\n"
            // On a descriptor of its own: the restart's output goes to /dev/null.
            . 'exec 3>&1; router_compose() { echo "compose $*" >&3; }; router_reconnect_all() { echo reconnect; }; router_generate_nginx_config() { :; }' . "\n"
            . self::function('router_refresh_image') . "\n");
        $sh = '. ' . escapeshellarg($this->tmp . '/router.sh') . "\n" . $snippet;
        $raw = (string) shell_exec('env -i PATH=/usr/bin:/bin sh -c ' . escapeshellarg($sh) . ' 2>&1');

        return array_values(array_filter(explode("\n", $raw), static fn (string $line): bool => $line !== ''));
    }

    private static function function(string $name): string
    {
        $script = (string) file_get_contents(\dirname(__DIR__, 2) . '/scaffold/bin/semitexa');
        self::assertSame(1, preg_match('/^' . preg_quote($name, '/') . '\(\) \{\n.*?^\}$/ms', $script, $m), $name . ' must still exist in bin/semitexa');

        return $m[0];
    }
}
