# Changelog

Changes to `semitexa/installer` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.31.2212 — 2026-12-31

### Added
- `install --essential` makes a project of the light set, `semitexa/essential`: pages on SQLite and Redis, ten Semitexa packages, no MySQL and no NATS container. It writes `.env.essential` with the settings that make it light. Commit that file: where a clone has no `.env`, the first `bin/semitexa` command makes it from there. Without the option an installation is the full set, as before.
- `SEMITEXA_ESSENTIAL_VERSION` in `.env` pins the first start of a light project to one release, as `SEMITEXA_ULTIMATE_VERSION` does for the full set.
- `bin/semitexa sh` opens a shell in the app container, as your user: for `composer` and the tools in `vendor/bin`. `bin/semitexa sh -c '<command>'` runs one command there. The installer had named this command for a long time, and it was not there.
- `WORKER_ON_DEMAND` in `.env` (seconds; 60 is a good value), for a small site whose only background work is its schedule and its pictures: no worker process waits in memory (about 1 MB in place of 50), and every so many seconds what is due is planned and run. An uploaded picture is not kept waiting for that: its sizes are made within a second or two. As soon as a package brings a queue to read, the resident worker runs as before. The light set has the line; a project without it changes nothing.
- `HTTP_IMAGE` in `.env`, set to `http`, runs the site in an image of its own: the same PHP, Swoole and extensions, without imagick, pcntl, pcov, git, composer, ssh, node and the compiler. It is 210 MB in place of 850, and what is not in it cannot be used by whoever gets into the site. Commands and the worker keep the full image; both come from the one `Dockerfile` (stages `cli` and `http`). A new project has the line. An existing one runs as before until you add it and restart. So does one whose own `docker-compose.yml` or `docker-compose.override.yml` builds `app` from a Dockerfile without that stage, or from another stage. **Check** first that no page of yours calls one of these tools: PHPStan reports it as `semitexa.cliOnly` (`bin/semitexa sh -c 'vendor/bin/phpstan analyse --memory-limit=1G'`).
- With `HTTP_IMAGE=http` the site starts no program, loads no library and changes no code. PHP's functions for it (`exec`, `proc_open` and the like) are switched off there, and the kernel refuses what no setting names, such as Swoole's `System::exec()`. The project is mounted for reading only (`docker-compose.site.yml`, loaded before your `docker-compose.override.yml`): the site writes in `var`, `public/assets/ssr` and memory (`/tmp`, `/dev/shm`), and its cache is in `var/cache/site`, from which no command runs PHP. Keeping a page from writing through a command that runs beside the site takes Linux 5.19 or newer; an older kernel says so in the site's log. Commands and the worker work as before. **Check** a page that writes elsewhere in the project: name its directory in `docker-compose.override.yml`, as the head of `docker-compose.site.yml` shows.
- Limits of memory and processor for each part, in `.env`: `HTTP_MEMORY_LIMIT` and `HTTP_CPUS` for the site, `WORKER_MEMORY_LIMIT` and `WORKER_CPUS` for the worker, `CLI_MEMORY_LIMIT` and `CLI_CPUS` for a command, whose memory may also be a share of the machine's, such as `75%`. A command or a worker's job that takes more memory is ended with a message that names the line to raise, and the site goes on; one that reaches its share of the processor is only slowed down. Nothing is limited until it is set; a new project has `CLI_MEMORY_LIMIT=75%`, and the light set limits all three. For the site and the worker, set a limit here or in `docker-compose.override.yml`, not in both. Where `.env` limits one of them, a full `server:restart` asks Docker first whether it takes the limits, and stops nothing when it does not. As soon as `CLI_MEMORY_LIMIT` or `CLI_CPUS` is set, a command has these two, and none of the limits of memory and processor the override gives `app`. A `docker-compose.yml` of the project's own that does not know the limits is named at `server:start` and `server:restart`.

### Changed
- A command (`bin/semitexa orm:sync`, `sh`, `mcp` and every other) runs in a container of its own beside the running site. It ran inside the site's container before, and took its memory from the site. It joins the site's network and processes, so `localhost`, the names of the services and `server:reload` work as they did. Where the machine is short, the site is preferred, then the worker, then commands: each gets more of the processor than the next, and is usually ended later for the memory. A project's `docker-compose.override.yml` applies to commands as before. **Check** a script of yours that looks for a command with `docker exec` in the app's container: it is in another one now, and ends with its command. So does what a command leaves outside the project's directory, in `/tmp` or installed from `bin/semitexa sh`: the next command and the site do not see it.

### Fixed
- On SQLite `bin/semitexa test:run` ran PHPUnit on the site's own database file. It gets one of its own now, `var/database/semitexa_test.sqlite`; `DB_TEST_SQLITE_PATH` moves it, and naming the site's file there is refused. E2E specs still run against the running app and its data, and the run says so. **Check** a site on SQLite whose tests write rows: what they left is still in its database.
- The project's `.gitignore` names `var/database/` and `var/ledger/`. A site on SQLite keeps its data there, and `git add .` put the file into the commit. **Check** a project that already runs on SQLite: `git ls-files var/database var/ledger` should list nothing. If it does, `git rm --cached` takes the file out of the next commit, not out of the history.

## 2026.12.31.0130 — 2026-12-31

### Added
- `bin/semitexa preview:snapshots --before=<address> --after=<address>` takes pictures of the pages a change touches, in light and dark, and marks what differs. Name pages with `--page=/prices`; the two sides can be taken on different days. The pictures are in `var/run/preview-snapshots/<name>/`. It needs a `semitexa/dev` that can take them, and says so otherwise.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- On a Mac, `bin/semitexa` could write over an `/etc/resolver/test` that another tool (dnsmasq, Valet) made while it asked "Create it?" or while `sudo` asked for the password, and kept no copy. It makes the file only where there is none now. One that appeared meanwhile is shown, and you are asked whether to replace it and keep a copy.
- Before it replaces that file, `sudo` asks for the password first, and the file is compared with what you were shown after that. If `sudo` refuses, or another tool writes the file meanwhile, the file is left as it is and the launcher says so.
