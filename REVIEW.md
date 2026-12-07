# Adversarial review: what's still open

The review was done at `5a0f404`. Its findings 1 to 11 and simplifications S1 to
S9 are done and have been removed from this file. S5 was done inside the code
only (floor and ceiling are both a `Watch`); the config format is unchanged, and a
public `watches` list could be added on top later. What's left is below.

| # | Item | Size |
|---|---|---|
| 1 | Re-import the `main` ruleset | Admin task |

## 1. Re-import the `main` ruleset

The required checks are now PHP-CS-Fixer, PHPStan and PHPUnit (PHP 8.3). Until
`.github/rulesets/main.json` is imported again, GitHub still expects the old
checks (other PHP versions and Rector) and PRs wait for them.
