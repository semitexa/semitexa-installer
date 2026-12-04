<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ep-local-router-on-caddy, step 3 (tk-router-renders-from-labels).
 *
 * A project on docker-compose.router.yml that server:stop took down has no
 * route: its domains answer the router's 404, not a 502. A project without
 * the overlay (an older scaffold) keeps its entry as before.
 *
 * Review on installer#149 shaped how:
 * - Domains are not read from labels in this step. The registry still holds
 *   what local-domain:remove took away, so the label becomes the source only
 *   when the registry goes (tk-router-registry-removed).
 * - Who is stopped is a mark the CLI writes and removes under the router
 *   lock, not a snapshot of `docker ps`. A snapshot taken by one render
 *   while another project came up removed that project's route.
 *
 * Driven against a stub docker; the functions are the script's own.
 */
final class RouterRendersFromLabelsTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../../scaffold/bin/semitexa';

    private string $root;

    private string $log;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-router-stopped-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/home/.semitexa/router/registry/domains', 0755, true);
        mkdir($this->root . '/home/.semitexa/router/caddy', 0755, true);
        mkdir($this->root . '/stub', 0755, true);
        foreach (['shop', 'blog', 'old'] as $project) {
            mkdir($this->root . '/' . $project, 0755, true);
            file_put_contents($this->root . "/{$project}/.env", "SWOOLE_PORT=9507\nAPP_DOMAIN={$project}.test\n");
        }
        // shop and blog run the new scaffold; old does not.
        touch($this->root . '/shop/docker-compose.router.yml');
        touch($this->root . '/blog/docker-compose.router.yml');
        $this->log = $this->root . '/docker.log';
        // docker: the router runs; every call is logged and answers nothing.
        file_put_contents($this->root . '/stub/docker', <<<SH
            #!/bin/sh
            printf '%s\\n' "\$*" >> '{$this->log}'
            case "\$*" in
              'inspect -f {{.Config.Image}} semitexa-router-proxy') echo caddy:2.10.2-alpine ;;
            esac
            exit 0
            SH);
        chmod($this->root . '/stub/docker', 0755);
        $this->entry('shop.test', 'shop', 9507);
        $this->entry('blog.test', 'blog', 9600);
        $this->entry('old.test', 'old', 9700);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function server_stop_marks_the_project_and_its_domains_go_while_the_others_stay(): void
    {
        $this->runScript('router_generate_proxy_config');
        self::assertStringContainsString('http://shop.test {', $this->domains(), 'routed while it runs');

        $this->runScript('router_drop_stopped_project', 'shop');
        $after = $this->domains();

        // Read first: an emptied config would also hold no shop.test (review, installer#149).
        self::assertStringContainsString("http://blog.test {\n\treverse_proxy host.docker.internal:9600 {", $after, 'another project on the overlay keeps its route');
        self::assertStringContainsString("http://old.test {\n\treverse_proxy host.docker.internal:9700 {", $after, 'a project without the overlay keeps its route');
        self::assertStringNotContainsString('shop.test', $after);
        self::assertStringContainsString("exec semitexa-router-proxy caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile\n", (string) file_get_contents($this->log));
        self::assertStringEqualsFile($this->mark('shop'), $this->root . '/shop', 'the mark holds the directory');

        // Every later render leaves it out too, whoever runs it.
        $this->runScript('router_generate_proxy_config', 'blog');
        self::assertStringContainsString('http://blog.test {', $this->domains());
        self::assertStringNotContainsString('shop.test', $this->domains());
    }

    #[Test]
    public function the_project_coming_up_removes_its_mark_and_is_routed_again(): void
    {
        $this->runScript('router_drop_stopped_project', 'shop');
        self::assertFileExists($this->mark('shop'));

        // The first thing attach does, before any of its early returns.
        $this->runScript('router_attach_project; router_generate_proxy_config', 'shop');

        self::assertFileDoesNotExist($this->mark('shop'));
        self::assertStringContainsString('http://shop.test {', $this->domains());
    }

    #[Test]
    public function a_start_that_rewrote_the_entries_outranks_a_mark_nothing_removed(): void
    {
        // A start by a bin/semitexa without marks (a rollback), or one that
        // stopped before attach: its sync rewrote the entries after the stop
        // (Fable review, installer#149).
        $this->runScript('router_drop_stopped_project', 'shop');
        self::assertStringNotContainsString('shop.test', $this->domains());
        touch($this->root . '/home/.semitexa/router/registry/domains/shop.test.env', time() + 5);

        $this->runScript('router_generate_proxy_config', 'blog');

        self::assertFileExists($this->mark('shop'), 'the mark is still there');
        self::assertStringContainsString('http://shop.test {', $this->domains());
    }

    #[Test]
    public function an_attach_renders_under_the_lock_and_gives_it_back(): void
    {
        // Two projects coming up at once: each attach's render is serialised
        // with the other's, and with a stop's (Fable review, installer#149).
        $this->runScript('router_generate_proxy_config() { printf "held=%s\n" "$ROUTER_LOCK_HELD" >> ' . escapeshellarg($this->root . '/renders') . '; }; router_render_and_reload_locked; printf "after=%s\n" "$ROUTER_LOCK_HELD" >> ' . escapeshellarg($this->root . '/renders'), 'blog');

        self::assertSame("held=1\nafter=\n", (string) file_get_contents($this->root . '/renders'));
        $script = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/^router_attach_project\(\) \{\n(.*?)^\}\n/ms', $script, $body));
        self::assertSame(2, substr_count($body[1], 'router_render_and_reload_locked'), 'both of attach\'s renders');
        self::assertStringNotContainsString('router_generate_proxy_config', $body[1], 'no render of its own outside the lock');
        self::assertStringStartsWith('    router_unmark_stopped', $body[1], 'the mark goes first, before any return');
    }

    #[Test]
    public function a_stop_waits_for_the_lock_and_renders_after_the_mark_is_written(): void
    {
        // CodeRabbit, installer#149: blog's attach render holds the lock and
        // read shop before the mark. A stop that tried the lock once gave up,
        // and blog installed a config with shop in it. The stop waits, then
        // renders with its mark written, so its render is the last.
        $renders = $this->root . '/renders';
        $this->runScript(
            'router_lock_acquire() { printf "acquire args=[%s]\n" "$*" >> ' . escapeshellarg($renders) . '; ROUTER_LOCK_HELD=1; }; '
            . 'router_lock_release() { echo release >> ' . escapeshellarg($renders) . '; ROUTER_LOCK_HELD=; }; '
            . 'router_generate_proxy_config() { [ -f ' . escapeshellarg($this->mark('shop')) . ' ] && echo "render marked" >> ' . escapeshellarg($renders) . '; }; '
            . 'router_drop_stopped_project',
            'shop',
        );

        self::assertSame("acquire args=[]\nrender marked\nrelease\n", (string) file_get_contents($renders), 'waited for (no single try), rendered with the mark, released');
    }

    #[Test]
    public function a_render_after_the_lock_wait_ran_out_says_how_to_render_again(): void
    {
        // CodeRabbit, installer#149: a run holding the lock past the wait may
        // install its config after this unlocked one.
        $out = $this->shellOut('router_lock_acquire() { return 1; }; router_generate_proxy_config() { echo rendered; }; router_reload_proxy() { echo reloaded; }; router_render_and_reload_locked', 'blog');

        self::assertStringContainsString("rendered\nreloaded\n", $out);
        self::assertStringContainsString('run bin/semitexa local-router:restart', $out);
        $quiet = $this->shellOut('router_lock_acquire() { ROUTER_LOCK_HELD=1; }; router_lock_release() { ROUTER_LOCK_HELD=; }; router_generate_proxy_config() { echo rendered; }; router_reload_proxy() { :; }; router_render_and_reload_locked', 'blog');
        self::assertSame("rendered\n", $quiet, 'the lock had: it renders and says nothing more');
    }

    #[Test]
    public function the_render_asks_docker_nothing_about_who_runs(): void
    {
        $this->runScript('router_generate_proxy_config');

        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('semitexa-router-proxy', $log, 'the stub was called');
        self::assertStringNotContainsString('ps ', $log, 'no snapshot of the running containers');
        self::assertStringNotContainsString('semitexa.router.domains', $log, 'no domain from a label');
    }

    #[Test]
    public function a_mark_that_names_another_directory_drops_nothing(): void
    {
        mkdir(dirname($this->mark('shop')), 0755, true);
        file_put_contents($this->mark('shop'), $this->root . '/elsewhere');

        $this->runScript('router_generate_proxy_config');

        self::assertStringContainsString('http://shop.test {', $this->domains());
    }

    #[Test]
    public function server_stop_marks_after_down(): void
    {
        $script = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/^cmd_server_stop\(\) \{\n(.*?)^\}\n/ms', $script, $body));
        $down = strpos($body[1], 'down --remove-orphans');
        $drop = strpos($body[1], 'router_drop_stopped_project');
        self::assertIsInt($down);
        self::assertIsInt($drop, 'server:stop marks and renders');
        self::assertGreaterThan($down, $drop, 'after down');
    }

    #[Test]
    public function a_stop_of_a_project_without_the_overlay_leaves_the_router_alone(): void
    {
        $this->runScript('router_drop_stopped_project', 'old');

        self::assertFileDoesNotExist($this->mark('old'));
        self::assertFileDoesNotExist($this->root . '/home/.semitexa/router/caddy/domains.caddy');
        self::assertFileDoesNotExist($this->log, 'docker is not even asked');
    }

    private function mark(string $project): string
    {
        $sum = trim((string) shell_exec('printf %s ' . escapeshellarg($this->root . '/' . $project) . ' | cksum | cut -d" " -f1'));

        return $this->root . '/home/.semitexa/router/stopped/' . $sum;
    }

    private function entry(string $domain, string $project, int $port): void
    {
        file_put_contents(
            $this->root . "/home/.semitexa/router/registry/domains/{$domain}.env",
            "DOMAIN={$domain}\nPROJECT_ROOT={$this->root}/{$project}\nCOMPOSE_PROJECT_NAME={$project}\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT={$port}\nMODE=dns\nUPDATED_AT=2026-12-04T00:00:00Z\n",
        );
    }

    private function domains(): string
    {
        return (string) file_get_contents($this->root . '/home/.semitexa/router/caddy/domains.caddy');
    }

    private function shellOut(string $calls, string $project): string
    {
        $harness = 'SEMITEXA_BIN_SOURCE_ONLY=1; . ' . escapeshellarg((string) realpath(self::SCRIPT)) . "\n"
            . 'PROJECT_ROOT=' . escapeshellarg($this->root . '/' . $project) . "; cd \"\$PROJECT_ROOT\"\n"
            . $calls . "\n";
        file_put_contents($this->root . '/harness-out.sh', $harness);
        exec('PATH=' . escapeshellarg($this->root . '/stub') . ':/usr/bin:/bin HOME=' . escapeshellarg($this->root . '/home') . ' SEMITEXA_HOME= sh ' . escapeshellarg($this->root . '/harness-out.sh') . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return implode("\n", $output) . "\n";
    }

    private function runScript(string $calls, string $project = 'shop'): void
    {
        // The script's own source mode (SEMITEXA_BIN_SOURCE_ONLY): every function
        // and setting, no command run.
        $harness = 'SEMITEXA_BIN_SOURCE_ONLY=1; . ' . escapeshellarg((string) realpath(self::SCRIPT)) . "\n"
            . 'PROJECT_ROOT=' . escapeshellarg($this->root . '/' . $project) . "; cd \"\$PROJECT_ROOT\"\n"
            . $calls . "\n";
        file_put_contents($this->root . '/harness.sh', $harness);
        exec('PATH=' . escapeshellarg($this->root . '/stub') . ':/usr/bin:/bin HOME=' . escapeshellarg($this->root . '/home') . ' SEMITEXA_HOME= sh ' . escapeshellarg($this->root . '/harness.sh') . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }
}
