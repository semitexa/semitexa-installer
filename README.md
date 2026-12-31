# Semitexa Installer

Docker-based project scaffolder that bootstraps a new Semitexa application with a single command.

## Install a new project

The canonical way is the one-liner. It checks Docker, runs this installer image, registers the app with the local port broker and prints the next steps:

```bash
curl -fsSL https://semitexa.com/install.sh | bash -s my-project
cd my-project
bin/semitexa server:start
bin/semitexa orm:sync
```

You can also run the image directly against an empty directory:

```bash
mkdir my-project && cd my-project
docker run --rm -v "$(pwd)":/app semitexa/installer install
./bin/semitexa server:start
```

### The light set, for a small site

```bash
docker run --rm -v "$(pwd)":/app semitexa/installer install --essential
```

The project is then [`semitexa/essential`](https://github.com/semitexa/semitexa-essential) in place of `semitexa/ultimate`: server-rendered pages on SQLite and Redis, ten Semitexa packages, no MySQL and no NATS container. The packages are the same ones, so a project moves to the full set by adding packages.

The settings that make it light are in `.env.essential`. Commit it: `.env` is not committed, and the first `bin/semitexa` command in a clone makes it from there.

Prerequisites: Docker with Compose v2 and a user in the `docker` group. No PHP or Composer on the host. Documentation: https://semitexa.com/docs

### The site, the worker and commands

Each runs in containers of its own, so what one takes of memory and of the processor is not the others':

| Part | Image | Limits in `.env` | How long it lives |
|---|---|---|---|
| The site | `http` (about 210 MB) with `HTTP_IMAGE=http`, else the full one | `HTTP_MEMORY_LIMIT`, `HTTP_CPUS` | until `server:stop` |
| The worker | the full one (about 850 MB) | `WORKER_MEMORY_LIMIT`, `WORKER_CPUS` | until `server:stop`; with `WORKER_ON_DEMAND` php comes only when there is work |
| A command | the full one | `CLI_MEMORY_LIMIT`, `CLI_CPUS` | while it runs |

Both images are stages of the project's one `Dockerfile` and have the same PHP and Swoole. A new project has `HTTP_IMAGE=http` and `CLI_MEMORY_LIMIT=75%`; `.env.default` says what each setting does.

## Purpose

Packages the project scaffold and installation logic into a standalone Docker image. Running the container against an empty directory produces a ready-to-run Semitexa project with Docker Compose configuration, environment defaults, and application entrypoints.

## Role in Semitexa

Standalone tool with no runtime dependency on other Semitexa packages. Produces a project skeleton that pulls in `semitexa/core` and other packages via Composer.

## Key Features

- Single-command project scaffolding via `docker run`
- Docker Compose base configuration plus overlays for MySQL, Redis, NATS, Ollama and tests
- Environment template with sensible defaults
- `--force` flag for overwriting existing scaffolds
- `--essential` flag for the light set of packages
- Alpine-based minimal Docker image
