<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * AGENTS.md is read by every agent run, whole, before the first command
 * (bench-agent-context-growth). The reference tables moved to
 * AGENTS_DOCTRINE.md §12, read when needed. Moved here from semitexa/ultimate
 * in step 7e of one source for bin/semitexa: the installer ships the docs.
 */
final class AgentsManualPointsToOneCheckTest extends TestCase
{
    /** The copy projects get: the installer's scaffold. Its byte budget is held in AgentDocsShipWithTheInstallerTest. */
    private const ROOT = __DIR__ . '/../../../scaffold';

    /**
     * One tool for checks (tk-verify-one-door): the manual listed lint:handlers and
     * lint:di as steps "after modifying", while ai:verify already ran both for those
     * files, so an agent repeated the work and learned two of sixteen layers.
     */
    #[Test]
    public function the_manual_names_one_check_and_no_lint_is_a_step_of_its_own(): void
    {
        $manual = (string) file_get_contents(self::ROOT . '/AGENTS.md');
        $doctrine = (string) file_get_contents(self::ROOT . '/AGENTS_DOCTRINE.md');

        self::assertStringContainsString('**`ai:verify` is the one check.**', $manual);
        // Read, not empty: the rows the next line looks at are there, saying ai:verify runs them.
        self::assertMatchesRegularExpression('/^\| `lint:di` \|[^\n]*`ai:verify` runs it/m', $doctrine);
        self::assertDoesNotMatchRegularExpression('/^\| `lint:[a-z-]+` \|[^\n]*\| After /m', $doctrine, 'a lint row sends the agent to run it beside ai:verify');
    }

    #[Test]
    public function what_left_the_manual_is_still_one_pointer_away(): void
    {
        $manual = (string) file_get_contents(self::ROOT . '/AGENTS.md');
        $doctrine = (string) file_get_contents(self::ROOT . '/AGENTS_DOCTRINE.md');

        self::assertStringContainsString('`AGENTS_DOCTRINE.md` §12', $manual);
        self::assertStringContainsString('## 12. Tool reference', $doctrine);
        foreach (['ai:agent', 'ai:quality', 'ai:report', 'ai:verify:receipt', 'ai:invoke', 'ai:backlog stats', 'lint:di'] as $command) {
            self::assertStringContainsString('`' . $command, $doctrine, $command . ' left the manual and is described nowhere');
        }
    }
}
