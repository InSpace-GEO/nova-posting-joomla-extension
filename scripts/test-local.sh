#!/usr/bin/env bash
# End-to-end test of install and update on the Docker test sites.
#
#   scripts/test-local.sh <from-ref>     e.g. v0.1.0 or a commit SHA
#   RESET=1 scripts/test-local.sh <ref>  start from empty sites (drops all site data)
#
# 1. Builds <from-ref> and the working tree, both pointing at a local update server.
# 2. Joomla 5.0 (PHP 8.1), 5.4 and 6.2: uploads the <from-ref> zip in the admin, runs the
#    scheduled task, stores a site ID, and on 5.4 disables the plugin (an admin's choice).
# 3. Joomla 4.4: uploads the zip and expects a refusal that leaves nothing behind.
# 4. Serves the working-tree build, then on each site clicks Check for Updates > Update
#    and checks versions, schema, kept settings, kept plugin state and the task again.
# 5. Joomla 6.2: uninstalls through the admin (0.2.0+: the ledger stays, the secrets go), installs the working
#    tree fresh, and compares its tables with the updated 5.4 site: a fresh install and an
#    update must end in the same schema and rows (RELEASING.md step 2).
set -uo pipefail
cd "$(dirname "$0")/.."

FROM_REF="${1:?usage: scripts/test-local.sh <from-ref>}"
PORT=8099
BASE="http://host.docker.internal:$PORT"
P="docker compose -p novajoomla"
export JOOMLA_ADMIN_PASSWORD=nova-local-admin-123
SITES="j50 j54 j62"
url() { echo "http://localhost:81${1#j}"; }   # j50 -> :8150, j62 -> :8162 (see docker-compose.yml)
FAIL=0
pass() { echo "  PASS $*"; }
fail() { echo "  FAIL $*"; FAIL=1; }
sql() { $P exec -T db mariadb -uroot -pexample "joomla${1#j}" -N -e "$2" 2>/dev/null; }

# ---- sites ----
if [[ "${RESET:-0}" == 1 ]]; then $P down -v >/dev/null 2>&1; fi
$P up -d >/dev/null 2>&1
for s in j50 j54 j62 j44; do
  for _ in $(seq 1 60); do
    $P exec -T "$s" test -f configuration.php 2>/dev/null && curl -fs -o /dev/null "$(url "$s")/administrator/" && break
    sleep 5
  done
done
if [[ -n "$(sql j54 "SELECT 1 FROM joom_extensions WHERE element='pkg_novaposting'")" ]]; then
  echo "Sites already have NOVA Posting installed; rerun with RESET=1"; exit 1
fi

# ---- builds ----
rm -rf build-from dist && mkdir -p build-from
git archive "$FROM_REF" | tar -x -C build-from
FROM_VERSION="$(tr -d '[:space:]' < build-from/VERSION)"
TO_VERSION="$(tr -d '[:space:]' < VERSION)"
(cd build-from && ALLOW_LOCAL_UPDATE_URL=1 UPDATE_BASE_URL="$BASE" ./build.sh >/dev/null) || exit 1
FROM_ZIP="build-from/dist/pkg_novaposting-$FROM_VERSION.zip"
echo "== from $FROM_REF ($FROM_VERSION) to working tree ($TO_VERSION)"
[[ "$FROM_VERSION" != "$TO_VERSION" ]] || { echo "VERSION was not bumped"; exit 1; }

# The update server serves dist/. Until the new build, it holds the old release only.
mkdir -p dist && cp "$FROM_ZIP" build-from/dist/updates.xml dist/
python3 -m http.server "$PORT" --bind 127.0.0.1 --directory dist >/dev/null 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
sleep 1

