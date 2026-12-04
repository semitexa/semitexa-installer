<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-dev-surfaces-behind-a-proxy-without-xff: server:start warns when the
 * project runs in dev mode on a host whose own address is public. The
 * functions are extracted from the shipped bin/semitexa and run with an `ip`
 * of the test's own on PATH, so the answer does not depend on the machine
 * the suite runs on.
 */
final class DevModeOnAPublicHostIsWarnedTest extends TestCase
{
    private const WARNING = 'WARN: APP_ENV=dev on a host with the public address 203.0.113.7. The developer tools '
        . '(/__observatory, the Workbench, the source) open to this machine only, but a proxy on this host that '
        . 'forwards a local name without X-Forwarded-For makes every visitor this machine. On a server set '
        . 'APP_ENV=prod, or SEMITEXA_DEV_SURFACES=off in .env.';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-public-host-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bin', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return iterable<string, array{string, ?string, list<string>}> */
    public static function hosts(): iterable
    {
        yield 'dev on a public address' => ["APP_ENV=dev\n", '203.0.113.7', [self::WARNING]];
        yield 'prod on a public address' => ["APP_ENV=prod\n", '203.0.113.7', []];
        yield 'unset APP_ENV is prod' => ["\n", '203.0.113.7', []];
        yield 'dev surfaces off' => ["APP_ENV=dev\nSEMITEXA_DEV_SURFACES=Off\n", '203.0.113.7', []];
        yield 'a home network' => ["APP_ENV=dev\n", '192.168.1.20', []];
        yield 'an office network' => ["APP_ENV=dev\n", '10.4.0.9', []];
        yield '172.16/12' => ["APP_ENV=dev\n", '172.31.255.1', []];
        yield 'just outside 172.16/12' => ["APP_ENV=dev\n", '172.32.0.1', ['WARN: APP_ENV=dev on a host with the public address 172.32.0.1.']];
        yield 'carrier-grade NAT' => ["APP_ENV=dev\n", '100.127.0.1', []];
        yield 'just outside carrier-grade NAT' => ["APP_ENV=dev\n", '100.128.0.1', ['WARN: APP_ENV=dev on a host with the public address 100.128.0.1.']];
        yield 'no default route' => ["APP_ENV=dev\n", '', []];
        yield 'no ip command (macOS)' => ["APP_ENV=dev\n", null, []];
    }

    /** @param list<string> $expected whole warnings, or the start of one */
    #[Test]
    #[DataProvider('hosts')]
    public function warns_only_dev_mode_on_a_public_address(string $env, ?string $address, array $expected): void
    {
        file_put_contents($this->root . '/.env', $env);
        if ($address !== null) {
            $route = $address === '' ? '' : "1.1.1.1 via 1.2.3.1 dev eth0 src {$address} uid 1000\\n    cache\\n";
            file_put_contents($this->root . '/bin/ip', "#!/bin/sh\nprintf '{$route}'\n");
            chmod($this->root . '/bin/ip', 0o755);
        }
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold/bin/semitexa');
        preg_match_all('/^(env_val|host_primary_address|dev_surfaces_public_host_warning)\(\) \{\n.*?^\}$/ms', $script, $m);
        self::assertCount(3, $m[0], 'the three functions are in bin/semitexa');

        $sh = 'warn(){ printf "WARN: %s\n" "$*"; }' . "\n"
            . 'env_merged_lines(){ cat "$PROJECT_ROOT/.env"; }' . "\n"
            . implode("\n", $m[0]) . "\ndev_surfaces_public_host_warning; echo \"status=\$?\"";
        // Only the test's bin and the tools the functions use: no host ip.
        $tools = $this->root . '/tools';
        mkdir($tools);
        foreach (['sed', 'head', 'grep', 'tr', 'cat', 'printf'] as $tool) {
            $path = trim((string) shell_exec('command -v ' . $tool));
            self::assertNotSame('', $path, "{$tool} is found");
            symlink($path, $tools . '/' . $tool);
        }
        $out = (string) shell_exec(sprintf(
            'env -i PATH=%s PROJECT_ROOT=%s %s -c %s 2>&1',
            escapeshellarg($this->root . '/bin:' . $tools),
            escapeshellarg($this->root),
            escapeshellarg(trim((string) shell_exec('command -v sh'))),
            escapeshellarg($sh),
        ));
        $lines = array_values(array_filter(explode("\n", $out), static fn (string $line): bool => $line !== ''));
        self::assertSame('status=0', array_pop($lines), $out);

        self::assertCount(count($expected), $lines, $out);
        foreach ($expected as $i => $warning) {
            self::assertStringStartsWith($warning, $lines[$i]);
        }
    }

    #[Test]
    public function server_start_gives_it(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold/bin/semitexa');
        self::assertSame(1, preg_match('/^cmd_server_start\(\) \{\n(.*?)^\}$/ms', $script, $m));
        self::assertStringContainsString("\n    dev_surfaces_public_host_warning\n", $m[1]);
    }
}
