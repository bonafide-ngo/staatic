# Independent Staatic WordPress Fork

This repository is an independently maintained fork of the Community edition of Staatic for WordPress, a static-site publishing plugin. It lets you continue authoring in WordPress while generating a static copy of the site's public output for deployment to a directory, storage service, or static hosting provider.

This project is not affiliated with, sponsored by, or endorsed by Staatic or its contributors. References to Staatic identify the upstream software only; they do not imply approval, support, or sponsorship. This README describes this Community fork only and does not document or include Staatic Premium.

## Features

- Crawl the WordPress site as a visitor and capture rendered pages and discovered assets.
- Build and publish from WordPress Admin, with publication status, progress, logs, results, and downloadable output.
- Deploy to a local directory, Amazon S3 or S3-compatible storage, GitHub, Netlify, SFTP, or a ZIP archive.
- Configure additional URLs and filesystem paths, URL and path exclusions, redirects, custom 404 behavior, and HTTP headers.
- Publish the full site or manually select URLs and paths for a partial publication.
- Choose **Full Publish** or **Publish Changes**; change publications crawl tracked content changes and merge the results into the active build.
- Use WP-CLI for publishing and publication maintenance.
- Use WordPress hooks and filters to integrate with other plugins and customize parts of the publishing workflow.
- Support WordPress Multisite, WPML, and origin sites protected with HTTP Basic Authentication.

## Requirements

- WordPress 5.0 or later.
- PHP 7.1 or later.
- A writable work directory and permission for the WordPress server to make HTTP requests to the origin site.
- A configured deployment target and valid credentials for the selected deployment method.

The WordPress.org plugin readme lists WordPress 7.2 as the tested version for this release. Check the current release metadata for updated compatibility information.

## Installation

### Install from WordPress

1. In WordPress Admin, open **Plugins > Add New** and search for **Staatic**.
2. Install and activate the plugin.

### Install manually

1. Install the packaged plugin directory into `wp-content/plugins/staatic/`.
2. Activate **Staatic - Static Site Generator** from the WordPress Plugins screen.

After activation, open the Staatic settings, configure the Build and Deployment settings, then start a publication.

## Publishing

The normal publication workflow crawls the site, builds the static output, then deploys it using the configured deployment method. Choose Full Publish or Publish Changes from the Staatic admin toolbar, or use WP-CLI:

```sh
wp staatic publish
```

Useful WP-CLI commands include:

```sh
wp staatic publish --help
wp staatic redeploy <publication-id>
wp staatic delete <publication-id>
wp staatic migrate <version>
```

`redeploy` deploys an existing completed build again; it does not recrawl WordPress. Publishing selections is available with `--only-urls` and `--only-paths`, for example:

```sh
wp staatic publish --only-urls=https://example.com/about/,https://example.com/contact/
wp staatic publish --only-paths=/var/www/site/files/
```

Selective publications contain only the selected URLs and paths. Depending on the deployment method, deploying a selection can remove other files at the destination. Use selections only when that behavior is intended.

The CLI also supports preview, skip-deploy, force, and verbose options where applicable. Run `wp staatic publish --help` for the options available in the installed version.

To publish tracked changes from WP-CLI, use:

```sh
wp staatic publish --partial
```

The admin toolbar also offers **Full Publish** and **Publish Changes**. Change publications track updates, publishing/unpublishing, and deletion of public posts and public taxonomy terms. They require a compatible completed publication to use as a baseline; without one, when tracking has not covered the baseline, or when no tracked changes exist, Staatic safely falls back to a full publication. The first change publication after installation, upgrade, or reactivation may therefore be a full publish. Do not combine `--partial` with `--only-urls` or `--only-paths`.

## REST API

This Community edition exposes authenticated REST endpoints for starting and monitoring publications:

- `POST /wp-json/staatic/v1/publish`
- `GET /wp-json/staatic/v1/publish-queue/{queueId}`
- `POST /wp-json/staatic/v1/publication-status`
- `POST /wp-json/staatic/v1/publication-logs`

The publish endpoint requires a `mode` in its JSON request body. Start a full publication with:

```json
{"mode":"full"}
```

Use `{"mode":"changes"}` to queue a change publication. Requests are durably stored and processed one at a time in FIFO order. The endpoint immediately responds with `202 Accepted`; this means the request was queued, not that publication has finished or even started. For example:

