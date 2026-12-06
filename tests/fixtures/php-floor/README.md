# Fixtures

Responses from the two WordPress.org endpoints used by the tests.

- `stats-php*.json`: `https://api.wordpress.org/stats/php/1.0/`
- `version-check*.json`: `https://api.wordpress.org/core/version-check/1.7/`
- `stats-php-empty.json` and `stats-php-malformed.json` cover the failure paths.

These files have the real endpoints' shape but **synthetic values**; they were
written without network access to WordPress.org. Re-record them with
`bin/record-fixtures.sh` and keep the tests' expected numbers in step.
