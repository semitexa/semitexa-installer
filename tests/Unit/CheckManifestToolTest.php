<?php

declare(strict_types=1);

namespace Semitexa\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * tools/check-manifest.php: the manifest semitexa/update will read from this
 * package describes scaffold/ in a form every released update reads, and keeps
 * every hash an earlier manifest knew.
 *
 * Each defect below is one that would reach every project once update reads
 * this manifest (step 2 of tk-one-source-for-bin-semitexa; Fable's review of
 * the plan, D2 and D3). The tool runs on a copy of this package's scaffold and
 * manifest, changed in one way per case.
 *
 * @phpstan-type Entry array{path: string, current_sha256: string, previous_sha256: list<string>, category: string, critical: bool, auto_update: bool, preserve_executable: bool, notes: string}
 * @phpstan-type Manifest array{schema_version: string, generated_at: string, files: list<Entry>}
 */
final class CheckManifestToolTest extends TestCase
{
    private const TOOL = __DIR__ . '/../../tools/check-manifest.php';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/installer-check-manifest-' . bin2hex(random_bytes(6));
        $package = \dirname(__DIR__, 2);
        mkdir($this->root . '/resources', 0755, true);
        copy($package . '/resources/scaffold-manifest.json', $this->root . '/resources/scaffold-manifest.json');
        copy($package . '/resources/scaffold-policy.php', $this->root . '/resources/scaffold-policy.php');
        $this->copyTree($package . '/scaffold', $this->root . '/scaffold');
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testTheShippedScaffoldAndManifestPass(): void
    {
        [$status, $output] = $this->check();

        self::assertSame(0, $status, $output);
        // verify:accept-test-change the scaffold grew by the six agent docs (step 7b of one source for bin/semitexa), then by the edge's shadow catch-all (shadow/off.caddy, shadow/on.caddy, origin/.gitignore), then by the site's own image, a command's own container and its limits, then by docker-compose.site.yml
        self::assertStringContainsString('describes scaffold/ (48 files)', $output);
    }

    /**
     * @param \Closure(string): void $break
     */
    #[DataProvider('defects')]
    public function testEachDefectIsNamed(\Closure $break, string $finding): void
    {
        $break($this->root);

        [$status, $output] = $this->check();

        self::assertSame(1, $status, $output);
        self::assertStringContainsString($finding, $output);
    }

    /**
     * @return iterable<string, array{\Closure(string): void, string}>
     */
    public static function defects(): iterable
    {
        yield 'a file changed and its entry did not' => [
            static function (string $root): void { file_put_contents($root . '/scaffold/bin/semitexa', "\n# edited\n", FILE_APPEND); },
            'bin/semitexa: the file hashes to',
        ];
        yield 'a new file with no entry' => [
            static function (string $root): void { file_put_contents($root . '/scaffold/docker-compose.new.yml', "services: {}\n"); },
            'docker-compose.new.yml: in scaffold/ with no manifest entry',
        ];
        yield 'an entry whose file is gone' => [
            static function (string $root): void { unlink($root . '/scaffold/docker-compose.redis.yml'); },
            'docker-compose.redis.yml: listed in the manifest with no file in scaffold/',
        ];
        yield 'a schema version no update reads' => [
            static function (string $root): void { self::edit($root, static function (array $m): array { $m['schema_version'] = 'semitexa.scaffold-manifest/v2'; return $m; }); },
            'schema_version is "semitexa.scaffold-manifest/v2"',
        ];
        yield 'no generated_at' => [
            static function (string $root): void { self::edit($root, static function (array $m): array { unset($m['generated_at']); return $m; }); },
            'generated_at is missing',
        ];
        yield 'a category no update knows' => [
            static function (string $root): void { self::editEntry($root, 'Dockerfile', static function (array $e): array { $e['category'] = 'container'; return $e; }); },
            'Dockerfile: category "container" is not one semitexa/update knows',
        ];
        yield 'a flag that is not a boolean' => [
            static function (string $root): void { self::editEntry($root, 'bin/semitexa', static function (array $e): array { $e['critical'] = 'yes'; return $e; }); },
            'bin/semitexa: critical is not true or false',
        ];
        yield 'a history hash that is not a sha256' => [
            static function (string $root): void { self::editEntry($root, 'bin/semitexa', static function (array $e): array { $e['previous_sha256'][] = str_repeat('a', 63); return $e; }); },
            'which is not a sha256',
        ];
        yield 'the current hash repeated in the history' => [
            static function (string $root): void { self::editEntry($root, 'bin/semitexa', static function (array $e): array { $e['previous_sha256'][] = $e['current_sha256']; return $e; }); },
            'bin/semitexa: previous_sha256 repeats the current hash',
        ];
        yield 'a history hash listed twice' => [
            static function (string $root): void { self::editEntry($root, 'bin/semitexa', static function (array $e): array { $e['previous_sha256'][] = $e['previous_sha256'][0]; return $e; }); },
            'bin/semitexa: previous_sha256 lists a hash twice',
        ];
        yield 'a path listed twice' => [
            static function (string $root): void { self::edit($root, static function (array $m): array { $m['files'][] = $m['files'][0]; return $m; }); },
            ': listed twice',
        ];
        yield 'a path that leaves the project' => [
            static function (string $root): void { self::edit($root, static function (array $m): array { $m['files'][0]['path'] = '../outside'; return $m; }); },
            'not a safe relative path: "../outside"',
        ];
        // Step 2.5 of one source for bin/semitexa: the policy decides each entry.
        yield 'a scaffold file with no policy row' => [
            static function (string $root): void { self::editPolicy($root, static function (array $p): array { unset($p['Dockerfile']); return $p; }); },
            'Dockerfile: in scaffold/ with no row in resources/scaffold-policy.php',
        ];
        yield 'an entry whose flag differs from its policy row' => [
            static function (string $root): void { self::editEntry($root, 'bin/semitexa', static function (array $e): array { $e['auto_update'] = false; return $e; }); },
            'bin/semitexa: auto_update is false, the policy says true',
        ];
        yield 'an entry whose notes differ from its policy row' => [
            static function (string $root): void { self::editEntry($root, 'Dockerfile', static function (array $e): array { $e['notes'] = 'edited by hand'; return $e; }); },
            'Dockerfile: notes is "edited by hand", the policy says',
        ];
        yield 'a policy row for a file the scaffold does not have' => [
            static function (string $root): void { self::editPolicy($root, static function (array $p): array { $p['docker-compose.gone.yml'] = $p['Dockerfile']; return $p; }); },
            'docker-compose.gone.yml: a policy row for a file scaffold/ does not have',
        ];
        yield 'a policy category no released reader knows' => [
            static function (string $root): void { self::editPolicy($root, static function (array $p): array { $p['Dockerfile']['category'] = 'container'; return $p; }); },
            'Dockerfile: the policy\'s category "container" is not one semitexa/update knows',
        ];
    }

