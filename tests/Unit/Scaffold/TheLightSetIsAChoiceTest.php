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
        self::assertSame(['SEMITEXA_APP_ID', 'HTTP_IMAGE', 'CLI_MEMORY_LIMIT'], $set[1], 'the app id, and what a project from before this does not have');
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
    public function installing_again_over_a_light_project_keeps_it_light(): void
    {
        $this->install('--essential');
        $output = $this->install('--force');

        self::assertStringContainsString("\nSEMITEXA_SKELETON=essential\n", (string) file_get_contents($this->tmp . '/app/.env'), 'its .env is written anew, and must not be the full set\'s');
        self::assertStringContainsString('Semitexa Essential: installation complete', $output);
    }

    /**
     * Whichever command comes first in a clone: orm:sync before server:start made
     * the tables in MySQL, and the start then looked for them in SQLite.
     */
    #[Test]
    public function a_clone_gets_its_env_before_any_command_starts_something(): void
    {
        foreach (['orm:sync', 'test:run --filter X', 'server:restart', 'sh -c true'] as $command) {
            $this->cloneOfALightProject();
            [, $output, $calls] = $this->launcher($command);

            self::assertStringContainsString('Made .env from .env.essential', $output, $command);
            self::assertStringStartsWith((string) file_get_contents(self::package() . '/commands/essential.env'), (string) file_get_contents($this->tmp . '/app/.env'), $command);
            // `down` names every file, to remove what an earlier start left; the rest start or use services.
            $starts = implode("\n", preg_grep('/ (up|run|exec|build) /', explode("\n", $calls)) ?: []);
            self::assertStringContainsString('docker-compose.redis.yml', $starts, $command);
            self::assertStringNotContainsString('docker-compose.mysql.yml', $starts, $command);
            self::assertStringNotContainsString('docker-compose.nats.yml', $starts, $command);
            self::assertSame(['.env', '.env.default', '.env.essential'], array_map('basename', glob($this->tmp . '/app/.env*') ?: []), $command . ': no copy left beside it');
        }
    }

    #[Test]
    public function what_it_says_about_env_is_not_in_the_commands_own_output(): void
    {
        $this->cloneOfALightProject();
        [, $output] = $this->launcher('orm:status --json', '2>/dev/null');

        self::assertSame("the command's answer", $output);
        self::assertFileExists($this->tmp . '/app/.env');
    }

    #[Test]
    public function a_command_that_only_shows_something_writes_nothing(): void
    {
        foreach (['help', 'list', '--help'] as $command) {
            $this->cloneOfALightProject();
            [$exit] = $this->launcher($command);

            self::assertSame(0, $exit, $command);
            self::assertFileDoesNotExist($this->tmp . '/app/.env', $command);
        }
    }

    #[Test]
    public function settings_that_cannot_be_copied_stop_the_command(): void
    {
        $this->cloneOfALightProject();
        // As a full disk or a file nobody may read: the tests may run as root, who reads everything.
        file_put_contents($this->tmp . '/bin/cp', "#!/bin/sh\nexit 1\n");
        chmod($this->tmp . '/bin/cp', 0o755);
        [$exit, $output, $calls] = $this->launcher('orm:sync');

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('Could not make .env from .env.essential', $output);
        self::assertSame('', $calls, 'nothing is started: on MySQL it would have made the tables there');
        self::assertFileDoesNotExist($this->tmp . '/app/.env');
    }

    /** GNU's mv -n fails where the file appeared meanwhile, busybox's does not: neither is a failure here. */
    #[Test]
    public function an_env_another_command_made_meanwhile_is_taken(): void
    {
        foreach ([1, 0] as $exitOfMv) {
            $this->cloneOfALightProject();
            file_put_contents($this->tmp . '/bin/mv', "#!/bin/sh\nprintf 'DB_DRIVER=sqlite\\nTHEIRS=1\\n' > .env\nexit {$exitOfMv}\n");
            chmod($this->tmp . '/bin/mv', 0o755);
            [$exit, $output, $calls] = $this->launcher('orm:sync');

            self::assertSame(0, $exit, $output);
            self::assertStringContainsString('orm:sync', $calls);
            self::assertStringContainsString("the command's answer", $output);
            self::assertStringNotContainsString('.env.essential', $output, 'nothing was made here, and nothing went wrong');
            self::assertSame("DB_DRIVER=sqlite\nTHEIRS=1\n", file_get_contents($this->tmp . '/app/.env'));
            self::assertSame(['.env', '.env.default', '.env.essential'], array_map('basename', glob($this->tmp . '/app/.env*') ?: []));
        }
    }

    #[Test]
    public function an_env_that_is_here_is_never_written_over(): void
    {
        $this->cloneOfALightProject();
        file_put_contents($this->tmp . '/app/.env', "DB_DRIVER=mysql\nDB_HOST=db\n");
        $this->launcher('orm:sync');
        self::assertSame("DB_DRIVER=mysql\nDB_HOST=db\n", file_get_contents($this->tmp . '/app/.env'));

        unlink($this->tmp . '/app/.env');
        symlink('/nowhere/shared.env', $this->tmp . '/app/.env');
        $this->launcher('orm:sync');
        self::assertTrue(is_link($this->tmp . '/app/.env'), 'a link this machine cannot follow is still the project\'s');
    }

    #[Test]
    public function a_project_of_the_full_set_gets_no_env_of_its_own(): void
    {
        $this->cloneOfALightProject();
        unlink($this->tmp . '/app/.env.essential');
        [, , $calls] = $this->launcher('orm:sync');

        self::assertFileDoesNotExist($this->tmp . '/app/.env');
        self::assertStringContainsString('docker-compose.mysql.yml', $calls, 'as before');
    }

    /** On SQLite the database is a file: the tests had the site's own (review, installer#170). */
    #[Test]
    public function tests_run_on_a_database_file_of_their_own(): void
    {
        self::assertMatchesRegularExpression(
            '#^  phpunit:\n(?:(?!^  \S).*\n)*?      DB_SQLITE_PATH: \$\{DB_TEST_SQLITE_PATH:-var/database/semitexa_test\.sqlite\}$#m',
            (string) file_get_contents(self::package() . '/scaffold/docker-compose.test.yml'),
        );

        $this->cloneOfALightProject();
        @mkdir($this->tmp . '/app/var/database', 0o777, true);
        file_put_contents($this->tmp . '/app/var/database/shop.sqlite', 'the site');
        symlink('shop.sqlite', $this->tmp . '/app/var/database/link.sqlite');
        foreach (['./var/database/shop.sqlite', 'var//database/shop.sqlite', '/var/www/html/var/database/shop.sqlite', 'var/run/../database/./shop.sqlite', '../html/var/database/shop.sqlite', 'var/database/link.sqlite'] as $same) {
            @unlink($this->tmp . '/calls');
            file_put_contents($this->tmp . '/app/.env', "DB_DRIVER=sqlite\nDB_SQLITE_PATH=var/database/shop.sqlite\nDB_TEST_SQLITE_PATH={$same}\n");
            // What the caller exports does not reach the containers past .env, so it must not reach the check.
            [$exit, $output, $calls] = $this->launcher('test:run --filter X', '2>&1', 'DB_TEST_SQLITE_PATH=var/database/other.sqlite');

            self::assertSame(1, $exit, $output);
            self::assertStringContainsString('are the same file', $output, $same);
            self::assertStringNotContainsString('phpunit', $calls, 'refused before the first write');
        }

        // The site's own path is read from the .env files alone: an exported one must not hide its default.
        file_put_contents($this->tmp . '/app/.env', "DB_DRIVER=sqlite\nDB_TEST_SQLITE_PATH=var/database/semitexa.sqlite\n");
        [$exit, $output] = $this->launcher('test:run --filter X', '2>&1', 'DB_SQLITE_PATH=var/database/other.sqlite');
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('are the same file', $output);

        file_put_contents($this->tmp . '/app/.env', "DB_DRIVER=sqlite\nDB_SQLITE_PATH=var/database/shop.sqlite\n");
        [, , $calls] = $this->launcher('test:run --filter X');
        self::assertStringContainsString('vendor/bin/phpunit', $calls, 'the default is another file');

        // A file beside the project in the container only sounds like the project's own.
        @unlink($this->tmp . '/calls');
        file_put_contents($this->tmp . '/app/.env', "DB_DRIVER=sqlite\nDB_SQLITE_PATH=/var/database/shop.sqlite\nDB_TEST_SQLITE_PATH=var/database/shop.sqlite\n");
        [, , $calls] = $this->launcher('test:run --filter X');
        self::assertStringContainsString('vendor/bin/phpunit', $calls, 'another file, of the same name');
    }

    /** A project in /var/www has the container's own path inside its root. */
    #[Test]
    public function the_containers_path_is_read_before_this_machines(): void
    {
        self::assertSame(1, preg_match('/^project_file_name\(\) \{\n.*?^\}/ms', (string) file_get_contents(self::package() . '/scaffold/bin/semitexa'), $function));
        foreach (['/var/www/html/var/shop.sqlite', '/var/www/./html/var/shop.sqlite', '/var/www//html/var/shop.sqlite', '/var/www/var/shop.sqlite', 'var/shop.sqlite'] as $file) {
            self::assertSame('/var/www/html/var/shop.sqlite', shell_exec('sh -c ' . escapeshellarg('PROJECT_ROOT=/var/www; ' . $function[0] . '; project_file_name ' . $file)), $file);
        }
        self::assertSame('/var/www/other/shop.sqlite', shell_exec('sh -c ' . escapeshellarg('PROJECT_ROOT=/var/www; ' . $function[0] . '; project_file_name ../other/shop.sqlite')), 'beside the project in the container, and no file of this machine');
    }

    #[Test]
    public function sh_is_a_shell_beside_the_site(): void
    {
        $this->cloneOfALightProject();
        [, , $calls] = $this->launcher("sh -c 'composer require semitexa/media'");

        self::assertMatchesRegularExpression('/ -f docker-compose\.command\.yml -f docker-compose\.command-limits\.yml run --rm --no-deps --label semitexa\.command=\S+ -T app sh -c composer require semitexa\/media$/m', $calls);
    }

    #[Test]
    public function sh_in_a_container_of_its_own_neither_builds_nor_pulls_where_that_is_off(): void
    {
        $this->cloneOfALightProject();
        $this->launcher('orm:status');
        file_put_contents($this->tmp . '/app/.env', "SEMITEXA_IMAGE_BUILD=off\n", FILE_APPEND);
        // The app is down, and `docker image inspect` knows the image or does not.
        foreach ([1, 0] as $exitOfInspect) {
            @unlink($this->tmp . '/calls');
            file_put_contents($this->tmp . '/bin/docker', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$CALLS\"\ncase \" \$* \" in *' image inspect '*) exit {$exitOfInspect} ;; *' config'*) printf 'name: shop\\nservices:\\n  app:\\n    image: shop-app\\n' ;; esac\n");
            [$exit, $output, $calls] = $this->launcher('sh -c true');

            self::assertSame($exitOfInspect, $exit, $output);
            if ($exitOfInspect === 1) {
                self::assertStringContainsString('SEMITEXA_IMAGE_BUILD=off', $output);
                self::assertStringContainsString('image inspect shop-app', $calls);
                self::assertStringNotContainsString(' run ', $calls);
            } else {
                self::assertMatchesRegularExpression('/ run --rm --pull never --no-deps -T --label \S+ --user \S+ app sh -c true$/m', $calls);
            }
        }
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
        exec('env -u SEMITEXA_SKELETON -u SEMITEXA_ESSENTIAL_VERSION -u SEMITEXA_ULTIMATE_VERSION ' . $variables . 'PATH=' . escapeshellarg($bin) . ':"$PATH" sh -eu ' . escapeshellarg($this->tmp . '/setup.sh') . ' 2>&1', $output);
        $result = is_file($asked) ? (string) file_get_contents($asked) : implode("\n", $output);
        if (is_file($asked)) {
            unlink($asked);
        }
        if (!$kept) {
            exec('rm -rf ' . escapeshellarg($project));
        }

        return $result;
    }

    /** /app as a clone has it: no .env, and the settings that make the project light. */
    private function cloneOfALightProject(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp . '/app') . ' ' . escapeshellarg($this->tmp . '/bin') . ' ' . escapeshellarg($this->tmp . '/calls'));
        mkdir($this->tmp . '/app/vendor/bin', 0o777, true);
        exec(sprintf('cp -R %s/scaffold/. %s && cp %s/commands/essential.env %s', self::package(), escapeshellarg($this->tmp . '/app'), self::package(), escapeshellarg($this->tmp . '/app/.env.essential')));
        file_put_contents($this->tmp . '/app/composer.json', '{}');
        file_put_contents($this->tmp . '/app/vendor/bin/semitexa', '');
        file_put_contents($this->tmp . '/app/vendor/bin/phpunit', '');
        mkdir($this->tmp . '/bin');
        file_put_contents($this->tmp . '/bin/docker', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$CALLS\"\ncase \" \$* \" in *' ps '*) echo running ;; *' exec '*|*' run '*) echo \"the command's answer\" ;; esac\n");
        chmod($this->tmp . '/bin/docker', 0o755);
    }

    /** @return array{int, string, string} the exit code, what was printed, what docker was asked */
    private function launcher(string $command, string $streams = '2>&1', string $exported = ''): array
    {
        exec(sprintf(
            'cd %s && env -i HOME=%s CALLS=%s PATH=%s:/usr/bin:/bin %s timeout 60 sh bin/semitexa %s </dev/null %s',
            escapeshellarg($this->tmp . '/app'),
            escapeshellarg($this->tmp),
            escapeshellarg($this->tmp . '/calls'),
            escapeshellarg($this->tmp . '/bin'),
            $exported,
            $command,
            $streams,
        ), $output, $exit);

        return [$exit, implode("\n", $output), (string) @file_get_contents($this->tmp . '/calls')];
    }
}
