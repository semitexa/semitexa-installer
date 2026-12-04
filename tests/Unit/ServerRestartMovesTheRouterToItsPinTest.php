<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-images-never-take-security-releases, PR 3 (Fable's review of
 * installer#141): the router's template pins an image patch, but the
 * shared proxy keeps the image it was created from, and server:restart never
 * rendered or recreated it. router_refresh_image, run by server:restart,
 * creates the proxy again when this project pins a newer Caddy, the running
 * one names no patch, or it is the nginx an older scaffold started
 * (tk-router-caddy-instead-of-nginx); never an older Caddy, since the router
 * is shared.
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
        yield 'a floating tag running' => ['caddy:alpine', 'caddy:2.10.2-alpine', true];
        yield 'an older patch running' => ['caddy:2.10.1-alpine', 'caddy:2.10.2-alpine', true];
        yield 'an older minor, compared as numbers' => ['caddy:2.9.20-alpine', 'caddy:2.10.2-alpine', true];
        // tk-router-caddy-instead-of-nginx: whatever nginx an older scaffold started.
        yield 'the nginx an older scaffold pinned' => ['nginx:1.31.10-alpine', 'caddy:2.10.2-alpine', true];
        yield 'a newer nginx than any caddy number' => ['nginx:9.0.0-alpine', 'caddy:2.10.2-alpine', true];
        yield 'the pin running' => ['caddy:2.10.2-alpine', 'caddy:2.10.2-alpine', false];
        yield 'a newer one running, from another project' => ['caddy:2.10.3-alpine', 'caddy:2.10.2-alpine', false];
        yield 'no router running' => [null, 'caddy:2.10.2-alpine', false];
        yield 'this project pins no patch' => ['caddy:2.10.2-alpine', 'caddy:alpine', false];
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
        if ($running !== null) {
            self::assertSame(['lock', 'inspect'], array_slice(array_values(array_filter($out, static fn (string $l): bool => in_array($l, ['lock', 'inspect', 'unlock'], true))), 0, 2), 'the image is read once the lock is held');
            self::assertSame('unlock', array_values(array_filter($out, static fn (string $l): bool => in_array($l, ['lock', 'inspect', 'unlock'], true)))[2] ?? null);
        }
    }

    #[Test]
    public function a_stopped_router_is_left_stopped(): void
    {
        // CodeRabbit, installer#142: docker inspect answers for a stopped container too.
        $out = $this->shell('caddy:alpine', 'caddy:2.10.2-alpine', 'router_refresh_image; echo "status=$?"', false);

        self::assertSame(['lock', 'inspect', 'unlock', 'status=0'], $out);
    }

    #[Test]
    public function two_restarts_never_both_recreate_it_because_the_lock_is_held(): void
    {
        // CodeRabbit, installer#142: two restarts that read the same old image
        // could each recreate the proxy, the older pin last.
        $out = $this->shell('caddy:2.10.1-alpine', 'caddy:2.10.2-alpine', 'router_lock_acquire() { echo busy; return 1; }; router_refresh_image; echo "status=$?"');

        self::assertSame(['busy', 'status=3'], $out);
    }

    #[Test]
    public function each_failure_says_which_stage_it_stopped_at(): void
    {
        $upFailed = $this->shell('caddy:alpine', 'caddy:2.10.2-alpine', 'router_compose() { echo "compose $*" >&3; return 1; }; router_refresh_image; echo "status=$?"');
        self::assertContains('status=1', $upFailed, 'not moved');
        self::assertContains('unlock', $upFailed);

        $configFailed = $this->shell('caddy:alpine', 'caddy:2.10.2-alpine', 'router_generate_proxy_config() { return 1; }; router_refresh_image; echo "status=$?"');
        self::assertContains('compose up -d proxy', $configFailed);
        self::assertContains('status=2', $configFailed, 'moved, but its config was not written');
        self::assertContains('unlock', $configFailed);

        $warnings = self::function('cmd_server_restart');
        self::assertStringContainsString('2) warn "The shared router was moved', $warnings);
        self::assertStringContainsString('1) warn "The shared router could not be moved', $warnings);
        self::assertStringContainsString('3) warn "The shared router was not checked', $warnings);
    }

    #[Test]
    public function a_project_without_shared_domains_leaves_the_router_alone(): void
    {
        $out = $this->shell('caddy:alpine', 'caddy:2.10.2-alpine', 'project_has_shared_domains() { return 1; }; router_refresh_image; echo "status=$?"');

        self::assertSame(['status=0'], $out);
    }

    #[Test]
    public function a_render_that_fails_recreates_nothing_and_says_so_by_its_status(): void
    {
        $out = $this->shell('caddy:alpine', 'caddy:2.10.2-alpine', 'router_render() { return 1; }; router_refresh_image; echo "status=$?"');

        self::assertSame(['lock', 'inspect', 'unlock', 'status=1'], $out);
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
    private function shell(?string $running, string $pinned, string $snippet, bool $up = true): array
    {
        file_put_contents($this->tmp . '/router.sh', 'T=' . escapeshellarg($this->tmp) . "\n"
            . 'ROUTER_COMPOSE="$T/docker-compose.yml"' . "\n"
            . 'RUNNING=' . escapeshellarg((string) $running) . '; PINNED=' . escapeshellarg($pinned) . "\n"
            . 'UP=' . ($up ? 'true' : 'false') . "\n"
            . 'docker() { echo inspect >&3; [ -n "$RUNNING" ] || return 1; printf "%s %s\n" "$UP" "$RUNNING"; }' . "\n"
            . 'router_lock_acquire() { echo lock; }; router_lock_release() { echo unlock; }' . "\n"
            . 'router_render() { printf "services:\n  proxy:\n    image: %s\n    container_name: semitexa-router-proxy\n" "$PINNED" > "$ROUTER_COMPOSE"; }' . "\n"
            . 'project_has_shared_domains() { return 0; }; info() { :; }' . "\n"
            // On a descriptor of its own: the restart's output goes to /dev/null.
            . 'router_compose() { echo "compose $*" >&3; }; router_reconnect_all() { echo reconnect; }; router_generate_proxy_config() { :; }' . "\n"
            . self::function('router_refresh_image') . "\n" . self::function('router_refresh_image_locked') . "\n");
        $sh = "exec 3>&1\n. " . escapeshellarg($this->tmp . '/router.sh') . "\n" . $snippet;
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
