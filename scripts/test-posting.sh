#!/usr/bin/env bash
# End-to-end test of the connector against the fake posting-service (tests/fakenova/server.php)
# on the Docker sites. It installs the working tree's build by upload, configures it through the
# admin form, and checks, per site (Joomla 5.0/PHP 8.1 and 6.2):
#   disabled = silent; enabled + idle = silent; webhook signature, timestamp and site checks;
#   webhook answered 202 while the pass is still running; publish via webhook (site request),
#   "Check deliveries" (admin request) and the Scheduled Task (command line); draft deliveries;
#   a lost 202 replayed byte for byte; a new attempt for a published delivery; a draft never
#   unpublishing a live article; a templated delivery refused; crash recovery when the article was
#   written but not recorded, and when it was not written; and the update from 0.1.1 staying silent.
# Finally every event body the fake received is validated against the pinned contract by an
# independent validator.
#
#   RESET=1 scripts/test-posting.sh [previous-release-ref]   (default: the 0.1.1 commit)
set -uo pipefail
cd "$(dirname "$0")/.."

FROM_REF="${1:-$(git log --format=%h --grep='0.1.1 update-path test release' -1)}"
P="docker compose -p novajoomla"
export JOOMLA_ADMIN_PASSWORD=nova-local-admin-123
FAKE=http://127.0.0.1:8097
SITE_ID=23456789-2345-4345-8345-23456789abcd
TOKEN=nova_pk_fake
SECRET=whsec_fake
FAIL=0
pass() { echo "  PASS $*"; }
fail() { echo "  FAIL $*"; FAIL=1; }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }
url() { echo "http://localhost:81${1#j}"; }
hook() { echo "http://$1/index.php?option=com_ajax&group=task&plugin=novaposting&format=raw"; }
sql() { $P exec -T db mariadb -uroot -pexample "joomla${1#j}" -N -e "$2" </dev/null 2>/dev/null; }
fake() { curl -s -X "${3:-POST}" "$FAKE$1" ${2:+-d "$2"}; }
requests() { fake /__fake/requests '' GET | jq length; }
admin() { python3 scripts/joomla_admin.py "$(url "$1")" "${@:2}"; }

configure() { # $1 site, $2 enabled
  admin "$1" configure "{\"enabled\":\"$2\",\"api_base\":\"http://fakenova:8099\",\"site_id\":\"$SITE_ID\",\"token\":\"$TOKEN\",\"webhook_secret\":\"$SECRET\",\"category_id\":\"2\",\"author_id\":\"\",\"draft_only\":\"0\"}" >/dev/null
}

# announce <suffix> <url_id> <url|null> <publication_status|null> <content json> [attempt] [configuration json]
announce() {
  local id="34567890-3456-4456-8456-34567890ab$1"
  local sha; sha=$(printf 'source-%s-%s' "$id" "$5" | shasum -a 256 | cut -d' ' -f1)
  local body; body=$(jq -cn --arg id "$id" --arg site "$SITE_ID" --arg sha "$sha" --arg urlid "$2" --argjson url "$3" \
    --argjson status "$4" --argjson content "$5" --arg attempt "${6:-a0000000-0000-4000-8000-0000000000$1}" --argjson config "${7:-null}" \
    '{id:$id, site_id:$site, client_id:"1", domain_id:"1", url_id:$urlid, url:$url, page_type_frontend:"informative",
      language:"en-GB", content_item_id:("90"+$urlid), content_item_version_id:("100"+($id[-2:])), version_number:1,
      source_sha256:$sha, publication_status:$status, configuration:$config, content:$content, _attempt:$attempt}
      | if .publication_status == null then del(.publication_status) else . end')
  fake /__fake/deliveries "$body" >/dev/null
  echo "$body" | jq -c 'del(._attempt)' >> "$CAPTURE_DIR/deliveries.jsonl"
}
notify() { fake /__fake/notify "{\"url\":\"$(hook "$1")\",\"secret\":\"${2:-$SECRET}\"${3:+,$3}}"; }
events_for() { fake /__fake/events '' GET | jq -c "[.[] | select(.delivery_id | endswith(\"ab$1\"))]"; }
kinds_for() { events_for "$1" | jq -r '[.[].kind] | join(",")'; }
wait_kind() { # $1 suffix, $2 kind
  for _ in $(seq 1 30); do kinds_for "$1" | grep -q "$2" && return 0; sleep 1; done; return 1
}
article() { sql "$1" "SELECT $3 FROM joom_content c JOIN joom_novaposting_article m ON m.article_id = c.id WHERE m.url_id = '$2'"; }
articles_for_url() { sql "$1" "SELECT COUNT(*) FROM joom_content c WHERE c.id IN (SELECT article_id FROM joom_novaposting_article WHERE url_id='$2') OR c.alias='$3'"; }
task_id() { sql "$1" "SELECT id FROM joom_scheduler_tasks WHERE type='novaposting.pull' LIMIT 1"; }
backstop() { $P exec -T -u www-data "$1" php cli/joomla.php scheduler:run --id="$(task_id "$1")" </dev/null >/dev/null 2>&1; }
retry_now() { sql "$1" "UPDATE joom_novaposting_delivery SET next_try_at = NULL WHERE delivery_id LIKE '%ab$2'"; }

