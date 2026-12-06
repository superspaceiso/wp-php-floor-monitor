#!/usr/bin/env bash
# Re-record the WordPress.org responses used by the tests.
set -euo pipefail
dir="$(cd "$(dirname "$0")/.." && pwd)/tests/fixtures/php-floor"
ua="wp-php-floor-monitor-fixtures/1"
curl -fsS -m 10 -A "$ua" https://api.wordpress.org/stats/php/1.0/ -o "$dir/stats-php.json"
curl -fsS -m 10 -A "$ua" https://api.wordpress.org/core/version-check/1.7/ -o "$dir/version-check.json"
echo "Recorded into $dir. Update expected shares in tests/Unit if they changed."
