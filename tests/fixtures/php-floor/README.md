# Fixtures

Responses from the two WordPress.org endpoints used by the tests.

- `stats-php*.json`: `https://api.wordpress.org/stats/php/1.0/`
- `version-check*.json`: `https://api.wordpress.org/core/version-check/1.7/`

`stats-php.json` and `version-check.json` are real responses, recorded on
2026-12-06 with `bin/record-fixtures.sh`. When you re-record them, update the
numbers in `UsageTest` and `MonitorTest::testRecordedWordPressOrgResponsesRunEndToEnd`.

The other files are synthetic, so that tests don't depend on real-world numbers:

- `stats-php-approaching.json`: PHP 7.4 and older on 8.6%, an approaching week
  for a 7.4 floor. Most `MonitorTest` scenarios use it.
- `stats-php-ready.json`: a ready week (under 5%).
- `version-check-core-8.0.json`: core requires PHP 8.0.
- `stats-php-empty.json` and `stats-php-malformed.json` cover the failure paths.
