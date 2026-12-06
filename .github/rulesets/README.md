# Repository rulesets

These files are imported by hand under **Settings → Rules → Rulesets → New
ruleset → Import a ruleset**. GitHub doesn't read them from the repository, so
re-import after changing one.

| File | Branch | Effect |
|---|---|---|
| `main.json` | `main` | Changes only through PRs that pass CI and are approved by the code owner (`.github/CODEOWNERS`). Admins may merge their own PRs without an approval, but can't push directly. No force-push or deletion. |
| `monitor-data.json` | `monitor-data` | Only the feed GitHub App may push. No force-push or deletion. |

## Feed GitHub App

GitHub doesn't let the built-in GitHub Actions identity bypass a ruleset, so
the publish-feed workflow writes with a token from a small GitHub App instead.
Set it up once, in this order:

1. **Create the app**: GitHub → Settings → Developer settings → GitHub Apps →
   New GitHub App.
   - Name: anything, e.g. `wp-php-floor-monitor-feed`. Homepage URL: this repo.
   - Webhook: untick **Active**.
   - Repository permissions: **Contents** read and write, **Issues** read and
     write, **Actions** read and write (Metadata read-only is added
     automatically).
   - Where can this app be installed: **Only on this account**.
2. **Note the App ID** on the app's settings page, then **generate a private
   key** there (a `.pem` file downloads).
3. **Install the app** (Install App, in the app's sidebar) on this repository
   only.
4. In this repository's **Settings → Secrets and variables → Actions**:
   - Variables tab: `FEED_APP_ID` = the App ID.
   - Secrets tab: `FEED_APP_PRIVATE_KEY` = the whole contents of the `.pem`
     file. Then delete the downloaded file.
5. **Run "Publish shared history feed"** manually (Actions tab) and check it
   succeeds. It now runs as the app.
6. **Import `monitor-data.json`**. It imports disabled and with an empty
   bypass list, because GitHub only accepts an app that is already installed
   on the repository and the file can't know its ID. In the imported ruleset:
   - Bypass list → **Add bypass** → pick the feed app → mode **Always allow**.
   - Enforcement status → **Active** → Save.
7. Run the workflow once more to confirm the app can still write to
   `monitor-data`.

Until `FEED_APP_ID` is set, the workflow falls back to the default workflow
token, so it keeps working before the app exists, just without the CI-only
rule.
