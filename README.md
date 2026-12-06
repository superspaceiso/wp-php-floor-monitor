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

The workflow needs `contents: write` (data branch only), `issues: write` and
`actions: write` (keepalive). No personal access token is needed.

### Inputs and outputs

| Input | Default | Purpose |
| --- | --- | --- |
| `config` | `.github/wp-php-floor-monitor.json` | Path to the project config |
| `dry-run` | `false` | Print planned changes; write nothing |
| `github-token` | `${{ github.token }}` | Token used by the `gh` CLI |
| `keepalive` | `true` | Re-enable the calling workflow each run |

| Output | Value |
| --- | --- |
| `state` | `watching`, `approaching`, `ready`, `core_dropped` or `invalid` |
| `share` | Share on the floor or older, e.g. `4.6` |
| `tickets-opened` | JSON array of issue numbers opened this run |
| `chart-url` | URL of the SVG on the data branch |

## Configuration

```json
{
  "floor": "7.4",
  "next": "8.0",
  "floor_sources": ["composer", "plugin_header:my-plugin.php", "readme"],
  "ready_below_percent": 5,
  "warn_below_percent": 10,
  "consecutive_weeks": 2,
  "snooze_weeks": 12,
  "history_weeks": 104,
  "table_weeks": 12,
  "show_next": true,
  "data_branch": "monitor-data",
  "history_source": "shared",
  "history_feed_url": "https://raw.githubusercontent.com/yourvendor/wp-php-floor-monitor/monitor-data/history.json",
  "tracking_issue": { "title": "PHP {{floor}} usage tracker", "labels": ["php-floor:tracking"], "pin": true },
  "ceiling": { "version": "8.5", "notice_above_percent": 1, "ready_above_percent": 5, "consecutive_weeks": 2 },
  "tickets": []
}
```

Unknown fields, unknown `{{placeholders}}` and missing templates fail the run
before anything is written. With an empty `tickets` list the action opens one
baseline ticket, "Drop PHP {{floor}} compatibility", on Ready or Core dropped (and
"Add PHP {{ceiling}} support" on ceiling adoption when a ceiling is set). See
`tests/fixtures/configs/multi-ticket` for a project with its own templates.

## Layout

```
action.yml                    composite action: inputs, outputs, steps
bin/wp-php-floor-monitor.php  entry point
src/Config.php                config loading, defaults and validation
src/Usage.php                 share maths and validation
src/Rules.php                 state machine (floor and ceiling)
src/RunState.php              hidden state block in the tracking issue
src/History.php               history.json
src/FloorSources.php          composer / plugin header / readme / theme floors
src/Tickets.php, Template.php ticket definitions, template rendering and dedupe
src/Report.php                trigger sentences and tracking issue body
src/Monitor.php               one weekly run, in the spec's step order
src/WordPressOrg.php, Http.php  the two endpoints and the shared feed
src/GitHub.php                thin wrapper over `gh api`
rector.php, phpstan.neon.dist, .php-cs-fixer.dist.php   dev tooling
src/Chart/                    chart model, SVG renderer, theme, PHP usage builder
templates/                    baseline ticket bodies
tests/                        PHPUnit tests, fixtures and snapshots
```

## Development

```sh
composer install
composer ci          # everything CI runs: cs, phpstan, rector:check, test
composer test
composer cs          # PHP-CS-Fixer, dry run with diff
composer cs:fix      # apply code style fixes
composer phpstan     # static analysis (level 8)
composer rector:check
composer rector      # apply Rector's changes
UPDATE_SNAPSHOTS=1 vendor/bin/phpunit   # after an intended change to rendered output
```

- **PHP-CS-Fixer** (`.php-cs-fixer.dist.php`): PER-CS 2.0 plus PHP 8.1 migration
  rules, strict types and ordered imports.
- **PHPStan** (`phpstan.neon.dist`): level 8 with the PHPUnit extension,
  analysed for PHP 8.1 to 8.4.
- **Rector** (`rector.php`): PHP 8.1 sets read from `composer.json`, plus
  dead-code, code-quality, type-declaration, early-return and PHPUnit sets.

CI (`.github/workflows/ci.yml`) runs the three checks and PHPUnit on PHP 8.1–8.4
in parallel; the action dry runs start once those pass.

The action itself needs no Composer dependencies; all of the above are dev only.
