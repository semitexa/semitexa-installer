<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `install --essential` makes a light project (semitexa/essential), and nothing
 * else changes: without the option a project is the full set, as before.
 *
 * The scripts run as they ship, with /app, /installer and the container's paths
 * turned into directories of this test, and with a composer that only writes
 * down what it was asked.
 */
final class TheLightSetIsAChoiceTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/light-set-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/app', 0o777, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    #[Test]
    public function the_option_writes_the_light_settings_before_the_first_start(): void
    {
        $output = $this->install('--essential');

        $settings = (string) file_get_contents(self::package() . '/commands/essential.env');
        $env = (string) file_get_contents($this->tmp . '/app/.env');
        self::assertSame($settings, file_get_contents($this->tmp . '/app/.env.essential'), 'the committed copy');
        self::assertStringContainsString("\nSEMITEXA_SKELETON=essential\n", $env);
        self::assertStringEndsWith($settings, $env, 'the containers of the first start are chosen by .env');
        self::assertMatchesRegularExpression('/^SEMITEXA_APP_ID=/m', $env);
        self::assertStringContainsString('Semitexa Essential: installation complete', $output);
    }

    #[Test]
    public function without_the_option_the_project_is_the_full_set(): void
    {
        $output = $this->install('');

        self::assertFileDoesNotExist($this->tmp . '/app/.env.essential');
        preg_match_all('/^([A-Z_]+)=/m', (string) file_get_contents($this->tmp . '/app/.env'), $set);
        self::assertSame(['SEMITEXA_APP_ID'], $set[1], 'nothing but the app id');
        self::assertStringContainsString('Semitexa Ultimate: installation complete', $output);
    }

    #[Test]
    public function installing_again_keeps_the_projects_own_light_settings(): void
    {
        file_put_contents($this->tmp . '/app/.env.essential', "DB_DRIVER=sqlite\nSWOOLE_WORKER_NUM=2\n");
        $this->install('--essential --force');

        self::assertStringEndsWith("DB_DRIVER=sqlite\nSWOOLE_WORKER_NUM=2\n", (string) file_get_contents($this->tmp . '/app/.env'));
    }

    #[Test]
    public function the_first_start_fetches_the_skeleton_env_names(): void
    {
        self::assertSame('semitexa/essential', $this->bootstrap(['SEMITEXA_SKELETON' => 'essential']));
        self::assertSame('semitexa/essential 2027.01.05.1000', $this->bootstrap(['SEMITEXA_SKELETON' => 'essential', 'SEMITEXA_ESSENTIAL_VERSION' => '2027.01.05.1000', 'SEMITEXA_ULTIMATE_VERSION' => '2026.12.31.0130']));
        self::assertSame('semitexa/ultimate', $this->bootstrap([]), 'as before');
        self::assertSame('semitexa/ultimate 2026.12.31.0130', $this->bootstrap(['SEMITEXA_ULTIMATE_VERSION' => '2026.12.31.0130', 'SEMITEXA_ESSENTIAL_VERSION' => '2027.01.05.1000']));
    }

    #[Test]
    public function a_skeleton_nobody_ships_is_refused_before_composer_is_asked(): void
    {
        self::assertStringContainsString('SEMITEXA_SKELETON is ultimate or essential, not lite', $this->bootstrap(['SEMITEXA_SKELETON' => 'lite']));
    }

    #[Test]
    public function a_project_that_is_here_starts_whatever_the_setting_says(): void
    {
        mkdir($this->tmp . '/project/vendor', 0o777, true);
        file_put_contents($this->tmp . '/project/composer.json', '{}');
        file_put_contents($this->tmp . '/project/vendor/autoload.php', '<?php');

        self::assertStringContainsString('already bootstrapped', $this->bootstrap(['SEMITEXA_SKELETON' => 'lite']));
    }

    #[Test]
    public function a_clone_gets_its_env_from_the_committed_settings(): void
    {
        file_put_contents($this->tmp . '/app/.env.default', "DB_DRIVER=mysql\n");
        file_put_contents($this->tmp . '/app/.env.essential', "DB_DRIVER=sqlite\n");

        self::assertSame(['INFO Made .env from .env.essential: this project runs on SQLite and Redis.', 'driver=sqlite'], $this->reconcile());
        self::assertSame("DB_DRIVER=sqlite\n", file_get_contents($this->tmp . '/app/.env'));
    }

    #[Test]
    public function an_env_that_is_here_is_never_written_over(): void
    {
        file_put_contents($this->tmp . '/app/.env.default', "DB_DRIVER=mysql\n");
        file_put_contents($this->tmp . '/app/.env.essential', "DB_DRIVER=sqlite\n");
        file_put_contents($this->tmp . '/app/.env', "DB_DRIVER=mysql\nDB_HOST=db\n");
        self::assertSame(['driver=mysql'], $this->reconcile());

        unlink($this->tmp . '/app/.env');
        symlink('/nowhere/shared.env', $this->tmp . '/app/.env');
        self::assertSame(['driver=mysql'], $this->reconcile(), 'a link this machine cannot follow is still the project\'s');
        self::assertTrue(is_link($this->tmp . '/app/.env'));
    }

    #[Test]
    public function a_project_of_the_full_set_gets_no_env_of_its_own(): void
    {
        file_put_contents($this->tmp . '/app/.env.default', "DB_DRIVER=mysql\n");

        self::assertSame(['driver=mysql'], $this->reconcile());
        self::assertFileDoesNotExist($this->tmp . '/app/.env');
    }

    /** A project on SQLite keeps its data in the project's directory: `git add .` must not take it (review, essential#1). */
    #[Test]
    public function the_data_of_a_site_stays_out_of_git(): void
    {
        $project = $this->tmp . '/app';
        copy(self::package() . '/scaffold/.gitignore', $project . '/.gitignore');
        mkdir($project . '/var/database', 0o777, true);
        mkdir($project . '/var/ledger', 0o777, true);
        foreach (['var/database/semitexa.sqlite', 'var/database/semitexa.sqlite-wal', 'var/ledger/ledger.sqlite', '.env', '.env.essential'] as $file) {
            file_put_contents($project . '/' . $file, 'x');
        }
        exec('cd ' . escapeshellarg($project) . ' && git init -q . && git add . 2>/dev/null && git ls-files', $added);

        self::assertSame(['.env.essential', '.gitignore'], $added);
    }

    private static function package(): string
    {
        return dirname(__DIR__, 3);
    }

    private function install(string $options): string
    {
        $script = strtr((string) file_get_contents(self::package() . '/commands/install.sh'), [
            '/installer/' => self::package() . '/',
            '/app' => $this->tmp . '/app',
        ]);
        file_put_contents($this->tmp . '/install.sh', $script);
        exec('sh ' . escapeshellarg($this->tmp . '/install.sh') . ' ' . $options . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return implode("\n", $output);
    }

    /**
     * The setup service's command, run in an empty directory unless the test filled it.
     *
     * @param array<string, string> $env
     * @return string the package and version composer was asked for, or what the bootstrap said
     */
    private function bootstrap(array $env): string
    {
        $compose = (string) file_get_contents(self::package() . '/scaffold/docker-compose.yml');
        self::assertSame(1, preg_match('/^  setup:\n.*?^      - -euc\n      - \|\n(.*?)^    restart: "no"$/ms', $compose, $match));
        $project = $this->tmp . '/project';
        $kept = is_dir($project);
        if (!$kept) {
            mkdir($project);
        }
        $script = strtr((string) preg_replace('/^ {8}/m', '', $match[1]), [
            '$$' => '$',
            '/var/www/html' => $project,
            '/tmp/semitexa-bootstrap' => $this->tmp . '/skeleton',
        ]);
        file_put_contents($this->tmp . '/setup.sh', $script);

        $bin = $this->tmp . '/bin';
        if (!is_dir($bin)) {
            mkdir($bin);
        }
        file_put_contents($bin . '/composer', <<<'SH'
            #!/bin/sh
            if [ "$1" = create-project ]; then
                _name=$2; _dir=$3; _version=''
                case "$4" in --*) ;; *) _version=" $4" ;; esac
                printf '%s%s' "$_name" "$_version" > "$ASKED"
                mkdir -p "$_dir" && echo '{}' > "$_dir/composer.json"
            fi
            SH);
        chmod($bin . '/composer', 0o755);

        $asked = $this->tmp . '/asked';
        $variables = '';
        foreach ($env + ['ASKED' => $asked, 'SEMITEXA_GIT_INIT' => '0'] as $name => $value) {
            $variables .= $name . '=' . escapeshellarg($value) . ' ';
        }
        exec('env -u SEMITEXA_SKELETON ' . $variables . 'PATH=' . escapeshellarg($bin) . ':"$PATH" sh -eu ' . escapeshellarg($this->tmp . '/setup.sh') . ' 2>&1', $output);
        $result = is_file($asked) ? (string) file_get_contents($asked) : implode("\n", $output);
        if (is_file($asked)) {
            unlink($asked);
        }
        if (!$kept) {
            exec('rm -rf ' . escapeshellarg($project));
        }

        return $result;
    }

    /** @return list<string> what local_app_reconcile() said, and the driver a start would read then */
    private function reconcile(): array
    {
        $launcher = (string) file_get_contents(self::package() . '/scaffold/bin/semitexa');
        $functions = '';
        foreach (['env_merged_lines', 'env_val', 'local_app_reconcile'] as $function) {
            self::assertSame(1, preg_match('/^' . $function . '\(\) \{\n.*?^\}$/ms', $launcher, $match), $function);
            $functions .= $match[0] . "\n";
        }
        $script = 'set -e; PROJECT_ROOT=' . escapeshellarg($this->tmp . '/app') . "\n"
            . 'info() { printf "INFO %s\n" "$*"; }; warn() { printf "WARN %s\n" "$*"; }' . "\n"
            // Past the seeding nothing of this machine's registry is touched.
            . 'router_lock_acquire() { echo "driver=$(env_val DB_DRIVER)"; exit 0; }' . "\n"
            . $functions . "local_app_reconcile\n";
        file_put_contents($this->tmp . '/reconcile.sh', $script);
        exec('sh ' . escapeshellarg($this->tmp . '/reconcile.sh') . ' 2>&1', $output);

        return array_values(array_filter($output, static fn (string $line): bool => $line !== ''));
    }
}
