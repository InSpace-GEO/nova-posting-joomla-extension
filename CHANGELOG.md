# Changelog

## 0.3.3

- The published URL now reaches NOVA. NOVA sends the planned URL as a path, which the extension echoed back
  as `intended_url`; the contract requires an absolute URL, so every URL report was dropped and NOVA kept the
  planned path. The path is now made absolute on the site's own address. When the article's real URL differs
  from the planned one, NOVA stores it and keeps the planned path in its URL history.
- A URL report the contract would refuse is logged (`publication_report_refused`) instead of vanishing.

## 0.3.2

- NOVA's main image is now set as both the intro image and the full article image, so NOVA articles show a
  thumbnail in blog and category lists like hand-made ones. An update keeps the editor's other image settings
  (float, class, caption) instead of replacing them.

## 0.3.1

- A layout or connection save that fails keeps what was entered and marks the fields that need attention.
- The status panel shows the last result as readable lines, and long values wrap inside the window.

## 0.3.0

- V3 layouts (ADR-0003): per NOVA content type, map the article title, text, meta description, browser page
  title, author alias and public custom fields (text, textarea, editor, URL) from an example article, then sync
  the layout to NOVA as that content type's default template (crash-safe, never taking over another template).
- Templated deliveries are written through the layout frozen for their exact template revision; new articles start
  from the example's captured content; custom fields are read back after saving. Deliveries for templates not
  synced here, or that differ from the synced revision, are refused before any write.

## 0.2.0

- Posting-service connector, working like the WordPress and Craft plug-ins with no posting-service change
  (ADR-0002): signed `content.ready` webhook, **Check deliveries**, and the Scheduled Task "NOVA Posting -
  deliveries" as backstop (created at install); delivery feed, exact snapshot checks, `received_complete` /
  `publication_succeeded` / `publication_failed`, replay and crash recovery.
- Deliveries without a template become com_content articles (one per NOVA page and language). Deliveries with
  a template are refused with `template_not_supported` until layout mapping lands.
- Connection screen with encrypted token and webhook secret; nothing is sent to NOVA until Enabled is on.
- Uninstall keeps the connector ledger and removes the secrets.

## 0.1.1

- Update-path test release: adds schema step `schema_0_1_1` and changes the status page text. No functional change.
- Replaces deprecated calls (`getQuery(true)`, `ToolbarHelper::preferences`) with `createQuery()` and the document toolbar.
- Drops the install script's PHP check, which could never fire (Joomla 5 needs PHP 8.1).

## 0.1.0

- First package: admin component with a status page and a site ID option, and a Scheduled Tasks routine that only logs. Install and update test build; does not publish content.
- Refuses Joomla below 5.0 (Joomla 5 itself needs PHP 8.1).