CAPTURE_DIR=$(mktemp -d "${TMPDIR:-/tmp}/novaposting-e2e.XXXXXX")
trap 'rm -rf "$CAPTURE_DIR"' EXIT

# ---- sites and build ----
[[ "${RESET:-0}" == 1 ]] && $P down -v >/dev/null 2>&1
$P up -d >/dev/null 2>&1
for s in j50 j54 j62; do
  for _ in $(seq 1 60); do
    $P exec -T "$s" test -f configuration.php </dev/null 2>/dev/null && curl -fs -o /dev/null "$(url "$s")/administrator/" && break
    sleep 5
  done
done
for _ in $(seq 1 30); do fake /__fake/reset >/dev/null 2>&1 && break; sleep 1; done
ALLOW_LOCAL_UPDATE_URL=1 UPDATE_BASE_URL=http://host.docker.internal:8099 ./build.sh >/dev/null || exit 1
ZIP="dist/pkg_novaposting-$(tr -d '[:space:]' < VERSION).zip"

for S in j50 j62; do
  echo "== $S ($($P exec -T "$S" php -r 'echo PHP_VERSION;' </dev/null))"
  fake /__fake/reset >/dev/null
  admin "$S" install "$ZIP" >/dev/null || fail "$S install"
  # Like a real blog, the article category has a menu item, so articles get path URLs that NOVA can
  # store (without one Joomla adds ?catid=, and the extension leaves the URL report out).
  sql "$S" "UPDATE joom_menu SET link='index.php?option=com_content&view=category&layout=blog&id=2' WHERE client_id=0 AND home=1" >/dev/null
  configure "$S" 0

  echo "-- disabled and idle"
  backstop "$S"
  check "$S disabled: the Scheduled Task sends nothing" '[[ $(requests) == 0 ]]'
  check "$S disabled: a valid webhook is refused with 503" '[[ $(notify "$S" | jq -r .status) == 503 ]]'
  configure "$S" 1
  backstop "$S"
  check "$S enabled, no wake: the Scheduled Task sends nothing" '[[ $(requests) == 0 ]]'

  echo "-- webhook checks"
  check "$S bad signature -> 401" '[[ $(notify "$S" "$SECRET" "\"signature\":\"sha256=00\"" | jq -r .status) == 401 ]]'
  check "$S stale timestamp -> 401" '[[ $(notify "$S" "$SECRET" "\"timestamp\":$(( $(date +%s) - 900 ))" | jq -r .status) == 401 ]]'
  check "$S wrong site -> 401" '[[ $(notify "$S" "$SECRET" "\"site\":\"99999999-2345-4345-8345-23456789abcd\"" | jq -r .status) == 401 ]]'
  check "$S rejected webhooks sent nothing" '[[ $(requests) == 0 ]]'

  echo "-- publish through the webhook (site request), with a slow feed"
  # NOVA sends the planned URL as a bare path (url.url), not an absolute URL.
  announce 01 1001 '"/blog/first-post"' '"publish"' '{"title":"First post | Brand","h1":"First post","meta_description":"Short description.","author_name":"Jane Writer","content":"<h1>First post</h1><p>Text with \"quotes\" and ë.</p><script>alert(1)</script><p onclick=\"x()\">Second</p>"}'
  fake /__fake/faults '{"list_delay":4}' >/dev/null
  R=$(notify "$S")
  check "$S webhook answered 202 before the pass finished ($(echo "$R" | jq -r .seconds)s)" '[[ $(echo "$R" | jq -r .status) == 202 ]] && [[ $(echo "$R" | jq -r ".seconds < 2") == true ]]'
  fake /__fake/faults '{}' >/dev/null
  check "$S receipt then publication accepted" 'wait_kind 01 publication_succeeded && [[ $(kinds_for 01) == "received_complete,publication_succeeded" ]]'
  check "$S article published with title, alias, page title, meta, author alias" '[[ "$(article "$S" 1001 "CONCAT_WS(\"|\", title, alias, state, JSON_VALUE(attribs, \"$.article_page_title\"), metadesc, created_by_alias)")" == "First post|first-post|1|First post | Brand|Short description.|Jane Writer" ]]'
  check "$S URL report: final, the article's own URL, the planned path made absolute" '[[ $(events_for 01 | jq -r "[.[] | select(.kind==\"publication_succeeded\")][0].publication | [.url_status, (.url | test(\"^http://$S/.*first-post\")), (.intended_url == \"http://$S/blog/first-post\"), .native.id] | map(tostring) | join(\"|\")") == "final|true|true|$(article "$S" 1001 c.id)" ]]'
  check "$S body has no h1, script or event handler" '! article "$S" 1001 introtext | grep -qiE "<h1|script|alert|onclick"'
  check "$S workflow association created" '[[ $(sql "$S" "SELECT COUNT(*) FROM joom_workflow_associations WHERE extension=\"com_content.article\" AND item_id=$(article "$S" 1001 c.id)") == 1 ]]'
  check "$S requests carry X-Nova-Plugin-Version $(tr -d '[:space:]' < VERSION)" '[[ $(fake /__fake/requests "" GET | jq -r "[.[].plugin_version] | unique | join(\",\")") == "$(tr -d "[:space:]" < VERSION)" ]]'

  echo "-- draft through Check deliveries (admin request)"
  announce 02 1002 '"https://example.test/blog/second-post"' '"draft"' '{"h1":"Second post","content":"<p>Draft body</p>"}'
  admin "$S" check >/dev/null
  check "$S draft delivery -> unpublished article" '[[ $(kinds_for 02) == "received_complete,publication_succeeded" && $(article "$S" 1002 state) == 0 ]]'

  echo "-- a lost 202 is replayed byte for byte"
  announce 03 1003 '"https://example.test/blog/third-post"' '"publish"' '{"h1":"Third post","content":"<p>Body</p>"}'
  fake /__fake/faults '{"fail_events":{"publication_succeeded":1}}' >/dev/null
  admin "$S" check >/dev/null
  retry_now "$S" 03
  admin "$S" check >/dev/null
  POSTS=$(fake /__fake/posts '' GET | jq -c '[.[] | select(.kind=="publication_succeeded" and (.body|fromjson|.delivery_id|endswith("ab03")))]')
  check "$S same event id and body sent twice (503, then 202)" '[[ $(echo "$POSTS" | jq -r "[.[].status] | join(\",\")") == "503,202" && $(echo "$POSTS" | jq -r "[.[].body] | unique | length") == 1 ]]'
  check "$S one article for the replayed delivery" '[[ $(articles_for_url "$S" 1003 third-post) == 1 ]]'

  echo "-- a new attempt for a published delivery updates, never duplicates"
  announce 01 1001 '"https://example.test/blog/first-post"' '"publish"' '{"title":"First post | Brand","h1":"First post","meta_description":"Short description.","author_name":"Jane Writer","content":"<h1>First post</h1><p>Text with \"quotes\" and ë.</p><script>alert(1)</script><p onclick=\"x()\">Second</p>"}' a0000000-0000-4000-8000-0000000001b1
  admin "$S" check >/dev/null
  check "$S second attempt reported" '[[ $(events_for 01 | jq "[.[] | select(.kind==\"publication_succeeded\")] | length") == 2 ]]'
  check "$S still one article for the page" '[[ $(articles_for_url "$S" 1001 first-post) == 1 ]]'

  echo "-- a draft never unpublishes a live article"
  announce 04 1001 '"https://example.test/blog/first-post"' '"draft"' '{"h1":"First post","content":"<p>Revised text</p>"}'
  admin "$S" check >/dev/null
  check "$S revised content written, article stays published" '[[ $(article "$S" 1001 state) == 1 ]] && article "$S" 1001 introtext | grep -q "Revised text"'
  check "$S fields the revision omits are kept (page title, meta, author alias)" '[[ "$(article "$S" 1001 "CONCAT_WS(\"|\", JSON_VALUE(attribs, \"$.article_page_title\"), metadesc, created_by_alias)")" == "First post | Brand|Short description.|Jane Writer" ]]'

  echo "-- a delivery for a template this site never synced is refused before any write"
  announce 05 1005 '"https://example.test/templated"' '"publish"' '{"field_one":"x"}' '' '{"id":"11111111-2345-4345-8345-23456789abcd","name":"T","page_type":"informative","revision":1,"fields":[],"groups":[]}'
  admin "$S" check >/dev/null
  check "$S unknown template -> publication_failed template_revision_unknown, no article" '[[ $(events_for 05 | jq -r ".[-1].kind + \":\" + (.[-1].reason // \"\" | split(\":\")[0])") == "publication_failed:template_revision_unknown" && $(articles_for_url "$S" 1005 templated) == 0 ]]'

  echo "-- the Scheduled Task resumes a wake whose pass was lost"
  announce 06 1006 null null '{"title":"Sixth from the backstop","content":"<p>CLI body</p>"}'
  sql "$S" "UPDATE joom_novaposting_setting SET value='lost-webhook-pass' WHERE name='wake_generation'"
  if [[ "$S" == j50 ]]; then
    # Joomla 5 cannot save articles from the command line: the CLI run must leave the work untouched,
    # and the lazy scheduler (a web request) must then resume it.
    B=$(requests); backstop "$S"
    check "$S command line on Joomla 5: nothing sent, wake still pending" '[[ $(requests) == "$B" && $(sql "$S" "SELECT COUNT(DISTINCT value) FROM joom_novaposting_setting WHERE name IN (\"wake_generation\",\"consumed_generation\")") == 2 ]]'
    # Joomla 5.0's command-line run leaves the task locked; a real site waits for the lock timeout.
    sql "$S" "UPDATE joom_scheduler_tasks SET next_execution = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, locked = NULL WHERE type='novaposting.pull'"
    # Each lazy-scheduler request runs one due task, and Joomla's own default tasks may be due first.
    for _ in $(seq 1 12); do
      curl -s -o /dev/null "$(url "$S")/index.php?option=com_ajax&format=raw&plugin=RunSchedulerLazy&group=system"
      kinds_for 06 | grep -q publication_succeeded && break
      sleep 1
    done
  else
    backstop "$S"
  fi
  check "$S Scheduled Task pass published it (no URL, no status -> published)" '[[ $(kinds_for 06) == "received_complete,publication_succeeded" && $(article "$S" 1006 "CONCAT(alias, \"|\", state)") == "sixth-from-the-backstop|1" ]]'

  echo "-- crash after the article was written, before the result was recorded"
  announce 07 1007 '"https://example.test/crash-written"' '"publish"' '{"h1":"Crash written","content":"<p>Body</p>"}'
  fake /__fake/faults '{"drop_events":{"publication_succeeded":1}}' >/dev/null
  admin "$S" check >/dev/null
  sql "$S" "UPDATE joom_novaposting_attempt SET op_state='started', target_id=NULL, publication_ref=NULL, published_at=NULL, publication_json=NULL WHERE delivery_id LIKE '%ab07'; DELETE FROM joom_novaposting_event WHERE delivery_id LIKE '%ab07' AND kind='publication_succeeded'; DELETE FROM joom_novaposting_article WHERE url_id='1007'"
  retry_now "$S" 07
  admin "$S" check >/dev/null
  check "$S reconcile found the written article: reported once, no second article" '[[ $(kinds_for 07) == "received_complete,publication_succeeded" && $(articles_for_url "$S" 1007 crash-written) == 1 ]]'

  echo "-- crash after the write started, before anything was stored"
  announce 08 1008 '"https://example.test/crash-unwritten"' '"publish"' '{"h1":"Crash unwritten","content":"<p>Body</p>"}'
  fake /__fake/faults '{"drop_events":{"received_complete":1}}' >/dev/null
  admin "$S" check >/dev/null
  sql "$S" "UPDATE joom_novaposting_attempt SET op_state='started', target_type='article', witness=REPEAT('0',64) WHERE delivery_id LIKE '%ab08'"
  retry_now "$S" 08
  admin "$S" check >/dev/null
  check "$S reconcile showed nothing written: written once and reported" '[[ $(kinds_for 08) == "received_complete,publication_succeeded" && $(articles_for_url "$S" 1008 crash-unwritten) == 1 ]]'

  check "$S no delivery held" '[[ $(sql "$S" "SELECT COUNT(*) FROM joom_novaposting_delivery WHERE state=\"held\"") == 0 ]]'

  # capture this site's traffic for the contract check
  fake /__fake/posts '' GET | jq -c --arg s "$S" '.[] | {schema:"ConnectorEventInput", label:($s + " " + .kind), body:(.body|fromjson)}' >> "$CAPTURE_DIR/items.jsonl"
