# NOVA Posting for Joomla

Joomla extension that publishes approved NOVA content into Joomla articles (NOVA-1441). It is a
posting-service connector that works the way the WordPress and Craft plug-ins do, with no change to
posting-service ([ADR-0002](docs/adr/0002-posting-service-connector.md)).

It publishes deliveries **without a template** (NOVA's standard fields) as articles in one category, and
**templated (V3) deliveries** through layouts that an administrator builds and syncs from this site
([ADR-0003](docs/adr/0003-v3-layouts.md)).

Supports **Joomla 5.x and 6.x on PHP 8.1 or newer** ([ADR-0001](docs/adr/0001-joomla-extension-platform-and-releases.md)). Sites on older Joomla versions have to upgrade first.
They are never offered updates. Uploading the zip on Joomla 4.4 is refused cleanly (tested). Joomla 3 has
not been tested: do not upload the zip there.

## What is in the package

`pkg_novaposting` installs two extensions:

| Extension | What it does now |
|---|---|
| `com_novaposting` (admin component) | **Components → NOVA Posting**: the NOVA connection (stored encrypted), the article category and author, the notification address to give NOVA, status, recent deliveries and **Check deliveries**. The connector core is in `src/Core` (ported from the PrestaShop module), the Joomla parts in `src/Joomla`. |
| `plg_task_novaposting` (task plugin) | Receives NOVA's signed notification (`index.php?option=com_ajax&group=task&plugin=novaposting&format=raw`), and provides the Scheduled Tasks routine **NOVA Posting - deliveries**, the backstop that resumes pending work. Enabled on first install; an update never changes an admin's choice. |

Install and update create the Scheduled Task "NOVA Posting - deliveries" (every minute) if none exists. It
contacts NOVA only while work is pending, so an idle site makes no request.

The package's install script refuses Joomla below 5.0 before anything is written; Joomla 5 itself does not run below PHP 8.1. The refusal is tested on Joomla 4.4; the script needs Joomla 4.2 or newer to run at all.

## Installing on a site

Needs an administrator login with install rights. No FTP, SSH or server access.

1. **System → Install → Extensions → Upload Package File**, then drop in `pkg_novaposting-<version>.zip`.
2. **Components → NOVA Posting**: copy the **notification address** and give it to NOVA. NOVA registers the
   site and issues the service address, site ID, API token and webhook signing secret.
3. Enter those values, pick the **article category** (and optionally an author and draft-only mode), and save.
   Saving sends nothing to NOVA.
4. Agree the moment with NOVA, then turn **Enabled** on and save. **The first request permanently switches the
   site's NOVA publishing to this extension**, so do this only when NOVA expects it.
5. Make sure Joomla's Scheduled Tasks run; the status page warns if the task is missing or disabled. On
   Joomla 5, use the lazy scheduler (the default) or web cron: Joomla 5 cannot save articles from the command
   line, so a system-cron run leaves the work for the next web-run pass. On Joomla 6 any of the three works.

How a delivery becomes an article:

| Delivery | Article |
|---|---|
| `h1` (else `title`) | Title |
| last segment of `url` (else the title) | Alias; an alias already used in the category is refused, never taken over |
| `content` (else `top_content` + `bottom_content`) | Article text, without its first `<h1>` (Joomla shows the title) and without scripts |
| `title` | Browser page title (article options) |
| `meta_description` | Meta description |
| `author_name` | Author alias |
| `image_url`, `image_alt` | Intro image and full article image, downloaded to `images/nova/` (HTTPS, up to 10 MB) |
| `language` | The matching published content language, else All |
| `publication_status` | `draft`, draft-only mode and NOVA demo URLs give an unpublished article; a published article is never unpublished |

One article per NOVA page and language: the first delivery creates it, later ones update it (a field the
newer delivery leaves out keeps its current value). If an editor
deleted or trashed that article, the delivery is reported failed instead of recreating it. The published URL
is reported to NOVA when the category has a menu item (a clean URL); otherwise NOVA keeps its own URL.

Updates are clicked through in the admin; see [RELEASING.md](RELEASING.md).

### Layouts for templated content (V3)

**Components → NOVA Posting → Layouts for templated content.** One layout per NOVA content type (blog articles,
category pages, service pages):

1. **New layout:** a name, the NOVA content type and the article category.
2. **Example article** from that category, then per field: what NOVA writes there (a purpose such as page
   heading, SEO title, complete article body, introduction, or a custom purpose with your own name), optional
   instructions, and whether a value is always required. Or keep the example's content, or leave an optional
   field empty on new articles. Fields: title (must be mapped), article text, meta description, browser page
   title, author alias, and published **public** custom fields of type text, textarea, editor or URL.
3. **Save layout** (local only), then **Sync as default for this content type**. Sync needs the connection
   enabled and an API token with template access (`templates:write`).

New articles start from the example's content as captured at the last sync; mapped fields get NOVA's content.
Updates change only the fields a delivery carries. A delivery for a template this site did not sync, or whose
fields differ from the synced revision, is reported failed with the reason, before anything is written. Change a
layout? Save and sync again: deliveries made against the earlier revision still use that revision. Page-builder
layouts (such as YOOtheme Pro) are not supported.

### Uninstalling

Uninstall keeps the connector's ledger (`#__novaposting_setting`, `_delivery`, `_attempt`, `_event`, `_article`,
`_layout`, `_layout_revision`),
so a reinstall never writes or reports a delivery twice. It removes the API token, the webhook secret and the
Enabled switch. Drop the tables by hand only once NOVA confirms nothing is pending for the site.

