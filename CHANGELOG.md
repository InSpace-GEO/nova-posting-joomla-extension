# Changelog

## 0.1.1

- Update-path test release: adds schema step `schema_0_1_1` and changes the status page text. No functional change.
- Replaces deprecated calls (`getQuery(true)`, `ToolbarHelper::preferences`) with `createQuery()` and the document toolbar.
- Drops the install script's PHP check, which could never fire (Joomla 5 needs PHP 8.1).

## 0.1.0

- First package: admin component with a status page and a site ID option, and a Scheduled Tasks routine that only logs. Install and update test build; does not publish content.
- Refuses Joomla below 5.0 (Joomla 5 itself needs PHP 8.1).
