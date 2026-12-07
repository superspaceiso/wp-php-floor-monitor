# Adversarial review: what's still open

The review was done at `5a0f404`. Its findings 1 to 10 and simplifications S1 to
S4, S6, S7 and S8 are done (commits `b0accd5` and `fa748dc`) and have been removed
from this file. What's left is below.

| # | Item | Size |
|---|---|---|
| 1 | Re-import the `main` ruleset | Admin task |
| 2 | A closed tracking issue loses its state | Small |
| 3 | Milestone lookup reads only the first 100 | Small |
| 4 | S5: treat the floor and the ceiling as one rule | Large, changes the config format |
| 5 | S9: smaller cuts | Small, refactoring only |

## 1. Re-import the `main` ruleset

The required checks are now PHP-CS-Fixer, PHPStan and PHPUnit (PHP 8.3). Until
`.github/rulesets/main.json` is imported again, GitHub still expects the old
checks (other PHP versions and Rector) and PRs wait for them.

## 2. A closed tracking issue loses its state

**Where:** `GitHub::findTrackingIssue` (`src/GitHub.php:57`).

The lookup only reads **open** issues. If a maintainer closes the tracking issue,
the next run opens a new one with an empty state block, so the floor and the
ticket records are gone. Tickets aren't duplicated any more, because the body
markers are looked up before opening, but the history of what was opened only
survives in those markers.

**Change:** look with `state=all`. If the newest matching issue is closed, either
reopen it, or read its state block into the new issue.

## 3. Milestone lookup reads only the first 100

**Where:** `GitHub::milestoneNumber` (`src/GitHub.php:141`).

Only the first page of open milestones is read, so a ticket's milestone is not
found in a repository with more than 100 open milestones. **Change:** follow the
`Link: rel="next"` header, or stop after a few pages.

## 4. S5: Treat the floor and the ceiling as one rule

**Cost:** `Rules::floorState` and `ceilingState`, two trigger builders in
`Report`, two baseline tickets and templates, two placeholder sets, ticket
`scope` handling and the rule against mixing states. The ceiling doubles the
state-machine surface.

**Simpler:** both are "the share of versions on one side of X compared with a
threshold, for N weeks". Model a list of watches:

```json
"watches": [
  { "id": "drop-7.4", "versions": "<=7.4", "below": 5, "warn_below": 10, "weeks": 2 },
  { "id": "add-8.5",  "versions": ">=8.5", "above": 5, "notice_above": 1, "weeks": 2 }
]
```

That gives one evaluator, one trigger sentence builder, and tickets attached to a
watch id. `floor` and `ceiling` in the config can stay as shorthand that expands
into watches, so existing configs keep working.

```mermaid
flowchart LR
    C["Config<br/>floor / ceiling (shorthand)<br/>watches (full form)"] --> W["list of watches"]
    W --> E["one evaluator<br/>share vs threshold for N weeks"]
    E --> T["tickets keyed by watch id"]
    E --> R["one trigger sentence builder"]
```

## 5. S9: Smaller cuts

| Where | What | Simpler |
|---|---|---|
| `Monitor` options array | Five untyped keys passed through a docblock shape | A small readonly `Options` class, or constructor arguments |
| `Monitor::fetch` return | A 6-element positional tuple destructured by index | A readonly `Reading` class |
| `Config` | `get()` plus a getter per field | Public readonly properties; keep the validation |
| `bin/wp-php-floor-monitor.php` | `WP_PHP_FLOOR_MONITOR_FIXTURES` / `_NOW` / `_ARTIFACTS` test hooks in the production entry point | Keep `_ROOT` for the CI dry run, and build fixtures only in tests |
