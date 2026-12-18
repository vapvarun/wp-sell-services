#!/usr/bin/env bash
# The one release build: `grunt release` (smoke-gated, autoloader-gated). Never `grunt dist`.
# Afterwards restore the tracked autoloader: composer dump-autoload --no-dev, stage, then composer dump-autoload.
set -euo pipefail
cd "$( dirname "${BASH_SOURCE[0]}" )/.."
exec ./node_modules/.bin/grunt release "$@"
