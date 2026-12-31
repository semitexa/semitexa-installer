<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A project on the internet had a web server in front of it that lived in no
 * repository: semitexa.com's host nginx held TLS, the redirects and, from
 * 2026-12-03, Cloudflare's real-IP rule, all set by hand on the server (and two
 * of Cloudflare's 22 ranges were missing). The scaffold now ships the edge as
 * code: docker-compose.edge.yml runs Caddy, loaded by bin/semitexa when .env
 * names EDGE_DOMAINS. The app believes X-Forwarded-For from the edge alone, and
 * the edge says who the client is. The Caddy configuration itself was proved
 * against the pinned image on 2026-12-03 (installer PR): a forged
 * CF-Connecting-IP and X-Forwarded-For from an untrusted peer were ignored, and
 * dev tools answered 404 while /__semitexa* passed.
 */
final class EdgeScaffoldTest extends TestCase
{
    private string $root;

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3) . '/scaffold';
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '') {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    #[Test]
    public function bin_semitexa_loads_the_edge_only_where_edge_domains_is_set(): void
    {
        $this->project(['docker-compose.edge.yml']);

        self::assertSame('-f docker-compose.yml -f docker-compose.edge.yml', $this->shell('compose_args', ['EDGE_DOMAINS' => 'example.com www.example.com']));
        self::assertSame('', $this->shell('compose_args', []), 'a dev machine starts as before');
        self::assertSame('', $this->shell('compose_args', ['EDGE_DOMAINS' => '']));
        self::assertSame('-f docker-compose.yml -f docker-compose.edge.yml', $this->shell('compose_all_args', []), 'stop and cleanup take the edge down whatever .env says now');

        // Before the operator's override, so it can change the edge too (review, installer#144).
        touch($this->tmp . '/docker-compose.override.yml');
        self::assertSame('-f docker-compose.yml -f docker-compose.edge.yml -f docker-compose.override.yml', $this->shell('compose_args', ['EDGE_DOMAINS' => 'example.com']));
    }

    #[Test]
    public function a_start_without_edge_domains_takes_a_leftover_edge_down(): void
    {
        $script = (string) file_get_contents($this->root . '/bin/semitexa');
        self::assertSame(1, preg_match('/^run_compose\(\) \{\n.*?^\}$/ms', $script, $m));

        // `up` without the overlay no longer knows the edge, so one left from
        // a start with EDGE_DOMAINS kept 80 and 443 open (review, installer#144).
        // Only the edge: --remove-orphans would take the project's other orphans.
        self::assertDoesNotMatchRegularExpression('/^\s*\$_compose .*--remove-orphans/m', ($m[0] ?? ''));
        $this->project(['docker-compose.edge.yml']);

        $calls = $this->runCompose(($m[0] ?? ''), ['EDGE_DOMAINS' => ''], removalFails: false);
        self::assertSame(0, $calls['status'], $calls['log']);
        self::assertSame("-f docker-compose.yml -f docker-compose.edge.yml rm --stop --force edge\nup -d", $calls['log']);

        // A removal that fails stops the start: the old edge would keep serving.
        $calls = $this->runCompose(($m[0] ?? ''), ['EDGE_DOMAINS' => ''], removalFails: true);
        self::assertSame(1, $calls['status']);
        self::assertSame('-f docker-compose.yml -f docker-compose.edge.yml rm --stop --force edge', $calls['log'], 'no up after the failure');
        self::assertStringContainsString('could not be removed', $calls['stderr']);

        $calls = $this->runCompose(($m[0] ?? ''), ['EDGE_DOMAINS' => 'example.com'], removalFails: false);
        self::assertSame('-f docker-compose.yml -f docker-compose.edge.yml up -d', $calls['log'], 'with EDGE_DOMAINS the edge is wanted');
    }

    /**
     * run_compose from bin/semitexa with compose replaced by a recorder.
     *
     * @param array<string, string> $env
     * @return array{status: int, log: string, stderr: string}
     */
    private function runCompose(string $runCompose, array $env, bool $removalFails): array
    {
        $log = $this->tmp . '/compose.log';
        @unlink($log);
        $fake = $this->tmp . '/fake-compose';
        file_put_contents($fake, "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg($log) . "\ncase \"\$*\" in *' rm '*) " . ($removalFails ? "echo 'invalid port' >&2; exit 15" : 'exit 0') . " ;; esac\nexit 0\n");
        chmod($fake, 0755);
        $script = (string) file_get_contents($this->root . '/bin/semitexa');
        $functions = '';
        foreach (['compose_args', 'site_has_its_own_image', 'site_image_is_its_own', 'compose_all_args'] as $function) {
            preg_match('/^' . $function . '\(\) \{\n.*?^\}$/ms', $script, $f);
            $functions .= ($f[0] ?? '') . "\n";
        }
        $values = '';
        foreach ($env as $key => $value) {
            $values .= "    {$key}) printf '%s' " . escapeshellarg($value) . " ;;\n";
        }
        $sh = "env_val() {\n  case \$1 in\n{$values}    *) printf '%s' \"\${2:-}\" ;;\n  esac\n}\n"
            . 'compose_bin() { printf %s ' . escapeshellarg($fake) . "; }\nenv_export_compose_context() { :; }\ncompose_write_worker_env() { :; }\n"
            . $functions . $runCompose . "\nrun_compose up -d";
        $proc = proc_open(['env', '-i', 'PATH=/usr/bin:/bin', 'PROJECT_ROOT=' . $this->tmp, 'sh', '-c', $sh], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $status = proc_close($proc);

        return ['status' => $status, 'log' => is_file($log) ? trim((string) file_get_contents($log)) : '', 'stderr' => $stderr];
    }

    #[Test]
    public function the_app_believes_the_edges_address_alone_and_no_other_container_can_take_it(): void
    {
        $edge = (string) file_get_contents($this->root . '/docker-compose.edge.yml');

        self::assertSame(1, preg_match('/ipv4_address: \$\{EDGE_ADDRESS:-([0-9.]+)\}/', $edge, $address));
        // EDGE_TRUSTED_PROXIES widens it for a staged start, while the old proxy still serves (Fable on installer#144).
        self::assertSame(1, preg_match('/TRUSTED_PROXIES: \$\{EDGE_TRUSTED_PROXIES:-\$\{EDGE_ADDRESS:-([0-9.]+)\}\}/', $edge, $trusted), 'the overlay sets the app\'s TRUSTED_PROXIES itself');
        self::assertSame($address[1], $trusted[1]);
        self::assertSame(1, preg_match('/subnet: \$\{EDGE_SUBNET:-([0-9.]+\/\d+)\}/', $edge, $subnet));
        self::assertSame(1, preg_match('/ip_range: \$\{EDGE_DYNAMIC_RANGE:-([0-9.]+\/\d+)\}/', $edge, $range));

        self::assertTrue(self::inCidr($address[1], $subnet[1]), 'the edge\'s address is in its network');
        self::assertTrue(self::inCidr(explode('/', $range[1])[0], $subnet[1]), 'the dynamic range is part of the network');
        // An app that joined first got the edge's fixed address, and the edge
        // could not start: "Address already in use" (seen 2026-12-03).
        self::assertFalse(self::inCidr($address[1], $range[1]), 'Docker never hands the edge\'s address to another container');
        // Docker's own pools: a network it made by itself could take the subnet.
        foreach (['172.16.0.0/12', '192.168.0.0/16'] as $pool) {
            self::assertFalse(self::inCidr(explode('/', $subnet[1])[0], $pool), "the default subnet is outside Docker's pool {$pool}");
        }
    }

    #[Test]
    public function the_edge_says_who_the_client_is_and_reads_no_header_a_client_writes(): void
    {
        $caddyfile = (string) file_get_contents($this->root . '/docker/edge/Caddyfile');
        $cloudflare = (string) file_get_contents($this->root . '/docker/edge/trust/cloudflare.caddy');

        // Caddy appends its own peer otherwise: behind Cloudflare, Cloudflare.
        self::assertMatchesRegularExpression('/^\s*header_up X-Forwarded-For \{client_ip\}$/m', $caddyfile);
        self::assertMatchesRegularExpression('/^\s*header_up X-Forwarded-Host \{host\}$/m', $caddyfile, 'the host the request came to, not one a trusted peer passed on');
        // The app believes these from its trusted proxy, the edge: from the
        // internet a client would choose its tenant (Fable on installer#144).
        self::assertMatchesRegularExpression('/^\s*request_header -\{\$TENANCY_HEADER_NAME:X-Tenant-ID\}$/m', $caddyfile);
        self::assertMatchesRegularExpression('/^\s*request_header -X-Environment$/m', $caddyfile);
        self::assertSame(1, preg_match('/^client_ip_headers (.+)$/m', $cloudflare, $headers));
        self::assertSame('CF-Connecting-IP', trim($headers[1]), 'X-Forwarded-For is read leftmost, which the client writes');
        self::assertSame(1, preg_match('/^trusted_proxies static (.+)$/m', $cloudflare, $ranges));
        $ranges = preg_split('/\s+/', trim($ranges[1])) ?: [];
        sort($ranges);
        // The whole list, as Cloudflare published it on 2026-12-03 (15 IPv4,
        // 7 IPv6): a count and two members would pass with 0.0.0.0/0 among them
        // (review, installer#144). Prod's hand-written list missed 131.0.72.0/22
        // and 2c0f:f248::/32.
        $published = [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
            '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
            '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
            '2a06:98c0::/29', '2c0f:f248::/32',
        ];
        sort($published);
        self::assertSame($published, $ranges);
    }

    #[Test]
    public function cloudflares_header_is_believed_only_from_the_projects_own_zone(): void
    {
        $caddyfile = (string) file_get_contents($this->root . '/docker/edge/Caddyfile');
        $site = (string) file_get_contents($this->root . '/docker/edge/trust/cloudflare-aop.site.caddy');
        $none = (string) file_get_contents($this->root . '/docker/edge/trust/none.site.caddy');
        $plain = (string) file_get_contents($this->root . '/docker/edge/trust/cloudflare.site.caddy');
        $aopServers = (string) file_get_contents($this->root . '/docker/edge/trust/cloudflare-aop.caddy');
        $on = (string) file_get_contents($this->root . '/docker/edge/shadow/on.caddy');

        // Cloudflare's ranges are every Cloudflare account's: a Worker in
        // anyone's account fetched the origin with our Host and wrote its own
        // CF-Connecting-IP, and the edge believed it
        // (tk-edge-cloudflare-trust-any-account-worker). The proof of our zone
        // is a client certificate signed by the project's own CA; measured on
        // caddy 2.10.2: without it "certificate required", with another CA's
        // "unknown ca", with it the request reached the app.
        $snippet = static function (string $file, string $name): string {
            self::assertSame(1, preg_match('/^\(' . $name . '\) \{\n(.*?)^\}$/ms', $file, $m), "snippet {$name}");

            return $m[1];
        };
        self::assertSame(
            "\tclient_auth {\n\t\tmode require_and_verify\n\t\ttrust_pool file /etc/caddy/origin-pull/ca.pem\n\t}\n",
            $snippet($site, 'semitexa_trust_tls'),
            'refused in the handshake; a mode that only asks, or a pool of system CAs, lets anyone in',
        );
        // What the handshake cannot cover: a site whose own tls block left the
        // snippet out, and plain HTTP on port 80 (both measured: no answer).
        self::assertSame(
            "\t@not_our_zone vars {tls_client_fingerprint} \"\"\n\tabort @not_our_zone\n",
            $snippet($site, 'semitexa_trust_guard'),
        );
        // EDGE_TRUST=none and the plain cloudflare mode: the same names, with
        // nothing in them. cloudflare stays as it was so that an update never
        // stops a running edge that has no ca.pem; cloudflare-aop is the opt-in.
        foreach (['none' => $none, 'cloudflare' => $plain] as $mode => $file) {
            // verify:accept-test-change empty is the claim: these modes ask for no certificate; the cloudflare-aop snippets above are asserted non-empty
            self::assertSame('', $snippet($file, 'semitexa_trust_tls'), $mode);
            self::assertSame('', $snippet($file, 'semitexa_trust_guard'), $mode);
            self::assertDoesNotMatchRegularExpression('/client_auth|abort|trusted_proxies/', (string) preg_replace('/^#.*$/m', '', $file), $mode);
        }
        // cloudflare-aop believes the header from the same ranges as cloudflare.
        self::assertSame("import cloudflare.caddy\n", (string) preg_replace('/^#.*\n/m', '', $aopServers));

        // Both parts of a mode come from the one variable: the header is never
        // believed without the certificate.
        self::assertMatchesRegularExpression('/^\t\timport trust\/\{\$EDGE_TRUST:none\}\.caddy$/m', $caddyfile);
        self::assertMatchesRegularExpression('/^import trust\/\{\$EDGE_TRUST:none\}\.site\.caddy$/m', $caddyfile);
        // Every site the scaffold writes asks for the certificate: EDGE_DOMAINS
        // and a project's sites through semitexa_tls, the catch-all in its own
        // tls block (it is the policy for a client that names no host).
        self::assertSame(1, preg_match('/^\(semitexa_tls\) \{\n(.*?)\n\}$/ms', $caddyfile, $tls));
        self::assertSame("\ttls {\n\t\tprotocols tls1.2 tls1.3\n\t\timport semitexa_trust_tls\n\t}", $tls[1]);
        self::assertMatchesRegularExpression('#^\ttls /etc/caddy/origin/cert\.pem /etc/caddy/origin/key\.pem \{\n(?:\t\t\#.*\n)*\t\timport semitexa_trust_tls\n\t\}$#m', $on);
        // And every site that reaches the app passes the guard, EDGE_DOMAINS,
        // semitexa_app and the catch-all alike.
        self::assertSame(1, preg_match('/^\(semitexa_guard\) \{\n(.*?)\n\}$/ms', $caddyfile, $guard));
        self::assertMatchesRegularExpression('/^\timport semitexa_trust_guard$/m', $guard[1]);
        self::assertStringContainsString('import semitexa_trust_tls', (string) file_get_contents($this->root . '/docker/edge/sites/README.caddy'), 'a site with its own protocols is told to import it');

        // The CA is the project's file; keys stay out of git, and the directory
        // exists in every project, so the read-only mount never makes it as root.
        $ignore = (string) file_get_contents($this->root . '/docker/edge/origin-pull/.gitignore');
        self::assertMatchesRegularExpression('/^\*$/m', $ignore);
        self::assertMatchesRegularExpression('/^!\.gitignore$/m', $ignore);
        self::assertStringContainsString('extendedKeyUsage=clientAuth', $ignore, 'Go refuses a client certificate made for another use');
        // The CA reaches Caddy through the edge service's mount of docker/edge,
        // read-only, at the path trust_pool reads (installer#154 review).
        self::assertSame(1, preg_match('/\n  edge:\n((?:    .*\n|\n)*)/', (string) file_get_contents($this->root . '/docker-compose.edge.yml'), $service));
        self::assertMatchesRegularExpression('#^\s+- \./docker/edge:/etc/caddy:ro$#m', $service[1] ?? '');
    }

    #[Test]
    public function dev_tools_stay_off_the_internet_and_the_public_doors_stay_open(): void
    {
        $caddyfile = (string) file_get_contents($this->root . '/docker/edge/Caddyfile');

        self::assertSame(1, preg_match('/@devtools \{\n(.*?)\n\s*\}/s', $caddyfile, $block));
        self::assertMatchesRegularExpression('#^\s*path /__\* /metrics /metrics/\*$#m', $block[1]);
        // KISS, HUG, the locale switch and the error pages are public and all
        // start /__semitexa (semitexa/dev TransportDoorPolicy).
        self::assertMatchesRegularExpression('#^\s*not path /__semitexa\*$#m', $block[1]);
        self::assertMatchesRegularExpression('/^\s*respond @devtools 404$/m', $caddyfile);
    }

    #[Test]
    public function every_site_that_reaches_the_app_gets_the_same_rules(): void
    {
        $caddyfile = (string) file_get_contents($this->root . '/docker/edge/Caddyfile');

        // A project's own site block in sites/*.caddy skipped every rule while
        // they sat inside the EDGE_DOMAINS block (Fable on installer#144).
        $snippet = static function (string $name) use ($caddyfile): string {
            self::assertSame(1, preg_match('/^\(' . $name . '\) \{\n(.*?)\n\}$/ms', $caddyfile, $m), "snippet {$name}");

            return $m[1];
        };
        foreach (['respond @devtools 404', 'max_size 32MB', 'request_header -X-Environment'] as $rule) {
            self::assertStringContainsString($rule, $snippet('semitexa_guard'));
        }
        self::assertStringContainsString('reverse_proxy app:', $snippet('semitexa_proxy'));
        // Caddy sorts a site's directives by kind, so a project's file_server
        // in routes/ ran after reverse_proxy and never answered (review,
        // installer#144); inside `route` they run as written: guard, the
        // project's rules, then the app.
        $ordered = '/^\troute \{\n\t\timport semitexa_guard\n%s\t\timport semitexa_proxy\n\t\}$/m';
        self::assertMatchesRegularExpression(sprintf($ordered, ''), $snippet('semitexa_app'));
        self::assertSame(1, preg_match('/^\{\$EDGE_DOMAINS\} \{\n(.*?)\n\}$/ms', $caddyfile, $site));
        self::assertMatchesRegularExpression(sprintf($ordered, '\t\timport routes\/\*\.caddy\n'), $site[1]);
        self::assertStringNotContainsString('reverse_proxy', $site[1], 'the site proxies through the snippet only');
        self::assertStringContainsString('import semitexa_app', (string) file_get_contents($this->root . '/docker/edge/sites/README.caddy'));
    }

    #[Test]
    public function a_pool_of_shadow_hosts_is_answered_only_when_edge_shadow_is_on(): void
    {
        $caddyfile = (string) file_get_contents($this->root . '/docker/edge/Caddyfile');
        $edge = (string) file_get_contents($this->root . '/docker-compose.edge.yml');
        $on = (string) file_get_contents($this->root . '/docker/edge/shadow/on.caddy');
        $off = (string) file_get_contents($this->root . '/docker/edge/shadow/off.caddy');

        // The edge served EDGE_DOMAINS alone, so a domain a shadow-mode app adds
        // at runtime (marena's landings) never reached it (tk-shadow-sessionless-forms-client-ip).
        self::assertMatchesRegularExpression('/^import shadow\/\{\$EDGE_SHADOW:off\}\.caddy$/m', $caddyfile, 'off unless asked for');
        self::assertMatchesRegularExpression('/^      EDGE_SHADOW: \$\{EDGE_SHADOW:-off\}$/m', $edge);
        self::assertStringContainsString('EDGE_SHADOW=off', $off, 'the file EDGE_SHADOW=off names is there');
        self::assertDoesNotMatchRegularExpression('/^[^#\s]/m', $off, 'off adds no site');

        self::assertSame(1, preg_match('/^https:\/\/ \{\n(.*?)\n\}$/ms', $on, $site), 'one catch-all HTTPS site');
        // The same rules as every site that reaches the app: dev tools refused,
        // tenant and environment headers dropped, the client IP the edge resolved.
        self::assertMatchesRegularExpression('/^\t\timport semitexa_guard\n\t\timport semitexa_proxy\n\t\}$/m', $site[1]);
        // One origin certificate, never one asked for per host: an open
        // catch-all with on-demand TLS lets anyone make the edge ask for any name.
        self::assertMatchesRegularExpression('#^\ttls /etc/caddy/origin/cert\.pem /etc/caddy/origin/key\.pem \{$#m', $site[1]);
        self::assertStringNotContainsString('on_demand', $on);
        self::assertMatchesRegularExpression('/^\theader -Server$/m', $site[1], 'Caddy does not name itself on a shadow host');

        // Caddy gave the catch-all's certificate to every name with no TLS
        // policy of its own, the console's included (caddy 2.10.2, measured):
        // every named site the scaffold writes carries one.
        self::assertSame(1, preg_match('/^\(semitexa_tls\) \{\n(.*?)\n\}$/ms', $caddyfile, $tls));
        self::assertMatchesRegularExpression('/^\ttls \{\n\t\tprotocols tls1\.2 tls1\.3\n\t\timport semitexa_trust_tls\n\t\}$/m', $tls[1]);
        self::assertSame(1, preg_match('/^\{\$EDGE_DOMAINS\} \{\n\timport semitexa_tls\n/m', $caddyfile), 'EDGE_DOMAINS has its own policy');
        // Not semitexa_app: a project site with a tls block of its own would
        // get two policies, and Caddy refuses to start on a different minimum
        // ("conflicting min protocol: tls1.3 vs. tls1.2", CodeRabbit on installer#153).
        self::assertSame(1, preg_match('/^\(semitexa_app\) \{\n(.*?)\n\}$/ms', $caddyfile, $app));
        self::assertStringContainsString('import semitexa_guard', $app[1], 'the snippet that was read is the routing one');
        self::assertStringNotContainsString('semitexa_tls', $app[1]);
        self::assertStringNotContainsString('tls ', $app[1]);
        self::assertSame(2, substr_count((string) file_get_contents($this->root . '/docker/edge/sites/README.caddy'), '#     import semitexa_tls'), 'both examples import it');
        // An issuer alone makes no connection policy (caddy 2.10.2 drops it, and
        // the origin certificate answered: CodeRabbit on installer#153), so the
        // README does not let a bare tls block stand in for semitexa_tls.
        $readme = (string) file_get_contents($this->root . '/docker/edge/sites/README.caddy');
        self::assertStringContainsString('an issuer alone makes no policy', $readme);
        self::assertStringNotContainsString('needs nothing more', $readme);
        // A dev-tools path answers as any unknown path does: an empty 404 of
        // the edge's own told it apart (shadow:probe through the edge, measured).
        self::assertMatchesRegularExpression('/^\t\trewrite @shadow_devtools \/__semitexa-not-found$/m', $site[1]);
        self::assertMatchesRegularExpression('/^\theader \{\n\t\t-Via\n\t\tdefer\n\t\}$/m', $site[1], 'nor does the proxy name itself');
        // Fable on the shadow edge, each reproduced on caddy 2.10.2: a host
        // with a trailing dot is the console to the app but no named site
        // here; an error the edge writes kept "Server: Caddy"; a loaded
        // certificate whose wildcard covered a named host took its place.
        self::assertMatchesRegularExpression('/^\t\t@trailing_dot expression \{host\}\.endsWith\("\."\)\n\t\tabort @trailing_dot$/m', $site[1]);
        self::assertMatchesRegularExpression('/^\thandle_errors \{\n\t\theader -Server\n\t\trespond "" \{err\.status_code\}\n\t\}$/m', $site[1]);
        self::assertMatchesRegularExpression('/^\tauto_https ignore_loaded_certs$/m', $caddyfile);

        self::assertSame(1, preg_match('/^http:\/\/ \{\n(.*?)\n\}$/ms', $on, $plain));
        self::assertMatchesRegularExpression('#^\tredir https://\{host\}\{uri\} permanent$#m', $plain[1]);
        self::assertStringNotContainsString('reverse_proxy', $plain[1], 'plain HTTP never reaches the app');

        // The key stays out of git; the directory exists in every project, so
        // the read-only mount never makes it as root.
        $ignore = (string) file_get_contents($this->root . '/docker/edge/origin/.gitignore');
        self::assertMatchesRegularExpression('/^\*$/m', $ignore);
        self::assertMatchesRegularExpression('/^!\.gitignore$/m', $ignore);
    }

    #[Test]
    public function the_edge_is_one_pinned_image_and_an_installer_file(): void
    {
        $edge = (string) file_get_contents($this->root . '/docker-compose.edge.yml');
        $compose = (string) file_get_contents($this->root . '/docker-compose.yml');

        self::assertMatchesRegularExpression('/^    image: caddy:\d+\.\d+\.\d+-alpine$/m', $edge, 'an exact version: a moving tag changes the edge under a running site');
        self::assertStringNotContainsString('profiles:', $edge, 'no compose profiles in the scaffold');
        self::assertSame(1, preg_match('/\n  edge:\n((?:    .*\n|\n)*)/', $edge, $service));
        self::assertStringContainsString('image: caddy:', $service[1]);
        self::assertDoesNotMatchRegularExpression('/^\s+depends_on:/m', $service[1], 'recreating the app must not restart the edge and drop every connection');
        self::assertMatchesRegularExpression('/^\s+docker-compose\.edge\.yml \\\\$/m', $compose, 'setup keeps a project\'s own copy, as with the other overlays');
        foreach (['issuer/letsencrypt.caddy', 'issuer/letsencrypt-http01.caddy', 'issuer/internal.caddy', 'trust/none.caddy', 'trust/none.site.caddy', 'trust/cloudflare.caddy', 'trust/cloudflare.site.caddy', 'trust/cloudflare-aop.caddy', 'trust/cloudflare-aop.site.caddy', 'shadow/off.caddy', 'shadow/on.caddy'] as $file) {
            self::assertFileExists($this->root . '/docker/edge/' . $file, 'EDGE_ISSUER, EDGE_TRUST and EDGE_SHADOW name files that exist');
        }
    }

    /** @param list<string> $files */
    private function project(array $files): void
    {
        $this->tmp = sys_get_temp_dir() . '/edge-scaffold-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        foreach (['docker-compose.yml', ...$files] as $file) {
            copy($this->root . '/' . $file, $this->tmp . '/' . $file);
        }
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $mask = (int) $bits === 0 ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;

        return ((int) ip2long($ip) & $mask) === ((int) ip2long($net) & $mask);
    }

    /** @param array<string, string> $env */
    private function shell(string $call, array $env): string
    {
        $script = (string) file_get_contents($this->root . '/bin/semitexa');
        $functions = '';
        foreach (['compose_args', 'site_has_its_own_image', 'site_image_is_its_own', 'compose_all_args'] as $function) {
            self::assertSame(1, preg_match('/^' . $function . '\(\) \{\n.*?^\}$/ms', $script, $m), "{$function} must still exist in bin/semitexa");
            $functions .= ($m[0] ?? '') . "\n";
        }
        $values = '';
        foreach ($env as $key => $value) {
            $values .= "    {$key}) printf '%s' " . escapeshellarg($value) . " ;;\n";
        }
        $sh = "env_val() {\n  case \$1 in\n{$values}    *) printf '%s' \"\${2:-}\" ;;\n  esac\n}\n" . $functions . $call;
        exec(sprintf('env -i PATH=/usr/bin:/bin PROJECT_ROOT=%s sh -c %s 2>&1', escapeshellarg($this->tmp), escapeshellarg($sh)), $output, $status);
        self::assertSame(0, $status, "{$call} failed: " . implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
