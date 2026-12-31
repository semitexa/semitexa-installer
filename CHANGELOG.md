# Changelog

Changes to `semitexa/installer` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## Unreleased

### Added
- `install --essential` makes a project of the light set, `semitexa/essential`: pages on SQLite and Redis, ten Semitexa packages, no MySQL and no NATS container. It writes `.env.essential` with the settings that make it light. Commit that file: where a clone has no `.env`, the first `bin/semitexa` command makes it from there. Without the option an installation is the full set, as before.
- `SEMITEXA_ESSENTIAL_VERSION` in `.env` pins the first start of a light project to one release, as `SEMITEXA_ULTIMATE_VERSION` does for the full set.
- `bin/semitexa sh` opens a shell in the app container, as your user: for `composer` and the tools in `vendor/bin`. `bin/semitexa sh -c '<command>'` runs one command there. The installer had named this command for a long time, and it was not there.
- `WORKER_ON_DEMAND` in `.env` (seconds; 60 is a good value), for a small site whose only background work is its schedule: no worker process waits in memory (about 1 MB in place of 50), and every so many seconds what is due is planned and run. As soon as a package brings a queue to read, the resident worker runs as before. The light set has the line; a project without it changes nothing.
- The image has a second set of PHP's ini files, without imagick. `PHP_INI_SCAN_DIR=/usr/local/etc/php/light.d` in `.env` takes it: 5 MB less for a site without `semitexa/media`, which is all that calls imagick. The light set has the line; take it out before adding `semitexa/media` or `semitexa/cms`. Every other project loads imagick as before.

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
