# ADR-0002: The extension is a posting-service connector, like the WordPress and Craft plugins

**Status:** accepted (3 Dec 2026, NOVA-1441)

## Context

NOVA publishes into CMSs through posting-service. Each CMS plug-in is its own connector:

- It receives a signed `content.ready` notification and reads its site's delivery feed with a site token.
- It fetches each delivery's exact snapshot, writes it into the CMS, and reports `received_complete` and then `publication_succeeded` or `publication_failed`.

The WordPress, Craft, TYPO3, Statamic, Magento and PrestaShop plug-ins all follow this contract: posting-service's integration guideline and its external OpenAPI file.

The requirement for Joomla: **behave the same way, with no posting-service change.** posting-service's code allows it:

- A connector registered without a `plugin_type` gets the same delivery, event, retry and webhook behaviour as every non-WordPress connector. It is reported as `custom`.
- The plug-in version check is off.
- Template routes come only with `X-Nova-Include-Template-Routes: 1`. This matters when templates arrive in a later version.

The webhook URL must be HTTPS on port 443 with no redirects. A query string is allowed, so `index.php?option=com_ajax&…` is a valid receiver.

The PrestaShop module (NOVA-1428, ADR-0001 there) has the cleanest CMS-independent implementation of the contract.

## Decision

1. **Port PrestaShop's connector core nearly verbatim** into `com_novaposting/administrator/src/Core`. It covers the API client, the snapshot check, the event builder, the pass runner, the store and writer interfaces, and the webhook verifier. Joomla adapters live in `src/Joomla`.
   - The contract is a schema extract (`contract.json`) from posting-service commit `contract/SOURCE_COMMIT`, made by `scripts/extract-schemas.py`.
   - The full OpenAPI file is not published in this public repository. The public WordPress plug-in publishes only an extract too.
2. **Triggers are the WordPress and Craft wake model:**
   - **Webhook:** the signed notification arrives at `index.php?option=com_ajax&group=task&plugin=novaposting&format=raw`. A valid one records a durable wake and is answered 202 at once. A pass then runs after the response.
   - **"Check deliveries":** the admin button does the same from the status page.
   - **Backstop:** the Scheduled Task "NOVA Posting - deliveries", created at install, runs every minute. It runs a pass only while work is pending, meaning an unfinished wake or a due retry.
   - **No periodic polling:** an idle site never contacts posting-service. WordPress likewise clears its backstop event when nothing is pending.
3. **Nothing contacts posting-service until an administrator turns Enabled on.** The first authorised request switches the site's publishing route permanently. Saving settings, installing and updating send nothing.
4. **Template-less deliveries are written as com_content articles** through Joomla's own `ArticleModel`, so workflow, versions, assets and content plug-ins run as they do for an editor.
   - One article per site, `url_id` and language: the first delivery creates it, later ones update it.
   - Field mapping:
     - title from `h1`, else `title`;
     - alias from the URL's last segment;
     - body from `content`, else `top_content` + `bottom_content`. The body's first `<h1>` is dropped, because Joomla shows the title. Script and style blocks are dropped too, and the rest goes through Joomla's default HTML block list.
     - `title` becomes the article's browser page title;
     - `meta_description` becomes `metadesc`;
     - `author_name` becomes the author alias;
     - the main image is downloaded to `images/nova/` and set as both the intro image (blog and category lists) and the full article image, with `image_alt` as both alt texts; the article's other image settings are kept (0.3.2).
   - On an update, a key the delivery omits leaves that article field as it is. The contract omits missing replacements and keeps original empty values.
   - The category, author and draft-only mode are site settings.
   - Deliveries with a template (`configuration` not null) are refused with `publication_failed: template_not_supported` before anything changes. V3 layout mapping comes in the next version.
