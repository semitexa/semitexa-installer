<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A production server runs images built elsewhere: on semitexa.com a build on
 * the server compiled Swoole for ten minutes with the site down (2026-11-20),
 * and since then images are built locally and loaded with docker save | ssh
 * docker load. The current bin/semitexa built on every start and restart
 * (`up --build`, `compose build`), so a server could not run it: found on
 * 2026-12-03 while rehearsing semitexa.com's move onto the current scaffold.
 * SEMITEXA_IMAGE_BUILD=off builds nothing, and a missing image refuses before
 * anything is stopped.
 */
final class ImagesBuiltElsewhereTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/images-elsewhere-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function a_restart_builds_where_building_is_allowed(): void
    {
        $run = $this->runShell('server_restart_build_or_warn', build: 'on', loaded: []);

        self::assertSame(0, $run['status']);
        self::assertSame('build', $run['compose']);
    }

    #[Test]
    public function a_restart_off_builds_nothing_when_every_image_is_loaded(): void
    {
        $run = $this->runShell('server_restart_build_or_warn', build: 'off', loaded: ['proj-app', 'mysql:8.4']);

        self::assertSame(0, $run['status'], $run['stderr']);
        self::assertSame('config --images', $run['compose'], 'nothing built, nothing pulled');
    }

    #[Test]
    public function a_restart_off_refuses_before_stopping_when_an_image_is_missing(): void
    {
        $run = $this->runShell('server_restart_build_or_warn', build: 'off', loaded: ['mysql:8.4']);

        self::assertSame(1, $run['status']);
        self::assertSame('config --images', $run['compose'], 'nothing built, pulled or stopped');
        self::assertStringContainsString('not on this host: proj-app', $run['stderr']);
        // verify:accept-test-change tk-image-build-off-followups: the harness's info() now writes stdout as bin/semitexa's does; the hint is still asserted
        self::assertStringContainsString('docker save', $run['stdout']);
    }

    /**
     * A named restart recreates its service with --no-deps: only that
     * service's own image counts (review, installer#145, round 3).
     */
    #[Test]
    public function a_named_restart_off_needs_only_that_services_own_image(): void
    {
        $setupMissing = $this->runShell('server_restart_build_or_warn app', build: 'off', loaded: ['proj-app']);
        self::assertSame(0, $setupMissing['status'], $setupMissing['stderr']);
        self::assertSame('config', $setupMissing['compose'], 'nothing built or pulled');

        $appMissing = $this->runShell('server_restart_build_or_warn app', build: 'off', loaded: ['proj-setup']);
        self::assertSame(1, $appMissing['status']);
        self::assertStringContainsString('not on this host: proj-app', $appMissing['stderr']);

        $unread = $this->runShell('server_restart_build_or_warn app', build: 'off', loaded: ['proj-app'], configFails: true);
        self::assertSame(1, $unread['status']);
        self::assertStringContainsString('could not be read', $unread['stderr']);
    }

    /**
     * `up --no-build` still pulls by each service's pull policy: a registry
     * that cannot be reached would leave a stopped stack (review,
     * installer#145, round 3).
     */
    #[Test]
    public function up_off_never_asks_a_registry(): void
    {
        $off = $this->runShell('compose_up_loaded -d --no-build', build: 'off', loaded: []);
        self::assertSame('up --pull never -d --no-build', $off['compose']);

        $on = $this->runShell('compose_up_loaded -d --build', build: 'on', loaded: []);
        self::assertSame('up -d --build', $on['compose']);
    }

    /** run_compose exports .env over the environment: .env's value is the one compose sees. */
    #[Test]
    public function the_compatibility_value_in_dotenv_wins_over_the_environment(): void
    {
        $dotenvOn = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: [], env: ['COMPOSE_COMPATIBILITY=0'], dotenvCompatibility: 'true');
        self::assertSame('proj_app', $dotenvOn['stdout']);

        $dotenvOff = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: [], env: ['COMPOSE_COMPATIBILITY=1'], dotenvCompatibility: '0');
        self::assertSame('proj-app', $dotenvOff['stdout']);
    }

    #[Test]
    public function compatibility_mode_names_a_built_image_with_an_underscore(): void
    {
        $run = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: ['proj-app'], env: ['COMPOSE_COMPATIBILITY=1']);

        self::assertSame(0, $run['status'], $run['stderr']);
        self::assertSame('proj_app', $run['stdout']);
    }

    #[Test]
    public function images_compose_cannot_list_refuse_rather_than_pass_unchecked(): void
    {
        $run = $this->runShell('server_restart_build_or_warn', build: 'off', loaded: ['proj-app', 'mysql:8.4'], configFails: true);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('could not be listed', $run['stderr']);
    }

    #[Test]
    public function an_empty_image_list_refuses_too(): void
    {
        // A stack always has images: an empty list means nothing was read.
        $run = $this->runShell('server_restart_build_or_warn', build: 'off', loaded: ['proj-app', 'mysql:8.4'], configEmpty: true);

        self::assertSame(1, $run['status']);
        self::assertStringContainsString('could not be listed', $run['stderr']);
    }

    /**
     * `config --images app` lists every image app depends on, the whole stack
     * with the worker overlay, and the handover runs app with --no-deps
     * (review, installer#145): only the app's own image counts.
     */
    #[Test]
    public function the_handover_waits_only_for_the_app_image_itself(): void
    {
        $setupMissing = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: ['proj-app']);
        self::assertSame(0, $setupMissing['status'], $setupMissing['stderr']);
        self::assertSame('', $setupMissing['stdout'], 'a missing setup image does not hold the handover');

        $appMissing = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: ['proj-setup']);
        self::assertSame(0, $appMissing['status'], $appMissing['stderr']);
        self::assertSame('proj-app', $appMissing['stdout'], 'a built image is named <project>-<service>');
    }

    #[Test]
    public function an_image_the_app_names_is_the_one_checked(): void
    {
        $run = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: ['proj-app'], appImage: 'registry.example/site:7');

        self::assertSame(0, $run['status'], $run['stderr']);
        self::assertSame('registry.example/site:7', $run['stdout']);
    }

    #[Test]
    public function a_config_compose_cannot_give_or_a_service_it_lacks_is_no_answer(): void
    {
        $unread = $this->runShell('service_own_image_not_loaded app', build: 'off', loaded: ['proj-app'], configFails: true);
        self::assertSame(1, $unread['status']);

        // A volume of that name is no service.
        $unknown = $this->runShell('service_own_image_not_loaded nope', build: 'off', loaded: ['proj-app']);
        self::assertSame(1, $unknown['status']);
    }

    #[Test]
    public function every_restart_path_stops_on_that_refusal_and_start_never_builds_when_off(): void
    {
        $script = $this->script();

        // Both restart paths: the refusal comes before `down` or the recreate.
        self::assertSame(2, substr_count($script, "server_restart_build_or_warn || exit 1\n") + substr_count($script, "server_restart_build_or_warn \"\$_service\" || exit 1\n"));
        self::assertSame(1, preg_match('/^server_start_compose_up_shown\(\) \{\n.*?^\}$/ms', $script, $start));
        self::assertStringContainsString('_ssu_build=--no-build', $start[0] ?? '');
        self::assertStringContainsString('prebuilt_images_ready ||', $start[0] ?? '');
        self::assertStringContainsString('compose_up_loaded -d "$_ssu_build"', $start[0] ?? '');
        // Every start and recreate goes through compose_up_loaded, never a bare up.
        $outside = (string) preg_replace('/^compose_up_loaded\(\) \{\n.*?^\}$/ms', '', $script, 1, $removed);
        self::assertSame(1, $removed);
        self::assertSame(0, preg_match('/^\s+run_compose up /m', $outside));
        self::assertSame(3, substr_count($script, 'compose_up_loaded -d '));
        self::assertSame(1, preg_match('/^project_ownership_reclaim\(\) \{\n.*?^\}$/ms', $script, $reclaim));
        // `run` builds a missing image by itself: off, the handover checks the
        // app image first and waits without it, before any run_compose run.
        self::assertSame(1, preg_match('/if ! images_built_here; then\n(.*?)\n\s*elif ! _reclaim_build="\$\(run_compose build app/s', $reclaim[0] ?? '', $off));
        self::assertStringContainsString('service_own_image_not_loaded app', $off[1]);
        self::assertStringContainsString('exit 0', $off[1]);
        self::assertStringNotContainsString('run_compose run', $off[1]);
    }

    /** Fable's Minors on installer#145 (tk-image-build-off-followups), one test each. */
    #[Test]
    public function off_is_off_in_any_case(): void
    {
        foreach (['OFF', 'Off', 'False', 'NO', '0'] as $value) {
            self::assertSame(1, $this->runShell('images_built_here', build: $value, loaded: [])['status'], "{$value} must not build");
        }
        self::assertSame(0, $this->runShell('images_built_here', build: 'On', loaded: [])['status']);
    }

    #[Test]
    public function a_service_in_an_inactive_profile_or_with_a_quoted_name_is_found(): void
    {
        $cli = $this->runShell('service_own_image_not_loaded cli', build: 'off', loaded: ['proj-app']);
        self::assertSame(0, $cli['status'], $cli['stderr']);
        self::assertSame('proj-cli', $cli['stdout'], 'plain config omits it; every profile on finds it');
        self::assertSame("config\n--profile * config", $cli['compose']);

        $quoted = $this->runShell('service_own_image_not_loaded my.svc', build: 'off', loaded: []);
        self::assertSame(0, $quoted['status'], $quoted['stderr']);
        self::assertSame('registry.example/my:1', $quoted['stdout']);

        // Still no answer for a service no profile has.
        self::assertSame(1, $this->runShell('service_own_image_not_loaded nope', build: 'off', loaded: [])['status']);
    }

    #[Test]
    public function off_promises_no_first_build(): void
    {
        $run = $this->runShell('app_image_build_notice or-unknown', build: 'off', loaded: []);

        self::assertSame(0, $run['status'], $run['stderr']);
        self::assertSame('', $run['stdout'] . $run['stderr']);
    }

    #[Test]
    public function a_one_off_off_needs_the_loaded_app_image_and_never_pulls(): void
    {
        $missing = $this->runShell('proxy_run_one_off_app routes:list', build: 'off', loaded: []);
        self::assertSame(1, $missing['status']);
        self::assertStringContainsString('needs are not on this host: proj-app', $missing['stderr']);
        self::assertSame('', $missing['stdout'], 'stdout stays clean for mcp:serve');
        self::assertStringNotContainsString(' run ', $missing['compose'], 'refused before any run');

        $loaded = $this->runShell('proxy_run_one_off_app routes:list', build: 'off', loaded: ['proj-app']);
        self::assertSame(0, $loaded['status'], $loaded['stderr']);
        self::assertStringContainsString('fake run --rm -T --pull never ', $loaded['compose']);

        // Without --no-deps the run starts app's dependencies too: each of
        // their images counts, or compose builds the missing one (review,
        // installer#155). `config --images app` lists them all.
        $depMissing = $this->runShell('proxy_run_one_off_app orm:sync', build: 'off', loaded: ['proj-app'], noDeps: false);
        self::assertSame(1, $depMissing['status']);
        self::assertStringContainsString('needs are not on this host: mysql:8.4', $depMissing['stderr']);
        self::assertSame('config --images app', $depMissing['compose'], 'listed, then refused before any run');

        $unlisted = $this->runShell('proxy_run_one_off_app orm:sync', build: 'off', loaded: ['proj-app', 'mysql:8.4'], configFails: true, noDeps: false);
        self::assertSame(1, $unlisted['status']);
        self::assertStringContainsString('compose could not list them', $unlisted['stderr']);

        $allLoaded = $this->runShell('proxy_run_one_off_app orm:sync', build: 'off', loaded: ['proj-app', 'mysql:8.4'], noDeps: false);
        self::assertSame(0, $allLoaded['status'], $allLoaded['stderr']);
        self::assertStringContainsString('config --images app', $allLoaded['compose']);
        self::assertMatchesRegularExpression('/^fake run --rm -T --pull never --label \S+ --user \d+:\d+ app php /m', $allLoaded['compose']);

        $on = $this->runShell('proxy_run_one_off_app routes:list', build: 'on', loaded: []);
        self::assertSame(0, $on['status'], $on['stderr']);
        self::assertStringContainsString('fake run --rm -T ', $on['compose']);
        self::assertStringNotContainsString('--pull never', $on['compose']);
    }

    /**
     * @param list<string> $loaded images `docker image inspect` finds
     * @param list<string> $env    NAME=value pairs the shell starts with
     * @param ?string      $dotenvCompatibility COMPOSE_COMPATIBILITY as .env sets it
     * @return array{status: int, compose: string, stdout: string, stderr: string}
     */
    private function runShell(string $call, string $build, array $loaded, bool $pullFails = false, bool $configFails = false, bool $configEmpty = false, string $appImage = '', array $env = [], ?string $dotenvCompatibility = null, bool $noDeps = true): array
    {
        $log = $this->tmp . '/compose.log';
        @unlink($log);
        file_put_contents($this->tmp . '/docker', "#!/bin/sh\ncase \" " . implode(' ', $loaded) . " \" in *\" \$3 \"*) exit 0 ;; esac\nexit 1\n");
        chmod($this->tmp . '/docker', 0755);
        $script = $this->script();
        $functions = '';
        file_put_contents($this->tmp . '/fakecompose', "#!/bin/sh\necho \"fake \$*\" >> " . escapeshellarg($log) . "\n");
        chmod($this->tmp . '/fakecompose', 0755);
        foreach (['images_built_here', 'compose_up_loaded', 'site_places', 'service_image', 'service_image_from_config', 'app_image_build_notice', 'proxy_run_one_off_app', 'service_own_image_not_loaded', 'images_not_loaded', 'prebuilt_images_ready', 'site_has_its_own_image', 'site_image_is_its_own', 'command_image_build', 'server_restart_build_or_warn'] as $function) {
            self::assertSame(1, preg_match('/^' . $function . '\(\) \{\n.*?^\}$/ms', $script, $m), "{$function} must exist in bin/semitexa");
            $functions .= ($m[0] ?? '') . "\n";
        }
        $sh = "env_val() { case \$1 in SEMITEXA_IMAGE_BUILD) printf %s " . escapeshellarg($build) . " ;; "
            . ($dotenvCompatibility !== null ? 'COMPOSE_COMPATIBILITY) printf %s ' . escapeshellarg($dotenvCompatibility) . ' ;; ' : '')
            . "*) printf %s \"\${2:-}\" ;; esac; }\n"
            . "run_compose() { echo \"\$*\" >> " . escapeshellarg($log) . "; case \"\$*\" in\n"
            . "  config) " . ($configFails ? 'return 1' : "printf '" . "name: proj\\nservices:\\n  app:\\n    build:\\n      context: .\\n" . ($appImage !== '' ? "    image: " . $appImage . "\\n" : '') . "  setup:\\n    image: proj-setup\\nnetworks:\\n  default:\\n    name: proj_default\\nvolumes:\\n  nope:\\n    name: proj_nope\\n" . "'") . " ;;\n"
            . "  '--profile * config') printf 'name: proj\\nservices:\\n  app:\\n    build:\\n      context: .\\n  cli:\\n    build:\\n      context: .\\n  \"my.svc\":\\n    image: registry.example/my:1\\n' ;;\n"
            . "  config*) " . ($configFails ? 'return 1' : ($configEmpty ? ':' : "printf 'proj-app\\nmysql:8.4\\n'")) . " ;;\n"
            . "  pull*) " . ($pullFails ? 'return 1' : 'return 0') . " ;;\n"
            . "esac; return 0; }\n"
            . "error() { echo \"\$*\" >&2; }\ninfo() { echo \"\$*\"; }\nwarn() { echo \"\$*\" >&2; }\n"
            . "compose_bin() { echo " . escapeshellarg($this->tmp . '/fakecompose') . "; }\ncompose_args() { :; }\nagent_env_args() { :; }\none_off_needs_no_services() { return " . ($noDeps ? '0' : '1') . "; }\nenv_export_compose_context() { :; }\n"
            . $functions . $call;
        $proc = proc_open(['env', '-i', 'PATH=' . $this->tmp . ':/usr/bin:/bin', ...$env, 'sh', '-c', $sh], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = (string) stream_get_contents($pipes[2]);
        $status = proc_close($proc);

        return ['status' => $status, 'compose' => is_file($log) ? trim((string) file_get_contents($log)) : '', 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/scaffold/bin/semitexa');
    }
}
