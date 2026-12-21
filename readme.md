# Page Builder by SiteOrigin 3

Development branch. Validate on a staging copy with backups before testing on a site that matters. Do not publish development builds.

See [Checking a release](docs/ci.md) to run `npm run ci` or test packaged plugins on temporary WordPress sites.

See [Upgrading and reversing an upgrade](docs/upgrade.md) for draft conversion, deactivation checks, the Page Builder 2 editor format and rollback procedures.

See [Page Builder translations](docs/translations.md) for catalog generation, WPML fields and the browser language pack test.

Use Node 22.14 or later to run `npm ci`, `npm test` and `npm run package`. The archive in `dist/` contains the PHP runtime and compiled assets. The editor uses the React implementation bundled with WordPress. `npm run dev` rebuilds files during development.
