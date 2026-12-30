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
    // verify:accept-test-change installer#160 review round 2: the app lists first and the runner is asked only when it names pages, so each case now also pins the probe's compose context and overlays
    /** @return iterable<string, array{0: string, 1: string, 2: list<string>, 3?: string}> */
    public static function runnerAnswers(): iterable
    {
        $list = 'list: exec|-T|app|php|vendor/bin/semitexa|ai:verify|--changed|--list-pages';
        $probe = 'compose: -f|docker-compose.test.yml|-f|overlay.yml|run|--rm|--no-deps|-T|e2e-runner|sh|-c';
        $second = 'list: exec|-T|-e|PLAYWRIGHT_BASE_URL=http://tenant.test:9502|-e|PLAYWRIGHT_PUBLIC_URL=https://tenant.example|app|php|vendor/bin/semitexa|ai:verify|--changed|--list-pages';
        yield 'the runner names its URLs' => ['/pricing', "printf 'urls\\nhttp://tenant.test:9502\\nhttps://tenant.example\\n'", [
            $list, 'context', $probe, $second, 'pages: /pricing (runner) 0 urls:http://tenant.test:9502 https://tenant.example',
        ]];
        // verify:accept-test-change asking again failing now opens no page: the first list was planned for the app's URLs, the browser would open the runner's (review, installer#160)
        yield 'asking again fails: no page is opened, and the note says why' => ['/pricing', "printf 'urls\\nhttp://tenant.test:9502\\nhttps://tenant.example\\n'", [
            $list, 'context', $probe, $second, 'pages:  3 urls:http://tenant.test:9502 https://tenant.example',
            "note: asking the app again with the runner's URLs (http://tenant.test:9502) failed (ai:verify --list-pages exited 3): no page was opened, rather than pages planned for another host",
        ], 'fail-second'];
        yield 'the runner names an empty one' => ['/pricing', "printf 'urls\\nhttp://localhost:9502\\n\\n'", [
            $list, 'context', $probe,
            'list: exec|-T|-e|PLAYWRIGHT_BASE_URL=http://localhost:9502|-e|PLAYWRIGHT_PUBLIC_URL=|app|php|vendor/bin/semitexa|ai:verify|--changed|--list-pages',
            'pages: /pricing (runner) 0 urls:http://localhost:9502 ',
        ]];
        yield 'the runner cannot be asked: the app\'s list stands' => ['/pricing', 'return 1', [$list, 'context', $probe, 'pages: /pricing 0 urls:']];
        yield 'the runner prints something else' => ['/pricing', "printf 'pulling image\\n'", [$list, 'context', $probe, 'pages: /pricing 0 urls:']];
        yield 'no page: the runner is not started' => ['', "printf 'urls\\nx\\n\\n'", [$list, 'pages:  0 urls:']];
    }

    /**
     * Reviews dev#397, installer#160 (tk-page-check-list-pages-gets-runner-base-url): once the app names
     * pages, the e2e-runner is asked, in the page check's compose context and overlays, for the URLs it
     * opens, and the list is asked again with them; with no page the runner is never started.
     *
     * @param list<string> $expected
     */
    #[DataProvider('runnerAnswers')]
    public function test_the_page_list_is_asked_with_the_runner_s_own_urls(string $pages, string $runner, array $expected, string $mode = ''): void
    {
        $bin = $this->bin();
        self::assertSame(1, preg_match('/^        _vurls_ok=""\n.*?^            done\n.*?^        fi\n.*?^        fi\n/ms', $bin, $block), 'the list and runner block, and what a failed list leaves');
        self::assertSame(2, substr_count($bin, '${_vurls_ok:+-e} ${_vurls_ok:+"PLAYWRIGHT_BASE_URL=$_vbase"} ${_vurls_ok:+-e} ${_vurls_ok:+"PLAYWRIGHT_PUBLIC_URL=$_vpublic"} app php'), 'both list calls');
        self::assertSame(1, preg_match('/run --rm --no-deps -T \\\\\n\s+\$\{_vurls_ok:\+-e\} \$\{_vurls_ok:\+"PLAYWRIGHT_BASE_URL=\$_vbase"\} \$\{_vurls_ok:\+-e\} \$\{_vurls_ok:\+"PLAYWRIGHT_PUBLIC_URL=\$_vpublic"\} \\\\\n\s+-e PAGE_CHECK_PAGES=/', $bin), 'the browser opens the URLs the list was planned for');

        $root = sys_get_temp_dir() . '/page-check-launcher-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor/semitexa/dev/resources/page-check', 0700, true);
        touch($root . '/vendor/semitexa/dev/resources/page-check/playwright.config.ts');
        $log = $root . '/calls.log';
        $sh = implode("\n", [
            'record() { _r="$1"; shift; _l=""; for a in "$@"; do _l="${_l:+$_l|}$a"; done; printf "%s: %s\n" "$_r" "$_l" >> "$LOG"; }',
            'env_export_compose_context() { printf "context\n" >> "$LOG"; }',
            'agent_env_args() { :; }',
            'fake_compose() { [ "$#" -ge 2 ] && set -- "$@"; record compose "$@"; ' . $runner . '; }',
            // The second list call answers with what the runner's URLs give, or fails when the case says so.
            'run_compose() { record list "$@"; case "$*" in *PLAYWRIGHT_BASE_URL=*) [ "$MODE" = fail-second ] && return 3; printf "%s (runner)" "$PAGES" ;; *) printf "%s" "$PAGES" ;; esac; }',
            'set -- --changed',
            '_vcompose=fake_compose; _voverlays="-f docker-compose.test.yml -f overlay.yml"; _vstdin=""; _vdir="$PROJECT_ROOT"; _vpages=""; _vpages_rc=0',
            '_vpcfg="vendor/semitexa/dev/resources/page-check/playwright.config.ts"',
            $block[0],
            // verify:accept-test-change each case now also pins whether the runner's URLs go to the browser (review, installer#160)
            'printf "pages: %s %s urls:%s\n" "$_vpages" "$_vpages_rc" "${_vurls_ok:+$_vbase $_vpublic}" >> "$LOG"',
            '[ -f "$_vdir/pages.txt" ] && sed "s/^/note: /" "$_vdir/pages.txt" >> "$LOG"; :',
        ]);
        shell_exec(sprintf('env -i PATH=/usr/bin:/bin PROJECT_ROOT=%s LOG=%s PAGES=%s MODE=%s sh -c %s 2>&1', escapeshellarg($root), escapeshellarg($log), escapeshellarg($pages), escapeshellarg($mode), escapeshellarg($sh)));
        $calls = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
        $calls = array_map(static fn (string $c): string => (string) preg_replace('/\|sh\|-c\|.*$/', '|sh|-c', $c), $calls);
        foreach ([$log, $root . '/pages.txt', $root . '/vendor/semitexa/dev/resources/page-check/playwright.config.ts'] as $file) {
            @unlink($file);
        }
        foreach (['/vendor/semitexa/dev/resources/page-check', '/vendor/semitexa/dev/resources', '/vendor/semitexa/dev', '/vendor/semitexa', '/vendor', ''] as $dir) {
            rmdir($root . $dir);
        }

        self::assertSame($expected, $calls);
    }

    /**
     * Review, installer#161: the export of .env gives its text as it stands, where Compose expands it, so a
     * value of .env passed on by name replaced the right one the service had. Only the caller's own account
     * is passed on, and never a half of it.
     *
     * @param array<string, string> $caller
     */
    #[DataProvider('accounts')]
    public function test_only_the_caller_s_whole_account_is_passed_on(array $caller, string $expected): void
    {
        self::assertSame(1, preg_match('/^env_export_with_account\(\) \{\n.*?^\}\n/ms', $this->bin(), $account));
        self::assertSame(1, preg_match('/^            \(\n                env_export_with_account\n.*?^            \) > /ms', $this->bin(), $block));
        $sh = implode("\n", [
            'env_export_compose_context() { export CMS_E2E_EMAIL=file@site.test CMS_E2E_PASSWORD=\'${NOT_EXPANDED}\'; }',
            'fake_compose() { _by=""; for a in "$@"; do case "$a" in CMS_*) _by="$_by $a" ;; esac; case "$a" in *S3cret*) echo "on the command line" ;; esac; done; echo "by name:$_by"; [ -z "$_by" ] || echo "$CMS_E2E_EMAIL $CMS_E2E_PASSWORD"; }',
            '_vcompose=fake_compose; _voverlays=""; _vurls_ok=""; _vpages=/a; _vrun=1; _vpcfg=c',
            $account[0],
            substr($block[0], 0, -strlen(' > ')),
        ]);
        $env = implode(' ', array_map(static fn (string $k, string $v): string => escapeshellarg("{$k}={$v}"), array_keys($caller), $caller));

        self::assertSame($expected, trim((string) shell_exec(sprintf('env -i PATH=/usr/bin:/bin %s sh -c %s 2>&1', $env, escapeshellarg($sh)))));
    }

    /**
     * The app plans the pages and has to know that a protected one can be opened: it is told there is an
     * account, never which one (tk-verify-opens-pages-that-answer-401).
     *
     * @param array<string, string> $caller
     */
    #[DataProvider('accounts')]
    public function test_the_app_is_told_of_the_caller_s_whole_account_and_not_the_account(array $caller, string $byName): void
    {
        self::assertSame(1, preg_match('/^agent_env_args\(\) \{\n.*?^\}\n/ms', $this->bin(), $function));
        $env = implode(' ', array_map(static fn (string $k, string $v): string => escapeshellarg("{$k}={$v}"), array_keys($caller), $caller));

        $told = trim((string) shell_exec(sprintf('env -i PATH=/usr/bin:/bin SEMITEXA_AI_TRACE_ID=t-1 %s sh -c %s 2>&1', $env, escapeshellarg($function[0] . 'agent_env_args'))));

        self::assertSame('-e SEMITEXA_AI_TRACE_ID=t-1' . ($byName === 'by name:' ? '' : ' -e SEMITEXA_VERIFY_ACCOUNT=1'), $told);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function accounts(): iterable
    {
        yield 'the caller gives one' => [['CMS_E2E_EMAIL' => 'me@site.test', 'CMS_E2E_PASSWORD' => 'S3cret "$x'], "by name: CMS_E2E_EMAIL CMS_E2E_PASSWORD\nme@site.test S3cret \"\$x"];
        yield 'only .env has one' => [[], 'by name:'];
        yield 'half of one' => [['CMS_E2E_EMAIL' => 'me@site.test'], 'by name:'];
    }

    /** REGRESSION (reviews update#77, installer#73): a proxy note or a blank line on stdout read as one more path. */
    public function test_a_list_call_keeps_stdout_to_paths(): void
    {
        $bin = $this->bin();

        self::assertStringContainsString('info() { printf "%s[INFO]%s  %s\n" "$C_CYAN" "$C_RESET" "$*" >&2; }', $bin);
        self::assertStringContainsString("grep -v '^[[:space:]]*$'", $bin);
    }
}