run_task() { # $1 site, $2 label: create (once) and run the NOVA scheduled task, expect exit code 0
  local id
  id="$(sql "$1" "SELECT id FROM joom_scheduler_tasks WHERE type='novaposting.pull' LIMIT 1")"
  if [[ -z "$id" ]]; then
    sql "$1" "INSERT INTO joom_scheduler_tasks (title, type, execution_rules, cron_rules, state, params, created, next_execution)
      VALUES ('NOVA test', 'novaposting.pull', '{\"rule-type\":\"interval-hours\",\"interval-hours\":\"24\"}',
      '{\"type\":\"interval\",\"exp\":\"PT24H\"}', 1,
      '{\"individual_log\":false,\"log_file\":\"\",\"notifications\":{\"success_mail\":\"0\",\"failure_mail\":\"0\",\"fatal_failure_mail\":\"0\",\"orphan_mail\":\"0\"}}',
      UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    id="$(sql "$1" "SELECT id FROM joom_scheduler_tasks WHERE type='novaposting.pull' LIMIT 1")"
  fi
  $P exec -T "$1" php cli/joomla.php scheduler:run --id="$id" >/dev/null 2>&1
  local code; code="$(sql "$1" "SELECT last_exit_code FROM joom_scheduler_tasks WHERE id=$id")"
  [[ "$code" == 0 ]] && pass "$1 $2: scheduled task ran (exit code 0)" || fail "$1 $2: scheduled task exit code '$code'"
}

versions() { sql "$1" "SELECT GROUP_CONCAT(CONCAT(element,'=',JSON_VALUE(manifest_cache,'$.version')) ORDER BY element)
  FROM joom_extensions WHERE element IN ('pkg_novaposting','com_novaposting','novaposting')"; }
expect_versions() { # $1 site, $2 version, $3 label
  local want="com_novaposting=$2,novaposting=$2,pkg_novaposting=$2" got; got="$(versions "$1")"
  [[ "$got" == "$want" ]] && pass "$1 $3: all three at $2" || fail "$1 $3: versions '$got'"
}

# ---- install the old release by upload ----
for s in $SITES; do
  echo "== $s install $FROM_VERSION by upload"
  python3 scripts/joomla_admin.py "$(url "$s")" install "$FROM_ZIP" || fail "$s install reported an error"
  expect_versions "$s" "$FROM_VERSION" "after install"
  [[ "$(sql "$s" "SELECT enabled FROM joom_extensions WHERE element='novaposting' AND folder='task'")" == 1 ]] \
    && pass "$s plugin enabled on first install" || fail "$s plugin not enabled on first install"
  [[ "$(sql "$s" "SELECT location FROM joom_update_sites WHERE name='NOVA Posting'")" == "$BASE/updates.xml" ]] \
    && pass "$s update server registered" || fail "$s update server not registered"
  run_task "$s" "after install"
  # an admin's settings, which the update must keep
  sql "$s" "UPDATE joom_extensions SET params='{\"site_id\":\"test-site-$s\"}' WHERE element='com_novaposting'"
done
sql j54 "UPDATE joom_extensions SET enabled=0 WHERE element='novaposting' AND folder='task'"

echo "== j44 (Joomla 4.4) install must be refused"
python3 scripts/joomla_admin.py "$(url j44)" install "$FROM_ZIP" && fail "j44 install was not refused" || pass "j44 install refused"
[[ -z "$(sql j44 "SELECT 1 FROM joom_extensions WHERE element LIKE '%novaposting%'")" ]] \
  && pass "j44 left no extension rows" || fail "j44 has leftover extension rows"
$P exec -T j44 test -e administrator/components/com_novaposting && fail "j44 has leftover component files" || pass "j44 left no component files"

# ---- publish the new build and update through the admin ----
ALLOW_LOCAL_UPDATE_URL=1 UPDATE_BASE_URL="$BASE" ./build.sh >/dev/null || exit 1
cp "$FROM_ZIP" dist/   # build.sh does not clear old zips; keep the old one served too
for s in $SITES; do
  echo "== $s Check for Updates > Update to $TO_VERSION"
  python3 scripts/joomla_admin.py "$(url "$s")" find-updates
  python3 scripts/joomla_admin.py "$(url "$s")" update pkg_novaposting || fail "$s update reported an error"
  expect_versions "$s" "$TO_VERSION" "after update"
  [[ "$(sql "$s" "SELECT JSON_VALUE(params,'$.site_id') FROM joom_extensions WHERE element='com_novaposting'")" == "test-site-$s" ]] \
    && pass "$s component options kept" || fail "$s component options lost"
  want=1; [[ "$s" == j54 ]] && want=0
  [[ "$(sql "$s" "SELECT enabled FROM joom_extensions WHERE element='novaposting' AND folder='task'")" == "$want" ]] \
    && pass "$s plugin enabled=$want kept" || fail "$s plugin enabled state changed"
  latest_sql="$(ls src/com_novaposting/administrator/sql/updates/mysql | sed 's/\.sql$//' | sort -V | tail -1)"
  [[ "$(sql "$s" "SELECT s.version_id FROM joom_schemas s JOIN joom_extensions e USING (extension_id) WHERE e.element='com_novaposting'")" == "$latest_sql" ]] \
    && pass "$s schema at $latest_sql" || fail "$s schema not at $latest_sql"
  [[ "$s" == j54 ]] && sql "$s" "UPDATE joom_extensions SET enabled=1 WHERE element='novaposting' AND folder='task'"
  run_task "$s" "after update"
  sql "$s" "SELECT CONCAT('  state: ', name, ' = ', value) FROM joom_novaposting_state ORDER BY name"
done

# ---- uninstall, then a fresh install of the new version ----
s=j62
echo "== $s uninstall, then fresh install of $TO_VERSION"
ledger="$(sql $s "SHOW TABLES LIKE 'joom_novaposting\_setting'")"
if [[ -n "$ledger" ]]; then   # 0.2.0+: the ledger survives uninstall, the secrets and the on switch do not (ADR-0002)
  sql $s "INSERT INTO joom_novaposting_setting (name, value) VALUES ('token','x'),('webhook_secret','x'),('enabled','1'),('cursor','123')"
fi
pkg_id="$(sql $s "SELECT extension_id FROM joom_extensions WHERE element='pkg_novaposting'")"
python3 scripts/joomla_admin.py "$(url $s)" uninstall "$pkg_id" || fail "$s uninstall reported an error"
[[ -z "$(sql $s "SELECT 1 FROM joom_extensions WHERE element IN ('pkg_novaposting','com_novaposting','novaposting')")" ]] \
  && pass "$s uninstall removed all extension rows" || fail "$s uninstall left extension rows"
[[ -z "$(sql $s "SHOW TABLES LIKE 'joom_novaposting\_state'")" ]] && pass "$s uninstall dropped the 0.1.x state table" || fail "$s uninstall left the state table"
if [[ -n "$ledger" ]]; then
  [[ "$(sql $s "SELECT GROUP_CONCAT(name ORDER BY name) FROM joom_novaposting_setting")" == "cursor" ]] \
    && pass "$s uninstall kept the ledger and removed token, webhook secret and on switch" || fail "$s uninstall settings: $(sql $s "SELECT GROUP_CONCAT(name) FROM joom_novaposting_setting")"
  sql $s "DELETE FROM joom_novaposting_setting"
else
  [[ -z "$(sql $s "SHOW TABLES LIKE 'joom_novaposting%'")" ]] && pass "$s uninstall dropped our tables" || fail "$s uninstall left tables"
fi
$P exec -T $s test -e administrator/components/com_novaposting && fail "$s uninstall left component files" || pass "$s uninstall removed component files"
python3 scripts/joomla_admin.py "$(url $s)" install "dist/pkg_novaposting-$TO_VERSION.zip" || fail "$s fresh install reported an error"
expect_versions "$s" "$TO_VERSION" "after fresh install"
[[ "$(sql "$s" "SELECT enabled FROM joom_extensions WHERE element='novaposting' AND folder='task'")" == 1 ]] \
  && pass "$s plugin enabled on fresh install" || fail "$s plugin not enabled on fresh install"
dump() { # our tables' definitions and rows, for comparing two sites
  for t in $(sql "$1" "SHOW TABLES LIKE 'joom_novaposting%'"); do
    sql "$1" "SHOW CREATE TABLE $t" | sed -E 's/AUTO_INCREMENT=[0-9]+ //'; sql "$1" "SELECT * FROM $t ORDER BY 1"
  done
  sql "$1" "SELECT s.version_id FROM joom_schemas s JOIN joom_extensions e USING (extension_id) WHERE e.element='com_novaposting'"
}
[[ "$(dump j62)" == "$(dump j54)" ]] && pass "fresh install (j62) and update (j54) end in the same schema and rows" \
  || { fail "fresh install and update differ"; diff <(dump j54) <(dump j62); }
run_task "$s" "after fresh install"

echo
[[ $FAIL == 0 ]] && echo "ALL CHECKS PASSED" || echo "SOME CHECKS FAILED"
exit $FAIL
