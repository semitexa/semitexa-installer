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

    // verify:accept-test-change installer#160 review: the launcher asks the e2e-runner for its URLs instead of mirroring compose's rules, so the test of that mirror is replaced by one running the asking block
    /** @return iterable<string, array{string, list<string>}> */
    public static function runnerAnswers(): iterable
    {
        yield 'the runner names its URLs' => [
            "printf 'urls\\nhttp://tenant.test:9502\\nhttps://tenant.example\\n'",
            ['exec', '-T', '-e', 'PLAYWRIGHT_BASE_URL=http://tenant.test:9502', '-e', 'PLAYWRIGHT_PUBLIC_URL=https://tenant.example', 'app', 'php'],
        ];
        yield 'the runner names an empty one' => [
            "printf 'urls\\nhttp://localhost:9502\\n\\n'",
            ['exec', '-T', '-e', 'PLAYWRIGHT_BASE_URL=http://localhost:9502', '-e', 'PLAYWRIGHT_PUBLIC_URL=', 'app', 'php'],
        ];
        yield 'the runner cannot be asked' => ['return 1', ['exec', '-T', 'app', 'php']];
        yield 'the runner prints something else' => ["printf 'pulling image\\n'", ['exec', '-T', 'app', 'php']];
    }

    /**
     * Reviews dev#397, installer#160 (tk-page-check-list-pages-gets-runner-base-url): the page list is
     * asked with the URLs the e2e-runner itself has, whatever .env, the project's overlays or the
     * caller's environment made them; when the runner cannot say, the app keeps its own.
     *
     * @param list<string> $expected
     */
    #[DataProvider('runnerAnswers')]
    public function test_the_page_list_is_asked_with_the_runner_s_own_urls(string $runner, array $expected): void
    {
        $bin = $this->bin();
        self::assertSame(1, preg_match('/^        _vurls=""\n.*?^        _vpublic=.*?\n/ms', $bin, $ask), 'the runner is asked');
        self::assertSame(1, preg_match('/^            _vpages="\$\(run_compose exec .*? < \/dev\/null 2>\/dev\/null\)" \|\| _vpages_rc=\$\?$/m', $bin, $list), 'the list call');
        self::assertSame(2, substr_count($bin, '${_vurls_ok:+-e} ${_vurls_ok:+"PLAYWRIGHT_BASE_URL=$_vbase"} ${_vurls_ok:+-e} ${_vurls_ok:+"PLAYWRIGHT_PUBLIC_URL=$_vpublic"} app php'), 'both list calls');

        $root = sys_get_temp_dir() . '/page-check-launcher-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor/semitexa/dev/resources/page-check', 0700, true);
        touch($root . '/vendor/semitexa/dev/resources/page-check/playwright.config.ts');
        $sh = implode("\n", [
            'env_export_compose_context() { :; }',
            'agent_env_args() { :; }',
            'fake_compose() { ' . $runner . '; }',
            'run_compose() { for a in "$@"; do printf "%s\n" "$a"; done; }',
            '_vcompose=fake_compose; _voverlays=""; _vpcfg="vendor/semitexa/dev/resources/page-check/playwright.config.ts"',
            $ask[0],
            ltrim(str_replace(['_vpages="$(', ')" || _vpages_rc=$?'], ['', ''], $list[0])),
        ]);
        $out = (string) shell_exec(sprintf('env -i PATH=/usr/bin:/bin PROJECT_ROOT=%s sh -c %s 2>&1', escapeshellarg($root), escapeshellarg($sh)));
        unlink($root . '/vendor/semitexa/dev/resources/page-check/playwright.config.ts');
        foreach (['/vendor/semitexa/dev/resources/page-check', '/vendor/semitexa/dev/resources', '/vendor/semitexa/dev', '/vendor/semitexa', '/vendor', ''] as $dir) {
            rmdir($root . $dir);
        }

        self::assertSame($expected, array_slice(explode("\n", $out), 0, count($expected)), $out);
    }

    /** REGRESSION (reviews update#77, installer#73): a proxy note or a blank line on stdout read as one more path. */
    public function test_a_list_call_keeps_stdout_to_paths(): void
    {
        $bin = $this->bin();

        self::assertStringContainsString('info() { printf "%s[INFO]%s  %s\n" "$C_CYAN" "$C_RESET" "$*" >&2; }', $bin);
        self::assertStringContainsString("grep -v '^[[:space:]]*$'", $bin);
    }
}