## Building

```sh
./build.sh   # dist/pkg_novaposting-<version>.zip + dist/updates.xml, for GitHub Releases
```

Releases are published as GitHub Releases of this repo; see [RELEASING.md](RELEASING.md). `UPDATE_BASE_URL=<url> ./build.sh` builds for another host instead (the local test uses this).

The version comes from `VERSION`; manifests hold `@VERSION@` / `@UPDATE_SERVER_URL@` placeholders that the build fills.

## Local testing

`docker-compose.yml` runs four Joomla sites on one MariaDB, reachable from this machine only (local test login `admin` / `nova-local-admin-123`):

| Service | Joomla / PHP | URL |
|---|---|---|
| `j50` | 5.0.3 / 8.1 (the minimum) | http://localhost:8150/administrator |
| `j54` | 5.4 / 8.3 | http://localhost:8154/administrator |
| `j62` | 6.2.2 / 8.4 | http://localhost:8162/administrator |
| `j44` | 4.4 / 8.1 (must be refused) | http://localhost:8144/administrator |

`fakenova` is a fake posting-service ([tests/fakenova/server.php](tests/fakenova/server.php)) on
http://127.0.0.1:8097, reachable from the sites as `http://fakenova:8099`. The sites set `NOVA_POSTING_ALLOW_HTTP=1`,
which lets the extension use plain HTTP; never set it on a real site.

```sh
RESET=1 scripts/test-local.sh <previous release ref>   # install and update path
RESET=1 scripts/test-posting.sh                        # the connector against the fake posting-service
RESET=1 scripts/test-layouts.sh                        # V3 layouts: sync and templated deliveries
docker run --rm -v "$PWD":/app -w /app composer:2 install && \
  docker run --rm -v "$PWD":/app -w /app php:8.1-cli vendor/bin/phpunit   # unit tests (also on 8.4)
```

`test-posting.sh` runs on Joomla 5.0 (PHP 8.1) and 6.2: disabled and idle sites send nothing; webhook signature,
timestamp and site checks; the webhook answered 202 while the pass is still running; publishing through the
webhook, **Check deliveries** and the command-line Scheduled Task; drafts; a lost 202 replayed byte for byte; a new
attempt updating instead of duplicating; a draft never unpublishing; a templated delivery refused; crash recovery
both ways; offline mode; and the update from 0.1.1 staying silent. It then validates every event body the fake
received, and every fake delivery, against the pinned contract with an independent validator. It never contacts a
real posting-service.

This installs the previous release by **uploading the zip in the admin**, then updates to the working tree through **Check for Updates → Update**, the way an admin would. It checks versions, schema steps, kept settings, kept plugin state and that the scheduled task runs. Finally it uninstalls on the 6.2 site, installs the working tree fresh, and checks that the fresh install ends in exactly the same tables and rows as the updated 5.4 site. `dist/` is served to the sites from `http://host.docker.internal:8099`. `RESET=1` deletes all test-site data. `scripts/joomla_admin.py` drives the admin pages; `scripts/db-state.sh <site>` prints what Joomla recorded.

Stop the sites with `docker compose -p novajoomla down` (add `-v` to delete their data).

## Compatibility notes

- No deprecated Joomla APIs that we know of. Checked on 5.4 and 6.2 with **Log Deprecated API** on: our admin page logs no kind of deprecation message that the admin home page doesn't already log, and the Scheduled Tasks type list logs the same kinds with our plugin on and off. That compares kinds of messages, not counts, so a call that core also makes would not show. The task's run path was not checked this way, because the Joomla CLI does not write that log. Joomla's own plugin loader logs `CMSPlugin: Use of DispatcherAwareInterface over CMSPlugin` for every plugin; that goes away in 7.0.
- 0.2.0 re-checked on 6.2: the admin page logs no new kind of deprecation message. A delivery's article save
  logs the same kinds as an editor's save in the admin, plus one from Joomla's own workflow publishing plug-in
  (`setUsed` on `WorkflowFunctionalityUsedEvent`), which fires because the delivery sets the article state.
- The one spot where 5.0 and 5.4+ differ is the plugin constructor: 5.0 requires the event dispatcher as first argument, while 5.4+ deprecates passing it (removed in 7.0). `plg_task_novaposting/services/provider.php` detects the signature at runtime.
- Use `$db->createQuery()` (not `getQuery(true)`) and `$this->getDocument()->getToolbar()` (not `ToolbarHelper` buttons). Both exist from 5.0 on.
- MySQL/MariaDB only for now. There are no PostgreSQL schema files.
- A command-line Scheduled Task run has no `JPATH_COMPONENT*` constants, which the article model's form loading
  needs; the writer defines them for com_content (ADR-0002).
- The contract is `src/com_novaposting/administrator/contract.json`, extracted from posting-service at
  `contract/SOURCE_COMMIT` with `scripts/extract-schemas.py`.
- `script.php` is kept to PHP 7.2 syntax so an unsupported site (Joomla 4 can run on PHP 7.2) shows the refusal message instead of a parse error.
