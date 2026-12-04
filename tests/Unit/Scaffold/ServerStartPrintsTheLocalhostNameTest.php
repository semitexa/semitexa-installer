<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-dev-surfaces-behind-a-proxy-without-xff: from the Docker gateway the dev
 * surfaces refuse a bare localhost, the name a same-host proxy's upstream
 * has. server:start prints http://<project>.localhost:<port> instead, which a
 * browser resolves to loopback itself.
 */
final class ServerStartPrintsTheLocalhostNameTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../../scaffold/bin/semitexa';

    /** @return iterable<string, array{string, string, string, 2?: string}> */
    public static function names(): iterable
    {
        yield 'the directory, a dot in it' => ['', '/work/semitexa.dev', 'http://semitexa-dev.localhost:9507'];
        // Review, installer#150: Compose runs under .env's name, which
        // env_export_compose_context exports over the caller's.
        yield ".env's compose project name" => ['', '/work/checkout', 'http://shop.localhost:9507', 'COMPOSE_PROJECT_NAME=shop'];
        yield ".env's name over the caller's" => ['caller', '/work/checkout', 'http://shop.localhost:9507', 'COMPOSE_PROJECT_NAME="shop"'];
        // Round 2: an empty file value is exported too, and Compose then uses the directory.
        yield ".env's empty name over the caller's" => ['caller', '/work/checkout', 'http://checkout.localhost:9507', 'COMPOSE_PROJECT_NAME='];
        yield 'the compose project name first' => ['My_Shop', '/work/anything', 'http://my-shop.localhost:9507'];
        yield 'nothing usable' => ['---', '/work/x', 'http://app.localhost:9507'];
        // Review: under a UTF-8 locale GNU sed let accented letters through. With
        // LC_ALL=C every byte outside the class is a dash (é is two); a sed that
        // reads characters gives one dash per letter, and fails this case.
        yield 'a newline in the directory name' => ['', "/work/my\nshop", 'http://my-shop.localhost:9507'];
        yield 'non-ASCII letters, under a UTF-8 locale' => ['Café_é1', '/work/x', 'http://caf-----1.localhost:9507'];
        yield 'longer than a DNS label' => [str_repeat('a', 70), '/work/x', 'http://' . str_repeat('a', 63) . '.localhost:9507'];
        yield 'a cut that would end in a dash' => [str_repeat('a', 62) . '-b', '/work/x', 'http://' . str_repeat('a', 62) . '.localhost:9507'];
    }

    #[Test]
    #[DataProvider('names')]
    public function the_direct_url_is_a_localhost_name_for_the_project(string $composeName, string $root, string $expected, string $env = ''): void
    {
        if ($env !== '') {
            $root = sys_get_temp_dir() . '/semitexa-localhost-name-' . bin2hex(random_bytes(4)) . '/' . basename($root);
            mkdir($root, 0755, true);
            file_put_contents($root . '/.env', $env . "\n");
        }
        $script = 'SEMITEXA_BIN_SOURCE_ONLY=1; . ' . escapeshellarg((string) realpath(self::SCRIPT)) . "\n"
            . 'PROJECT_ROOT=' . escapeshellarg($root) . "\n"
            . ($composeName === '' ? 'unset COMPOSE_PROJECT_NAME' : 'COMPOSE_PROJECT_NAME=' . escapeshellarg($composeName)) . "\n"
            . "project_localhost_url 9507\n";
        exec('LC_ALL=C.UTF-8 sh -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        if ($env !== '') {
            exec('rm -rf ' . escapeshellarg(dirname($root)));
        }

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame($expected, implode("\n", $output));
    }

    #[Test]
    public function server_start_prints_it_and_no_bare_localhost(): void
    {
        $source = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/\n    # Show project-specific URLs\..*?\n    fi\n/s', $source, $block), 'the URL block of server:start is found');

        self::assertStringContainsString('project_localhost_url "$_port"', $block[0]);
        self::assertStringNotContainsString('http://localhost', $block[0]);
    }
}
