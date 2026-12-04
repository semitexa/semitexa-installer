<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tk-images-never-take-security-releases: the scaffold built from
 * php:8.4-cli-alpine and ran the router on nginx:alpine. A floating tag is
 * pulled once and nothing pulls it again, so semitexa.com ran PHP 8.4.24 while
 * 8.4.28 carried security fixes, and the shared router an nginx from February.
 * An exact patch tag changes when a release moves it, and that change is what
 * a project rebuilds or re-pulls on.
 */
final class ImagesNamePatchReleasesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** @return iterable<string, array{string, string}> */
    public static function images(): iterable
    {
        yield 'the project image' => ['scaffold/Dockerfile', 'php'];
        yield 'the installer image' => ['Dockerfile', 'php'];
        yield 'the local router' => ['scaffold/bin/semitexa', 'caddy'];
        yield 'the edge' => ['scaffold/docker-compose.edge.yml', 'caddy'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('images')]
    public function the_image_names_an_exact_patch_release(string $file, string $image): void
    {
        $text = (string) file_get_contents(self::ROOT . '/' . $file);
        preg_match_all('/(?:^FROM\s+|^\s+image:\s+)' . $image . ':(\S+)/m', $text, $tags);

        self::assertNotSame([], $tags[1], "{$file} names no {$image} image");
        foreach ($tags[1] as $tag) {
            self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(?:-[a-z0-9-]+)?$/', $tag, "{$file}: {$image}:{$tag} floats; name the patch release");
        }
    }

    /**
     * tk-router-caddy-instead-of-nginx: the local router runs the edge's
     * Caddy, so one pin is kept current and a project meets the same proxy
     * on its machine as on its server.
     */
    #[Test]
    public function the_local_router_runs_the_edges_caddy(): void
    {
        preg_match_all('/^\s+image:\s+(caddy:\S+)/m', (string) file_get_contents(self::ROOT . '/scaffold/bin/semitexa'), $router);
        preg_match_all('/^\s+image:\s+(caddy:\S+)/m', (string) file_get_contents(self::ROOT . '/scaffold/docker-compose.edge.yml'), $edge);

        self::assertCount(1, $router[1], 'the router names one caddy image');
        self::assertSame($edge[1], $router[1]);
    }
}
