# Implementation notes and assumptions

Where the spec was unclear, the code does the following. Each is easy to change.

1. **Week keys.** History and counts are keyed by the Monday that starts the ISO
   week (`2026-12-07` = `2026-W50`), matching the `week` field in the spec's
   `history.json` example. Entries whose week isn't a Monday, or is after the
   current week, are dropped when history or the feed is read.
2. **Counts come from history.** The weeks below `ready_below_percent` (and the
   ceiling's weeks above) are the trailing run of weekly entries in `history.json`
   that meet the threshold. Weeks with no data are skipped; a missing week ends the
   run. Nothing is counted in the run state, so a rerun, or a reading for an
   earlier week, can't count a week twice. Three no-data weeks in a row fail the run.
3. **Core dropped on a no-data week.** If the PHP stats are invalid but core's
   minimum is known and above the floor, the state is still `core_dropped`.
4. **Baseline tickets.** The floor baseline applies when no configured ticket
   uses a floor state; the ceiling baseline when a ceiling is set and no ticket
   uses a ceiling state. The ceiling baseline uses the label `php-floor:ceiling`.
5. **Tickets are opened once.** A ticket is opened the first time its condition
   holds for the current floor (or ceiling) and never reopened or commented on.
   Its body ends with `<!-- wp-php-floor-monitor:ticket <id>@<scope> -->`; before
   opening, the run looks for an issue with that marker (among the ticket's first
   label, or the 300 newest issues when it has none), so a lost state block can't
   cause a duplicate. Ceiling tickets get the ceiling's trigger sentence as
   `{{trigger}}`.
6. **Shared feed.** `history_feed_url` is a new optional config field (not in the
   spec's config block) so the feed location isn't hard-coded. With the feed, the
   reading is the feed's latest week. If the feed is unreachable or more than 10
   days old, the run fetches WordPress.org directly instead. The feed is published
   by `bin/publish-feed.php`, which reads only WordPress.org.
7. **Chart URL.** The issue links to
   `https://github.com/<repo>/raw/<data_branch>/php-floor.svg?v=<date>`. This
   needs checking on a real repository (private repositories in particular).
8. **Keepalive** uses the REST endpoint `PUT /actions/workflows/<file>/enable`.
9. **GitHub API.** Calls go straight to the REST API with curl and a JSON body;
   titles never reach a command line. Pinning the tracking issue uses the GraphQL
   `pinIssue` mutation and only warns if it fails.
10. **Tracking issue.** The open issue with the tracking label that a bot opened,
    or whose body holds the state block. Labelling someone else's issue doesn't
    get it overwritten.
11. **Data branch refused.** The tracking issue still updates, but the run fails
    and that week isn't counted until the history is saved.

## Not done yet

- The real GitHub client is tested by reading a public repository in dry-run
  mode; writes are tested against an in-memory GitHub only.
