# Adversarial review: wp-php-floor-monitor

Reviewed at `5a0f404`. The review assumes things go wrong: other workflows,
contributors and maintainers act in unexpected ways, the network fails partway
through a run, and the data is hostile. Findings marked **verified** were
reproduced with a script that runs the real `Monitor`, `Rules` and `History`
classes against `tests/Support/FakeGitHub` (see [Appendix](#appendix-reproduction-output)).

## Summary

| # | Severity | Finding | Status |
|---|---|---|---|
| 1 | **High** | Any workflow run, including a fork PR's, can plant a `wp-php-floor-monitor-data` artifact that is merged into history and, from this repo, into the **shared feed every consumer trusts** | verified (merge logic) |
| 2 | **High** | Duplicate tickets: the only record of what's been opened lives in the tracking issue body. Closing or relabelling that issue, or a failure partway through a run, re-opens every ticket | verified |
| 3 | **High** | A single "no data" week makes every open ticket get a "The condition for this issue holds again" comment the following week | verified |
| 4 | Medium | The consecutive-weeks count can double-count when the reading week goes backwards, and counts weeks months apart as consecutive | verified |
| 5 | Medium | `History::mergeFeed` drops local weeks the feed doesn't have, so a week fetched directly while the feed was down disappears on the next run | verified |
| 6 | Medium | A label is enough to take over the tracking issue: the newest open issue with the label has its body overwritten | by reading |
| 7 | Medium | The entry point catches only two exception types, so other failures crash without outputs | by reading |
| 8 | Medium | `publish()` treats every 403/404/409/422 as "rules refused", which hides races and bad refs | by reading |
| 9 | Medium | `data_branch` can be the default branch, so history and the chart get committed onto `main` | by reading |
| 10 | Low | A symlinked ticket template can read files outside the checkout (e.g. `/proc/self/environ`) into a public issue | by reading |
| 11 | Low | Assorted smaller issues: unescaped notes, a possible pipe deadlock, pagination, no size cap, config cross-checks | by reading |

[Over-engineering and how to simplify](#over-engineering-and-how-to-simplify)
covers what could be removed. The shared feed stays, published by a dedicated
script. Cutting the artifact fallback and the stored counters would delete the
code behind findings 1, 4 and 8, rather than patching it.

## Status on this branch

The simplifications were done first, then the fixes that were still needed.

| Item | Status |
|---|---|
| S1 Dedicated feed publisher | Done. `bin/publish-feed.php` / `FeedPublisher` reads only WordPress.org; release step removed; the workflow needs only `contents: write` |
| S2 Artifact fallback | Removed (`Zip`, artifact listing/download, `History::merge`, the data artifact step). A refused push fails the run |
| S3 Counts from history | Done. `History::streak()` / `invalidStreak()`; `RunState` keeps only floor, tickets and keepalive |
| S4 Chart | Done: `src/Chart/` replaced by `src/MermaidChart.php`, a Mermaid xychart in the tracking issue body. Only `history.json` is published; `chart-url` is the tracking issue URL |
| S5 Floor/ceiling as one rule | Not done (would change the config format) |
| S6 Ticket lifecycle | Done. Opened once, never touched again; `snooze_weeks` deprecated with a warning |
| S7 curl instead of `gh` | Done. Real status codes and messages, no subprocesses |
| S8 Tooling | Done. PHP 8.3 only; Rector is no longer a CI check. **`.github/rulesets/main.json` must be re-imported** |
| Findings 1, 4, 5, 8 | Fixed by S1–S3 plus week bounds in `History::fromJson` and the union `mergeFeed` |
| Finding 2 | Fixed: ticket body markers, looked up before opening |
| Finding 3 | Fixed by S6 (no "holds again" comments at all) |
| Finding 6 | Fixed: the tracking issue must be bot-authored or carry the state block |
| Finding 7 | Fixed: catch-all `Throwable`, fallback outputs on every failure |
| Finding 9 | Fixed: default branch refused, stricter branch names, per-segment ref encoding |
| Finding 10 | Fixed: `RepoPath` resolves symlinks and `..` |
| Finding 11 | Mostly fixed: notes escaped, deadlock gone with S7, response size cap, `next`/`ceiling` checked against `floor`, issue number 0 rejected, floor moving down handled. Milestone pagination is not done |

## Where the trust boundaries are

The weak points sit where data from outside the repo's own commits (feed,
artifacts, issue state) can change decisions without being checked.

```mermaid
flowchart TD
    subgraph Untrusted["Untrusted or weakly trusted inputs"]
        WPORG[WordPress.org stats + version-check]
        FEED["Shared feed history.json<br/>(any https URL)"]
        ART["Artifacts named<br/>wp-php-floor-monitor-data<br/>(any workflow run in the repo)"]
        ISSUE["Tracking issue body<br/>(found by label only)"]
    end

    subgraph Run["Monitor::run()"]
        F1[FloorSources::agree] --> F2[fetch]
        F2 --> F3[RunState::fromIssueBody]
        F3 --> F4["localHistory()<br/>History::merge(branch, artifact)"]
        F4 --> F5[Rules::evaluateFloor / Ceiling]
        F5 --> F6["History::mergeFeed + upsert"]
        F6 --> F7["publish(): commit to data_branch<br/>or fall back to the artifact"]
        F7 --> F8["Tickets::plan → createIssue / comment"]
        F8 --> F9["updateIssue(tracking body + state)"]
    end

    WPORG --> F2
    FEED -->|"latest() picks the reading week<br/>no week-bounds check"| F2
    ART -->|"newest by created_at<br/>no origin check"| F4
    ISSUE --> F3

    F8 -. "crash here = tickets opened<br/>but never recorded" .-> F9
    F7 -->|"this repo only"| PUB[(monitor-data/history.json<br/>= shared feed)]
    PUB -->|"read by every consumer"| FEED

    classDef bad fill:#fde2e1,stroke:#c0392b,color:#000;
    class ART,ISSUE,FEED bad;
```

---

## 1. Planted artifacts can poison history and the shared feed (High)

**Where:** `GitHub::latestArtifact` (`src/GitHub.php:211`), `Monitor::localHistory`
(`src/Monitor.php:315`), `History::clean` / `merge` / `latest`
(`src/History.php:48`, `:135`, `:170`), `WordPressOrg::feed` (`src/WordPressOrg.php:50`).

`latestArtifact` takes the newest unexpired artifact **in the repository** with
the fixed name. It doesn't check which workflow, event, branch or head repository
produced it. `actions/upload-artifact` works in `pull_request` runs from forks, and
those runs use the PR's own workflow files, so a contributor whose runs aren't held
for approval can upload a crafted `history.json` under that name.

The merge then trusts whatever is in it:

- `History::clean` accepts any `YYYY-MM-DD` as a week. It doesn't have to be a
  Monday or in the past. Verified: `2099-01-05` and `2026-12-08` (a Tuesday) are both
  kept.
- `History::merge` keeps the entry with the later `fetched_at`, so a far-future
  `fetched_at` wins every later merge. The real data can never replace it. Verified.
- `History::latest()` returns the entry with the highest week key, so a future week
  becomes "the latest". Verified.

**Blast radius:** `publish-feed.yml` runs the monitor on **this** repository, and
its `monitor-data/history.json` is the default `history_feed_url` for every
consumer. A poisoned future week with, say, `{"7.4": 0, "8.0": 100}` gets pushed
to the feed. Each consumer's `fetch()` takes `$feed->latest()` as this week's
reading. The freshness check passes because it uses the attacker's own
`fetched_at`, so `share = 0`, and the next run makes every consumer `ready`, which
opens "Drop PHP 7.4" tickets across every repo that uses the default feed.

```mermaid
sequenceDiagram
    autonumber
    actor A as Fork PR author
    participant CI as pull_request run (PR's own ci.yml)
    participant Arts as Repo artifacts
    participant Pub as publish-feed (this repo, Monday 03:23)
    participant Feed as monitor-data/history.json
    participant C as Every consumer (Monday 06:17)

    A->>CI: PR adds a step: upload-artifact name=wp-php-floor-monitor-data
    CI->>Arts: history.json with week 2099-01-05, dist {7.4: 0}, fetched_at 2099-…
    Pub->>Arts: latestArtifact("wp-php-floor-monitor-data")
    Arts-->>Pub: attacker's zip (newest, no origin check)
    Pub->>Pub: History::merge → 2099 entry kept (later fetched_at)
    Pub->>Feed: commit history.json (now contains 2099-01-05)
    C->>Feed: feed(): latest() = 2099-01-05, fetched_at is "fresh"
    C->>C: share(7.4) = 0% → count advances → ready
    C->>C: open "Drop PHP 7.4 compatibility" in every repo
```

**What should change**

1. **Check where the artifact came from.** The list-artifacts response includes
   `workflow_run { id, head_branch, head_repository_id, repository_id }`. Accept an
   artifact only when `head_repository_id === repository_id`, and when its run
   belongs to the **current workflow** (look up `GET /actions/runs/{id}` and
   compare its `path` with the file from `github.workflow_ref`) on the
   **default branch**. Better still, make the artifact name include the workflow
   file so two monitors can't share it either (NOTES.md item 10 already flags this).
2. **Check the bounds of every week entry** in `History::clean`: the date must be a
   Monday (`Week::key($d) === $d`) and no later than `Week::key($now)`. Pass `$now`
   in, or check again in `Monitor` before merging.
3. **Cap `fetched_at`** at `now` when merging, so a future timestamp can't make an
   entry permanent.
4. **The feed publisher shouldn't read artifacts at all.** Add a
   `read_artifacts: false` option, or skip `localHistory()`'s artifact merge when
   the run is the publisher. The feed repo's branch is protected by a ruleset and
   should never be in a state where it needs to fall back to an artifact.
5. **Consumers:** in `WordPressOrg::feed`, reject a feed whose `latest()['week']`
   is after `Week::key($now)`, and base freshness on the **week** as well as
   `fetched_at`.

## 2. Ticket de-duplication depends entirely on the tracking issue body (High)

**Where:** `Monitor::run` steps 3 and 8 to 10 (`src/Monitor.php:57`, `:172-227`),
`Tickets::plan` (`src/Tickets.php:106`).

A ticket counts as already open only if its key (`drop-php@7.4`) is in the
hidden JSON block of the tracking issue. That block is lost or never written when:

- **A maintainer closes the tracking issue**, or removes its label.
  `findOpenIssueByLabel` returns nothing, a new tracking issue is created with empty
  state, and every ticket whose condition holds is opened again. **Verified:**
  with `core_dropped`, week 2 opens a second "Drop PHP 7.4 compatibility" (#4)
  while #2 is still open.
- **A run fails between `createIssue` and `updateIssue`.** Anything can throw
  there: the second `createIssue`, a `comment`, `milestoneNumber`, or the final
  `PATCH`. The issues already created are never recorded, and the next run opens
  them again.
- **The block is edited by hand and corrupted.** `RunState::fromIssueBody` rebuilds
  it. The note says "count reset to 0", but it's silent about the ticket map also
  being wiped. `core_dropped` tickets reopen immediately.

```mermaid
sequenceDiagram
    participant M as Monitor
    participant GH as GitHub
    Note over M,GH: Current
    M->>GH: createIssue("Drop PHP 7.4") → #12
    M->>GH: comment(#9, ...) ✗ 502
    Note over M: GitHubException → exit 1<br/>state never written
    M->>GH: (next week) createIssue("Drop PHP 7.4") → #13 duplicate

    Note over M,GH: Proposed
    M->>GH: search open+closed issues for marker wpfm-ticket:drop-php@7.4
    GH-->>M: none
    M->>GH: createIssue(body includes the marker comment) → #12
    M->>GH: updateIssue(tracking, state with #12) right away
    M->>GH: comment(#9, ...) ✗ 502
    M->>GH: (next week) search marker → finds #12, no duplicate
```

**What should change**

1. **Put an idempotency marker in every ticket body**, e.g.
   `<!-- wp-php-floor-monitor:ticket drop-php@7.4 -->`. Before opening, look for it
   (`GET /search/issues?q=repo:X+"wp-php-floor-monitor:ticket drop-php@7.4"+in:body`,
   or list issues by the ticket's labels with `state=all`). If one is found, adopt it
   into state instead of opening a new one. Then the tracking issue becomes a cache,
   not the only record.
2. **Save state after each write that has side effects.** Patch the tracking
   body straight after each `createIssue`, or at least wrap step 8 in
   `try/finally` so that state reaches `updateIssue` even when a later call fails.
3. **Find the tracking issue by a marker too**, with `state=all`. If it was closed,
   reopen it, or read its state block before creating a new one. Then closing it by
   mistake doesn't lose anything.
4. Make the "rebuilt" note say that the ticket records were reset as well.

## 3. One "no data" week causes spurious "holds again" comments (High)

**Where:** `Tickets::plan` (`src/Tickets.php:182`).

`$record['active'] = $triggered;` runs on every run. When WordPress.org returns
nothing, `floor_state` is `invalid`, so `$triggered` is false and every record goes
inactive. The next valid week, `!$wasActive` is true and each open ticket gets
*"The condition for this issue holds again."* The README promises that "an invalid
week neither advances nor resets the count". The ticket layer doesn't keep that
promise.

**Verified:** ready → ready (ticket #2 opened) → invalid → ready gives one
spurious comment on #2.

**What should change:** skip the update to `active`, and the "holds again" logic,
when the current state for that ticket's scope is `invalid`:

```php
if ($current === Rules::INVALID) {
    $state->tickets[$key] = $record; // keep 'active' as it was
    continue;
}
```

Look at the related design question at the same time. States are exclusive, so a
`when: ["approaching"]` ticket lapses as soon as the state moves on to `ready`.
If the share then rises back above `ready_below` for a week, the ticket gets a
"holds again" comment. If that's not intended, treat `ready` as including
`approaching` for this purpose, or document how it behaves.

## 4. The consecutive-weeks count isn't really about consecutive weeks (Medium)

**Where:** `Rules::count` (`src/Rules.php:126`).

```php
if ($countWeek !== $week) { $base = $count; }
```

- **The week going backwards double-counts.** In shared mode the reading week comes
  from the feed. A rerun in week N can read week N−1 after an earlier attempt that
  same week fetched directly and counted N. `N−1 !== N`, so the count goes up again.
  **Verified:** readings `11-30, 12-07, 11-30` give `consecutive = 3` and `ready`
  with `consecutive_weeks: 3`.
- **Gaps don't reset.** If the workflow was disabled or failed for months,
  `2026-01-05` followed by `2026-05-25` still counts as 2 consecutive weeks.
  **Verified.**

**What should change:**

```php
if ($countWeek !== null && $week < $countWeek) {
    return [$count, $base, $countWeek];          // older reading: ignore
}
if ($countWeek !== null && $week !== $countWeek
    && $week !== Week::addWeeks($countWeek, 1)) {
    $count = 0;                                   // gap: start again
}
```

Decide whether a gap should be filled in from `history.json` (which has the real
weekly readings) rather than reset. Then the count could be **derived from
history** rather than stored, which removes the `count_base` / `count_week`
bookkeeping entirely:

```mermaid
stateDiagram-v2
    [*] --> Derive
    Derive: count = trailing run of history weeks<br/>where share < ready_below,<br/>skipping dist=null weeks,<br/>stopping at any missing week
    Derive --> Ready: count ≥ consecutive_weeks
    Derive --> Approaching: share < warn_below
    Derive --> Watching: otherwise
    Derive --> CoreDropped: core_min > floor
```

## 5. `History::mergeFeed` throws away local-only weeks (Medium)

**Where:** `src/History.php:115`.

The merged result is built only from the feed's entries. Weeks that exist only
locally are lost on the next feed-backed run: for example, a week the project
fetched directly because the feed was down, or weeks older than the feed's own
`history_weeks`. **Verified:** local `[11-30, 12-07]` and feed `[12-07]` give
`[12-07]`.

**What should change:** merge the two. For overlapping weeks take the feed's
`dist`/`core_min` and keep the project's own `floor`/`state`. Keep every week
that's only local. Then `trim()` as now.

## 6. Anyone who can label issues can take over the tracking issue (Medium)

**Where:** `GitHub::findOpenIssueByLabel` (`src/GitHub.php:41`).

The first open issue returned with `php-floor:tracking` (newest first) is treated
as the tracking issue. Its title and body are then **overwritten** by
`updateIssue`. Anyone with triage rights, or a mistake when applying the label,
can point the bot at an unrelated issue and wipe its description.

**What should change:** among the issues with that label, accept only one whose
body contains the `wp-php-floor-monitor-state` marker **and** whose author is the
token's identity (`github-actions[bot]` or the feed app). Store the tracking issue
number in the data branch (e.g. `state.json`) as a second source.

## 7. The entry point catches only two exception types (Medium)

**Where:** `bin/wp-php-floor-monitor.php:97-101`.

- `GitHubException` exits 1 **without setting outputs**. Callers that branch on
  `steps.x.outputs.state` see an empty string.
- `InvalidArgumentException` (missing or odd `GITHUB_REPOSITORY`, e.g. when run
  locally), `JsonException`, `ValueError` and `TypeError` aren't caught, so the run
  ends in a PHP fatal error with a stack trace and no `::error::` annotation.

**What should change:** add a final `catch (\Throwable $e)` that emits
`::error::`, sets the fallback outputs, and exits 1. Set the fallback outputs in
the `GitHubException` branch too.

## 8. `publish()` lumps every failure together as "rules refused" (Medium)

**Where:** `src/Monitor.php:356-367`.

409 and 422 also mean "not a fast-forward" (two runs racing, though the
`concurrency` group in the example prevents that) and "invalid ref". 404 can mean
the token can't see the repo. All of them quietly turn into an artifact fallback
with a note that blames repository rules. That fallback is also the input for
finding 1.

**What should change:** fall back only when the error body says
`Repository rule violations` (GitHub's wording for a ruleset refusal), or for a 403
on the ref update specifically. For a non-fast-forward, read the ref again and
retry once. Surface anything else as an error.

## 9. `data_branch` isn't protected from pointing at a real branch (Medium)

**Where:** `Config::fromArray` (`src/Config.php:111`), `GitHub::commitFiles`.

`"data_branch": "main"` passes validation. `commitFiles` then builds on `main`'s
tree and adds `history.json` and `php-floor.svg` to the default branch every week.
The docblock's "Never touches any other branch" holds only if the config is right.
The pattern also accepts names that aren't valid git refs (`a..b`, `-x`,
`foo.lock`, a trailing `/`).

**What should change:** in `Monitor`, refuse a `data_branch` that equals the
repo's `default_branch`, or any branch whose tip has files other than
`history.json` and `php-floor.svg`. Tighten the pattern to git's ref rules.

Also check the `rawurlencode($branch)` in `git/ref/heads/…`. A branch with a slash
(`feeds/php`) becomes `feeds%2Fphp`. It's worth confirming GitHub resolves that.
`FakeGitHub` decodes it, so the tests can't tell. Encoding each path segment
separately is the safe choice.

## 10. Ticket templates can read files outside the repo through symlinks (Low)

**Where:** `Tickets::__construct` (`src/Tickets.php:70`), `FloorSources::contents`.

The only guard is `str_contains($path, '..')`. A committed symlink
`.github/wp-php-floor-monitor/leak.md → /proc/self/environ` is followed by
`file_get_contents`. That file includes `GH_TOKEN`, and it would be rendered into
a public issue. This needs a commit to the default branch, so it's
defense in depth, but it's a one-line fix.

**What should change:** use `realpath()` on the resolved path and require it to
start with `realpath($projectRoot) . '/'`. Do the same in `FloorSources::contents`.

## 11. Smaller issues

| Where | Issue | Change |
|---|---|---|
| `Report::trackingBody` notes | Notes include `gh` stderr text and artifact `created_at` without escaping | Pass non-constant parts through `Markdown::escape` |
| `GitHub::run` | Reads all of stdout, then stderr. If `gh` writes more than about 64 KB to stderr, both processes block | Send stderr to a temp file, or use `stream_select` |
| `GitHub::milestoneNumber`, `findOpenIssueByLabel` | Only the first page of 100 is read | Paginate (`gh api --paginate`) or search by title |
| `Http::once` | The response size isn't capped, and `history_feed_url` can be any https URL | `CURLOPT_MAXFILESIZE` / a write callback limit (e.g. 2 MB) |
| `Config` | Doesn't check that `next` is above `floor`, or `ceiling.version` above `floor` | Add the cross-field checks |
| `Monitor::floorMoved` | Lowering the floor (8.0 → 7.4) leaves `@8.0` ticket records in state forever, with no comment | Treat any floor change, up or down, the same way |
| `action.yml` / README | The `tickets-opened` output includes nothing when `createIssue` returns `number: 0` | Fail instead. A 0 means the response was unexpected |
| Tests | `FakeGitHub` returns artifacts without `workflow_run` and accepts any ref encoding, so finding 1's fix and the `%2F` question can't be tested | Add those fields to the fake, and add failure-injection tests (throw on the Nth write) for finding 2 |

## Over-engineering and how to simplify

The job is small: once a week, read one JSON endpoint, work out a percentage,
update one issue, and maybe open another. It takes about 3,000 lines of `src/`
plus a GitHub App, two rulesets and a release. Much of that complexity handles
rare situations, and several bugs above come from exactly those parts: findings
1, 4, 5 and 8 all sit in the feed, artifact and counter machinery.

Each item below says what it costs, what it protects against, and what to do
instead. Line counts are from `wc -l` at `5a0f404`.

### Current versus simplified

```mermaid
flowchart LR
    subgraph Now["Now: four places hold state"]
        direction TB
        N1[WordPress.org] --> NM[Monitor]
        N2["Shared feed<br/>(GitHub App, ruleset, release)"] --> NM
        N3["Data branch<br/>history.json + SVG"] <--> NM
        N4["Artifact fallback<br/>+ pure-PHP Zip reader"] <--> NM
        N5["Hidden RunState<br/>counters + ticket map"] <--> NM
        NM --> N6["Generic SVG chart library"]
    end

    subgraph Simple["Simplified: history is the source of truth"]
        direction TB
        S1["Shared feed<br/>(published by a dedicated script)"] --> SM[Monitor]
        S2[WordPress.org fallback] --> SM
        S3["Data branch<br/>history.json only"] <--> SM
        SM --> S4["Tracking issue:<br/>table + Mermaid chart<br/>(state derived from history)"]
        SM --> S5["Tickets found by<br/>a marker in the body"]
    end

    Now -. "about 900 fewer lines" .-> Simple
```

### S1. Keep the shared feed, but publish it with a dedicated script

The shared feed is staying. It gives every project two years of history from
its first run (WordPress.org only serves the current snapshot), and one reading
per week for every consumer. The simplification is in **how it's published**.

**Cost now:** `publish-feed.yml` runs the **full monitor** on this repository to
produce the feed. That covers floor sources, the tracking issue, tickets,
keepalive, the chart and the artifact fallback. The feed therefore inherits every
monitor bug, and finding 1's poisoning path goes through exactly this: the
publisher's `localHistory()` merges any artifact with the right name before
pushing. The workflow also uploads `history.json` as a release asset, which
nothing reads, because the default `history_feed_url` is the raw branch file.

**Simpler:**

- **A small `bin/publish-feed.php`** that only does the feed's job. It fetches
  WordPress.org, validates the reading with `Usage::validateStats`, upserts this
  week into the branch's `history.json`, trims it, and commits with
  `GitHub::commitFiles`. That's about 40 lines reusing the existing classes, and
  it never reads artifacts, issues or project config. If this repository should
  also dogfood the monitor, run that as a separate job that *consumes* the feed
  like any other project.
- **Remove the release step** from `publish-feed.yml`, or switch the default URL
  to it, but don't keep both.
- **Make consumers check the feed in one place.** Put the week bounds from
  finding 1 (a Monday, not in the future) in `History::clean`, and change
  `mergeFeed` to a union (finding 5). The feed then only supplies `dist` and
  `core_min`, and can never remove a project's own weeks.
- **Keep the GitHub App and the `monitor-data` ruleset.** They're the right
  protection for a branch other repositories trust.

```mermaid
flowchart LR
    subgraph Pub["publish-feed.yml (this repo)"]
        W[WordPress.org] --> P["bin/publish-feed.php<br/>validate → upsert week → trim"]
        P -->|"App token, ruleset-protected"| B[(monitor-data/history.json)]
    end
    B -->|"week bounds checked<br/>union merge"| C1[Project A monitor]
    B --> C2[Project B monitor]
    B --> C3["This repo's own monitor<br/>(optional dogfood job)"]
    W -. "fallback if feed stale<br/>or unreachable" .-> C1
```

This keeps everything the feed is for, and removes the one path by which a
monitor bug or a planted artifact could reach every consumer.

### S2. Drop the artifact fallback

**Cost:** `Zip` (74 lines), `latestArtifact` / `downloadArtifact`,
`History::merge`, `Monitor::localHistory`'s artifact branch, two artifact steps in
`action.yml`, the `data_artifact_dir` option, `ZipWriter`, `ZipTest`, the zip
fixture, five `MonitorTest` cases, and the `actions: read` permission. That's
about 300 lines. It's also the cause of findings 1 (artifact half) and 8. NOTES.md
says the real download path has never been tested.

**What it protects against:** a maintainer adding a ruleset that blocks the bot
from the data branch, which is a configuration mistake.

**Simpler:** if the push is refused, fail the run with an `::error::` that names
the branch and says to exempt it from the ruleset or pick another `data_branch`.
Keep saving the raw WordPress.org response as a debug artifact, but never read
artifacts back. A missed week is visible and harmless, because the floor state can
be worked out again from the next reading.

### S3. Derive the run state from history

**Cost:** `RunState` keeps `consecutive`, `count_base`, `count_week`,
`invalid_streak`, `invalid_week`, and the same four counters again for the ceiling.
`Rules::count` exists to keep those counters right across reruns, which
finding 4 shows it doesn't fully manage.

**Simpler:** `history.json` already records every week's reading. Work out the
values each run:

- `consecutive` = the trailing run of weekly entries with `share < ready_below`,
  stopping at a missing week (see the state diagram in finding 4).
- `invalid_streak` = the trailing run of entries with `dist: null`.

Then reruns are idempotent by construction, and `RunState` shrinks to the ticket
map plus `keepalive_ok`. With markers in ticket bodies (finding 2), the ticket map
becomes a cache too.

### S4. Replace the generic chart library with a Mermaid chart

**Cost:** `src/Chart/` is 661 lines, about 22% of `src/`, plus `ChartTest`
(151 lines) and an SVG snapshot. It's a general-purpose chart framework with one
user. Parts no caller uses:

- `ChartData::MAX_SERIES` and its exception (the builder adds at most 3 series).
- `Theme::SPARE` colours and their round-robin assignment (series ids are always
  `floor`, `next` and `ceiling`).
- The `$extraEvents` parameter of `PhpUsageChartBuilder::build` (never passed).
- `Event` style validation, threshold de-duplication, legend wrapping, and
  collision avoidance for event labels.

The SVG also depends on the data branch's raw URL being viewable. NOTES.md item 7
says that's unverified for private repos.

**Simpler:** GitHub renders Mermaid in issue bodies. An `xychart-beta` block with
one line per series and the last N weeks fits in about 30 lines of PHP, has no file
to publish, no URL to cache-bust, works in private repos, and follows GitHub's
theme. The history table is already there for exact values. Check that
`xychart-beta` renders in the target GitHub before switching. It can't show gaps
for invalid weeks, so drop those points. If you keep the SVG, at least remove the
unused parts listed above (about 120 lines).

### S5. Treat the floor and the ceiling as one rule

**Cost:** `evaluateFloor` and `evaluateCeiling`, two trigger builders in
`Report`, two baseline tickets and templates, two placeholder sets, ticket
`scope` handling, the rule against mixing states, and separate RunState
sub-objects. The ceiling doubles the state-machine surface.

**Simpler:** both are "the share of versions on one side of X compared with a
threshold, for N weeks". Model a list of watches:

```json
"watches": [
  { "id": "drop-7.4", "versions": "<=7.4", "below": 5, "warn_below": 10, "weeks": 2 },
  { "id": "add-8.5",  "versions": ">=8.5", "above": 5, "notice_above": 1, "weeks": 2 }
]
```

That gives one evaluator, one trigger sentence builder, and tickets attached to a
watch id. `floor` and `ceiling` in the config can stay as sugar that expands into
watches.

### S6. Fewer ticket lifecycle rules

**Cost:** `Tickets::plan` handles snoozing on "not planned" (with
`snooze_closed_at` to detect a second close), re-snoozing when a snooze runs out,
asking about issues closed as completed after 2 weeks (`completed_weeks`,
`completed_asked`), and "holds again" comments (`active`). Five state fields per
ticket, and finding 3 is a bug in exactly this logic.

**Simpler:** one rule. *Open a ticket the first time its condition holds for a
given floor. Never touch it again.* A closed ticket stays closed, and the
monitor's view is always current in the tracking issue. When the floor moves, the
existing comment on old tickets already covers the one follow-up that matters. If
snoozing is wanted, it needs one field (`snoozed_until`), not three.

### S7. Call the REST API directly instead of through `gh`

**Cost:** `GitHub::call` / `callRaw` / `run` start a `gh` process for each
request, write every body to a temp file, and get the HTTP status by
regex-matching `HTTP (\d{3})` in stderr, which gives status `0` when the format
differs. This is where finding 11's pipe deadlock comes from.

**Simpler:** `Http` already wraps curl. Add an `Authorization: Bearer $GH_TOKEN`
header and `POST`/`PATCH`/`PUT`. You get real status codes and the response body
for error messages (e.g. `Repository rule violations` for finding 8), and none of
the temp files or subprocesses. The security reason for `--input` (titles never
reach a command line) doesn't arise when there is no command line.

### S8. Dev tooling is heavier than the code needs

**Cost:** CI runs PHP-CS-Fixer, PHPStan level 8, Rector in dry-run mode, and
PHPUnit on PHP 8.1, 8.2, 8.3 and 8.4, which is 7 jobs before the dry runs. But
`action.yml` **pins PHP 8.3 at runtime**, so the 8.1, 8.2 and 8.4 jobs test
versions the action never runs on. As a CI gate, Rector fails the build whenever a
Rector release adds a rule, which creates work that has nothing to do with the
change being tested.

**Simpler:** test on the runtime PHP only (8.3). Set
`composer.json` to `"php": ">=8.3"` and PHPStan's `phpVersion` to match, so the
targets are honest. Keep PHP-CS-Fixer and PHPStan. Run Rector locally or on a
monthly schedule, not as a required check.

### S9. Smaller cuts

| Where | What | Simpler |
|---|---|---|
| `Monitor::run` options array | Six untyped keys passed through a docblock shape | A small readonly `Options` class, or constructor arguments |
| `Monitor::fetch` return | A 6-element positional tuple destructured by index | A readonly `Reading` class |
| `Config` | 360 lines of hand-written validation with `get()` plus a getter per field | Keep the validation, but drop `get()` and the trivial getters in favour of public readonly properties |
| `Http` retries | 3 retries with 2/4/8 s backoff, and the action also has a run-level fallback | 1 retry is enough for a weekly job, whose next run is the real retry |
| `FixtureHttp` + `WP_PHP_FLOOR_MONITOR_FIXTURES` / `_NOW` / `_ROOT` env vars | Test hooks in the production entry point | Keep `_ROOT` for the CI dry run, and build fixtures only in tests |

### What the simplifications do to the findings

| Simplification | Findings removed or made moot |
|---|---|
| S1 (dedicated feed publisher) | 1 (the path from artifacts into the feed). Findings 4 and 5 still need their own fixes |
| S2 (drop the artifact fallback) | 1 (artifact half), 8, and the untested real download path in NOTES |
| S3 (derive state from history) | 4 (both halves), and most of the "state lost" fallout in 2 |
| S6 (fewer lifecycle rules) | 3 |
| S7 (curl instead of `gh`) | The pipe deadlock in 11, and makes 8's fix possible |

Taken together, S1 to S4 and S6 remove roughly 900 lines of `src/` and tests,
plus the unused release step, and make several of this review's findings moot.
What's left (the feed, floor sources, rules, tickets, tracking issue) is the part
that does the actual job.

## Suggested order of work

If the simplifications are accepted, do S1, S2 and S3 **before** the fixes. They
delete the code that findings 1, 4 and 8 would otherwise patch. Then:

1. Finding 1: week and `fetched_at` bounds in `History::clean`, so consumers
   reject a bad feed. The artifact origin check isn't needed once S2 removes
   artifact reading, and S1 stops the publisher reading artifacts at all. This
   protects every consumer.
2. Findings 2 and 3: ticket markers, saving state after each write, and keeping
   `active` on invalid weeks. These stop the bot making noise in repos.
3. Findings 4 and 5: derive the count from history, and merge the feed without
   losing weeks.
4. Findings 6 to 9: the tracking-issue identity check, the catch-all in the entry
   point, the publish fallback, and `data_branch` safety.
5. The rest.

## Appendix: reproduction output

The script is at
`C:\Users\Scott\AppData\Local\Temp\claude\s\388959056475\scratchpad\verify\probe.php`
and is run as `php probe.php <repo root>`.

```
== Probe 1: one invalid week between two 'ready' weeks ==
2026-12-07 state=approaching opened=[]
2026-12-14 state=ready opened=[2]
2026-12-21 state=invalid opened=[]
2026-12-28 state=ready opened=[]
  comment on #2: The condition for this issue holds again.

== Probe 2: tracking issue closed by a maintainer => state lost ==
week1 opened=[2]
week2 opened=[4]
  #1 [closed] PHP 7.4 usage tracker
  #2 [open] Drop PHP 7.4 compatibility
  #3 [open] PHP 7.4 usage tracker
  #4 [open] Drop PHP 7.4 compatibility

== Probe 3: mergeFeed drops local-only weeks ==
local weeks: 2026-11-30,2026-12-07
after mergeFeed: 2026-12-07

== Probe 4: poisoned future week in a feed / artifact ==
weeks accepted: 2026-12-07,2026-12-08,2099-01-05
latest() = 2099-01-05
merge(branch, artifact) keeps poisoned 2099 entry: {"7.4":0,"8.0":100}

== Probe 5: reading week moves backwards => double count ==
reading 2026-11-30 -> consecutive=1 state=approaching
reading 2026-12-07 -> consecutive=2 state=approaching
reading 2026-11-30 -> consecutive=3 state=ready

== Probe 6: gap of 20 weeks still 'consecutive' ==
reading 2026-01-05 -> consecutive=1 state=approaching
reading 2026-05-25 -> consecutive=2 state=ready
```
