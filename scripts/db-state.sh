#!/usr/bin/env bash
# Print what Joomla recorded for NOVA Posting on one Docker test site (j50, j54, j62, j44).
set -euo pipefail
site="$1"; db="joomla${site#j}"
docker compose -p novajoomla exec -T db mariadb -uroot -pexample "$db" --table -e "
SELECT e.extension_id, e.type, e.folder, e.element, e.enabled,
       JSON_VALUE(e.manifest_cache, '$.version') AS version, s.version_id AS schema_version
  FROM joom_extensions e LEFT JOIN joom_schemas s ON s.extension_id = e.extension_id
 WHERE e.element IN ('pkg_novaposting', 'com_novaposting', 'novaposting') ORDER BY e.extension_id;
SELECT us.update_site_id, us.name, us.location, us.enabled
  FROM joom_update_sites us WHERE us.name = 'NOVA Posting';
SELECT JSON_VALUE(params, '$.site_id') AS site_id FROM joom_extensions WHERE element = 'com_novaposting';
SELECT * FROM joom_novaposting_state;" 2>&1 | grep -v "Using a password"
