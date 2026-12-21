# Metricet for WordPress

The WordPress plugin for [Metricet](https://www.metricet.com). `readme.txt` is the page for site owners; this file is for people who work on the code.

## Two packages from one source

| Command | For | Difference |
|---|---|---|
| `bin/build-zip.sh --target=wporg` | wordpress.org | No own updater; the full dashboard opens in a new tab |
| `bin/build-zip.sh --target=site` | metricet.com | Updates itself from there; the full dashboard is inside wp-admin |

WordPress.org does not allow the updater or the framed page (guideline 8), and the build fails if either gets in. Both zips land in `dist/`.

## Tests

You need PHP 7.4 or newer, Composer, Node, `msgfmt` (gettext) and MySQL. WooCommerce and WP Consent API must be in folders next to this one.

```bash
composer install
wp core download --path=tests/.wordpress
mysql -e 'CREATE DATABASE metricet_tests'   # emptied on every run
composer gate                               # standards, analysis, tests, wordpress.org zip
```

`tests/phpunit/config.php` lists the `WP_TESTS_*` variables for another database or WordPress folder. The tests never contact Metricet; `Metricet_Server_Mock` answers instead.

## Translations

```bash
wp i18n make-pot . languages/metricet.pot --domain=metricet --exclude=vendor,tests,dist,bin --package-name=Metricet
msgmerge --update --backup=none --no-fuzzy-matching languages/metricet-fa_IR.po languages/metricet.pot
msgfmt --check -o languages/metricet-fa_IR.mo languages/metricet-fa_IR.po
```

## Release

1. Set the version in `metricet.php` (header and `METRICET_VERSION`) and `Stable tag` in `readme.txt`, and add a changelog entry. The build stops if they differ.
2. Run `composer gate`.
3. Run the "Deploy to WordPress.org" workflow by hand. That is always a dry run.
4. Publish a GitHub release tagged `v<version>`. The same workflow then sends the plugin and the pictures in `.wordpress-org/` to wordpress.org.

Until wordpress.org has approved the plugin, that workflow sends nothing and says so. To send a release that is already on GitHub, turn it back into a draft and publish it again.

To change only `readme.txt` or the pictures, merge to `main`. "Update readme and pictures on WordPress.org" sends them if the Stable tag is the version people can download today, and does nothing otherwise.

Both workflows need the repository secrets `SVN_USERNAME` and `SVN_PASSWORD`.
