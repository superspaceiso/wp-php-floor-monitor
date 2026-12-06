# Implementation notes and assumptions

Where the spec was unclear, the code does the following. Each is easy to change.

1. **Week keys.** History and counts are keyed by the Monday that starts the ISO
   week (`2026-12-07` = `2026-W50`), matching the `week` field in the spec's
   `history.json` example.
2. **Rerun with a different reading.** A rerun in the same week recomputes the
   count from the count before that week, so a corrected reading can move the
   week in or out of the count, but never count it twice.
3. **Core dropped on a no-data week.** If the PHP stats are invalid but core's
   minimum is known and above the floor, the state is still `core_dropped`.
4. **Baseline tickets.** The floor baseline applies when no configured ticket
   uses a floor state; the ceiling baseline when a ceiling is set and no ticket
   uses a ceiling state. The ceiling baseline uses the label `php-floor:ceiling`.
5. **Comments instead of duplicates.** An open ticket gets a comment when its
   condition lapses and then holds again. A ticket closed as "not planned" is
   snoozed for `snooze_weeks` from its close date; when the snooze ends and the
   condition still holds it gets one comment and is snoozed again.
6. **Shared feed.** `history_feed_url` is a new optional config field (not in the
   spec's config block) so the feed location isn't hard-coded. With the feed, the
   reading for the count is the feed's latest week, so a project can't count a
   week twice if the feed hasn't updated yet.
7. **Chart URL.** The issue links to
   `https://github.com/<repo>/raw/<data_branch>/php-floor.svg?v=<date>`. This
   needs checking on a real repository (private repositories in particular).
8. **Keepalive** uses the REST endpoint `PUT /actions/workflows/<file>/enable`,
   which is what `gh workflow enable` calls.
9. **Writes and the pinned issue.** Every write uses `gh api --input <file>`; titles never reach a
   command line. Pinning the tracking issue uses the GraphQL `pinIssue`
   mutation and only warns if it fails.

## Not done yet

- PHP-CS-Fixer, PHPStan and Rector are configured but haven't been run yet: the
  build environment couldn't download them from GitHub. Before the first push, run
  `composer install`, then `composer cs:fix`, `composer rector` and
  `composer phpstan`, and commit the fixes. If PHPStan reports findings you'd
  rather adopt for now, run `composer phpstan:baseline` and enable the baseline
  include in `phpstan.neon.dist`.
- `shivammathur/setup-php` and `actions/upload-artifact` are referenced by tag
  with a TODO; they need pinning to full commit SHAs before `v1`.
- With `history_source: local` and a blocked data branch, the next run doesn't
  yet read the previous run's artifact back.
- Fixtures under `tests/fixtures/php-floor/` have the endpoints' real shape but
  synthetic values: WordPress.org wasn't reachable from the build environment.
  Re-record with `bin/record-fixtures.sh`.
- `yourvendor` is a placeholder in `action.yml`, `composer.json`, the default
  feed URL and the example workflow.