```json
{"queueId":"queue-uuid","requestedMode":"changes","status":"queued","queueStatusUrl":"https://example.com/wp-json/staatic/v1/publish-queue/queue-uuid"}
```

Poll `queueStatusUrl` to see whether the request is `queued`, `starting`, `running`, `completed`, `failed`, or `canceled`. Completed, failed, and canceled queue records are retained for 30 days. Once a request has a `publicationId`, send that ID to the publication status and logs endpoints to monitor the build. If `changes` has no compatible baseline or no tracked events, it safely becomes a full publication; the queue status reports the actual `publicationType`.

Canceling the active publication from the Staatic admin toolbar, or replacing it with WP-CLI `--force`, also cancels queued REST publication requests. New requests submitted afterward are queued normally.

All four endpoints require a user with the `staatic_publish` capability. Authentication uses WordPress's standard REST API mechanisms, such as cookie authentication with an `X-WP-Nonce` or an Application Password over HTTPS; this plugin adds no separate token scheme.

The status and log endpoints accept a publication ID in the JSON request body:

```json
{"id":"publication-id"}
```

The endpoints are also available at custom WordPress REST API prefixes and under subdirectory installations; use the site's REST API index or the returned `queueStatusUrl` instead of assuming `/wp-json/`.

## Compatibility and operational notes

Staatic publishes the output WordPress renders. The deployed static site does not run WordPress, PHP, or database queries for visitor requests. Features that depend on server-side WordPress processing, such as native comments, membership flows, e-commerce, or personalized content, need a static-compatible service or a separate dynamic backend.

WordPress REST API responses are excluded by default through the URL exclusion rules. To publish a REST response intentionally, add its URL under **Additional URLs** and adjust any exclusion rule that matches it, such as `/wp-json/*`.

Change tracking does not cover global changes to menus, themes, templates, plugin settings, or arbitrary files. Use **Full Publish** after those changes. Partial publications include configured Additional URLs and linked assets discovered from changed pages, but do not rescan every Additional Path; use a full publication after changing unlinked files in those paths.

Large sites need sufficient disk space for the working files and published output. If a publication stalls or fails, review Staatic's publication logs and Site Health checks, confirm that loopback HTTP requests work, and check that the server can write to the configured work directory and reach the deployment target.

## Fork Enhancements

This section lists changes introduced specifically by this fork. Keep upstream Community features documented above; add fork-specific behavior here, including configuration, migration, or compatibility notes.

### Full and change-only publishing

- Added in: 1.15.3
- Behavior: choose a full-site publication or publish tracked post and taxonomy changes into the previous compatible build.
- REST API: `POST /wp-json/staatic/v1/publish` accepts `mode: full` or `mode: changes` and uses WordPress REST authentication plus the `staatic_publish` capability.
- Configuration or migration: change events are created by the `1.15.3` migration. Full publication remains the default in WP-CLI; use `wp staatic publish --partial` for change-only mode.

### REST publication queue

- Added in: 1.15.4
- Behavior: REST publish requests are durably queued and started one at a time in FIFO order; the request immediately returns `202 Accepted` with a queue ID rather than waiting for the build to finish. A database-level atomic claim prevents two publishers from starting at once.
- Configuration or migration: the queue table is created by the `1.15.4` database migration. Poll `GET /wp-json/staatic/v1/publish-queue/{queueId}` for queue status.

Suggested entry format:

```text
### Enhancement name
- Added in: version or date
- Behavior: what changed for users
- Configuration or migration: required setup, if any
```

## License

The upstream code is distributed under the BSD 3-Clause License. See [`license.txt`](license.txt), and preserve its copyright, conditions, and disclaimer when redistributing source or binaries.

The BSD 3-Clause license prohibits using the copyright holder's or contributors' names to endorse or promote a derived product without specific prior written permission. This license does not grant trademark rights. Do not use upstream names or branding in a way that suggests this fork is official or endorsed; seek permission before using those names to promote the fork.

This notice clarifies the project's status but is not a guarantee of legal protection. Review the licenses for bundled third-party dependencies and assets separately.

## Upstream resources

- [Staatic documentation](https://staatic.com/wordpress/documentation/)
- [Staatic FAQ](https://staatic.com/wordpress/faq/)
- [WordPress.org support forum](https://wordpress.org/support/plugin/staatic/)
