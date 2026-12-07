*I created this workflow as a bit of an experiment to see what I could create for CI pipelines using GitHub Actions and Claude Code. I'm not sure if it's useful to anyone else.*

# WordPress PHP floor monitor

A reusable GitHub Action for WordPress plugins, themes and libraries. Every week it
checks how many WordPress sites still run your minimum PHP version (from
WordPress.org's public stats), keeps a tracking issue with a chart up to date, and
opens issues when it's time to drop that version. It is advisory: it never changes
code, `composer.json` or `Requires PHP` headers.

## Use it in a project

1. Copy [`examples/wp-php-floor-monitor.yml`](examples/wp-php-floor-monitor.yml) to
   `.github/workflows/wp-php-floor-monitor.yml`.
2. Add `.github/wp-php-floor-monitor.json`. Only `floor` is required (or
   `floor_sources`):

   ```json
   { "floor": "7.4", "next": "8.0" }
   ```

3. Run the workflow once by hand with `dry_run: true` and read the job summary.
   (`dry_run` is the example workflow's own input; it passes through to the
   action's `dry-run` input.)

The workflow needs `contents: write` (data branch only), `issues: write` and
`actions: write` (keepalive). No personal access token is needed.

### Inputs and outputs

| Input | Default | Purpose |
| --- | --- | --- |
| `config` | `.github/wp-php-floor-monitor.json` | Path to the project config |
| `dry-run` | `false` | Print planned changes; write nothing |
| `github-token` | `${{ github.token }}` | Token used for GitHub API calls |
| `keepalive` | `true` | Re-enable the calling workflow each run |

| Output | Value |
| --- | --- |
| `state` | `watching`, `approaching`, `ready`, `core_dropped` or `invalid` |
| `share` | Share on the floor or older, e.g. `4.6` |
| `tickets-opened` | JSON array of issue numbers opened this run |
| `chart-url` | URL of the tracking issue, where the chart is |

## States

The floor state is worked out each week from the share of sites on the floor or
older:

| State | When |
| --- | --- |
| `watching` | None of the conditions below holds |
| `approaching` | Share is below `warn_below_percent` |
| `ready` | Share has been below `ready_below_percent` for `consecutive_weeks` weeks in a row |
| `core_dropped` | WordPress core's own minimum PHP is above your floor |
| `invalid` | WordPress.org returned no usable PHP stats this week |

When more than one applies, the first match in this order wins: `core_dropped`,
`invalid`, `ready`, `approaching`, `watching`. So `core_dropped` is reported even
in a week with no usable stats, and a `ready` floor is never shown as
`approaching`.

A week counts once, even if the workflow is rerun. An invalid week neither advances
nor resets the count.

With a `ceiling` set, the ceiling version is tracked too: `ceiling_emerging` once
its share (that version or newer) reaches `notice_above_percent`, and
`ceiling_adopted` once it has stayed at or above `ready_above_percent` for the
ceiling's `consecutive_weeks`.

## Configuration

```json
{
  "floor": "7.4",
  "next": "8.0",
  "floor_sources": ["composer", "plugin_header:my-plugin.php", "readme"],
  "ready_below_percent": 5,
  "warn_below_percent": 10,
  "consecutive_weeks": 2,
  "history_weeks": 104,
  "table_weeks": 12,
  "show_next": true,
  "data_branch": "monitor-data",
  "history_source": "shared",
  "history_feed_url": "https://raw.githubusercontent.com/superspaceiso/wp-php-floor-monitor/monitor-data/history.json",
  "tracking_issue": { "title": "PHP {{floor}} usage tracker", "labels": ["php-floor:tracking"], "pin": true },
  "ceiling": { "version": "8.5", "notice_above_percent": 1, "ready_above_percent": 5, "consecutive_weeks": 2 },
  "tickets": []
}
```

Values shown are the defaults, except `floor`, `next`, `floor_sources` and
`ceiling` (unset by default). Unknown fields, unknown `{{placeholders}}` and missing
templates fail the run before anything is written.

| Field | Meaning |
| --- | --- |
| `floor` | The minimum PHP version your project supports, e.g. `"7.4"` |
| `next` | The version you'd move to. Optional; templates say "the next version" without it |
| `ready_below_percent`, `warn_below_percent`, `consecutive_weeks` | Thresholds for the floor states above |
| `history_weeks` | How many weeks `history.json` keeps; older weeks are dropped |
| `table_weeks` | How many recent weeks the `{{history_table}}` placeholder shows |
| `show_next` | Also draw a "`next` or older" line on the chart |
| `data_branch` | Branch that holds this project's `history.json` |
| `history_source`, `history_feed_url` | Where weekly readings come from; see below |
| `tracking_issue` | Title, labels (used to find the issue again) and whether to pin it |
| `ceiling` | An optional newer version to watch rising; see [States](#states) |
| `tickets` | Your own tickets; see [Tickets](#tickets) |

### Floor sources

Instead of (or as well as) `floor`, `floor_sources` reads the minimum PHP your
project already declares:

| Source | Reads |
| --- | --- |
| `composer` | The lowest version allowed by `require.php` in `composer.json` |
| `plugin_header:<file>` | `Requires PHP` in that plugin file's header |
| `readme` | `Requires PHP` in `readme.txt` |
| `theme` | `Requires PHP` in `style.css` |

There is no precedence: every source, and `floor` if set, must declare the same
version, or the run fails and names each file and its version. When you raise the
floor in those files, the monitor notices, comments on the open tickets for the old
floor and starts watching the new one.

### History: shared feed or local

With `history_source: "shared"` (the default), the run reads its weekly reading from
a shared `history.json` at `history_feed_url`, so many projects don't all fetch
WordPress.org, and a new project starts with up to two years of history in its
chart. This repository publishes that feed with
[`publish-feed.yml`](.github/workflows/publish-feed.yml) every Monday, before the
example workflow's default run. It runs [`bin/publish-feed.php`](bin/publish-feed.php),
which reads nothing but WordPress.org, and writes as a GitHub App so that only CI can
push to its `monitor-data` branch (setup in
[`.github/rulesets/README.md`](.github/rulesets/README.md)). Projects drop any feed
week that isn't a Monday or is after the current week. If the feed is unreachable or
more than 10 days old, the run fetches WordPress.org directly and says so in the
summary; that week is kept when the feed comes back.

With `history_source: "local"`, every run fetches WordPress.org itself.

Either way, each project keeps its own `history.json` on `data_branch`.
That history is the source of truth: the weeks counted towards `ready` are worked
out from it on every run, so a rerun can never count a week twice. If the push to
`data_branch` is refused (for example by a repository rule), the tracking issue
still updates but the run fails, and that week doesn't count until it is saved.
`data_branch` can't be the repository's default branch.

### Tickets

When no configured ticket uses a floor state, the action adds a baseline ticket,
"Drop PHP {{floor}} compatibility" (label `php-floor:move`), opened on `ready` or
`core_dropped`. When a `ceiling` is set and no configured ticket uses a ceiling
state, it adds "Add PHP {{ceiling}} support" (label `php-floor:ceiling`), opened
on `ceiling_adopted`. Their bodies are in [`templates/`](templates/).

To define your own, add entries to `tickets`:

```json
{
  "id": "heads-up",
  "when": ["approaching"],
  "title": "PHP {{floor}} is under {{warn_below}}%: plan the move to {{next}}",
  "template": ".github/wp-php-floor-monitor/heads-up.md",
  "labels": ["planning"],
  "assignees": [],
  "milestone": null
}
```

- `id`, `when` and `title` are required. `id` uses lowercase letters, digits, `-`
  and `_`, and must be unique.
- `when` lists one or more of `approaching`, `ready`, `core_dropped`,
  `ceiling_emerging` and `ceiling_adopted`. A ticket can't mix floor and ceiling
  states, and ceiling states need a `ceiling`.
- `template` is a Markdown file path relative to the repository root. Without one,
  the matching baseline template is used.
- Placeholders available in titles and templates: `floor`, `next`, `share`,
  `weeks_below`, `ready_below`, `warn_below`, `core_min`, `state`, `trigger`,
  `date`, `tracking_issue`, `chart_url` (the tracking issue URL) and
  `history_table`. Ceiling tickets also get `ceiling` and `ceiling_share`.

Each ticket is opened once for a floor (or ceiling) and never reopened or commented
on again, so closing it, as completed or not planned, is final. When the floor moves,
the old floor's tickets get one comment and the new floor starts fresh. Every ticket
body carries a hidden marker, so a ticket is found again rather than duplicated if
the tracking issue's state is lost. Closing the tracking issue doesn't stop the
monitor: the next run reopens it and says so in the issue; disable the workflow to
stop monitoring. (`snooze_weeks` is no longer used;
it is still accepted, with a warning.) See
[`tests/fixtures/configs/multi-ticket`](tests/fixtures/configs/multi-ticket) for a
complete example.

## Layout

```
action.yml                    composite action: inputs, outputs, steps
bin/wp-php-floor-monitor.php  entry point
bin/publish-feed.php          shared feed publisher (publish-feed.yml)
bin/autoload.php              class loading for both entry points
bin/record-fixtures.sh        re-record the WordPress.org fixtures
src/Config.php                config loading, defaults and validation
src/Usage.php                 share maths and validation
src/Watch.php                 one rule for the floor and the ceiling: share, state, trigger sentence
src/Rules.php                 state names and labels
src/RunState.php              hidden state block in the tracking issue
src/History.php               history.json, and the week counts derived from it
src/FeedPublisher.php         appends one WordPress.org reading a week to the feed
src/Week.php, Version.php     ISO week keys, PHP version parsing and comparison
src/FloorSources.php          composer / plugin header / readme / theme floors
src/RepoPath.php              keeps config paths (and symlinks) inside the checkout
src/Tickets.php, Template.php ticket definitions, markers and template rendering
src/Report.php                tracking issue body
src/Markdown.php              escaping and tables for issue bodies
src/Monitor.php               one weekly run, in the spec's step order
src/Options.php, Reading.php  a run's workflow settings, and one week's reading
src/WordPressOrg.php, Http.php  the two endpoints and the shared feed
src/GitHub.php                small GitHub REST client (curl)
src/*Exception.php            config, GitHub and invalid-data errors
src/MermaidChart.php          usage chart for the tracking issue, as a Mermaid xychart
templates/                    baseline ticket bodies
examples/                     workflow and config to copy into a project
tests/                        PHPUnit tests, fixtures, snapshots, and fakes for HTTP and GitHub
.github/workflows/            CI and the shared feed publisher
.github/rulesets/             branch rulesets to import, and the feed GitHub App setup
.github/CODEOWNERS            required reviewer for main
.github/dependabot.yml        weekly updates for the pinned GitHub Actions
NOTES.md                      implementation notes, assumptions and open items
REVIEW.md                     open items from the adversarial code review
rector.php, phpstan.neon.dist, .php-cs-fixer.dist.php, phpunit.xml.dist   dev tooling
```

## Development

```sh
composer install
composer ci          # everything CI runs: cs, phpstan, test
composer test
composer cs          # PHP-CS-Fixer, dry run with diff
composer cs:fix      # apply code style fixes
composer phpstan     # static analysis (level 8)
composer rector:check # not a CI check; run it now and then
composer rector      # apply Rector's changes
UPDATE_SNAPSHOTS=1 vendor/bin/phpunit   # after an intended change to rendered output
```

The action runs on PHP 8.3 (pinned in `action.yml`), so that is the only version
the tooling targets and CI tests.

- **PHP-CS-Fixer** (`.php-cs-fixer.dist.php`): PER-CS 2.0 plus PHP 8.1 migration
  rules, strict types and ordered imports.
- **PHPStan** (`phpstan.neon.dist`): level 8 with the PHPUnit extension,
  analysed for PHP 8.3.
- **Rector** (`rector.php`): PHP 8.3 sets read from `composer.json`, plus
  dead-code, code-quality, type-declaration and PHPUnit code-quality sets. Run it
  by hand; it isn't a CI check, so a new Rector release can't fail unrelated PRs.

CI (`.github/workflows/ci.yml`) runs PHP-CS-Fixer, PHPStan and PHPUnit on PHP 8.3
in parallel; the action dry runs start once those pass.

The action itself needs no Composer dependencies; all of the above are dev only.
