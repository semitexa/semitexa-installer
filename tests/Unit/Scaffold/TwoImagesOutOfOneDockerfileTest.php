<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-two-images-and-limits. The site needs PHP, Swoole and a few extensions;
 * commands need imagick, composer, git, a compiler. One Dockerfile gives both:
 * the stage `http` takes the extensions the stage `cli` built, so there is one
 * PHP and one Swoole, compiled once.
 */
final class TwoImagesOutOfOneDockerfileTest extends TestCase
{
    private const SCAFFOLD = __DIR__ . '/../../../scaffold';

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-two-images-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** An extension loads only into the PHP it was built for. */
    #[Test]
    public function both_stages_name_the_same_php(): void
    {
        self::assertSame(2, preg_match_all('/^FROM (php:\S+) AS (cli|http)$/m', self::dockerfile(), $m));
        self::assertSame(['cli', 'http'], $m[2]);
        self::assertSame($m[1][0], $m[1][1]);
    }

    /** `docker build .`, and a project whose Compose files name no target, get what they always got. */
    #[Test]
    public function a_build_that_names_no_target_is_the_full_image(): void
    {
        preg_match_all('/^FROM (.+)$/m', self::dockerfile(), $m);
        self::assertSame('cli', end($m[1]));
        self::assertStringEndsWith("FROM cli\n", self::dockerfile());
    }

    #[Test]
    public function the_site_gets_every_extension_but_the_commands_three(): void
    {
        self::assertSame(1, preg_match('/^FROM cli AS http-parts\nUSER root\nRUN (.*?[^\\\\])$/ms', self::dockerfile(), $m));
        $built = $this->tmp . '/usr/local';
        $modules = $built . '/lib/php/extensions/no-debug-non-zts-20240924';
        mkdir($modules, 0o777, true);
        mkdir($built . '/etc/php/conf.d', 0o777, true);
        foreach (['swoole', 'redis', 'pdo_mysql', 'intl', 'imagick', 'pcntl', 'pcov'] as $name) {
            touch("{$modules}/{$name}.so");
            touch($built . '/etc/php/conf.d/' . ($name === 'pcov' ? 'zz-pcov.ini' : "docker-php-ext-{$name}.ini"));
        }
        exec('sh -c ' . escapeshellarg(strtr($m[1], ['/parts' => $this->tmp . '/parts', ' /usr/local' => " {$built}"])) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $left = static fn (string $glob): array => array_map('basename', glob($glob) ?: []);
        self::assertSame(['intl.so', 'pdo_mysql.so', 'redis.so', 'swoole.so'], $left($this->tmp . '/parts/usr/local/lib/php/extensions/*/*'));
        self::assertSame(
            ['docker-php-ext-intl.ini', 'docker-php-ext-pdo_mysql.ini', 'docker-php-ext-redis.ini', 'docker-php-ext-swoole.ini'],
            $left($this->tmp . '/parts/usr/local/etc/php/conf.d/*'),
        );
    }

    /** What is not in the image cannot be used by whoever gets into the site. */
    #[Test]
    public function the_sites_image_has_none_of_the_tools(): void
    {
        self::assertSame(1, preg_match('/^FROM php:\S+ AS http\n(.*?)^FROM /ms', self::dockerfile(), $m));
        $stage = (string) preg_replace('/^#.*$/m', '', $m[1]);

        self::assertDoesNotMatchRegularExpression('/composer|\bgit\b|openssh|nodejs|npm|bash|imagemagick|PHPIZE|docker-php-ext|pecl/i', $stage);
        self::assertSame(1, preg_match_all('/^USER (.+)$/m', $stage, $user));
        self::assertSame('semitexa', $user[1][0]);
    }

    #[Test]
    public function the_overlay_names_the_stage_and_an_image_of_its_own(): void
    {
        $overlay = (string) file_get_contents(self::SCAFFOLD . '/docker-compose.http.yml');
        self::assertMatchesRegularExpression('/^      target: http$/m', $overlay);
        // Under the app's own name each build would take the image from under the other.
        self::assertMatchesRegularExpression('/^    image: \$\{COMPOSE_PROJECT_NAME\}-http$/m', $overlay);
        foreach (['docker-compose.yml', 'docker-compose.worker.yml', 'docker-compose.test.yml'] as $file) {
            $yaml = (string) file_get_contents(self::SCAFFOLD . '/' . $file);
            self::assertStringContainsString('build:', $yaml, $file);
            self::assertStringNotContainsString('target:', $yaml, "{$file}: commands, the worker and the tests have the full image");
        }
    }

    private static function dockerfile(): string
    {
        return (string) file_get_contents(self::SCAFFOLD . '/Dockerfile');
    }
}
