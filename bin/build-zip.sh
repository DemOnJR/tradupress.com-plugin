#!/usr/bin/env bash
# Build dist/tradu-<version>.zip for WordPress.org (excludes tests, README.md, dotfiles, AI-tool files).
set -e
cd "$(dirname "$0")/.."
python -I bin/build-zip.py
