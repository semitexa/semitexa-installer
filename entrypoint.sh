#!/bin/sh
set -e

COMMAND="${1:-help}"
shift || true

case "$COMMAND" in
    install)
        exec sh /installer/commands/install.sh "$@"
        ;;
    help|--help|-h)
        cat <<'EOF'
Semitexa Installer

Usage:
  docker run --rm -v "$(pwd)":/app semitexa/installer <command>

Commands:
  install [--force]   Scaffold a new Semitexa project into the current directory
  install --essential The same with the light set for a small site: SQLite, Redis, fewer packages
  help                Show this help

Example:
  mkdir my-project && cd my-project
  docker run --rm -v "$(pwd)":/app semitexa/installer install
  ./bin/semitexa server:start
EOF
        ;;
    *)
        echo "[ERROR] Unknown command: $COMMAND" >&2
        echo "Run with 'help' to see available commands." >&2
        exit 1
        ;;
esac
