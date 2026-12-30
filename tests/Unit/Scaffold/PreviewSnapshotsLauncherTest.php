<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * tk-preview-visual-snapshots: bin/semitexa preview:snapshots, which has the e2e-runner take the pages of a change
 * before it and after it. The pictures themselves are semitexa/dev's (tests/E2E/page-snapshots.spec.ts there). The
 * launcher's own functions run here, with a compose, an app and a list of pages that are made up.
 */
final class PreviewSnapshotsLauncherTest extends TestCase
{
    private const CONFIG = 'vendor/semitexa/dev/resources/page-check/snapshots.config.ts';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/preview-snapshots-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/' . dirname(self::CONFIG), 0o700, true);
        touch($this->root . '/' . self::CONFIG);
    }

    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function both_sides_are_taken_one_after_the_other_and_older_pictures_go_first(): void
    {
        $this->taken('spring', 'index.json');
        $this->taken('winter', 'index.json');

        [$status, $calls] = $this->runLauncher(['--before=http://old:9502', '--after', '--page=/prices', '--page=shop.example/rooms/1?day=mon', '--name=spring']);

        $pages = "/prices\n/rooms/1?day=mon\tshop.example\n";
        self::assertSame(0, $status);
        self::assertSame([$this->browser('before', 'http://old:9502', $pages, 'spring'), $this->browser('after', '', $pages, 'spring')], $calls);
        self::assertFileDoesNotExist($this->root . '/var/run/preview-snapshots/spring/index.json');
        self::assertDirectoryExists($this->root . '/var/run/preview-snapshots/spring');
        self::assertFileExists($this->root . '/var/run/preview-snapshots/winter/index.json', 'the pictures of another change');
    }

    #[Test]
    public function the_later_side_alone_takes_the_pages_of_the_earlier_one(): void
    {
        [$status, $calls, $said] = $this->runLauncher(['--after=https://new.example']);
        self::assertSame([1, []], [$status, $calls]);
        self::assertStringContainsString("Nothing was taken before as 'change'", $said);

        $this->taken('change', 'index.json');
        [$status, $calls] = $this->runLauncher(['--after=https://new.example']);
        self::assertSame([0, [$this->browser('after', 'https://new.example', '', 'change')]], [$status, $calls]);
        self::assertFileExists($this->root . '/var/run/preview-snapshots/change/index.json');
    }

    #[Test]
    public function with_no_page_named_the_app_is_asked_which_pages_show_the_change(): void
    {
        [$status, $calls] = $this->runLauncher(['--before', '--git-ref=origin/main', '--files=a b.twig'], 'LIST=/prices');
        self::assertSame(0, $status);
        self::assertSame(['list: --git-ref=origin/main|--files=a b.twig|--list-pages', $this->browser('before', '', '/prices', 'change')], $calls);

        $this->taken('change', 'index.json');
        [$status, $calls, $said] = $this->runLauncher(['--before'], 'LIST=');
        self::assertSame([1, ['list: --list-pages']], [$status, $calls]);
        self::assertStringContainsString('Name the pages: --page=/prices', $said);
        self::assertFileExists($this->root . '/var/run/preview-snapshots/change/index.json', 'nothing is taken, so nothing goes');

        [$status, $calls, $said] = $this->runLauncher(['--before'], 'LIST_STATUS=4 LIST=/prices');
        self::assertSame([1, ['list: --list-pages']], [$status, $calls]);
        self::assertStringContainsString('Asking the app which pages show this change failed', $said);
    }

    /** @param list<string> $arguments */
    #[Test]
    #[TestWith([['--before', '--name=../../etc']])]
    #[TestWith([['--before', '--name=']])]
    #[TestWith([['--before', '--name=.']])]
    #[TestWith([['--before', '--name=a b']])]
    #[TestWith([['--before', "--name=a\nb"]])]
    #[TestWith([['--before=old:9502']])]
    #[TestWith([['--before=file:///etc/passwd']])]
    #[TestWith([['--after=http://']])]
    #[TestWith([['--before', '--page=prices']])]
    #[TestWith([['--before', '--json']])]
    #[TestWith([['--page=/prices']])]
    public function what_it_cannot_take_is_said_and_nothing_is_touched(array $arguments): void
    {
        $this->taken('change', 'index.json');
        $before = $this->files();

        [$status, $calls, $said] = $this->runLauncher($arguments, 'LIST=/prices');

        self::assertSame([2, []], [$status, $calls]);
        self::assertStringContainsString('ERROR', $said);
        self::assertSame($before, $this->files());
    }

    #[Test]
    public function without_a_running_app_or_a_dev_package_that_can_it_says_so(): void
    {
        [$status, $calls, $said] = $this->runLauncher(['--before', '--page=/'], 'RUNNING=1');
        self::assertSame([1, []], [$status, $calls]);
        self::assertStringContainsString('bin/semitexa server:start', $said);

        unlink($this->root . '/' . self::CONFIG);
        [$status, $calls, $said] = $this->runLauncher(['--before', '--page=/']);
        self::assertSame([1, []], [$status, $calls]);
        self::assertStringContainsString(self::CONFIG . ' is missing', $said);
    }

    #[Test]
    public function a_side_that_fails_is_told_by_the_exit_and_the_other_one_is_taken_all_the_same(): void
    {
        [$status, $calls] = $this->runLauncher(['--before', '--after', '--page=/'], 'FAILS=before');
        self::assertSame(3, $status);
        self::assertCount(2, $calls);
    }

    /** Named and never given on a command line, where everybody on the machine reads it. */
    #[Test]
    public function an_account_of_the_callers_own_goes_whole_or_not_at_all(): void
    {
        $whole = $this->runLauncher(['--before', '--page=/'], 'CMS_E2E_EMAIL=me@example.test CMS_E2E_PASSWORD=not-a-real-one')[1];
        self::assertSame([str_replace('|e2e-runner|', '|-e|CMS_E2E_EMAIL|-e|CMS_E2E_PASSWORD|e2e-runner|', $this->browser('before', '', "/\n", 'change')) . ' as me@example.test'], $whole);
        $half = $this->runLauncher(['--before', '--page=/'], 'CMS_E2E_EMAIL=me@example.test')[1];
        self::assertSame([$this->browser('before', '', "/\n", 'change')], $half);
    }

    #[Test]
    public function it_is_listed_and_explains_itself_without_the_app(): void
    {
        self::assertStringContainsString('    preview:snapshots) cmd_preview_snapshots "$@" ;;', self::script());
        self::assertStringContainsString('                    preview:snapshots) preview_snapshots_usage ;;', self::script());
        self::assertStringContainsString('"preview:snapshots"      "Pictures', self::script());
    }

    private function browser(string $side, string $address, string $pages, string $name): string
    {
        return 'compose: -f|docker-compose.yml|-f|docker-compose.test.yml|run|--rm|--no-deps|-T|-e|SNAPSHOT_SIDE=' . $side . '|-e|SNAPSHOT_URL=' . $address
            . '|-e|SNAPSHOT_PAGES=' . str_replace("\n", '⏎', rtrim($pages, "\n") . (str_ends_with($pages, "\n") ? "\n" : '')) . '|-e|SNAPSHOT_OUT=/var/www/html/var/run/preview-snapshots/' . $name
            . '|e2e-runner|npx|--no-install|playwright|test|--config=' . self::CONFIG;
    }

    private function taken(string $name, string $file): void
    {
        @mkdir($this->root . '/var/run/preview-snapshots/' . $name, 0o700, true);
        file_put_contents($this->root . '/var/run/preview-snapshots/' . $name . '/' . $file, '{"pages":[]}');
    }

    private function files(): string
    {
        return (string) shell_exec('cd ' . escapeshellarg($this->root) . ' && find . | sort');
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, list<string>, string} its exit, what it called, what it said
     */
    private function runLauncher(array $arguments, string $environment = ''): array
    {
        $log = $this->root . '.log';
        $shell = implode("\n", [
            'record() { _r="$1"; shift; _l=""; for a in "$@"; do _l="${_l:+$_l|}$a"; done; printf "%s: %s" "$_r" "$_l" | tr "\n" "%" | sed "s/%/⏎/g" >> "$LOG"; }',
            'error() { echo "ERROR $*" >&2; }; info() { echo "INFO $*"; }',
            'has_compose() { return 0; }; is_app_running() { return "${RUNNING:-0}"; }',
            'compose_bin() { printf fake_compose; }; test_compose_overlays() { printf "%s" "-f docker-compose.yml -f docker-compose.test.yml"; }',
            // What it reads of .env must not take the place of the caller's own.
            'env_export_compose_context() { CMS_E2E_EMAIL=env@example.test; CMS_E2E_PASSWORD=from-env; }',
            'fake_compose() { record compose "$@"; case "$*" in *CMS_E2E_EMAIL*) printf " as %s" "$CMS_E2E_EMAIL" >> "$LOG" ;; esac; echo >> "$LOG"; case "$*" in *"SNAPSHOT_SIDE=${FAILS:-none}"*) return 3 ;; esac; }',
            'cmd_ai_verify() { record list "$@"; echo >> "$LOG"; printf "%s\n" "${LIST:-}"; return "${LIST_STATUS:-0}"; }',
            self::function('preview_snapshots_usage'), self::function('env_export_with_account'), self::function('cmd_preview_snapshots'),
            'cmd_preview_snapshots "$@"; echo "exit $?"',
        ]);
        file_put_contents($log, '');
        $said = (string) shell_exec(sprintf('env -i PATH=/usr/bin:/bin PROJECT_ROOT=%s LOG=%s %s sh -c %s sh %s 2>&1', escapeshellarg($this->root), escapeshellarg($log), $environment, escapeshellarg($shell), implode(' ', array_map(escapeshellarg(...), $arguments))));
        $calls = array_values(array_filter(explode("\n", (string) file_get_contents($log)), static fn (string $line): bool => $line !== ''));
        unlink($log);
        self::assertSame(1, preg_match('/^exit (\d+)$/m', $said, $exit), $said);

        return [(int) $exit[1], $calls, $said];
    }

    private static function function(string $name): string
    {
        self::assertSame(1, preg_match('/^' . preg_quote($name, '/') . '\(\) \{\n.*?^\}\n/ms', self::script(), $body), $name);

        return $body[0];
    }

    private static function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold' . '/bin/semitexa');
    }
}
