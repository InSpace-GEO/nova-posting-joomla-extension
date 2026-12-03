# Changelog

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
