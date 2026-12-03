# ADR-0003: V3 layouts for templated deliveries

**Status:** accepted (3 Dec 2026, NOVA-1441)

## Context

0.2.0 writes deliveries without a template, using NOVA's canonical fields, and refuses templated ones (ADR-0002). NOVA describes a site's content types with V3 templates. Each field has a purpose, a value type (text, rich text, URL or email), a required flag and instructions. A templated delivery carries `content[field_id]` and a frozen copy of the template's fields.

The WordPress, Craft, Statamic and Magento plug-ins let an administrator build those templates on the site from an example page, sync them to posting-service, and keep a local, frozen record of each confirmed revision.

Two decisions were taken with the user on 3 Dec 2026:

- **The layout screen is a field list.** Preview click-to-map comes later. In plain Joomla articles every target is a discrete field, so the list is the full inventory, as it is in the siblings.
- **Layouts map article fields and public custom fields.**

## Decision

1. **One layout per NOVA content type** (`informative`, `category`, `service`) per connection.
   - A layout names a category and an example article in it.
   - Per destination it records a purpose (or "keep the example's content", or "leave empty on new articles"), instructions and "always require a value".
   - Destinations are the article title, article text, meta description, browser page title, author alias, and published custom fields with **public** access of type text, textarea, editor or URL that apply to the category.
   - Public only, so every visitor sees what NOVA writes, the same as the article itself.
   - The title must be mapped, so new articles never repeat the example's title.
2. **Saving is local; Sync is the only request.** Sync is refused while the connection is disabled, and it needs a token with `templates:write`.
3. **The sync protocol is Craft's** (`Core/Layout/TemplateSync`):
   - It reads the defaults with `X-Nova-Include-Template-Routes: 1`.
   - It creates the template, or updates it with `If-Match`.
   - It checks the returned template against what it sent, and its revision ETag.
   - It freezes the confirmed revision locally.
   - It selects the template as the content type's default, writing back the defaults and routes it did not change.
   - **Crash safety:** a "creating" state is stored before the POST; a later sync finds the created template instead of creating a second one. A "pending" projection is stored before the PUT. A lost acknowledgement of the defaults change is checked with a GET.
   - **Never takes over:** a default owned by another template, or a template changed elsewhere, stops the sync.
4. **Each confirmed revision freezes its native authority.**
   - It records which destination each field writes, which destinations new articles leave empty, and each destination's native details.
   - It also records **the example's content captured at sync time**, so editing the example later changes nothing until the next sync.
   - Frozen revisions belong to one connection (service address plus site ID). Like the ledger, they survive uninstall.
5. **A templated delivery is applied only through the authority frozen for its exact template id and revision** (`Core/Layout/LayoutPlan`). It is refused before anything is written in these cases:
   - **Unknown template:** one this site never synced (for example one made by staff in inspace-app), or a V1 template: `template_revision_unknown` / `template_version_unsupported`.
   - **Drift:** a field descriptor that differs from the frozen one, an unknown content key, or a group: `template_drift`.
   - **Missing required value:** `required_value_missing`.
   - **Bad value:** a value of the wrong kind or over its length limit: `invalid_value`.
6. **Writing:**
   - **New article:** starts from the captured example content. Destinations marked "leave empty" are emptied, and delivered values replace the rest.
   - **Update:** writes only the delivered values.
   - **Rich text** is filtered like canonical bodies (scripts and event handlers removed), but its first `<h1>` is kept, because the layout says where the body goes.
   - **The article is saved as the article author**, like the Craft and TYPO3 plug-ins' posting user, so content and action-log plug-ins see who wrote it.
   - **Custom field values are written directly** to `#__fields_values`, one row per field and article, the way com_fields' `FieldModel::setFieldValue()` stores them. Neither of Joomla's own paths works for a pass:
     - The Fields plug-in saved nothing in a notification (site) or command-line pass in testing. Its save depends on the request's client.
     - `setFieldValue()` checks the **session's** user, which those passes don't have.
   - **Custom fields are read back after the save**, because they are stored after the article row, so the in-row write marker alone doesn't prove them.
   - **Reconcile:** it reports a write as done only when the marker and the custom fields match. Otherwise it writes again: `plan()` finds the article by its marker and updates it, never creating a second one.
7. **Canonical deliveries are unchanged** from 0.2.0.

## Consequences

- An administrator can map Joomla's own fields and simple custom fields. The following are out of scope:
  - page-builder layouts (YOOtheme Pro, used by the first pilot site), which would need their own adapter;
  - subform, media and list custom fields;
  - repeating groups (`groups` must be empty);
  - URL path routes (the default per content type only).
- V3 deliveries need NOVA to have V3 adaptation enabled in the environment (`POSTING_ADAPTATION_*` settings). posting-service needs no code change: a `custom` site gets V3 like any non-WordPress site. WordPress's configured-URL exception does not apply.
- Every layout change needs another sync. Deliveries already made against an older revision keep using that revision's frozen authority.

## Rejected alternatives

- **Click-to-map on a preview in this version.** The user chose to ship the field list first.
- **Reading the example's current content at delivery time.** An editor's later change to the example would silently change every new article.
- **Applying a delivery for a template this site did not sync**, by guessing destinations from labels. Only a frozen authority may name native destinations, as in the Craft plug-in.
