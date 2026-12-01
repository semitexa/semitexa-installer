<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The agent docs reach projects through the installer (step 7 of one source
 * for bin/semitexa): its scaffold ships them, its manifest carries the
 * history semitexa/update's manifest held, and its install.sh writes them
 * into a new project. Moved here from ultimate (AgentsManualStaysShortTest)
 * and update (AgentDocsParityTest), which keep their copies until 7e and 7c.
 */
final class AgentDocsShipWithTheInstallerTest extends TestCase
{
    public const DOCS = ['AGENTS.md', 'AGENTS_DOCTRINE.md', 'AI_CONTEXT.md', 'AI_ENTRY.md', 'AI_REFERENCE.md', 'CLAUDE.md'];

    /** Bytes. Lower it when the manual shrinks; raising it needs a reason in the commit. */
    private const BUDGET = 21_000;

    private static function installer(): string
    {
        return dirname(__DIR__, 3);
    }

    #[Test]
    public function every_agent_doc_is_in_the_scaffold_with_its_released_history(): void
    {
        $manifest = json_decode((string) file_get_contents(self::installer() . '/resources/scaffold-manifest.json'), true);
        self::assertIsArray($manifest);
        $entries = [];
        foreach ($manifest['files'] ?? [] as $entry) {
            $entries[$entry['path']] = $entry;
        }
        foreach (self::DOCS as $doc) {
            self::assertFileExists(self::installer() . '/scaffold/' . $doc);
            self::assertSame('agent_docs', $entries[$doc]['category'] ?? null, $doc);
            self::assertSame(hash_file('sha256', self::installer() . '/scaffold/' . $doc), $entries[$doc]['current_sha256'] ?? null, $doc);
        }
        // Seeded from semitexa/update's manifest: every version update ever
        // shipped stays known, so an untouched old copy is replaced, not taken for an edit.
        self::assertGreaterThanOrEqual(54, count($entries['AGENTS.md']['previous_sha256'] ?? []));
        // And its retired list, or a project that skipped releases keeps files
        // only update knew to remove (Fable's review of the step 7 plan).
        self::assertGreaterThanOrEqual(58, count($manifest['retired'] ?? []));
    }

    /**
     * The docs a project may have edited are kept: install --force runs over an
     * existing project. Run as install.sh writes it, on two folders.
     */
    #[Test]
    public function install_writes_an_agent_doc_only_where_the_project_has_none(): void
    {
        $script = (string) file_get_contents(self::installer() . '/commands/install.sh');
        self::assertSame(1, preg_match('/^for _doc in [^\n]*\n.*?^done$/ms', $script, $m), 'install.sh has no loop over the agent docs');

        $tmp = sys_get_temp_dir() . '/installer-docs-' . bin2hex(random_bytes(4));
        mkdir($tmp . '/scaffold', 0777, true);
        mkdir($tmp . '/app', 0777, true);
        try {
            foreach (self::DOCS as $doc) {
                file_put_contents($tmp . '/scaffold/' . $doc, "shipped {$doc}\n");
            }
            file_put_contents($tmp . '/app/AGENTS.md', "edited by the project\n");
            // A doc the project links to a file outside it: dangling in the container, still kept.
            symlink('/nowhere/CLAUDE.md', $tmp . '/app/CLAUDE.md');

            $block = str_replace(['/installer/scaffold', '/app'], [$tmp . '/scaffold', $tmp . '/app'], $m[0]);
            exec('sh -c ' . escapeshellarg($block) . ' 2>&1', $output, $exit);

            self::assertSame(0, $exit, implode("\n", $output));
            self::assertSame("edited by the project\n", file_get_contents($tmp . '/app/AGENTS.md'));
            foreach (array_slice(self::DOCS, 1, 4) as $doc) {
                self::assertSame("shipped {$doc}\n", file_get_contents($tmp . '/app/' . $doc), $doc);
            }
            self::assertTrue(is_link($tmp . '/app/CLAUDE.md'), 'a dangling symlink the project keeps is not replaced');
            self::assertSame('/nowhere/CLAUDE.md', readlink($tmp . '/app/CLAUDE.md'));
            self::assertMatchesRegularExpression('#^chown -h [^\n]*/app/CLAUDE\.md#m', $script, 'the docs are given to the host user without following a link');
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    /** From ultimate's AgentsManualStaysShortTest: AGENTS.md is read whole by every agent run. */
    #[Test]
    public function the_manual_every_run_reads_stays_within_its_budget(): void
    {
        $size = filesize(self::installer() . '/scaffold/AGENTS.md');
        self::assertIsInt($size);
        self::assertGreaterThan(0, $size);
        self::assertLessThanOrEqual(self::BUDGET, $size, 'AGENTS.md grew: move reference material to AGENTS_DOCTRINE.md, keep the rules here');
    }

    /**
     * From update's AgentDocsParityTest: while ultimate still carries its
     * copies (until step 7e), the installer's are the same bytes.
     * Standalone, the copy is held to the manifest above: still a check.
     */
    #[Test]
    public function the_shipped_docs_are_the_ones_ultimate_still_carries(): void
    {
        $ultimate = dirname(self::installer()) . '/semitexa-ultimate';
        if (!is_file($ultimate . '/AGENTS.md')) {
            $this->every_agent_doc_is_in_the_scaffold_with_its_released_history();

            return;
        }
        $diverged = [];
        foreach (self::DOCS as $doc) {
            $ours = hash_file('sha256', self::installer() . '/scaffold/' . $doc);
            $theirs = hash_file('sha256', $ultimate . '/' . $doc);
            if ($ours === false || $theirs === false || $ours !== $theirs) {
                $diverged[] = $doc;
            }
        }
        self::assertSame([], $diverged, 'run bin/semitexa scaffold:sync-docs');
    }
}