5. **The write marker is stored inside the article row** (`attribs.novaposting_write` = the plan's witness), not in a separate table in one transaction.
   - Joomla's asset table runs `LOCK TABLES`, which commits any open transaction. A command-line run proved it: an article was stored, the transaction "rolled back", and the retry found no marker.
   - Now the marker is saved by the same statement as the article. `reconcile()` finds the article by it, and a missing marker means nothing was written.
6. **Never take over or demote:**
   - An alias already used in the target category is refused (`alias_in_use`).
   - An article mapped earlier and since deleted or trashed is refused (`mapped_article_missing`, `mapped_article_trashed`). It is never recreated.
   - A published article is never unpublished by a draft delivery.
   - These always give unpublished articles: draft deliveries, draft-only mode, and NOVA demo URLs (`lorem-ipsum-demo-`).
7. **The ledger survives uninstall.** The settings, deliveries, attempts, events and article map are kept, so a reinstall never writes or reports a delivery twice. Uninstall removes only the token, the webhook secret and the Enabled switch.
8. **Secrets are encrypted at rest** with libsodium. The key is derived (HKDF) from the site secret in `configuration.php`, so a database copy alone does not reveal them.
9. **The published URL is reported only when it is reliable:**
   - The URL must come from the site router as an absolute path URL, in a web request.
   - A query-string URL (`?catid=…`, no menu item for the category) or a command-line run gives no `publication` object, as the guideline asks.
   - `native` is `{system: "joomla", type: "article", id}` and `publication_ref` is `joomla:article:<id>`.
   - NOVA's delivery `url` is the planned path as NOVA stores it (`/my-page`), so `intended_url` is that path on the article URL's origin. Up to 0.3.2 the raw path was echoed; the contract refused it, the whole report was dropped and NOVA never recorded the published URL (fixed in 0.3.3).
   - A report the contract would refuse is logged (`publication_report_refused`) and left out; the event is still sent.
   - With a final URL that differs from the planned path, NOVA's backend writes the new path to the page and keeps the planned one in `url_history` (backend ADR-326-A). A provisional URL (unpublished article) is not applied.
10. **Plain HTTP to posting-service is refused**, unless the web server sets `NOVA_POSTING_ALLOW_HTTP=1`. Only the Docker test sites in this repository set it.

## Consequences

- **Scheduled Tasks must actually run on the site** for the backstop to work: through Joomla's lazy scheduler, web cron or system cron. Without them, interrupted work resumes only on the next notification or "Check deliveries". The status page warns when the task is missing or disabled.
- **Joomla 5 cannot save articles from the command line.** Its `Workflow` class accepts only a web application (fixed in 6.0). On Joomla 5 a command-line run of the Scheduled Task (system cron) therefore does nothing and logs a warning, and the pending work waits for a web-run pass: the lazy scheduler, web cron, the next notification or "Check deliveries". The detection reads `Workflow::__construct()`'s signature, not a version number.
- **Command-line runs need a workaround.** Joomla defines `JPATH_COMPONENT*` only while it dispatches a component, and the article model's form loading needs them. A command-line run defines them for com_content before saving.
- **Translations** become separate articles per language. They are not linked through Joomla associations.
- **Images:** a delivery image that cannot be downloaded leaves the article without an image. The article is still written.
- **Marker lifetime:** an editor's later save of the article drops the marker key. That is fine, because the marker matters only in the crash window right after a write.
- **Tests:**
  - The fake posting-service in `tests/fakenova` is our reading of the contract.
  - `scripts/test-posting.sh` therefore also validates every captured event body and fake delivery against the pinned schemas with an independent validator.
  - A run against real posting-service is a separate, manual step agreed with NOVA. The first authorised request switches the route.

## Rejected alternatives

- **A transaction around the article save and a separate marker table.** `LOCK TABLES` in Joomla's asset table commits it (decision 5).
- **A separate system plug-in for the webhook.** The task plug-in already loads under `com_ajax`'s `group=task`, and a system plug-in would run on every page view.
- **Periodic polling while idle.** The WordPress and Craft plug-ins don't do it, and it would put load on posting-service for nothing.
- **Recreating a deleted mapped article.** An editor who deleted it decided against it; a person has to decide with NOVA.
