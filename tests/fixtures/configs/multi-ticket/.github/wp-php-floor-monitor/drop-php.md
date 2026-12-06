{{trigger}}

- [ ] Decide the new floor ({{next}}, or straight to a later version)
- [ ] Raise `require.php` in composer.json and `Requires PHP` in the fixture and consuming plugins
- [ ] Raise Rector's PHP set and run it; review the diff
- [ ] Raise PHPCompatibilityWP `testVersion`
- [ ] Update the CI matrix; drop the PHP {{floor}} job
- [ ] Changelog entry and major version bump
- [ ] Update `floor` and `next` in .github/wp-php-floor-monitor.json

{{history_table}}
