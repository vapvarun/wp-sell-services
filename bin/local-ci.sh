#!/usr/bin/env bash
# Local CI: the blocking static jobs of .github/workflows/ci.yml plus the repo's own guards.
# Runs them all, then exits non-zero if any failed. Usage: bin/local-ci.sh [since-tag]
# The guards write to the local site's database: run it only when nobody is walking that site.
set -uo pipefail
cd "$( dirname "${BASH_SOURCE[0]}" )/.."
SINCE="${1:-$(git describe --tags --abbrev=0 2>/dev/null)}"
WP_ROOT="$(cd ../../.. && pwd)"
FAIL=0
step(){ echo "== $1"; shift; "$@" || { echo "FAIL: $*"; FAIL=1; }; }
step "WPCS"      vendor/bin/phpcs --standard=phpcs.xml -q --no-colors
step "PHPStan"   bin/phpstan-run analyse --no-progress --memory-limit=2G
# The guards include contract scripts that create and delete orders on this site's database:
# never run this while someone walks the site, and hand back every invoice number they take.
SEQ_FILE="$(mktemp "${TMPDIR:-/tmp}/wpss-seq.XXXXXX")"
( cd "$WP_ROOT" && wp eval-file wp-content/plugins/wp-sell-services/bin/test-invoice-seq.php save "$SEQ_FILE" 2>/dev/null )
step "Guards"    bash -c 'bin/run-guards.sh | tee /dev/stderr | grep -q "red=0"'
( cd "$WP_ROOT" && wp eval-file wp-content/plugins/wp-sell-services/bin/test-invoice-seq.php settle "$SEQ_FILE" 2>/dev/null )
rm -f "$SEQ_FILE"
step "Docs"      python3 bin/docs-audit.py
step "Catalog"   bash -c "cd '$WP_ROOT' && wp --require=wp-content/plugins/wp-sell-services/bin/qa-catalog-admin.php eval-file wp-content/plugins/wp-sell-services/bin/qa-catalog-check.php wp-content/plugins/wp-sell-services strict since=$SINCE 2>/dev/null | tee /dev/stderr | grep -q ' 0 fail'"
echo; [ "$FAIL" -eq 0 ] && echo "local-ci: all passed" || echo "local-ci: FAILED"
exit $FAIL