    /**
     * @param \Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $change
     */
    private static function editPolicy(string $root, \Closure $change): void
    {
        $path = $root . '/resources/scaffold-policy.php';
        $policy = require $path;
        self::assertIsArray($policy);
        /** @var array<string, array<string, mixed>> $policy */
        file_put_contents($path, "<?php\n\nreturn " . var_export($change($policy), true) . ";\n");
    }

    public function testAHashTheEarlierManifestKnewMustStillBeKnown(): void
    {
        $earlier = $this->root . '/earlier.json';
        copy($this->root . '/resources/scaffold-manifest.json', $earlier);
        $dropped = '';
        self::editEntry($this->root, 'bin/semitexa', static function (array $e) use (&$dropped): array {
            $dropped = (string) array_pop($e['previous_sha256']);
            return $e;
        });
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $dropped, 'bin/semitexa had no history to drop');

        [$status, $output] = $this->check('--previous=' . $earlier);

        self::assertSame(1, $status, $output);
        self::assertStringContainsString("bin/semitexa: {$dropped} was known to the earlier manifest and is not any more", $output);
    }

    public function testAPathTheEarlierManifestListedMustStillBeListed(): void
    {
        $earlier = $this->root . '/earlier.json';
        copy($this->root . '/resources/scaffold-manifest.json', $earlier);
        unlink($this->root . '/scaffold/docker-compose.nats.yml');
        self::edit($this->root, static function (array $m): array {
            $m['files'] = array_values(array_filter($m['files'], static fn (array $e): bool => $e['path'] !== 'docker-compose.nats.yml'));
            return $m;
        });

        [$status, $output] = $this->check('--previous=' . $earlier);

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('docker-compose.nats.yml: the earlier manifest lists it and this one neither lists nor retires it', $output);
    }

    public function testAFileTakenOutOnPurposeIsRetiredWithEveryHashItShippedWith(): void
    {
        $earlier = $this->root . '/earlier.json';
        copy($this->root . '/resources/scaffold-manifest.json', $earlier);
        $shipped = [];
        foreach (self::read($earlier)['files'] as $entry) {
            if ($entry['path'] === 'docker-compose.nats.yml') {
                $shipped = [$entry['current_sha256'], ...$entry['previous_sha256']];
            }
        }
        self::assertNotSame([], $shipped, 'docker-compose.nats.yml is not in the manifest: the case would retire nothing.');
        unlink($this->root . '/scaffold/docker-compose.nats.yml');
        // Its policy row goes with it: a row for a file the scaffold lacks is a finding.
        self::editPolicy($this->root, static function (array $p): array { unset($p['docker-compose.nats.yml']); return $p; });
        /**
         * @param list<string> $hashes
         * @return \Closure(Manifest): array<mixed>
         */
        $retire = static function (array $hashes): \Closure {
            return static function (array $m) use ($hashes): array {
                $kept = [];
                foreach (is_array($m['files'] ?? null) ? $m['files'] : [] as $entry) {
                    if (is_array($entry) && ($entry['path'] ?? null) !== 'docker-compose.nats.yml') {
                        $kept[] = $entry;
                    }
                }
                $m['files'] = $kept;
                // Added to what the manifest already retires: since step 7b it carries
                // semitexa/update's retired list, and dropping it is a finding of its own.
                $m['retired'] = [...(is_array($m['retired'] ?? null) ? $m['retired'] : []), ['path' => 'docker-compose.nats.yml', 'shipped_sha256' => $hashes]];
                return $m;
            };
        };

        self::edit($this->root, $retire($shipped));
        [$status, $output] = $this->check('--previous=' . $earlier);
        self::assertSame(0, $status, $output);

        // Retired without one of its versions, a project still on it would keep the file.
        self::edit($this->root, $retire(array_slice($shipped, 1)));
        [$status, $output] = $this->check('--previous=' . $earlier);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString("docker-compose.nats.yml: {$shipped[0]} was known to the earlier manifest and is not any more", $output);
    }

    /**
     * Review on installer#118: the comparison read only the earlier `files`. A
     * retirement the earlier manifest made, dropped later, passed, and every
     * project with a shipped copy of that file would have kept it.
     */
    public function testARetirementTheEarlierManifestMadeIsKeptWithEveryVersion(): void
    {
        $retired = [str_repeat('d', 64), str_repeat('e', 64)];
        $retire = static function (array $hashes): \Closure {
            return static function (array $m) use ($hashes): array {
                $m['retired'] = [['path' => 'docker-compose.legacy.yml', 'shipped_sha256' => $hashes]];
                return $m;
            };
        };
        self::edit($this->root, $retire($retired));
        $earlier = $this->root . '/earlier.json';
        copy($this->root . '/resources/scaffold-manifest.json', $earlier);

        [$status, $output] = $this->check('--previous=' . $earlier);
        self::assertSame(0, $status, 'an unchanged retirement holds: ' . $output);

        // The retired section dropped, on purpose (the cases' reader keeps it since step 7b).
        self::edit($this->root, static function (array $m): array {
            return array_diff_key($m, ['retired' => true]);
        });
        [$status, $output] = $this->check('--previous=' . $earlier);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString('docker-compose.legacy.yml: the earlier manifest retires it and this one neither retires nor lists it', $output);

        self::edit($this->root, $retire([$retired[0]]));
        [$status, $output] = $this->check('--previous=' . $earlier);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString("docker-compose.legacy.yml: {$retired[1]} was a retired version in the earlier manifest and is not any more", $output);
    }

    public function testARetiredPathTheScaffoldStillShipsIsRefused(): void
    {
        self::edit($this->root, static function (array $m): array {
            $m['retired'] = [['path' => 'bin/semitexa', 'shipped_sha256' => [str_repeat('c', 64)]]];
            return $m;
        });

        [$status, $output] = $this->check();

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('bin/semitexa: both shipped and retired', $output);
    }

    public function testAManifestThatIsNotJsonCannotBeRead(): void
    {
        file_put_contents($this->root . '/resources/scaffold-manifest.json', '{"files": [');

        [$status, $output] = $this->check();

        self::assertSame(2, $status, $output);
        self::assertStringContainsString('Not JSON', $output);
    }

    /**
     * The durable half of D2: nothing the last tag's manifest knew is lost on
     * this line. Tags sit on master's merge commits, which develop does not
     * contain, so the newest is found by version, not by `git describe`.
     */
    public function testThisLineKeepsEveryHashOfTheLastTag(): void
    {
        $package = \dirname(__DIR__, 2);
        // ultimate's stack smoke fetches one commit of each package (fetch --depth 1),
        // so its checkout has no tags to compare with; the release stage
        // installer-manifest-fresh checks the history there. A full checkout
        // without tags is a checkout that was not fetched, and fails below.
        exec(sprintf('git -C %s rev-parse --is-shallow-repository 2>&1', escapeshellarg($package)), $shallow, $status);
        self::assertSame(0, $status, 'git could not read ' . $package . ': ' . implode("\n", $shallow));
        if (trim($shallow[0] ?? '') === 'true') {
            // verify:accept-test-change a shallow checkout (ultimate's stack smoke) has no tags to compare with; the release stage checks the history against the last tag
            self::markTestSkipped('A shallow checkout holds no release tags: the release stage installer-manifest-fresh checks the history against the last tag.');
        }
        exec(sprintf('git -C %s tag -l %s --sort=-version:refname 2>&1', escapeshellarg($package), escapeshellarg('20*')), $tags, $status);
        self::assertSame(0, $status, 'git could not list the tags of ' . $package . ': ' . implode("\n", $tags));
        self::assertNotSame([], $tags, 'This checkout has no release tags: fetch them (git fetch --tags) to check the history against the last release.');
        $earlier = $this->root . '/last-tag.json';
        exec(sprintf('git -C %s show %s 2>&1', escapeshellarg($package), escapeshellarg($tags[0] . ':resources/scaffold-manifest.json')), $lines, $status);
        self::assertSame(0, $status, "The last tag {$tags[0]} has no manifest: " . implode("\n", $lines));
        file_put_contents($earlier, implode("\n", $lines) . "\n");

        // Checked on the package itself, not the copy: this is about the line.
        exec(sprintf('%s %s --previous=%s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg(self::TOOL), escapeshellarg($earlier)), $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString('keeps every hash of the earlier manifest', implode("\n", $output));
    }

    /**
     * @return array{int, string}
     */
    private function check(string ...$arguments): array
    {
        $command = sprintf('%s %s --root=%s', escapeshellarg(PHP_BINARY), escapeshellarg(self::TOOL), escapeshellarg($this->root));
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        exec($command . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    /**
     * @param \Closure(Manifest): array<mixed> $change
     */
    private static function edit(string $root, \Closure $change): void
    {
        $path = $root . '/resources/scaffold-manifest.json';
        file_put_contents($path, json_encode($change(self::read($path)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * The manifest in the shape the cases change it in; a field of another type fails the case here.
     *
     * @return Manifest
     */
    private static function read(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['files'] ?? null)) {
            self::fail("{$path} has no files list.");
        }
        $files = [];
        foreach ($data['files'] as $entry) {
            if (!is_array($entry) || !is_array($entry['previous_sha256'] ?? null)) {
                self::fail("{$path}: an entry without a history list.");
            }
            $history = [];
            foreach ($entry['previous_sha256'] as $hash) {
                $history[] = self::text($hash, 'previous_sha256');
            }
            $files[] = [
                'path' => self::text($entry['path'] ?? null, 'path'),
                'current_sha256' => self::text($entry['current_sha256'] ?? null, 'current_sha256'),
                'previous_sha256' => $history,
                'category' => self::text($entry['category'] ?? null, 'category'),
                'critical' => self::flag($entry['critical'] ?? null, 'critical'),
                'auto_update' => self::flag($entry['auto_update'] ?? null, 'auto_update'),
                'preserve_executable' => self::flag($entry['preserve_executable'] ?? null, 'preserve_executable'),
                'notes' => self::text($entry['notes'] ?? null, 'notes'),
            ];
        }

        // The retired list is carried as it is: since step 7b the shipped manifest
        // has one, and an edit that dropped it would make every case fail on that.
        return [
            'schema_version' => self::text($data['schema_version'] ?? null, 'schema_version'),
            'generated_at' => self::text($data['generated_at'] ?? null, 'generated_at'),
            'files' => $files,
        ] + (is_array($data['retired'] ?? null) ? ['retired' => $data['retired']] : []);
    }

    private static function text(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            self::fail("{$field} is not a string in the manifest the case starts from.");
        }

        return $value;
    }

    private static function flag(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            self::fail("{$field} is not a boolean in the manifest the case starts from.");
        }

        return $value;
    }

    /**
     * @param \Closure(Entry): array<mixed> $change
     */
    private static function editEntry(string $root, string $path, \Closure $change): void
    {
        $found = false;
        self::edit($root, static function (array $manifest) use ($path, $change, &$found): array {
            foreach ($manifest['files'] as $i => $entry) {
                if ($entry['path'] === $path) {
                    $manifest['files'][$i] = $change($entry);
                    $found = true;
                }
            }
            return $manifest;
        });
        self::assertTrue($found, "No entry for {$path} in the copy: the case would change nothing.");
    }

    private function copyTree(string $from, string $to): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        mkdir($to, 0755, true);
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $target = $to . '/' . substr($item->getPathname(), \strlen($from) + 1);
            if ($item->isDir()) {
                mkdir($target, 0755, true);
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }
}
