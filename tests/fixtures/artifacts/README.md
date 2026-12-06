# Artifact fixtures

- `data-artifact.zip`: a `wp-php-floor-monitor-data` artifact holding a one-week
  `history.json` and a placeholder `php-floor.svg`, written by PowerShell's
  `Compress-Archive`, so `ZipTest` reads an archive this project's code didn't
  build. Tests that need other archives build them with `Tests\Support\ZipWriter`.
