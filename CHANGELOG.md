# Changelog

Changes to `semitexa/installer` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- On a Mac, `bin/semitexa` could write over an `/etc/resolver/test` that another tool (dnsmasq, Valet) made while it asked "Create it?" or while `sudo` asked for the password, and kept no copy. It makes the file only where there is none now. One that appeared meanwhile is shown, and you are asked whether to replace it and keep a copy.
- Before it replaces that file, `sudo` asks for the password first, and the file is compared with what you were shown after that. If `sudo` refuses, or another tool writes the file meanwhile, the file is left as it is and the launcher says so.
