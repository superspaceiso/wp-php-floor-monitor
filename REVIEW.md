# Adversarial review: what's still open

The review was done at `5a0f404`. Its findings 1 to 11 and simplifications S1 to
S4, S6, S7 and S8 are done and have been removed from this file. What's left is
below.

| # | Item | Size |
|---|---|---|
| 1 | Re-import the `main` ruleset | Admin task |
| 2 | S5: treat the floor and the ceiling as one rule | Large, changes the config format |
| 3 | S9: smaller cuts | Small, refactoring only |

## 1. Re-import the `main` ruleset

The required checks are now PHP-CS-Fixer, PHPStan and PHPUnit (PHP 8.3). Until
`.github/rulesets/main.json` is imported again, GitHub still expects the old
checks (other PHP versions and Rector) and PRs wait for them.

## 2. S5: Treat the floor and the ceiling as one rule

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

## 3. S9: Smaller cuts

| Where | What | Simpler |
|---|---|---|
| `Monitor` options array | Five untyped keys passed through a docblock shape | A small readonly `Options` class, or constructor arguments |
| `Monitor::fetch` return | A 6-element positional tuple destructured by index | A readonly `Reading` class |
| `Config` | `get()` plus a getter per field | Public readonly properties; keep the validation |
| `bin/wp-php-floor-monitor.php` | `WP_PHP_FLOOR_MONITOR_FIXTURES` / `_NOW` / `_ARTIFACTS` test hooks in the production entry point | Keep `_ROOT` for the CI dry run, and build fixtures only in tests |
