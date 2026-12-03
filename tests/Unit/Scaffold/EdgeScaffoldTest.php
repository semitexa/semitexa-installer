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
        self::assertCount(22, $ranges, 'Cloudflare publishes 15 IPv4 and 7 IPv6 ranges (2026-12-03)');
        self::assertContains('131.0.72.0/22', $ranges, 'one prod\'s hand-written list missed');
        self::assertContains('2c0f:f248::/32', $ranges, 'the other');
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
        self::assertSame(1, preg_match('/^\(semitexa_app\) \{\n(.*?)\n\}$/ms', $caddyfile, $snippet));
        foreach (['respond @devtools 404', 'max_size 32MB', 'request_header -X-Environment', 'reverse_proxy app:'] as $rule) {
            self::assertStringContainsString($rule, $snippet[1]);
        }
        self::assertSame(1, preg_match('/^\{\$EDGE_DOMAINS\} \{\n(.*?)\n\}$/ms', $caddyfile, $site));
        self::assertMatchesRegularExpression('/^\s*import semitexa_app$/m', $site[1]);
        self::assertStringNotContainsString('reverse_proxy', $site[1], 'the site proxies through the snippet only');
        self::assertStringContainsString('import semitexa_app', (string) file_get_contents($this->root . '/docker/edge/sites/README.caddy'));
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
        foreach (['issuer/letsencrypt.caddy', 'issuer/letsencrypt-http01.caddy', 'issuer/internal.caddy', 'trust/none.caddy', 'trust/cloudflare.caddy'] as $file) {
            self::assertFileExists($this->root . '/docker/edge/' . $file, 'EDGE_ISSUER and EDGE_TRUST name files that exist');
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
        foreach (['compose_args', 'compose_all_args'] as $function) {
            self::assertSame(1, preg_match('/^' . $function . '\(\) \{\n.*?^\}$/ms', $script, $m), "{$function} must still exist in bin/semitexa");
            $functions .= $m[0] . "\n";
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
