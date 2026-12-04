<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-registry-entry-with-a-space-runs-a-word: every reader of the local
 * registries (~/.semitexa/router/registry/apps and /domains) sourced the entry.
 * An entry holds the project's root unquoted. When sourced:
 * - a root with $(...) or a backtick in it ran that command on every start;
 * - a root with a space ran the rest of the path as a command, and the project
 *   was never found by its root.
 *
 * registry_entry_load() and the readers run as bin/semitexa has them, on
 * registries in a temporary directory.
 */
final class ARegistryEntryIsReadAsDataTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/registry-data-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/apps', 0o777, true);
        mkdir($this->tmp . '/domains');
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    #[Test]
    public function a_root_that_holds_shell_runs_nothing_and_is_read_as_it_is(): void
    {
        $root = '/home/dev/My Projects/app$(touch ' . $this->tmp . '/ran)`touch ' . $this->tmp . '/ran2`';
        $this->appEntry('app-123456', $root, 'app', '9555');

        $out = $this->shell(
            ['registry_entry_load'],
            'registry_entry_load ' . escapeshellarg($this->tmp . '/apps/app-123456.env') . '; printf "%s\n" "$PROJECT_ROOT" "$APP_ID" "$SWOOLE_PORT"',
        );

        self::assertSame([$root, 'app-123456', '9555'], $out);
        self::assertFileDoesNotExist($this->tmp . '/ran', 'the $(...) in the root ran');
        self::assertFileDoesNotExist($this->tmp . '/ran2', 'the backtick in the root ran');
    }

    #[Test]
    public function a_project_whose_root_has_a_space_is_found_by_it(): void
    {
        $this->appEntry('app-123456', '/home/dev/My Projects/app', 'app', '9555');

        self::assertSame(['app-123456'], $this->shell(
            ['registry_entry_load', 'router_app_find_by_project'],
            'router_app_find_by_project "/home/dev/My Projects/app"; echo',
        ));
    }

    #[Test]
    public function the_project_that_holds_a_port_is_named_without_running_its_root(): void
    {
        $this->appEntry('app-other1', '/home/dev/x$(touch ' . $this->tmp . '/ran)', 'other', '9555');

        self::assertSame(['other'], $this->shell(
            ['registry_entry_load', 'port_owner_name'],
            'port_owner_name 9555 app-123456; echo',
        ));
        self::assertFileDoesNotExist($this->tmp . '/ran');
    }

    #[Test]
    public function a_domain_entry_is_read_the_same_way(): void
    {
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\nPROJECT_ROOT=/home/dev/a b\$(touch {$this->tmp}/ran)\nUPSTREAM_PORT=9555\nMODE=shared\n");

        $out = $this->shell(
            ['registry_entry_load'],
            'registry_entry_load ' . escapeshellarg($this->tmp . '/domains/shop.test.env') . '; printf "%s\n" "$DOMAIN" "$PROJECT_ROOT" "$UPSTREAM_PORT" "$MODE"',
        );

        self::assertSame(['shop.test', '/home/dev/a b$(touch ' . $this->tmp . '/ran)', '9555', 'shared'], $out);
        self::assertFileDoesNotExist($this->tmp . '/ran');
    }

    // verify:accept-test-change PROJECT_NAME is read as written since ultimate#166 (a name a writer took from a directory must round-trip); quote dropping is shown on SWOOLE_PORT, which still has it
    #[Test]
    public function quotes_a_hand_edit_added_are_dropped_and_other_keys_ignored(): void
    {
        file_put_contents($this->tmp . '/apps/app-123456.env', "APP_ID=app-123456\nSWOOLE_PORT=\"9555\"\nPROJECT_ROOT='/home/dev/my app'\nPATH=/nowhere\n");

        self::assertSame(['9555', '/home/dev/my app', '/usr/bin:/bin'], $this->shell(
            ['registry_entry_load'],
            'registry_entry_load ' . escapeshellarg($this->tmp . '/apps/app-123456.env') . '; printf "%s\n" "$SWOOLE_PORT" "$PROJECT_ROOT" "$PATH"',
        ));
    }

    /** As sourcing did: a key the entry does not have is left as the reader set it. */
    #[Test]
    public function a_key_the_entry_lacks_is_left_as_it_was(): void
    {
        file_put_contents($this->tmp . '/domains/b.test.env', "DOMAIN=b.test\n");

        self::assertSame(['b.test', 'kept'], $this->shell(
            ['registry_entry_load'],
            'COMPOSE_PROJECT_NAME=kept; registry_entry_load ' . escapeshellarg($this->tmp . '/domains/b.test.env') . '; printf "%s\n" "$DOMAIN" "$COMPOSE_PROJECT_NAME"',
        ));
    }

    #[Test]
    public function an_entry_that_is_gone_sets_nothing_and_says_so(): void
    {
        self::assertSame(['1', 'kept'], $this->shell(
            ['registry_entry_load'],
            'APP_ID=kept; registry_entry_load ' . escapeshellarg($this->tmp . '/apps/none.env') . '; printf "%s\n" "$?" "$APP_ID"',
        ));
    }

    /** What a hand edit or another editor leaves is read as sourcing read it (Fable's review). */
    #[Test]
    public function a_hand_edited_entry_is_read_as_sourcing_read_it(): void
    {
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\r\n  MODE=shared\nexport UPSTREAM_PORT=9555\n\tUPSTREAM_HOST=host.docker.internal");

        self::assertSame(['shop.test', 'shared', '9555', 'host.docker.internal'], $this->shell(
            ['registry_entry_load'],
            'registry_entry_load ' . escapeshellarg($this->tmp . '/domains/shop.test.env') . '; printf "%s\n" "$DOMAIN" "$MODE" "$UPSTREAM_PORT" "$UPSTREAM_HOST"',
        ));
    }

    #[Test]
    public function an_entry_it_cannot_read_sets_nothing_and_stops_nothing(): void
    {
        file_put_contents($this->tmp . '/apps/app-123456.env', "APP_ID=app-123456\n");
        chmod($this->tmp . '/apps/app-123456.env', 0o000);
        // Root reads a file whatever its mode, so there the entry is read. Both
        // runs go on, which is what the guard is for: dash and bash stopped on
        // a redirect they could not open.
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;

        self::assertSame($root ? ['0', 'app-123456', 'went on'] : ['1', 'kept', 'went on'], $this->shell(
            ['registry_entry_load'],
            'APP_ID=kept; registry_entry_load ' . escapeshellarg($this->tmp . '/apps/app-123456.env') . '; printf "%s\n" "$?" "$APP_ID" "went on"',
        ));
    }

    /** The one way left to put keys of its own into an entry is closed where entries are written (Fable's review). */
    #[Test]
    public function a_directory_with_a_line_break_in_its_name_is_not_recorded(): void
    {
        $root = "/home/dev/app\nSWOOLE_PORT=80";

        $out = $this->shell(
            ['registry_entry_load', 'registry_value_is_one_line', 'router_app_entry_path', 'router_app_write_entry'],
            'router_ensure_app_dirs() { mkdir -p "$ROUTER_APP_REGISTRY_DIR"; }; error() { printf "ERROR %s\n" "$*"; }' . "\n"
                . 'router_app_write_entry app-123456 9555 ' . escapeshellarg($root) . '; printf "%s\n" "$?"',
        );

        self::assertSame(["ERROR The project's directory has a line break in its name, which the local app registry cannot record: rename the directory.", '1'], $out);
        self::assertSame([], glob($this->tmp . '/apps/*.env'));
    }

    #[Test]
    public function the_router_renders_only_what_the_writers_write(): void
    {
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555\nUPSTREAM_CONTAINER=shop-app-1;evil\nUPSTREAM_NETWORK=shop_default\nUPSTREAM_CONTAINER_PORT=9555\n");
        file_put_contents($this->tmp . '/domains/a.test.env', "DOMAIN=a.test; } server { listen 80\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555\n");
        file_put_contents($this->tmp . '/domains/b.test.env', "DOMAIN=b.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555; return 302 http://elsewhere\n");
        // An upstream http://:9555 made nginx refuse the whole configuration (Fable's review).
        file_put_contents($this->tmp . '/domains/c.test.env', "DOMAIN=c.test\nUPSTREAM_PORT=9555\n");

        // Both write a heredoc with a closing brace of its own: taken whole, up to the function after them.
        $renderers = $this->region('router_generate_proxy_config() {', 'router_generate_compose() {');
        $out = $this->shell(
            ['registry_entry_load', 'router_validate_domain', 'router_port_normalize', 'router_route_admit'],
            $renderers . "\n"
                . 'router_ensure_dirs() { :; }; router_proxy_networks() { printf "shop_default\n"; }; warn() { printf "WARN %s\n" "$*"; }' . "\n"
                . 'ROUTER_PROXY_MAIN=' . escapeshellarg($this->tmp . '/default.conf') . '; ROUTER_PROXY_DOMAINS=' . escapeshellarg($this->tmp . '/domains.conf') . "\n"
                . 'ROUTER_DNSMASQ_CONF=' . escapeshellarg($this->tmp . '/dnsmasq.conf') . '; ROUTER_DNS_DOMAINS=' . escapeshellarg($this->tmp . '/dns-domains.conf') . "\n"
                . 'router_generate_proxy_config; router_generate_dns_config',
        );

        self::assertSame([
            'WARN Left out of the local router: a.test.env does not name a .test domain.',
            'WARN Left out of the local router: b.test.env holds an upstream port that is not one.',
            'WARN Left out of the local router: c.test.env names an upstream host other than host.docker.internal.',
        ], $out);
        $proxy = (string) file_get_contents($this->tmp . '/domains.conf');
        self::assertSame(1, substr_count($proxy, 'reverse_proxy '), $proxy);
        self::assertStringContainsString('http://shop.test {', $proxy);
        self::assertStringContainsString('reverse_proxy host.docker.internal:9555 {', $proxy, 'a container name that is not one falls back to the host port');
        self::assertStringNotContainsString('evil', $proxy);
        // DNS publishes no entry at all, so no hostile one: one wildcard (tk-router-wildcard-test-dns).
        self::assertSame("address=/test/127.0.0.1\n", file_get_contents($this->tmp . '/dns-domains.conf'));
    }

    /**
     * Fable's review: the domain check ran for every entry and set the callers'
     * _domain to the last entry's, so local-domain:remove aaa.test took
     * zzz.test's line out of /etc/hosts.
     */
    #[Test]
    public function rendering_the_router_leaves_the_callers_domain_as_it_was(): void
    {
        file_put_contents($this->tmp . '/domains/zzz.test.env', "DOMAIN=zzz.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555\n");

        self::assertSame(['aaa.test'], $this->shell(
            ['registry_entry_load', 'router_validate_domain', 'router_port_normalize', 'router_route_admit'],
            $this->region('router_generate_proxy_config() {', 'router_generate_compose() {') . "\n"
                . 'router_ensure_dirs() { :; }; router_proxy_networks() { :; }; warn() { :; }' . "\n"
                . 'ROUTER_PROXY_MAIN=default.conf; ROUTER_PROXY_DOMAINS=domains.conf; ROUTER_DNSMASQ_CONF=dnsmasq.conf; ROUTER_DNS_DOMAINS=dns.conf' . "\n"
                . '_domain=aaa.test; router_generate_proxy_config && router_generate_dns_config && printf "%s\n" "$_domain"',
        ));
        // Both read the entry: a renderer that returned before it could not clobber anything (review, ultimate#165).
        self::assertStringContainsString('http://zzz.test {', (string) file_get_contents($this->tmp . '/domains.conf'));
        self::assertSame("address=/test/127.0.0.1\n", (string) file_get_contents($this->tmp . '/dns.conf'), 'DNS reads no entry: one wildcard');
    }

    #[Test]
    public function the_router_reads_a_projects_entries_under_a_home_with_a_space(): void
    {
        mkdir($this->tmp . '/John Smith/domains', 0o777, true);
        file_put_contents($this->tmp . '/John Smith/domains/shop.test.env', "DOMAIN=shop.test\nPROJECT_ROOT=/home/dev/shop\nUPSTREAM_NETWORK=shop_default\n");

        $this->detach($this->tmp . '/John Smith/domains');

        self::assertSame("shop_default\n", @file_get_contents($this->tmp . '/disconnected'), 'the network named in the entry is let go');
    }

    /** Review, update#113: detach matched the raw line, so an entry with CRLF ends kept its network attached. */
    #[Test]
    public function detach_reads_an_entry_with_crlf_line_ends_as_the_router_does(): void
    {
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\r\nPROJECT_ROOT=/home/dev/shop\r\nUPSTREAM_NETWORK=shop_default\r\n");

        $this->detach($this->tmp . '/domains');

        self::assertSame("shop_default\n", @file_get_contents($this->tmp . '/disconnected'));
    }

    /**
     * Review, update#113: a port nginx could not take, in a proxy_pass, made it
     * refuse the whole configuration. On a container route it hid a good
     * host route.
     */
    #[Test]
    public function a_port_the_proxy_cannot_take_leaves_the_route_out_or_falls_back_to_the_host(): void
    {
        file_put_contents($this->tmp . '/domains/a.test.env', "DOMAIN=a.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=65536\n");
        file_put_contents($this->tmp . '/domains/b.test.env', "DOMAIN=b.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=0\n");
        // An .env may carry a leading zero into an entry: 08080 is read as 8080 (review, installer#111).
        file_put_contents($this->tmp . '/domains/d.test.env', "DOMAIN=d.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=08080\n");
        file_put_contents($this->tmp . '/domains/c.test.env', "DOMAIN=c.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=8080\nUPSTREAM_CONTAINER=c-app-1\nUPSTREAM_NETWORK=c_default\nUPSTREAM_CONTAINER_PORT=65536\n");

        $out = $this->shell(
            ['registry_entry_load', 'router_validate_domain', 'router_port_normalize', 'router_route_admit'],
            $this->region('router_generate_proxy_config() {', 'router_generate_compose() {') . "\n"
                . 'router_ensure_dirs() { :; }; router_proxy_networks() { printf "c_default\n"; }; warn() { printf "WARN %s\n" "$*"; }' . "\n"
                . 'ROUTER_PROXY_MAIN=default.conf; ROUTER_PROXY_DOMAINS=domains.conf' . "\n"
                . 'router_generate_proxy_config',
        );

        self::assertSame([
            'WARN Left out of the local router: a.test.env holds an upstream port that is not one.',
            'WARN Left out of the local router: b.test.env holds an upstream port that is not one.',
        ], $out);
        $proxy = (string) file_get_contents($this->tmp . '/domains.conf');
        self::assertSame(2, substr_count($proxy, 'reverse_proxy '), $proxy);
        self::assertSame(2, substr_count($proxy, 'reverse_proxy host.docker.internal:8080 {'), 'the container port that is not one falls back to the host route, and 08080 is 8080');
        self::assertStringNotContainsString('65536', $proxy);
        self::assertStringNotContainsString('08080', $proxy);
    }

    /**
     * Fable review, tk-router-caddy-instead-of-nginx: Caddy refuses a whole
     * config that defines one site twice (nginx took the first), so a copied
     * entry file took every domain down. The second is left out, said.
     */
    #[Test]
    public function a_domain_two_entries_name_is_routed_once(): void
    {
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555\n");
        file_put_contents($this->tmp . '/domains/shop.test.copy.env', "DOMAIN=shop.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9556\n");
        file_put_contents($this->tmp . '/domains/blog.test.env', "DOMAIN=blog.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9600\n");

        $out = $this->shell(
            ['registry_entry_load', 'router_validate_domain', 'router_port_normalize', 'router_route_admit'],
            $this->region('router_generate_proxy_config() {', 'router_generate_compose() {') . "\n"
                . 'router_ensure_dirs() { :; }; router_proxy_networks() { :; }; warn() { printf "WARN %s\n" "$*"; }' . "\n"
                . 'ROUTER_PROXY_MAIN=default.conf; ROUTER_PROXY_DOMAINS=domains.conf' . "\n"
                . 'router_generate_proxy_config; echo "status=$?"',
        );

        self::assertSame(['WARN Left out of the local router: shop.test.env names shop.test, which another entry already routes.', 'status=0'], $out);
        $proxy = (string) file_get_contents($this->tmp . '/domains.conf');
        self::assertSame(1, substr_count($proxy, 'http://shop.test {'), $proxy);
        self::assertStringContainsString("http://shop.test {\n\treverse_proxy host.docker.internal:9556 {", $proxy, 'the first in the order the router reads them');
        self::assertStringContainsString('http://blog.test {', $proxy, 'the others still routed');
    }

    /**
     * CodeRabbit, installer#152: Caddy decodes a punycode label, and one that
     * does not decode (xn--0) made it refuse the whole config. Measured on
     * caddy:2.10.2-alpine: only such labels; ab--c, -a, a..b it takes.
     */
    #[Test]
    public function a_punycode_label_is_not_admitted(): void
    {
        file_put_contents($this->tmp . '/domains/xn--0.test.env', "DOMAIN=xn--0.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9555\n");
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\nUPSTREAM_HOST=host.docker.internal\nUPSTREAM_PORT=9556\n");

        $out = $this->shell(
            ['registry_entry_load', 'router_validate_domain', 'router_port_normalize', 'router_route_admit'],
            $this->region('router_generate_proxy_config() {', 'router_generate_compose() {') . "\n"
                . 'router_ensure_dirs() { :; }; router_proxy_networks() { :; }; warn() { printf "WARN %s\n" "$*"; }' . "\n"
                . 'ROUTER_PROXY_MAIN=default.conf; ROUTER_PROXY_DOMAINS=domains.conf' . "\n"
                . 'router_generate_proxy_config; echo "status=$?"' . "\n"
                . 'for d in xn--0.test XN--0.test a.xn--0.test xn--80ak6aa92e.test ab--c.test a-b.test; do router_validate_domain "$d" && echo "takes $d" || echo "refuses $d"; done',
        );

        self::assertSame([
            'WARN Left out of the local router: xn--0.test.env does not name a .test domain.',
            'status=0',
            'refuses xn--0.test', 'refuses XN--0.test', 'refuses a.xn--0.test', 'refuses xn--80ak6aa92e.test',
            'takes ab--c.test', 'takes a-b.test',
        ], $out);
        $proxy = (string) file_get_contents($this->tmp . '/domains.conf');
        self::assertStringContainsString('http://shop.test {', $proxy);
        self::assertStringNotContainsString('xn--', $proxy);
    }

    /** Review, update#113: the loader takes a carriage return at a line's end for a CRLF ending, so such a root would not match itself. */
    #[Test]
    public function a_root_ending_in_a_carriage_return_is_not_recorded(): void
    {
        $out = $this->shell(
            ['registry_entry_load', 'registry_value_is_one_line', 'router_app_entry_path', 'router_app_write_entry'],
            'router_ensure_app_dirs() { mkdir -p "$ROUTER_APP_REGISTRY_DIR"; }; error() { printf "ERROR %s\n" "$*"; }' . "\n"
                . 'router_app_write_entry app-123456 9555 ' . escapeshellarg("/home/dev/app\r") . '; printf "%s\n" "$?"',
        );

        self::assertSame(["ERROR The project's directory has a line break in its name, which the local app registry cannot record: rename the directory.", '1'], $out);
        self::assertSame([], glob($this->tmp . '/apps/*.env'));
    }

    /** Review, installer#111: sourcing dropped a comment after a one-word value; a path keeps what may be its own. */
    #[Test]
    public function a_comment_after_a_one_word_value_goes_as_sourcing_dropped_it(): void
    {
        file_put_contents($this->tmp . '/domains/demo.test.env', "DOMAIN=demo.test # local demo\nUPSTREAM_PORT=9555\t# moved\nPROJECT_ROOT=/home/dev/project #1\n");

        self::assertSame(['demo.test', '9555', '/home/dev/project #1'], $this->shell(
            ['registry_entry_load'],
            'registry_entry_load ' . escapeshellarg($this->tmp . '/domains/demo.test.env') . '; printf "%s\n" "$DOMAIN" "$UPSTREAM_PORT" "$PROJECT_ROOT"',
        ));
    }

    /**
     * Review, installer#111: every entry sets COMPOSE_PROJECT_NAME to its own
     * project's. nginx's renderer put the caller's back, dnsmasq's did not, and
     * router_compose after a render ran in the last entry's project.
     */
    #[Test]
    public function rendering_the_router_leaves_the_compose_project_as_it_was(): void
    {
        file_put_contents($this->tmp . '/domains/demo.test.env', "DOMAIN=demo.test\r\nCOMPOSE_PROJECT_NAME=demo\r\nUPSTREAM_HOST=host.docker.internal\r\nUPSTREAM_PORT=9555\r\n");
        $render = $this->region('router_generate_proxy_config() {', 'router_generate_compose() {') . "\n"
            . 'router_ensure_dirs() { :; }; router_proxy_networks() { :; }; warn() { :; }' . "\n"
            . 'ROUTER_PROXY_MAIN=default.conf; ROUTER_PROXY_DOMAINS=domains.conf; ROUTER_DNSMASQ_CONF=dnsmasq.conf; ROUTER_DNS_DOMAINS=dns.conf' . "\n";
        $functions = ['registry_entry_load', 'router_validate_domain', 'router_port_normalize', 'router_route_admit'];

        // Read from a child shell, as docker compose reads it: a renderer that put the value back without export would fail this (review, ultimate#165).
        self::assertSame(['router'], $this->shell($functions, $render . 'export COMPOSE_PROJECT_NAME=router; router_generate_proxy_config && router_generate_dns_config && sh -c \'printf "%s\\n" "${COMPOSE_PROJECT_NAME-unset}"\''));
        // That run read the entry: a renderer that returned early could not have changed anything (review, ultimate#166).
        self::assertStringContainsString('http://demo.test {', (string) file_get_contents($this->tmp . '/domains.conf'));
        self::assertSame("address=/test/127.0.0.1\n", file_get_contents($this->tmp . '/dns.conf'));
        unlink($this->tmp . '/domains.conf');
        unlink($this->tmp . '/dns.conf');
        self::assertSame(['unset'], $this->shell($functions, $render . 'unset COMPOSE_PROJECT_NAME; router_generate_proxy_config && router_generate_dns_config && printf "%s\n" "${COMPOSE_PROJECT_NAME-unset}"'));
        self::assertSame("address=/test/127.0.0.1\n", file_get_contents($this->tmp . '/dns.conf'), 'one wildcard');
    }

    /**
     * Review, update#113: a hand-edited network name with a blank was split
     * into disconnects of networks the entry never named. Review, ultimate#165:
     * a charset guard dropped names Docker accepts. Each name goes whole.
     */
    // verify:accept-test-change detach no longer refuses names outside a charset (ultimate#165): each goes whole to docker, never split, which is what this checks
    #[Test]
    public function detach_lets_go_of_each_name_whole_and_never_splits_one(): void
    {
        file_put_contents($this->tmp . '/domains/shop.test.env', "DOMAIN=shop.test\nPROJECT_ROOT=/home/dev/shop\nUPSTREAM_NETWORK=\"router_default other_default\"\n");
        file_put_contents($this->tmp . '/domains/blog.test.env', "DOMAIN=blog.test\nPROJECT_ROOT=/home/dev/shop\nUPSTREAM_NETWORK=shop_default\n");

        $this->detach($this->tmp . '/domains');

        // A quoted name is the text between its quotes (ultimate#166, round 2): the hand edit goes whole.
        self::assertSame("router_default other_default\nshop_default\n", @file_get_contents($this->tmp . '/disconnected'), 'one disconnect a name, the hand-edited one whole: router_default alone is never let go');
    }

    /** Runs router_detach_project on one registry, the docker calls it makes written down in "disconnected". */
    private function detach(string $registry): void
    {
        $this->shell(
            ['registry_entry_load', 'router_detach_project'],
            'ROUTER_REGISTRY_DIR=' . escapeshellarg($registry) . '; PROJECT_ROOT=/home/dev/shop' . "\n"
                // The disconnect's own output goes to /dev/null: the stub writes it down instead.
                . 'docker() { case "$1 $2" in "network disconnect") printf "%s\n" "$4" >> disconnected ;; "inspect semitexa-router-proxy") return 0 ;; esac; return 1; }' . "\n"
                . 'compose_bin() { echo false; }; compose_args() { :; }; router_proxy_networks() { :; }' . "\n"
                . 'router_detach_project',
        );
    }

    #[Test]
    public function no_reader_sources_an_entry_any_more(): void
    {
        $script = $this->script();

        self::assertSame(0, self::sourcings($script), 'an entry is read with registry_entry_load, never sourced');
        // The gate sees a sourcing wherever a command starts, not only at a line's start (review, ultimate#165).
        self::assertSame(4, self::sourcings(". \"\$_entry\"\nload \"\$x\"; . \"\$_entry\"\nif true; then source \$f; fi\n[ -f \"\$e\" ] && . \"\$e\"\n"), 'the gate catches each sourcing');
        self::assertSame(4, self::sourcings("if . \"\$_entry\"; then :; fi\nwhile source \$f; do :; done\n( . \"\$e\" )\n! . \"\$e\"\n"), 'and a sourcing in a condition, a subshell or after !');
        self::assertGreaterThanOrEqual(17, substr_count($script, 'registry_entry_load "'), 'every reader that sourced an entry reads it with the loader');
    }

    /**
     * @param list<string> $functions the bin/semitexa functions the snippet needs
     * @return list<string> the lines it printed
     */
    private function shell(array $functions, string $snippet): array
    {
        $sh = 'ROUTER_APP_REGISTRY_DIR=' . escapeshellarg($this->tmp . '/apps') . "\n"
            . 'ROUTER_REGISTRY_DIR=' . escapeshellarg($this->tmp . '/domains') . "\n"
            . implode("\n", array_map($this->function(...), $functions)) . "\n" . $snippet;
        $raw = (string) shell_exec(sprintf('cd %s && env -i PATH=/usr/bin:/bin sh -c %s 2>&1', escapeshellarg($this->tmp), escapeshellarg($sh)));

        // Only the last newline goes: an empty value is a line of its own.
        return explode("\n", str_ends_with($raw, "\n") ? substr($raw, 0, -1) : $raw);
    }

    private function appEntry(string $id, string $root, string $name, string $port): void
    {
        file_put_contents($this->tmp . '/apps/' . $id . '.env', "APP_ID={$id}\nPROJECT_ROOT={$root}\nPROJECT_NAME={$name}\nSWOOLE_PORT={$port}\n");
    }

    private function function(string $name): string
    {
        self::assertSame(1, preg_match('/^' . $name . '\(\) \{\n.*?^\}$/ms', $this->script(), $match), $name . ' must still exist in bin/semitexa');

        return $match[0] ?? '';
    }

    /** The script from one line up to, not including, another. */
    private function region(string $from, string $to): string
    {
        $script = $this->script();
        $start = strpos($script, "\n" . $from);
        $end = strpos($script, "\n" . $to);
        self::assertIsInt($start, $from . ' must still be in bin/semitexa');
        self::assertIsInt($end, $to . ' must still be in bin/semitexa');
        self::assertGreaterThan($start, $end);

        return substr($script, $start + 1, $end - $start);
    }

    /** How many times $script sources a file named by a variable, at any place a command starts. */
    private static function sourcings(string $script): int
    {
        // A command position: a line start, after ; & | ( { or !, or after a
        // keyword that starts a command (if/elif/while/until take a command
        // as their condition: CodeRabbit on installer#134).
        $count = preg_match_all('/(?:^|[;&|({!]|\b(?:then|do|else|if|elif|while|until))\s*(?:\.|source)\s+["$]/m', $script);
        self::assertIsInt($count, 'the pattern compiles');

        return $count;
    }

    private function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold' . '/bin/semitexa');
    }
}
