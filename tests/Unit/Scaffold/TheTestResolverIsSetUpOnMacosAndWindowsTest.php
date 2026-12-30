<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit\Scaffold;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * tk-router-test-resolver-macos-windows: dns mode bound .test to the router only
 * through systemd-resolved, so on macOS and Windows a .test name resolved nowhere
 * and nothing said so. macOS now gets /etc/resolver/test (nameserver 127.0.0.1,
 * port 5553); Windows an NRPT rule for .test to 127.0.0.1, where the router's
 * dnsmasq also answers on port 53, since a rule names no port. Each says what it
 * set up, and refuses loudly, with the command to run, when it cannot.
 */
final class TheTestResolverIsSetUpOnMacosAndWindowsTest extends TestCase
{
    private const NRPT_ADD = "Add-DnsClientNrptRule -Namespace '.test' -NameServers '127.0.0.1' -Comment 'semitexa-router'";

    /** A person at a terminal, who answers $ANSWER. */
    private const ASKED = 'FAKE_UNAME=Darwin; tty_available() { return 0; }; router_confirm_system_change() { printf "ASK %s\n" "$1"; [ "$ANSWER" = y ]; }; ';

    /** A write that fails has read what it was given: or the shell says "Broken pipe" now and then. */
    private const READS = '[ "$1" != sh ] || cat > /dev/null;';

    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-test-resolver-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/bin', 0o777, true);

        // powershell.exe answers the rule lookup with $NRPT_EXISTS and logs every add.
        file_put_contents($this->tmp . '/bin/powershell.exe', "#!/bin/sh\n"
            . 'case "$*" in *Get-DnsClientNrptRule*) [ "${NRPT_EXISTS:-0}" = 1 ]; exit $? ;; esac' . "\n"
            . 'printf "%s\n" "$*" >> "$T/powershell.log"; exit "${NRPT_ADD_STATUS:-0}"' . "\n");
        // net session succeeds only for an administrator.
        file_put_contents($this->tmp . '/bin/net', "#!/bin/sh\n" . '[ "${IS_ADMIN:-0}" = 1 ]' . "\n");
        chmod($this->tmp . '/bin/powershell.exe', 0o755);
        chmod($this->tmp . '/bin/net', 0o755);

        $functions = '';
        foreach ([
            'tty_available', 'sudo_ready', 'host_os', 'router_confirm_system_change',
            'router_configure_macos_resolver', 'router_replace_macos_resolver', 'router_macos_resolver_is_as_shown', 'router_move_macos_resolver', 'router_write_macos_resolver', 'router_configure_windows_nrpt', 'router_configure_test_resolver',
        ] as $name) {
            $functions .= self::function($name) . "\n";
        }
        self::assertSame(1, preg_match('/^ROUTER_WINDOWS_NRPT_ADD=.*$/m', self::script(), $add));

