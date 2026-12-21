# Shared SiteOrigin Installer

The first active host in an admin request supplies the Installer. Page Builder, Widgets Bundle and Premium each work alone. The other hosts defer to the loaded class. Frontend requests do not boot the dashboard.

## Maintaining the three releases

The PHP source in `src/Installer` is the shared implementation. It is independent of the host APIs. Change it in Page Builder, format with Composer, then run these commands from the Page Builder checkout. Without `--write`, the script only compares the modules.

```sh
node tools/share-installer.mjs --write ../so-widgets-bundle ../siteorigin-premium
node tools/share-installer.mjs ../so-widgets-bundle ../siteorigin-premium
```

Review each diff and regenerate each translation catalog. The generated modules use the text domain of their host. Each release archive includes local PHP files, so users can disable or remove any of the other hosts.

## Checking the admin screen

On a disposable site, run `wp eval-file tests/installer/wordpress.php --user=operator --context=admin` as a local administrator. Test the hosts individually and together. Repeat on a managed installation that forbids file modifications. Check the visibility setting, the `siteorigin_add_installer` filter and links to `admin.php?page=siteorigin-installer&highlight=so-widgets-bundle`.

The product list uses the installed plugins, themes and WordPress update data. A host can extend it through `siteorigin_installer_products`. Use a directory slug as the key and provide `name`, `type` (plugins or themes) and optional `weight`, `description`, `documentation` and `demo`. The presentation filter `siteorigin_installer_products_transient` can hide or relabel products. A request rechecks the registered product, task, capability and nonce. Installations use the directory API. Updates use the WordPress dashboard upgrader. SiteOrigin Premium remains a separate download.

To verify actual changes, install and update an isolated test plugin and theme twice. In one run activate both before the update. In the other, activate each after updating. Confirm WordPress retains the original activation state in both runs, including the selected stylesheet. Restore the original theme before deleting the fixtures.
