<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/semitexa's side of the page check semitexa/dev ships: it asks the app which
 * pages to open, runs resources/page-check in the e2e-runner with the two variables
 * the spec reads, and leaves a reason whenever no page was filed. The spec and
 * PageCheckResult agree on the rest (semitexa-dev PageCheckVerificationTest).
 * Read from the copy this package ships, so no installer checkout is needed.
 */
final class PageCheckLauncherTest extends TestCase
{
    private function bin(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold' . '/bin/semitexa');
    }

    public function test_it_hands_the_spec_its_pages_and_where_to_file_them(): void
    {
        $bin = $this->bin();

        foreach (['PAGE_CHECK_PAGES', 'PAGE_CHECK_OUT'] as $env) {
            self::assertStringContainsString("-e {$env}=", $bin);
        }
        // Where PageCheckResult looks: var/run/verify-e2e/<run>/pages.
        self::assertStringContainsString('PAGE_CHECK_OUT="/var/www/html/var/run/verify-e2e/$_vrun/pages"', $bin);
        self::assertStringContainsString('vendor/semitexa/dev/resources/page-check/playwright.config.ts', $bin);
        self::assertStringContainsString('ai:verify "$@" --list-pages', $bin);
    }

    /**
     * REGRESSION (review installer#72): the spec makes pages/ before it opens anything, so an
     * existing directory proved nothing, and an empty list left no reason behind.
     */
    public function test_no_page_filed_always_leaves_a_reason(): void
    {
        $bin = $this->bin();

        self::assertStringContainsString('ls "$_vdir/pages/"*.json', $bin, 'a page filed, not a directory made');
        self::assertStringContainsString('ai:verify --list-pages named no page', $bin);
        self::assertStringContainsString('this semitexa/dev has no page check', $bin, 'an older semitexa/dev says so');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function baseUrls(): iterable
    {
        yield '.env names it' => ["PLAYWRIGHT_BASE_URL=http://127.0.0.1:9502\n", 'http://shell:1', 'http://127.0.0.1:9502'];
        yield 'only the shell names it' => ["APP_ENV=dev\n", 'http://127.0.0.1:9600', 'http://127.0.0.1:9600'];
        yield 'nobody names it' => ["APP_ENV=dev\n", '', 'http://localhost:9502'];
        yield 'the port .env names' => ["SWOOLE_PORT=9611\n", '', 'http://localhost:9611'];
        // Review installer#160: compose takes .env's empty line over the caller's value, then its default.
        yield '.env empties it over the shell' => ["PLAYWRIGHT_BASE_URL=\n", 'http://tenant.test:9502', 'http://localhost:9502'];
        yield '.env empties the port over the shell' => ["SWOOLE_PORT=\n", 'port:9611', 'http://localhost:9502'];
    }

    /**
     * Review dev#397 (tk-page-check-list-pages-gets-runner-base-url): the app lists the pages for the
     * host the e2e-runner opens, so --list-pages is handed the runner's effective base URL.
     */
    #[DataProvider('baseUrls')]
    public function test_the_page_list_is_asked_for_the_runner_s_base_url(string $env, string $shell, string $expected): void
    {
        $bin = $this->bin();
        self::assertSame(1, preg_match('/^env_val\(\) \{\n.*?^\}$/ms', $bin, $val));
        self::assertSame(1, preg_match('/^e2e_runner_base_url\(\) \{\n.*?^\}$/ms', $bin, $url));
        self::assertSame(1, preg_match('/^e2e_runner_env\(\) \{\n.*?^\}$/ms', $bin, $runnerEnv));
        self::assertSame(2, substr_count($bin, '-e "PLAYWRIGHT_BASE_URL=$(e2e_runner_base_url)" app php vendor/bin/semitexa ai:verify "$@" --list-pages'), 'both --list-pages calls');

        $sh = 'env_merged_lines(){ printf "%s" "$ENVFILE"; }' . "\n" . $val[0] . "\n" . $runnerEnv[0] . "\n" . $url[0] . "\nprintf '[%s]' \"\$(e2e_runner_base_url)\"";
        $vars = sprintf('ENVFILE=%s', escapeshellarg($env)) . match (true) {
            $shell === '' => '',
            str_starts_with($shell, 'port:') => ' SWOOLE_PORT=' . escapeshellarg(substr($shell, 5)),
            default => ' PLAYWRIGHT_BASE_URL=' . escapeshellarg($shell),
        };
        $out = (string) shell_exec(sprintf('env -i PATH=/usr/bin:/bin %s sh -c %s 2>&1', $vars, escapeshellarg($sh)));

        self::assertSame("[{$expected}]", $out);
    }

    /** REGRESSION (reviews update#77, installer#73): a proxy note or a blank line on stdout read as one more path. */
    public function test_a_list_call_keeps_stdout_to_paths(): void
    {
        $bin = $this->bin();

        self::assertStringContainsString('info() { printf "%s[INFO]%s  %s\n" "$C_CYAN" "$C_RESET" "$*" >&2; }', $bin);
        self::assertStringContainsString("grep -v '^[[:space:]]*$'", $bin);
    }
}
