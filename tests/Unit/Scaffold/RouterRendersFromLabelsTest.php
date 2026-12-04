<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ep-local-router-on-caddy, step 3 (tk-router-renders-from-labels).
 *
 * The router config is rendered from the running containers, together with
 * the registry. A project on docker-compose.router.yml is routed while its
 * app runs. Stopped, its domains answer the router's 404, not a 502. A domain
 * only its label names is routed too. A project without the overlay (an older
 * scaffold) keeps its entry as before. Driven against a stub docker; the
 * functions are the script's own.
 */
final class RouterRendersFromLabelsTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../../scaffold/bin/semitexa';

    private string $root;

    private string $log;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-router-labels-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/home/.semitexa/router/registry/domains', 0755, true);
        mkdir($this->root . '/home/.semitexa/router/nginx/generated', 0755, true);
        mkdir($this->root . '/stub', 0755, true);
        foreach (['shop', 'blog', 'old'] as $project) {
            mkdir($this->root . '/' . $project, 0755, true);
            file_put_contents($this->root . "/{$project}/.env", "SWOOLE_PORT=9507\nAPP_DOMAIN={$project}.test\n");
        }
        // shop and blog run the new scaffold; old does not.
        touch($this->root . '/shop/docker-compose.router.yml');
        touch($this->root . '/blog/docker-compose.router.yml');
        $this->log = $this->root . '/docker.log';
        $this->ps('');
        // docker: the router is on its own network and on shop_default. `ps`
        // answers from a file, or fails with PS_EXIT. Every call is logged.
        file_put_contents($this->root . '/stub/docker', <<<SH
            #!/bin/sh
            printf '%s\\n' "\$*" >> '{$this->log}'
            case "\$*" in
              'ps --format '*) [ -z "\${PS_EXIT:-}" ] || exit "\$PS_EXIT"; cat '{$this->root}/ps.out'; exit 0 ;;
              *'.NetworkSettings.Networks'*' semitexa-router-proxy') printf 'router_default\\nshop_default\\n\\n' ;;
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
    public function a_stopped_project_on_the_overlay_has_no_route_and_an_older_one_keeps_its_own(): void
    {
        // Only shop runs; blog (overlay) and old (no overlay) are stopped.
        $this->ps("shop-app-1|9507|shop_default|shop.test|{$this->root}/shop\nshop-mysql-1|||| {$this->root}/shop-not-a-root\n");

        $this->runScript('router_generate_nginx_config');
        $conf = $this->domains();

        self::assertStringContainsString("server_name shop.test;\n\n    location / {\n        proxy_pass http://host.docker.internal:9507;", $conf, 'a running project keeps its entry\'s route');
        self::assertStringNotContainsString('blog.test', $conf, 'a stopped project on the overlay answers 404');
        self::assertStringContainsString("server_name old.test;\n\n    location / {\n        proxy_pass http://host.docker.internal:9700;", $conf, 'a project without the overlay keeps its entry, stopped or not');
        self::assertSame(1, substr_count($conf, 'server_name shop.test;'), 'the label does not route a domain its entry already routes');
    }

    #[Test]
    public function a_domain_only_the_label_names_is_routed_into_the_app_or_through_the_host_port(): void
    {
        $this->ps(
            "shop-app-1|9507|bridge,shop_default|Shop.test,admin.shop.test|{$this->root}/shop\n"
            . "blog-app-1|9600|blog_default|api.blog.test|{$this->root}/blog\n",
        );

        $this->runScript('router_generate_nginx_config');
        $conf = $this->domains();

        self::assertStringContainsString("server_name admin.shop.test;\n\n    location / {\n        resolver 127.0.0.11 valid=5s ipv6=off;\n        set \$semitexa_upstream shop-app-1;\n        proxy_pass http://\$semitexa_upstream:9507;", $conf, 'the router shares shop_default with the app');
        self::assertStringContainsString("server_name api.blog.test;\n\n    location / {\n        proxy_pass http://host.docker.internal:9600;", $conf, 'no shared network: the host port');
        self::assertStringContainsString('server_name blog.test;', $conf, 'blog runs, so its entry routes again');
        self::assertSame(1, substr_count($conf, 'server_name shop.test;'), 'the same domain in another case is the same domain');
    }

    #[Test]
    public function a_label_that_is_not_a_domain_a_name_or_a_port_routes_nothing(): void
    {
        $this->ps(
            "shop-app-1|9507|shop_default|evil.test;return 200,example.com,ok.test|{$this->root}/shop\n"
            . "bad name|9507|shop_default|name.test|{$this->root}/shop\n"
            . "shop-app-2|99999|shop_default|port.test|{$this->root}/shop\n"
            . "shop-app-3||shop_default|none.test|{$this->root}/shop\n",
        );

        $this->runScript('router_generate_nginx_config');
        $conf = $this->domains();

        self::assertStringContainsString('server_name ok.test;', $conf);
        foreach (['evil.test', 'example.com', 'return 200', 'name.test', 'port.test', 'none.test'] as $left) {
            self::assertStringNotContainsString($left, $conf, $left);
        }
    }

    #[Test]
    public function a_docker_that_does_not_answer_leaves_every_entry_routed(): void
    {
        $this->runScript('router_generate_nginx_config', 'PS_EXIT=1');
        $conf = $this->domains();

        foreach (['shop.test', 'blog.test', 'old.test'] as $domain) {
            self::assertStringContainsString("server_name {$domain};", $conf, $domain);
        }
    }

    #[Test]
    public function server_stop_renders_after_down_and_the_stopped_domains_go(): void
    {
        $this->ps("shop-app-1|9507|shop_default|shop.test|{$this->root}/shop\nblog-app-1|9600|blog_default|blog.test|{$this->root}/blog\n");
        $this->runScript('router_generate_nginx_config');
        self::assertStringContainsString('server_name shop.test;', $this->domains(), 'routed while it runs');

        // shop stops: its app is gone from `ps`.
        $this->ps("blog-app-1|9600|blog_default|blog.test|{$this->root}/blog\n");
        $this->runScript('router_drop_stopped_project', '', 'shop');
        self::assertStringNotContainsString('shop.test', $this->domains());
        self::assertStringContainsString("exec semitexa-router-proxy nginx -s reload\n", (string) file_get_contents($this->log));

        $script = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/^cmd_server_stop\(\) \{\n(.*?)^\}\n/ms', $script, $body));
        $down = strpos($body[1], 'down --remove-orphans');
        $drop = strpos($body[1], 'router_drop_stopped_project');
        self::assertIsInt($down);
        self::assertIsInt($drop, 'server:stop renders');
        self::assertGreaterThan($down, $drop, 'after down: the app is gone from ps by then');
    }

    #[Test]
    public function a_stop_of_a_project_without_the_overlay_leaves_the_router_alone(): void
    {
        $this->runScript('router_drop_stopped_project', '', 'old');

        self::assertFileDoesNotExist($this->root . '/home/.semitexa/router/nginx/generated/domains.conf');
        self::assertFileDoesNotExist($this->log, 'docker is not even asked');
    }

    private function entry(string $domain, string $project, int $port): void
    {
        file_put_contents(
            $this->root . "/home/.semitexa/router/registry/domains/{$domain}.env",
            "DOMAIN={$domain}\nPROJECT_ROOT={$this->root}/{$project}\nCOMPOSE_PROJECT_NAME={$project}\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT={$port}\nMODE=dns\nUPDATED_AT=2026-12-04T00:00:00Z\n",
        );
    }

    private function ps(string $lines): void
    {
        file_put_contents($this->root . '/ps.out', $lines);
    }

    private function domains(): string
    {
        return (string) file_get_contents($this->root . '/home/.semitexa/router/nginx/generated/domains.conf');
    }

    private function runScript(string $calls, string $env = '', string $project = 'shop'): void
    {
        // The script's own source mode (SEMITEXA_BIN_SOURCE_ONLY): every function
        // and setting, no command run.
        $harness = 'SEMITEXA_BIN_SOURCE_ONLY=1; . ' . escapeshellarg((string) realpath(self::SCRIPT)) . "\n"
            . 'PROJECT_ROOT=' . escapeshellarg($this->root . '/' . $project) . "; cd \"\$PROJECT_ROOT\"\n"
            . $calls . "\n";
        file_put_contents($this->root . '/harness.sh', $harness);
        exec($env . ' PATH=' . escapeshellarg($this->root . '/stub') . ':/usr/bin:/bin HOME=' . escapeshellarg($this->root . '/home') . ' SEMITEXA_HOME= sh ' . escapeshellarg($this->root . '/harness.sh') . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }
}
