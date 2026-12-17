#!/usr/bin/env bash
# Local CI: the blocking static jobs of .github/workflows/ci.yml plus the repo's own guards.
# Runs them all, then exits non-zero if any failed. Usage: bin/local-ci.sh [since-tag]
set -uo pipefail
cd "$( dirname "${BASH_SOURCE[0]}" )/.."
SINCE="${1:-$(git describe --tags --abbrev=0 2>/dev/null)}"
WP_ROOT="$(cd ../../.. && pwd)"
FAIL=0
step(){ echo "== $1"; shift; "$@" || { echo "FAIL: $*"; FAIL=1; }; }
step "WPCS"      vendor/bin/phpcs --standard=phpcs.xml -q --no-colors
step "PHPStan"   bin/phpstan-run analyse --no-progress --memory-limit=2G
step "Guards"    bash -c 'bin/run-guards.sh | tee /dev/stderr | grep -q "red=0"'
step "Docs"      python3 bin/docs-audit.py
step "Catalog"   bash -c "cd '$WP_ROOT' && wp --require=wp-content/plugins/wp-sell-services/bin/qa-catalog-admin.php eval-file wp-content/plugins/wp-sell-services/bin/qa-catalog-check.php wp-content/plugins/wp-sell-services strict since=$SINCE 2>/dev/null | tee /dev/stderr | grep -q ' 0 fail'"
echo; [ "$FAIL" -eq 0 ] && echo "local-ci: all passed" || echo "local-ci: FAILED"
exit $FAIL
