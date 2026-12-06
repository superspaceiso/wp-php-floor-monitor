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
   week twice if the feed hasn't updated yet. If the feed is unreachable or more
   than 10 days old, the run fetches WordPress.org directly instead.
7. **Chart URL.** The issue links to
   `https://github.com/<repo>/raw/<data_branch>/php-floor.svg?v=<date>`. This
   needs checking on a real repository (private repositories in particular).
8. **Keepalive** uses the REST endpoint `PUT /actions/workflows/<file>/enable`,
   which is what `gh workflow enable` calls.
9. **Writes and the pinned issue.** Every write uses `gh api --input <file>`;
   titles never reach a command line. Pinning the tracking issue uses the GraphQL `pinIssue`
   mutation and only warns if it fails.
10. **History while the data branch is blocked.** A refused push uploads the chart
    and history as the fixed-name artifact `wp-php-floor-monitor-data`
    (`overwrite: true`, so a rerun attempt replaces its own). Every run looks up
    the newest unexpired artifact by that name, downloads it with
    `gh api .../actions/artifacts/<id>/zip` and merges its `history.json` with the
    branch's: each week keeps the entry with the later `fetched_at`, so a stale
    artifact can't undo a newer reading on the branch. The zip is read in pure PHP
    (`Zip`), because the runner's PHP isn't guaranteed the zip extension. If the
    artifacts can't be listed or read, the run warns and uses the branch alone.
    Two monitor workflows in one repository would share the artifact name.

## Not done yet

- Third-party actions are referenced by tag and need pinning to full commit SHAs
  before `v1`: `shivammathur/setup-php` (in `action.yml` and twice in `ci.yml`,
  marked TODO), `actions/upload-artifact` (twice in `action.yml`, marked TODO),
  `actions/create-github-app-token` (in `publish-feed.yml`, marked TODO) and
  `actions/checkout` (three times in `ci.yml`, in `publish-feed.yml` and in the
  example workflow, not yet marked).
- Reading the data artifact back is tested against an in-memory GitHub only; the
  real `gh api .../zip` download (it follows a redirect to blob storage) needs
  checking on a repository whose data branch push is refused.
- The rulesets and the feed GitHub App are set up by hand (see
  [`.github/rulesets/README.md`](.github/rulesets/README.md)). Until
  `FEED_APP_ID` is set and `monitor-data.json` is imported, `publish-feed.yml`
  writes with the workflow token and `monitor-data` isn't limited to CI.
