<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A reading agent learns where a doc comes from by its header. From step 7e of
 * one source for bin/semitexa the agent docs come from semitexa/installer only
 * (semitexa/ultimate no longer carries them), so the header names the
 * installer. Init is retired: no header sends anyone to it (moved here from
 * ultimate's InitIsRetiredTest, tk-scaffold-doc-headers-name-the-retired-init).
 */
final class AgentDocHeadersNameTheInstallerTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function docs(): iterable
    {
        foreach (['AGENTS.md', 'AGENTS_DOCTRINE.md', 'AI_ENTRY.md', 'AI_REFERENCE.md', 'AI_CONTEXT.md', 'CLAUDE.md'] as $doc) {
            yield $doc => [$doc];
        }
    }

    #[Test]
    #[DataProvider('docs')]
    public function the_header_names_the_installer_and_never_init(string $doc): void
    {
        $path = \dirname(__DIR__, 3) . '/scaffold/' . $doc;
        self::assertFileExists($path);
        $text = (string) file_get_contents($path);
        self::assertMatchesRegularExpression('/^# \S/', $text, $doc . ' is read: it opens with its title');
        $head = implode("\n", array_slice(explode("\n", $text), 0, 6));

        self::assertStringContainsString('`semitexa/installer`', $head, $doc . ': its header names the package it comes from');
        self::assertStringNotContainsString('semitexa/ultimate', $head, $doc . ': ultimate no longer ships it');
        self::assertStringContainsString('bin/semitexa update', $head, $doc . ': a project keeps it current with update');
        self::assertStringNotContainsString('bin/semitexa init', $text, $doc . ': init is retired');
    }
}
