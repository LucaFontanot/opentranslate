# Working on Liberonda Translate

There is no build step for the JavaScript and CSS, and no Composer package is needed at run time.

## Quick start

You need Docker with Compose.

```bash
bin/test-env.sh
```

This starts WordPress at <http://localhost:8130>, installs it on the first run and activates the plugin from your working copy. The test login is at the top of `docker-compose.test.yml`. The site is disposable:

```bash
docker compose -f docker-compose.test.yml down -v   # delete it
```

Useful variables: `LIBERONDA_TRANSLATE_PORT` (port), `WP_TAG` (tag of the `wordpress` image, for example `6.5`) and `COMPOSE_PROJECT_NAME`, to run several sites side by side.

## Checks

```bash
# Tests. They create and delete content, and refuse to run outside a local environment.
docker compose -f docker-compose.test.yml exec -T cli wp eval-file wp-content/plugins/liberonda-translate/tests/run.php
# One case, a file of tests/cases
docker compose -f docker-compose.test.yml exec -T cli wp eval-file wp-content/plugins/liberonda-translate/tests/run.php editing

# Coding standards
composer install && composer lint

# Package: dist/liberonda-translate.zip
bin/build.sh
```

The cases for other plugins are skipped until that plugin is active on the test site. Elementor needs more memory than WP-CLI has by default: use `php -d memory_limit=1G /usr/local/bin/wp` in place of `wp`.

## Releases

1. Write the new version in the header of `liberonda-translate.php`, in `LIBERONDA_TRANSLATE_VERSION` and in `Stable tag`, and add its entry to the changelog in `readme.txt`.
2. Merge into `master`, then push the tag:

```bash
git tag v1.2.3 && git push origin v1.2.3
```

`.github/workflows/release.yml` runs every check, publishes a GitHub release with `liberonda-translate.zip` and the changelog entry, and sends that same package to WordPress.org. Sites then receive the update from WordPress.org: its [rules](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) do not allow a listed plugin to update itself from another server.

The last step is off until the plugin is approved there. To turn it on, create the environment `wordpress-org` in the settings of the repository, limit it to tags `v*`, add the secrets `SVN_USERNAME` and `SVN_PASSWORD` to it, and set the repository variable `WORDPRESS_ORG_DEPLOY` to `true`.

## Contributing

Keep changes small, add a test in `tests/cases` for each behaviour you change, and run the tests and `composer lint` before you open a pull request. Conventions and the map of the code are in [AGENTS.md](../AGENTS.md). The reasons behind the design are in [DESIGN.md](DESIGN.md).