done

echo "== offline mode: the webhook still works (j62)"
$P exec -T j62 sed -i 's/public $offline = false;/public $offline = true;/' configuration.php </dev/null
fake /__fake/reset >/dev/null
check "j62 offline site answers a valid webhook with 202" '[[ $(notify j62 | jq -r .status) == 202 ]]'
$P exec -T j62 sed -i 's/public $offline = true;/public $offline = false;/' configuration.php </dev/null

echo "== update from $FROM_REF stays silent (j54)"
rm -rf build-from && mkdir -p build-from && git archive "$FROM_REF" | tar -x -C build-from
(cd build-from && ALLOW_LOCAL_UPDATE_URL=1 UPDATE_BASE_URL=http://host.docker.internal:8099 ./build.sh >/dev/null)
admin j54 install "build-from/dist/pkg_novaposting-$(tr -d '[:space:]' < build-from/VERSION).zip" >/dev/null || fail "j54 install previous"
admin j54 install "$ZIP" >/dev/null || fail "j54 upgrade by upload"
fake /__fake/reset >/dev/null
backstop j54
check "j54 updated, not configured: Scheduled Task exists and sends nothing" '[[ -n "$(task_id j54)" && $(requests) == 0 ]]'

echo "== contract check (independent validator)"
jq -c '{schema:"Delivery", label:"fake delivery", body:.}' "$CAPTURE_DIR/deliveries.jsonl" >> "$CAPTURE_DIR/items.jsonl"
jq -s . "$CAPTURE_DIR/items.jsonl" > "$CAPTURE_DIR/items.json"
docker run --rm -i -v "$PWD:/repo:ro" python:3.12-alpine \
  sh -c 'pip -q install --root-user-action=ignore openapi-schema-validator==0.6.3 >/dev/null 2>&1 && python -I /repo/tests/validate_contract.py' \
  < "$CAPTURE_DIR/items.json" && pass "every event body and fake delivery matches the pinned contract" || fail "contract check"

echo
[[ $FAIL == 0 ]] && echo "ALL CHECKS PASSED" || echo "SOME CHECKS FAILED"
exit $FAIL
