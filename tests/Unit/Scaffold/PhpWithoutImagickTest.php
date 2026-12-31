<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-light-runtime-image. Imagick costs every container 5 MB at rest and only
 * semitexa/media calls it. The image keeps it for everybody and carries a
 * second set of ini files without it, which a light project's .env names.
 */
final class PhpWithoutImagickTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-light-ini-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/conf.d', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function the_second_set_is_the_first_one_without_imagick(): void
    {
        $dockerfile = (string) file_get_contents(self::package() . '/scaffold/Dockerfile');
        self::assertSame(1, preg_match('#^RUN (mkdir -p /usr/local/etc/php/light\.d (?:.*\\\\\n)+.*)$#m', $dockerfile, $m));
        self::assertGreaterThan(strrpos($dockerfile, 'docker-php-ext-install'), strpos($dockerfile, $m[0]), 'after the last extension, or the set would miss it');
        $instructions = (string) preg_replace('/^#.*$/m', '', $dockerfile);
        self::assertStringContainsString('light.d', $instructions);
        self::assertStringNotContainsString('PHP_INI_SCAN_DIR', $instructions, 'an image that is asked nothing has every extension, as before');

        foreach (['docker-php-ext-imagick', 'docker-php-ext-swoole', 'docker-php-ext-redis', 'zz-pcov'] as $ini) {
            file_put_contents($this->tmp . "/conf.d/{$ini}.ini", "; {$ini}");
        }
        // Twice: an image built from this one runs the line again for the ini it added.
        for ($run = 0; $run < 2; $run++) {
            exec('sh -c ' . escapeshellarg(str_replace('/usr/local/etc/php', $this->tmp, $m[1])) . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, implode("\n", $output));
        }

        $light = array_map('basename', glob($this->tmp . '/light.d/*.ini') ?: []);
        self::assertSame(['docker-php-ext-redis.ini', 'docker-php-ext-swoole.ini', 'zz-pcov.ini'], $light);
        self::assertSame('; docker-php-ext-redis', file_get_contents($this->tmp . '/light.d/docker-php-ext-redis.ini'));
    }

    /** A directory that is not there would leave PHP without Swoole, and the site would not start. */
    #[Test]
    public function the_light_settings_name_the_directory_the_image_has(): void
    {
        $settings = (string) file_get_contents(self::package() . '/commands/essential.env');
        self::assertSame(1, preg_match('/^PHP_INI_SCAN_DIR=(\S+)$/m', $settings, $m));
        self::assertStringContainsString('RUN mkdir -p ' . $m[1] . ' ', (string) file_get_contents(self::package() . '/scaffold/Dockerfile'));
    }

    private static function package(): string
    {
        return dirname(__DIR__, 3);
    }
}