        file_put_contents($this->tmp . '/resolver.sh', 'export T=' . escapeshellarg($this->tmp) . "\n"
            . 'PATH="$T/bin:$PATH"; C_YELLOW=; C_RESET=; ROUTER_MACOS_RESOLVER="$T/etc/resolver/test"' . "\n"
            . 'info() { printf "INFO %s\n" "$*"; }; success() { printf "OK %s\n" "$*"; }; warn() { printf "WARN %s\n" "$*"; }' . "\n"
            . $add[0] . "\n"
            . $functions
            // After the real ones: no TTY here, and sudo runs the command as it is.
            . 'tty_available() { return 1; }; sudo_ready() { [ "${SUDO_FREE:-1}" = 1 ]; }; sudo() { "$@"; }' . "\n"
            . 'router_lock_acquire() { ROUTER_LOCK_HOLDER="another bin/semitexa run (process 7)"; [ "${LOCKED:-0}" = 0 ] && : > "$T/lock"; }; router_lock_release() { rm "$T/lock"; }' . "\n"
            . 'uname() { echo "$FAKE_UNAME"; }; router_configure_resolved_for_test() { echo "systemd-resolved"; }' . "\n");
    }

    protected function tearDown(): void
    {
        shell_exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    #[Test]
    public function on_a_mac_one_resolver_file_sends_test_to_the_router_once(): void
    {
        $out = $this->shell('FAKE_UNAME=Darwin; router_configure_test_resolver; echo "status=$?"');

        self::assertSame([
            'INFO Shared Semitexa router is not yet bound to .test on this Mac.',
            "OK Created {$this->tmp}/etc/resolver/test: .test names resolve through the shared router.",
            'status=0',
        ], $out);
        self::assertSame("nameserver 127.0.0.1\nport 5553\n", file_get_contents($this->tmp . '/etc/resolver/test'));

        self::assertSame(['status=0'], $this->shell('FAKE_UNAME=Darwin; router_configure_test_resolver; echo "status=$?"'), 'set up already: nothing said');

        shell_exec('rm -r ' . escapeshellarg($this->tmp . '/etc/resolver'));
        $this->shell('umask 077; FAKE_UNAME=Darwin; router_configure_test_resolver');
        self::assertSame([0o755, 0o644], array_map(fn (string $file): int => fileperms($this->tmp . $file) & 0o777, ['/etc/resolver', '/etc/resolver/test']), 'read by everybody, whatever the umask of who ran it');
    }

    #[Test]
    public function on_a_mac_that_cannot_ask_for_sudo_it_refuses_with_the_command_to_run(): void
    {
        $out = $this->shell('FAKE_UNAME=Darwin; SUDO_FREE=0; router_configure_test_resolver; echo "status=$?"');

        self::assertSame([
            'INFO Shared Semitexa router is not yet bound to .test on this Mac.',
            'WARN Skipping the .test resolver on macOS (no TTY and sudo requires a password).',
            "WARN .test names do not resolve on this Mac until {$this->tmp}/etc/resolver/test exists: "
                . "sudo mkdir -p {$this->tmp}/etc/resolver && printf 'nameserver 127.0.0.1\\nport 5553\\n' | sudo tee {$this->tmp}/etc/resolver/test",
            'status=1',
        ], $out);
        self::assertFileDoesNotExist($this->tmp . '/etc/resolver/test');
    }

    /**
     * tk-installer-mac-resolver-is-overwritten: another tool's file (dnsmasq, Valet) was taken for no file, "Create"
     * was asked, and a yes wrote over it.
     */
    #[Test]
    public function on_a_mac_a_file_that_says_something_else_is_shown_and_kept_when_a_person_says_yes(): void
    {
        $kept = $this->tmp . '/etc/resolver-test.before-semitexa';
        $this->somebodysResolver("# mine\nnameserver 127.0.0.1\nport 5354\n");

        self::assertSame([
            "WARN {$this->tmp}/etc/resolver/test exists and says something else than the router needs:",
            '    # mine',
            '    nameserver 127.0.0.1',
            '    port 5354',
            "ASK Replace it, so .test names resolve through the router, and keep it as {$kept}? (requires sudo)",
            "OK Replaced {$this->tmp}/etc/resolver/test: .test names resolve through the shared router. What it said is in {$kept}.",
            'status=0',
        ], $this->shell(self::ASKED . 'ANSWER=y; router_configure_test_resolver; echo "status=$?"'));
        self::assertSame("nameserver 127.0.0.1\nport 5553\n", file_get_contents($this->tmp . '/etc/resolver/test'));
        self::assertSame("# mine\nnameserver 127.0.0.1\nport 5354\n", file_get_contents($kept));
        self::assertSame(['.', '..', 'test'], scandir($this->tmp . '/etc/resolver'), 'macOS takes every file in there for a resolver');

        // Another tool wrote it again: the first copy is not written over either.
        file_put_contents($this->tmp . '/etc/resolver/test', "nameserver 127.0.0.1\n");
        self::assertContains('status=0', $this->shell(self::ASKED . 'ANSWER=y; router_configure_test_resolver; echo "status=$?"'));
        self::assertSame(["# mine\nnameserver 127.0.0.1\nport 5354\n", "nameserver 127.0.0.1\n"], [file_get_contents($kept), file_get_contents($kept . '.2')]);
    }

    /** A link is moved as a link: written through it, the file of the other tool would be lost. */
    #[Test]
    public function on_a_mac_a_link_is_kept_and_what_it_leads_to_is_not_written(): void
    {
        $this->somebodysResolver('');
        file_put_contents($this->tmp . '/theirs', "nameserver 10.0.0.1\n");
        unlink($this->tmp . '/etc/resolver/test');
        symlink($this->tmp . '/theirs', $this->tmp . '/etc/resolver/test');

        self::assertContains('status=0', $this->shell(self::ASKED . 'ANSWER=y; router_configure_test_resolver; echo "status=$?"'));
        self::assertSame("nameserver 10.0.0.1\n", file_get_contents($this->tmp . '/theirs'));
        self::assertSame($this->tmp . '/theirs', readlink($this->tmp . '/etc/resolver-test.before-semitexa'));
        self::assertFalse(is_link($this->tmp . '/etc/resolver/test'));
        self::assertSame("nameserver 127.0.0.1\nport 5553\n", file_get_contents($this->tmp . '/etc/resolver/test'));
    }

    /**
     * tk-installer-mac-resolver-made-over-one-written-meanwhile: there was no file when "Create" was asked. One that another
     * tool made before the answer, or while sudo asked for a password, was written over without a copy.
     */
    #[Test]
    #[TestWith(['router_confirm_system_change() { ASKS=$((${ASKS:-0} + 1)); echo "ASK $ASKS"; [ "$ASKS" != 1 ] || somebody; [ "$ASKS" = 1 ] || [ "$SECOND" = y ]; }'])]
    #[TestWith(['router_confirm_system_change() { ASKS=$((${ASKS:-0} + 1)); echo "ASK $ASKS"; [ "$ASKS" = 1 ] || [ "$SECOND" = y ]; }; sudo() { [ "$1" != mkdir ] || somebody; "$@"; }'])]
    public function on_a_mac_a_file_made_while_a_person_was_asked_is_shown_and_not_written_over(string $meanwhile): void
    {
        [$test, $kept] = [$this->tmp . '/etc/resolver/test', $this->tmp . '/etc/resolver-test.before-semitexa'];
        $snippet = 'umask 077; FAKE_UNAME=Darwin; tty_available() { return 0; }; somebody() { mkdir -p "$T/etc/resolver"; [ -e "$ROUTER_MACOS_RESOLVER" ] || echo "nameserver 10.0.0.1" > "$ROUTER_MACOS_RESOLVER"; }; ' . $meanwhile
            . '; router_configure_test_resolver; echo "status=$?"';

        $no = $this->shell('SECOND=n; ' . $snippet);
        self::assertSame(['ASK 1', "WARN {$test} exists and says something else than the router needs:", '    nameserver 10.0.0.1', 'ASK 2'], array_slice($no, 1, 4));
        self::assertSame('status=1', end($no));
        self::assertSame("nameserver 10.0.0.1\n", file_get_contents($test));

        unlink($test);
        $yes = $this->shell('SECOND=y; ' . $snippet);
        self::assertSame(["OK Replaced {$test}: .test names resolve through the shared router. What it said is in {$kept}.", 'status=0'], array_slice($yes, -2));
        self::assertSame(["nameserver 127.0.0.1\nport 5553\n", "nameserver 10.0.0.1\n"], [file_get_contents($test), file_get_contents($kept)]);
        self::assertSame(0o644, fileperms($test) & 0o777, 'read by everybody, whatever the umask of who ran it');
    }

    /** What another run of ours made is what was wanted; a link is somebody's too, wherever it leads. */
    #[Test]
    public function on_a_mac_the_file_of_another_run_and_a_link_are_not_written_over_either(): void
    {
        $test = $this->tmp . '/etc/resolver/test';
        $while = static fn (string $does): string => self::ASKED . 'ANSWER=y; sudo() { [ "$1" != mkdir ] || { "$@"; ' . $does . '; return 0; }; "$@"; }; router_configure_test_resolver; echo "status=$?"';

        $done = $this->shell($while("printf 'nameserver 127.0.0.1\nport 5553\n' > '{$test}'"));
        self::assertSame(['status=0'], array_slice($done, 2), 'nothing to say: it is set up');

        unlink($test);
        $this->shell(str_replace('ANSWER=y', 'ANSWER=y; router_replace_macos_resolver() { return 1; }', $while("ln -s '{$this->tmp}/nowhere' '{$test}'")));
        self::assertSame([true, false], [is_link($test), is_file($this->tmp . '/nowhere')]);
    }

    /** Review, installer#167: between the move of the shown file and the write of ours another tool can write as well. Valet's file begins as ours does. */
    #[Test]
    #[TestWith(["echo 'nameserver 10.0.0.2' > \"$5\"", "nameserver 10.0.0.2\n"])]
    #[TestWith(["echo 'nameserver 127.0.0.1' > \"$5\"", "nameserver 127.0.0.1\n"])]
    #[TestWith([': > "$5"', ''])]
    #[TestWith(['ln -s "$T/nowhere" "$5"', null])]
    #[TestWith(['mkdir "$T/folder"; ln -s "$T/folder" "$5"', null])]
    #[TestWith(['echo > "$T/empty"; ln -s "$T/empty" "$5"', null])]
    #[TestWith(["printf 'nameserver 127.0.0.1\nport 5553\n' > \"$5\"", "nameserver 127.0.0.1\nport 5553\n"])]
    public function on_a_mac_what_is_written_after_the_move_is_not_written_over(string $does, ?string $stays): void
    {
        [$test, $kept] = [$this->tmp . '/etc/resolver/test', $this->tmp . '/etc/resolver-test.before-semitexa'];
        $this->somebodysResolver("nameserver 10.0.0.1\n");

        $said = $this->shell(self::ASKED . 'ANSWER=y; sudo() { [ "$1" != sh ] || { ' . $does . '; }; "$@"; }; router_configure_test_resolver; echo "status=$?"');

        self::assertSame($stays === "nameserver 127.0.0.1\nport 5553\n"
            ? ["OK Replaced {$test}: .test names resolve through the shared router. What it said is in {$kept}.", 'status=0']
            : ["WARN Something else has written {$test} meanwhile, so it is left as it is. What it said before is in {$kept}. Run this again.", 'status=1'], array_slice($said, -2));
        self::assertSame("nameserver 10.0.0.1\n", file_get_contents($kept));
        self::assertFileDoesNotExist($this->tmp . '/nowhere');
        self::assertSame($stays, is_link($test) ? null : file_get_contents($test));
    }

    /** sudo asks for a password when it is first needed, and that takes as long as a person takes. */
    #[Test]
    public function on_a_mac_the_file_is_compared_after_sudo_has_its_password(): void
    {
        [$test, $kept] = [$this->tmp . '/etc/resolver/test', $this->tmp . '/etc/resolver-test.before-semitexa'];
        $this->somebodysResolver("nameserver 10.0.0.1\n");
        $password = static fn (string $does): string => self::ASKED . 'SUDO_FREE=0; ANSWER=y; sudo() { [ "$1" != -v ] || { ' . $does . '; return; }; "$@"; }; router_configure_test_resolver; echo "status=$?"';

        $said = $this->shell($password("echo 'nameserver 10.0.0.2' > '{$test}'"));
        self::assertSame(["WARN {$test} or {$kept} has changed since you were asked, so nothing is replaced. Run this again.", 'status=1'], array_slice($said, -2));
        $refused = $this->shell($password('false'));
        self::assertStringStartsWith("WARN sudo refused, so {$test} is left as it is. To replace it by hand: sudo mv {$test} {$kept}", $refused[count($refused) - 2] ?? '');
        self::assertSame("nameserver 10.0.0.2\n", file_get_contents($test));
        self::assertFileDoesNotExist($kept);
        self::assertSame('status=0', array_slice($this->shell($password('true')), -1)[0] ?? null);
        self::assertSame("nameserver 10.0.0.2\n", file_get_contents($kept));
    }

    /** Two terminals ask at once: the second would move what the first one wrote over the copy that the first one kept. */
    #[Test]
    public function on_a_mac_what_changed_while_a_person_was_asked_is_not_replaced(): void
    {
        [$test, $kept] = [$this->tmp . '/etc/resolver/test', $this->tmp . '/etc/resolver-test.before-semitexa'];
        $this->somebodysResolver("nameserver 10.0.0.1\n");
        $meanwhile = static fn (string $does): string => 'FAKE_UNAME=Darwin; tty_available() { return 0; }; sudo() { [ -e "$T/lock" ] || echo "without the lock: $*"; "$@"; }; '
            . 'router_confirm_system_change() { ' . $does . '; }; router_configure_test_resolver; echo "status=$?"';

        $changed = $this->shell($meanwhile("echo 'nameserver 10.0.0.2' > '{$test}'"));
        self::assertSame(["WARN {$test} or {$kept} has changed since you were asked, so nothing is replaced. Run this again.", 'status=1'], array_slice($changed, 2));
        $taken = $this->shell($meanwhile("echo theirs > '{$kept}'"));
        self::assertSame($changed[2], $taken[2] ?? null);
        self::assertSame(["nameserver 10.0.0.2\n", "theirs\n"], [file_get_contents($test), file_get_contents($kept)]);
        unlink($kept);
        self::assertSame($changed[2], $this->shell($meanwhile("ln -s '{$this->tmp}/nowhere' '{$kept}'"))[2] ?? null, 'a link that leads nowhere is there too');
        unlink($kept);
        file_put_contents($test, '');
        self::assertSame($changed[2], $this->shell($meanwhile("rm '{$test}'"))[2] ?? null, 'an empty one that is gone is not the empty one that was shown');
        file_put_contents($test, "nameserver 10.0.0.2\n");

        $held = $this->shell('LOCKED=1; ' . $meanwhile(':'));
        self::assertSame(["WARN {$test} is left as it is: another bin/semitexa run (process 7) is at work on the shared router. Run this again when it has ended.", 'status=1'], array_slice($held, 2));
        self::assertFileDoesNotExist($kept);

        $first = "mv '{$test}' '{$kept}'; printf 'nameserver 127.0.0.1\nport 5553\n' > '{$test}'";
        self::assertSame(['status=0'], array_slice($this->shell($meanwhile($first)), 2), 'the other run has done it');
        self::assertSame(["nameserver 127.0.0.1\nport 5553\n", "nameserver 10.0.0.2\n"], [file_get_contents($test), file_get_contents($kept)]);

        // The command to run by hand, which a "no" is told, would write over what the other run has kept.
        [$kept2, $test2] = ["{$kept}.2", "nameserver 10.0.0.4\n"];
        file_put_contents($test, $test2);
        self::assertSame(["WARN {$test} or {$kept2} has changed since you were asked, so nothing is replaced. Run this again.", 'status=1'], array_slice($this->shell($meanwhile(str_replace($kept, $kept2, $first) . '; return 1')), 2));
        self::assertSame(["nameserver 127.0.0.1\nport 5553\n", $test2], [file_get_contents($test), file_get_contents($kept2)]);
        unlink($kept2);

        file_put_contents($test, "nameserver 10.0.0.3\n");
        self::assertSame(['status=0'], array_slice($this->shell($meanwhile(':')), 3), 'done under the lock');
        self::assertFileDoesNotExist($this->tmp . '/lock', 'and the lock is given back');
    }

    /** The lock is of one SEMITEXA_HOME: a run with another one comes in between the last look and the move, as while sudo asks for a password. */
    #[Test]
    public function on_a_mac_the_copy_that_a_run_with_another_home_kept_is_not_written_over(): void
    {
        [$test, $kept] = [$this->tmp . '/etc/resolver/test', $this->tmp . '/etc/resolver-test.before-semitexa'];
        $moved = "mv '{$test}' '{$kept}'";
        $wrote = "printf 'nameserver 127.0.0.1\nport 5553\n' > '{$test}'";
        // A command to run by hand, as after another failure, would write over the copy.
        $changed = ["WARN {$test} or {$kept} has changed since you were asked, so nothing is replaced. Run this again.", 'status=1'];
        $done = ["OK Replaced {$test}: .test names resolve through the shared router. What it said is in {$kept}.", 'status=0'];
        // An mv -n that finds the place taken does nothing, and ends with an error (newer GNU) or with success (a Mac).
        [$fails, $succeeds] = [1, 0];

        foreach ([
            'the other has done, an error' => ["{$moved}; {$wrote}", $fails, $changed, true],
            'the other has done, success' => ["{$moved}; {$wrote}", $succeeds, $changed, true],
            'the other is half way, an error' => [$moved, $fails, $changed, false],
            'the other is half way, success' => [$moved, $succeeds, $done, true],
        ] as $case => [$other, $status, $says, $isWritten]) {
            $this->somebodysResolver("nameserver 10.0.0.1\n");
            $said = $this->shell(self::ASKED . 'ANSWER=y; sudo() { [ "$1" != mv ] || { ' . $other . '; [ "$2" != -n ] || return ' . $status . '; }; "$@"; }; router_configure_test_resolver; echo "status=$?"');

            self::assertSame($says, array_slice($said, -2), $case);
            self::assertSame("nameserver 10.0.0.1\n", file_get_contents($kept), $case);
            self::assertSame($isWritten ? "nameserver 127.0.0.1\nport 5553\n" : null, is_file($test) ? file_get_contents($test) : null, $case);
            unlink($kept);
        }
    }

    /** What a person says yes to is what is compared with the file before it is moved. */
    #[Test]
    public function on_a_mac_what_is_shown_is_what_is_replaced(): void
    {
        $test = $this->tmp . '/etc/resolver/test';
        $this->somebodysResolver("nameserver 10.0.0.1\n");

        $said = $this->shell(self::ASKED . 'ANSWER=y; dirname() { echo "nameserver 10.0.0.2" > "$ROUTER_MACOS_RESOLVER"; command dirname "$@"; }; router_configure_test_resolver; echo "status=$?"');

        self::assertSame('    nameserver 10.0.0.1', $said[1] ?? null);
        self::assertStringContainsString('has changed since you were asked, so nothing is replaced.', $said[3] ?? '');
        self::assertSame("nameserver 10.0.0.2\n", file_get_contents($test));
    }

    /** Ctrl-D at the question was taken for Enter, which is a yes. */
    #[Test]
    public function only_an_answer_is_a_yes(): void
    {
        $confirm = str_replace('/dev/tty', '"$T/answer"', self::function('router_confirm_system_change'));

        foreach (["\n" => 0, "y\n" => 0, "n\n" => 1, "N\n" => 1, '' => 1] as $answer => $status) {
            file_put_contents($this->tmp . '/answer', $answer);
            $said = $this->shell('tty_available() { return 0; }; ' . $confirm . "\n" . 'router_confirm_system_change Really? it; echo "status=$?"');
            self::assertStringEndsWith("status={$status}", implode("\n", $said), json_encode($answer, JSON_THROW_ON_ERROR));
        }
        // But for the question on another port for the project, which is done without a question too where nobody can be asked.
        self::assertSame(1, preg_match_all('#read -r _[a-z_]*ans </dev/tty(?! \|\| \{ _[a-z_]*ans="n"; echo; \})#', self::script()), 'one question more, and Ctrl-D is a yes to it');
    }

    #[Test]
    public function on_a_mac_a_file_that_says_something_else_stays_without_a_yes(): void
    {
        $by = "sudo mv {$this->tmp}/etc/resolver/test {$this->tmp}/etc/resolver-test.before-semitexa && printf 'nameserver 127.0.0.1\\nport 5553\\n' | sudo tee {$this->tmp}/etc/resolver/test";
        $this->somebodysResolver('');

        $no = $this->shell(self::ASKED . 'ANSWER=n; router_configure_test_resolver; echo "status=$?"');
        self::assertSame(['    (nothing that can be read)', "WARN {$this->tmp}/etc/resolver/test is left as it is: .test names do not resolve through the router on this Mac. To replace it: {$by}", 'status=1'], [$no[1] ?? null, ...array_slice($no, 3)]);

        // sudo asks for no password here, and still nobody said yes.
        $nobody = $this->shell('FAKE_UNAME=Darwin; router_configure_test_resolver; echo "status=$?"');
        self::assertSame(["WARN There is nobody to ask whether it may be replaced, so .test names do not resolve through the router on this Mac. To replace it: {$by}", 'status=1'], array_slice($nobody, 2));
        self::assertSame(['', false], [file_get_contents($this->tmp . '/etc/resolver/test'), file_exists($this->tmp . '/etc/resolver-test.before-semitexa')]);

        // The command to run by hand does the same.
        self::assertSame(["nameserver 127.0.0.1", 'port 5553'], $this->shell($by));
        self::assertSame(["nameserver 127.0.0.1\nport 5553\n", ''], [file_get_contents($this->tmp . '/etc/resolver/test'), file_get_contents($this->tmp . '/etc/resolver-test.before-semitexa')]);
    }

    #[Test]
    public function on_a_mac_a_replacement_that_fails_leaves_the_file_as_it_was(): void
    {
        $this->somebodysResolver("nameserver 10.0.0.1\n");

        foreach (['mv' => 'aside, so it is left as it is.', 'sh' => 'so it is put back as it was.'] as $fails => $said) {
            $out = $this->shell(self::ASKED . 'ANSWER=y; sudo() { [ "$1" = ' . $fails . ' ] && { ' . self::READS . ' return 1; }; "$@"; }; router_configure_test_resolver; echo "status=$?"');
            self::assertStringContainsString($said, $out[3] ?? '');
            self::assertSame(['status=1'], array_slice($out, 4));
            self::assertSame("nameserver 10.0.0.1\n", file_get_contents($this->tmp . '/etc/resolver/test'));
            self::assertFileDoesNotExist($this->tmp . '/etc/resolver-test.before-semitexa');
        }

        // A link that leads nowhere is there all the same, also when an mv that did nothing says it did.
        unlink($this->tmp . '/etc/resolver/test');
        symlink($this->tmp . '/nowhere', $this->tmp . '/etc/resolver/test');
        $link = $this->shell(self::ASKED . 'ANSWER=y; sudo() { [ "$1" = mv ] || "$@"; }; router_configure_test_resolver; echo "status=$?"');
        self::assertStringContainsString('aside, so it is left as it is.', $link[3] ?? '');
        self::assertSame($this->tmp . '/nowhere', readlink($this->tmp . '/etc/resolver/test'));
        unlink($this->tmp . '/etc/resolver/test');
        $this->somebodysResolver("nameserver 10.0.0.1\n");

        // A full disk: nothing of ours is left, neither there nor beside it.
        $onAFullDisk = self::ASKED . 'ANSWER=y; sudo() ( [ "$1" != sh ] || { trap "" XFSZ; ulimit -f 0; }; "$@" ); router_configure_test_resolver; echo "status=$?"';
        self::assertStringContainsString('so it is put back as it was.', $this->shell($onAFullDisk)[3] ?? '');
        self::assertSame("nameserver 10.0.0.1\n", file_get_contents($this->tmp . '/etc/resolver/test'));
        self::assertSame(['.', '..', 'resolver'], scandir($this->tmp . '/etc'));
        unlink($this->tmp . '/etc/resolver/test');
        self::assertStringContainsString("WARN Could not create {$this->tmp}/etc/resolver/test", implode("\n", $this->shell($onAFullDisk)));
        self::assertSame(['.', '..'], scandir($this->tmp . '/etc/resolver'));
        $this->somebodysResolver("nameserver 10.0.0.1\n");

        $kept = $this->tmp . '/etc/resolver-test.before-semitexa';
        foreach (['return 1' => false, 'echo "nameserver 10.0.0.3" > "$4"' => true] as $does => $another) {
            $lost = $this->shell(self::ASKED . 'ANSWER=y; sudo() { [ "$1" != sh ] || { ' . self::READS . ' return 1; }; [ "$3" != "$T/etc/resolver-test.before-semitexa" ] || { ' . $does . '; }; "$@"; }; router_configure_test_resolver; echo "status=$?"');
            self::assertStringContainsString("could not put it back: what it said is in {$kept}. To put it back: sudo mv -n {$kept} {$this->tmp}/etc/resolver/test", implode("\n", $lost));
            self::assertSame($another ? "nameserver 10.0.0.3\n" : false, @file_get_contents($this->tmp . '/etc/resolver/test'));
            self::assertSame("nameserver 10.0.0.1\n", file_get_contents($kept));
            rename($kept, $this->tmp . '/etc/resolver/test');
        }
    }

    #[Test]
    public function on_windows_an_administrator_gets_the_nrpt_rule_added(): void
    {
        $out = $this->shell('FAKE_UNAME=MINGW64_NT-10.0-22631; export IS_ADMIN=1; router_configure_test_resolver; echo "status=$?"');

        self::assertSame([
            'INFO Shared Semitexa router is not yet bound to .test on this Windows machine.',
            'OK Added an NRPT rule: .test names resolve through the shared router (127.0.0.1:53).',
            'status=0',
        ], $out);
        self::assertSame('-NoProfile -NonInteractive -Command ' . self::NRPT_ADD . "\n", file_get_contents($this->tmp . '/powershell.log'));
    }

    #[Test]
    public function on_windows_a_rule_already_there_is_left_alone(): void
    {
        self::assertSame(['status=0'], $this->shell('FAKE_UNAME=MSYS_NT-10.0; export NRPT_EXISTS=1 IS_ADMIN=1; router_configure_test_resolver; echo "status=$?"'));
        self::assertFileDoesNotExist($this->tmp . '/powershell.log', 'nothing added');
    }

    #[Test]
    public function on_windows_without_an_administrator_it_refuses_with_the_command_to_run(): void
    {
        $out = $this->shell('FAKE_UNAME=MINGW64_NT-10.0; export IS_ADMIN=0; router_configure_test_resolver; echo "status=$?"');

        self::assertSame([
            'INFO Shared Semitexa router is not yet bound to .test on this Windows machine.',
            'WARN .test names do not resolve here until an NRPT rule sends them to the router, and adding one needs an administrator. '
                . 'In an administrator PowerShell run: ' . self::NRPT_ADD,
            'status=1',
        ], $out);
        self::assertFileDoesNotExist($this->tmp . '/powershell.log', 'nothing added');
    }

    #[Test]
    public function on_windows_a_failed_add_is_said(): void
    {
        $out = $this->shell('FAKE_UNAME=CYGWIN_NT-10.0; export IS_ADMIN=1 NRPT_ADD_STATUS=1; router_configure_test_resolver; echo "status=$?"');

        self::assertSame('WARN Could not add the NRPT rule: .test names do not resolve here. In an administrator PowerShell run: ' . self::NRPT_ADD, $out[1] ?? null);
        self::assertSame('status=1', $out[2] ?? null);
    }

    #[Test]
    public function linux_keeps_systemd_resolved_and_another_system_is_told_what_to_do(): void
    {
        self::assertSame(['systemd-resolved', 'status=0'], $this->shell('FAKE_UNAME=Linux; router_configure_test_resolver; echo "status=$?"'));
        self::assertSame([
            'WARN No .test resolver set up on FreeBSD: point .test at 127.0.0.1:5553 by hand, or use hosts mode (bin/semitexa local-domain:mode hosts).',
        ], $this->shell('FAKE_UNAME=FreeBSD; router_configure_test_resolver'));
    }

    #[Test]
    public function dns_mode_runs_the_resolver_of_the_system_and_windows_publishes_dnsmasq_on_53(): void
    {
        $apply = self::function('router_apply_name_resolution');
        self::assertStringContainsString("router_configure_test_resolver || true\n", $apply, 'a resolver that could not be set up does not stop the registration');

        $compose = self::function('router_generate_compose');
        self::assertStringContainsString('- "127.0.0.1:5553:53/tcp"$_rc_dns_also' . "\n", $compose);
        self::assertSame(1, preg_match('/if \[ "\$\(host_os\)" = windows \]; then\n\s+_rc_dns_also=\'\n\s+- "127\.0\.0\.1:53:53\/udp"\n\s+- "127\.0\.0\.1:53:53\/tcp"\'\n\s+fi/', $compose), 'only Windows publishes 53, on loopback');
    }

    private function somebodysResolver(string $says): void
    {
        is_dir($this->tmp . '/etc/resolver') || mkdir($this->tmp . '/etc/resolver', 0o755, true);
        file_put_contents($this->tmp . '/etc/resolver/test', $says);
    }

    /** @return list<string> */
    private function shell(string $snippet): array
    {
        $sh = '. ' . escapeshellarg($this->tmp . '/resolver.sh') . "\n" . $snippet;
        $raw = (string) shell_exec('env -i PATH=/usr/bin:/bin ' . self::sh() . ' -c ' . escapeshellarg($sh) . ' 2>&1');

        return array_values(array_filter(explode("\n", $raw), static fn (string $line): bool => $line !== ''));
    }

    /** The shell under test: sh, or the one SEMITEXA_TEST_SH names (dash, bash, "busybox sh"). */
    private static function sh(): string
    {
        $sh = getenv('SEMITEXA_TEST_SH');

        return \is_string($sh) && preg_match('/^[a-z]+( sh)?$/', $sh) === 1 ? $sh : 'sh';
    }

    private static function function(string $name): string
    {
        self::assertSame(1, preg_match('/^' . preg_quote($name, '/') . '\(\) \{\n.*?^\}$/ms', self::script(), $m), $name . ' must still exist in bin/semitexa');

        return $m[0];
    }

    private static function script(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3) . '/scaffold/bin/semitexa');
    }
}
