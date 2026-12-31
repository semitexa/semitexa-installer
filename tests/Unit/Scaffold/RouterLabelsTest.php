<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ep-local-router-on-caddy, step 2 (tk-router-domains-as-labels).
 *
 * The router will learn a project's domains from labels on its app container
 * instead of a registry of files in ~/.semitexa. In this step the labels are
 * only written:
 * - docker-compose.router.yml puts them on the app;
 * - bin/semitexa fills them from .env on every compose call;
 * - local-router:doctor says where they and the registry differ.
 *
 * The router still serves from the registry.
 */
final class RouterLabelsTest extends TestCase
{
    private string $root;

    private string $tmp;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3) . '/scaffold';
        $this->tmp = sys_get_temp_dir() . '/router-labels-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/domains', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function the_overlay_labels_the_app_with_the_domains_and_port_the_cli_passes(): void
    {
        $yml = (string) file_get_contents($this->root . '/docker-compose.router.yml');

        self::assertStringContainsString('semitexa.router.domains: "${SEMITEXA_ROUTER_DOMAINS:-}"', $yml);
        self::assertStringContainsString('semitexa.router.port: "${SWOOLE_PORT:-8080}"', $yml);
        // Self-contained: it names only the app, which every project runs.
        self::assertSame(1, preg_match_all('/^  [a-z][a-z0-9_-]*:$/m', $yml, $services), implode(',', $services[0]));
        self::assertSame('  app:', $services[0][0]);
    }

    #[Test]
    public function every_compose_call_loads_the_overlay_before_the_project_s_override(): void
    {
        touch($this->tmp . '/docker-compose.router.yml');
        touch($this->tmp . '/docker-compose.override.yml');

        self::assertSame('-f docker-compose.yml -f docker-compose.router.yml -f docker-compose.override.yml', $this->run_('compose_args'));
        self::assertSame('-f docker-compose.yml -f docker-compose.router.yml -f docker-compose.override.yml', $this->run_('compose_all_args'));
    }

    /**
     * tk-router-shared-network: the app joins the router's network only on a
     * machine that has it. Prod and CI have no router_default, and an up there
     * would fail on an external network that does not exist.
     */
    #[Test]
    public function the_router_network_overlay_is_loaded_only_where_the_network_exists(): void
    {
        touch($this->tmp . '/docker-compose.router.yml');
        touch($this->tmp . '/docker-compose.router-net.yml');
        $here = 'docker(){ [ "$*" = "network inspect router_default" ]; }; ';
        $absent = 'docker(){ return 1; }; ';

        self::assertSame('-f docker-compose.yml -f docker-compose.router.yml -f docker-compose.router-net.yml', $this->run_($here . 'compose_args'));
        self::assertSame('-f docker-compose.yml -f docker-compose.router-net.yml -f docker-compose.router.yml', $this->run_($here . 'compose_all_args'));
        self::assertSame('-f docker-compose.yml -f docker-compose.router.yml', $this->run_($absent . 'compose_args'));
        self::assertSame('-f docker-compose.yml -f docker-compose.router.yml', $this->run_($absent . 'compose_all_args'));
        unlink($this->tmp . '/docker-compose.router-net.yml');
        self::assertSame('-f docker-compose.yml -f docker-compose.router.yml', $this->run_($here . 'compose_args'), 'a project without the file is as before');
    }

    #[Test]
    public function the_overlay_puts_only_the_app_on_the_external_router_network(): void
    {
        $yml = (string) file_get_contents($this->root . '/docker-compose.router-net.yml');

        // One service, the app, and one network, the router's.
        self::assertSame(2, preg_match_all('/^  [a-z][a-z0-9_-]*:$/m', $yml, $services), implode(',', $services[0]));
        self::assertSame(['  app:', '  router_default:'], $services[0]);
        self::assertStringContainsString("      default: {}\n      router_default: {}\n", $yml, 'the app keeps its project network');
        self::assertStringContainsString("  router_default:\n    external: true\n", $yml);
    }

    #[Test]
    public function the_doctor_names_an_app_that_is_not_on_the_router_network(): void
    {
        $docker = "docker(){ case \"\$*\" in 'network inspect router_default') return 0 ;; "
            . "'ps -q --filter label=semitexa.router.domains') printf 'c1\\nc2\\n' ;; "
            . "*Networks*' c1') printf 'router_default\\nshop_default\\n' ;; *Networks*' c2') printf 'blog_default\\n' ;; "
            . "*.Name*' c2') echo /blog-app-1 ;; esac; }; ";

        self::assertSame("WARN Not on the router's network (router_default): blog-app-1. Its route is lost when the container is recreated; in that project, bin/semitexa update (for docker-compose.router-net.yml), then server:start, puts it on.", $this->run_($docker . 'router_net_membership'));
        self::assertSame("OK Every running app with router labels is on the router's network.", $this->run_(str_replace("printf 'c1\\nc2\\n'", 'echo c1', $docker) . 'router_net_membership'));
        $failing = "docker(){ case \"\$*\" in 'network inspect router_default') return 0 ;; *) return 1 ;; esac; }; ";
        self::assertSame('INFO Router network membership not checked: docker ps did not answer.', $this->run_($failing . 'router_net_membership'), 'a docker ps that failed is not every app on the network');
    }

    #[Test]
    public function the_label_is_the_test_domains_the_env_names_whatever_the_caller_set(): void
    {
        $merged = "APP_DOMAIN=Shop.test\nADMIN_DOMAINS=\"admin.shop.test, api.shop.test\"\nMAIL_DOMAIN=example.com\nSWOOLE_PORT=9555";

        $out = $this->run_('SEMITEXA_ROUTER_DOMAINS=forged.test; env_export_compose_context; printf "%s" "$SEMITEXA_ROUTER_DOMAINS"', $merged);

        self::assertSame('admin.shop.test,api.shop.test,shop.test', $out);
        self::assertSame('', $this->run_('env_export_compose_context; printf "%s" "$SEMITEXA_ROUTER_DOMAINS"', 'SWOOLE_PORT=9555'), 'a project with no .test domain has an empty label');
    }

    #[Test]
    public function the_doctor_says_where_labels_and_registry_differ(): void
    {
        $this->entry('shop.test');
        $this->entry('stopped.test');

        $out = $this->run_("docker() { printf 'Shop.test,new.test\\n\\nevil;touch x.test\\n'; }; router_label_parity; echo rc=\$?");

        self::assertSame(
            "WARN On a running app's label, not in the registry: new.test. bin/semitexa server:start in that project registers them.\n"
            . 'INFO In the registry, on no running app\'s label: stopped.test. Its project is stopped, or was started before docker-compose.router.yml.' . "\n"
            . 'rc=0',
            $out,
        );
        // The file the payload would make if run: `touch x.test` (CodeRabbit, installer#147).
        self::assertFileDoesNotExist($this->tmp . '/x.test', 'a label is data');
    }

    #[Test]
    public function the_doctor_says_when_they_agree_and_when_docker_does_not_answer(): void
    {
        $this->entry('shop.test');
        $this->entry('admin.shop.test');

        self::assertSame("OK Labels and registry agree: 2 domain(s).", $this->run_("docker() { printf 'shop.test,admin.shop.test\\n'; }; router_label_parity"));
        self::assertSame('INFO Labels not compared with the registry: docker ps did not answer.', $this->run_('docker() { return 1; }; router_label_parity'));
    }

    private function entry(string $domain): void
    {
        file_put_contents($this->tmp . "/domains/{$domain}.env", "DOMAIN={$domain}\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555\n");
    }

    private function run_(string $call, string $merged = ''): string
    {
        $script = (string) file_get_contents($this->root . '/bin/semitexa');
        $functions = '';
        foreach (['compose_args', 'site_has_its_own_image', 'site_image_is_its_own', 'compose_all_args', 'docker_is_rootless', 'command_limits_export', 'env_export_compose_context', 'router_collect_project_domains', 'router_validate_domain', 'registry_entry_load', 'router_label_parity', 'router_net_membership'] as $function) {
            self::assertSame(1, preg_match('/^' . $function . '\(\) \{\n.*?^\}$/ms', $script, $m), "{$function} must still exist in bin/semitexa");
            $functions .= $m[0] . "\n";
        }
        $sh = 'warn(){ printf "WARN %s\n" "$*"; }; info(){ printf "INFO %s\n" "$*"; }; success(){ printf "OK %s\n" "$*"; }; '
            . 'env_val(){ printf "%s" "${2:-}"; }; '
            . 'env_merged_lines(){ [ -n "$MERGED" ] && printf "%s\n" "$MERGED"; }' . "\n"
            . $functions . $call;

        return trim((string) shell_exec(sprintf(
            'cd %s && env -i PATH=/usr/bin:/bin HOME=%s PROJECT_ROOT=%s ROUTER_REGISTRY_DIR=%s SEMITEXA_AGENTS_HOST_DIR=%s _SEMITEXA_ROOTLESS=0 MERGED=%s sh -c %s 2>&1',
            escapeshellarg($this->tmp),
            escapeshellarg($this->tmp),
            escapeshellarg($this->tmp),
            escapeshellarg($this->tmp . '/domains'),
            escapeshellarg($this->tmp . '/agents'),
            escapeshellarg($merged),
            escapeshellarg($sh),
        )));
    }
}
