#!/usr/bin/env bash
# End-to-end test of V3 layouts against the fake posting-service, on Joomla 5.0 (PHP 8.1) and 6.2:
# layouts are created and synced through the admin forms, templated deliveries are built by the fake
# from the synced template revision, and the articles are checked in the database. Covers: sync
# refused while disabled; a default owned by another template; lost create and lost defaults
# responses; new articles from the example (map / keep / leave empty); partial updates; a delivery
# for an older frozen revision after a resync; a missing required value; an unknown content key; a
# template this site never synced; custom fields lost after the article row (crash recovery); and
# templated writes from the webhook (site request), Check deliveries and the command line (6.2).
# Every template and defaults body sent is validated against the pinned contract independently.
#
#   RESET=1 scripts/test-layouts.sh
set -uo pipefail
cd "$(dirname "$0")/.."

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
api() { curl -s "$FAKE/v1/sites/$SITE_ID$1" -H "Authorization: Bearer $TOKEN"; }
admin() { python3 scripts/joomla_admin.py "$(url "$1")" "${@:2}"; }
configure() { admin "$1" configure "{\"enabled\":\"$2\",\"api_base\":\"http://fakenova:8099\",\"site_id\":\"$SITE_ID\",\"token\":\"$TOKEN\",\"webhook_secret\":\"$SECRET\",\"category_id\":\"2\",\"author_id\":\"\",\"draft_only\":\"0\"}" >/dev/null; }
writes() { fake /__fake/config-writes '' GET | jq length; }
templates() { api /templates | jq length; }
events_for() { fake /__fake/events '' GET | jq -c "[.[] | select(.delivery_id | endswith(\"$1\"))]"; }
last_event() { events_for "$1" | jq -r '.[-1] | .kind + (if .reason then ":" + (.reason | split(":")[0]) else "" end)'; }
article_id() { sql "$1" "SELECT article_id FROM joom_novaposting_article WHERE url_id='$2'"; }
col() { sql "$1" "SELECT $3 FROM joom_content WHERE id='$(article_id "$1" "$2")'"; }
fieldval() { sql "$1" "SELECT IFNULL((SELECT v.value FROM joom_fields_values v JOIN joom_fields f ON f.id=v.field_id WHERE f.name='$3' AND v.item_id='$(article_id "$1" "$2")'), '')"; }
task_id() { sql "$1" "SELECT id FROM joom_scheduler_tasks WHERE type='novaposting.pull' LIMIT 1"; }

# deliver <site> <suffix> <url_id> <template_id> <content json, keys = field labels> [revision] [extra content json, raw keys]
deliver() {
  local t; t=$(api "/templates/$4")
  local extra="${7:-}"; [[ -n "$extra" ]] || extra='{}'
  local content; content=$(echo "$t" | jq -c --argjson c "$5" --argjson extra "$extra" \
    '([.definition.fields[] | {(.label): .id}] | add) as $ids | ($c | with_entries(.key = $ids[.key])) + $extra')
  local id="34567890-3456-4456-8456-34567890$2"
  local sha; sha=$(printf 'layout-%s-%s' "$id" "$content" | shasum -a 256 | cut -d' ' -f1)
  local body; body=$(jq -cn --arg tid "$4" --arg id "$id" --arg site "$SITE_ID" --arg sha "$sha" --arg urlid "$3" \
    --argjson content "$content" --argjson rev "${6:-null}" \
    '{template_id:$tid, delivery:{id:$id, site_id:$site, client_id:"1", domain_id:"1", url_id:$urlid,
      url:("https://example.test/blog/layout-" + $urlid), page_type_frontend:"informative", language:"en-GB",
      content_item_id:("9" + $urlid), content_item_version_id:("5" + ($id[-4:] | gsub("[a-f]"; "1"))), version_number:1,
      source_sha256:$sha, publication_status:"publish", content:$content}} + (if $rev then {revision:$rev} else {} end)')
  fake /__fake/templated-delivery "$body" | jq -c '.delivery' >> "$CAPTURE_DIR/deliveries.jsonl"
}

CAPTURE_DIR=$(mktemp -d "${TMPDIR:-/tmp}/novaposting-layouts.XXXXXX")
trap 'rm -rf "$CAPTURE_DIR"' EXIT

[[ "${RESET:-0}" == 1 ]] && $P down -v >/dev/null 2>&1
$P up -d >/dev/null 2>&1
for s in j50 j62; do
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
  sql "$S" "DELETE FROM joom_novaposting_setting WHERE name IN ('cursor','wake_generation','consumed_generation','paused_until','auth_failed_at')"
  configure "$S" 0

  echo "-- fixtures: two public custom fields and an example article"
  sql "$S" "INSERT INTO joom_fields (context,title,name,label,type,note,description,state,required,only_use_in_subform,ordering,params,fieldparams,language,created_time,modified_time,access) VALUES
    ('com_content.article','CTA text','cta-text','CTA text','text','','',1,0,0,1,'{}','{\"maxlength\":\"120\"}','*',NOW(),NOW(),1),
    ('com_content.article','Intro box','intro-box','Intro box','editor','','',1,0,0,2,'{}','{}','*',NOW(),NOW(),1),
    ('com_content.article','Booking link','booking-link','Booking link','url','','',1,0,0,3,'{}','{}','*',NOW(),NOW(),1)"
  (cd scripts && python3 -I - "$(url "$S")" <<'PY'
import os, sys
sys.path.insert(0, os.getcwd())
from joomla_admin import Admin
a = Admin(sys.argv[1]); a.login()
page = a.get("option=com_content&task=article.add")
page = a.get("option=com_content&view=article&layout=edit")
a.post({"option": "com_content", "task": "article.save", a.token(page): "1", "jform[id]": "0", "jform[alias]": "layout-example", "jform[title]": "Layout example", "jform[catid]": "2",
        "jform[articletext]": "<p>Example body</p>", "jform[state]": "1", "jform[language]": "*", "jform[access]": "1",
        "jform[created_by_alias]": "Example author", "jform[metadesc]": "Example meta"})
PY
  )
  EX=$(sql "$S" "SELECT id FROM joom_content WHERE title='Layout example' ORDER BY id DESC LIMIT 1")
  sql "$S" "INSERT INTO joom_fields_values (field_id,item_id,value) SELECT id,'$EX','Book a visit' FROM joom_fields WHERE name='cta-text'; INSERT INTO joom_fields_values (field_id,item_id,value) SELECT id,'$EX','<p>Example intro box</p>' FROM joom_fields WHERE name='intro-box'; INSERT INTO joom_fields_values (field_id,item_id,value) SELECT id,'$EX','https://example.test/book' FROM joom_fields WHERE name='booking-link'"
  CTA=$(sql "$S" "SELECT id FROM joom_fields WHERE name='cta-text'"); BOX=$(sql "$S" "SELECT id FROM joom_fields WHERE name='intro-box'"); LINK=$(sql "$S" "SELECT id FROM joom_fields WHERE name='booking-link'")
  check "$S example article created" '[[ -n "$EX" ]]'

  echo "-- a failed save keeps what was entered and marks the field"
  LID=$(admin "$S" layout-create '{"name":"Blog article","page_type":"informative","catid":"2"}' | head -1)
  OUT=$(admin "$S" layout-save "$LID" "{\"example_id\":$EX,\"rules\":{\"article.text\":{\"purpose\":\"content\",\"instructions\":\"Keep this text\"},\"field.$CTA\":{\"purpose\":\"custom\",\"instructions\":\"Also kept\"}}}")
  check "$S save without a title mapping and an unnamed custom purpose: refused, 2 fields marked, entries kept" '[[ "$OUT" == *"invalid=2 kept=all"* && $(sql "$S" "SELECT JSON_LENGTH(rules) FROM joom_novaposting_layout WHERE id=$LID") == 0 ]]'

  echo "-- layout saved locally; sync refused while disabled"
  RULES="{\"article.title\":{\"purpose\":\"h1\"},\"article.text\":{\"purpose\":\"content\",\"instructions\":\"Two sections.\"},\"article.metadesc\":{\"purpose\":\"meta_description\"},\"field.$CTA\":{\"purpose\":\"custom\",\"label\":\"Call to action\",\"instructions\":\"At most six words.\",\"required\":true},\"field.$BOX\":{\"purpose\":\"omit\"},\"field.$LINK\":{\"purpose\":\"custom\",\"label\":\"Booking page\"}}"
  admin "$S" layout-save "$LID" "{\"example_id\":$EX,\"instructions\":\"Friendly tone.\",\"rules\":$RULES}" >/dev/null
  check "$S layout saved with its rules" '[[ $(sql "$S" "SELECT JSON_LENGTH(rules) FROM joom_novaposting_layout WHERE id=$LID") == 6 ]]'
  admin "$S" layout-sync "$LID" >/dev/null
  check "$S sync while disabled sent nothing" '[[ $(fake /__fake/requests "" GET | jq length) == 0 ]]'

  echo "-- sync creates the template and selects it as the default"
  configure "$S" 1
  admin "$S" layout-sync "$LID" >/dev/null
  TID=$(sql "$S" "SELECT template_id FROM joom_novaposting_layout WHERE id=$LID")
  check "$S template created (revision 1) and default selected" '[[ -n "$TID" && $(api /templates | jq -r ".[0].revision") == 1 && $(api /template-defaults | jq -r ".defaults.informative") == "$TID" ]]'
  check "$S template fields: 5 mapped, intro box left out, CTA required" '[[ $(api "/templates/$TID" | jq -c "[.definition.fields[] | .label + \":\" + (.required|tostring)] | sort") == "[\"Article text:false\",\"Booking link:false\",\"CTA text:true\",\"Meta description:false\",\"Title:true\"]" ]]'
  check "$S defaults written with If-Match" '[[ $(fake /__fake/config-writes "" GET | jq -r "[.[] | select(.path==\"/template-defaults\") | .if_match] | join(\",\")") == "\"1\"" ]]'

  echo "-- templated delivery through the webhook: new article from the example"
  deliver "$S" a001 4001 "$TID" '{"Title":"Layout post","Article text":"<h2>Part</h2><p>Delivered body</p><script>x()</script>","CTA text":"Plan your stay"}'
  check "$S webhook answered 202" '[[ $(fake /__fake/notify "{\"url\":\"$(hook "$S")\",\"secret\":\"$SECRET\"}" | jq -r .status) == 202 ]]'
  for _ in $(seq 1 20); do [[ $(last_event a001) == publication_succeeded ]] && break; sleep 1; done
  check "$S published" '[[ $(last_event a001) == publication_succeeded ]]'
  check "$S mapped values written (title, body without script, CTA)" '[[ "$(col "$S" 4001 "CONCAT(title, \"|\", alias)")" == "Layout post|layout-4001" && "$(col "$S" 4001 introtext)" == "<h2>Part</h2><p>Delivered body</p>" && "$(fieldval "$S" 4001 cta-text)" == "Plan your stay" ]]'
  check "$S unmapped destinations keep the example (author alias); optional mapped but not delivered keep the example (meta, booking link)" '[[ "$(col "$S" 4001 created_by_alias)" == "Example author" && "$(col "$S" 4001 metadesc)" == "Example meta" && "$(fieldval "$S" 4001 booking-link)" == "https://example.test/book" ]]'
  check "$S the destination left empty on new articles is empty (intro box)" '[[ "$(fieldval "$S" 4001 intro-box)" == "" ]]'

  echo "-- an update writes only the delivered values"
  deliver "$S" a002 4001 "$TID" '{"Title":"Layout post revised","CTA text":"Book now"}'
  admin "$S" check >/dev/null
  check "$S update: title and CTA changed, body and meta kept, still one article" '[[ $(last_event a002) == publication_succeeded && "$(col "$S" 4001 title)" == "Layout post revised" && "$(fieldval "$S" 4001 cta-text)" == "Book now" && "$(col "$S" 4001 introtext)" == "<h2>Part</h2><p>Delivered body</p>" && $(sql "$S" "SELECT COUNT(*) FROM joom_content WHERE alias=\"layout-4001\"") == 1 ]]'

  echo "-- refusals before any write"
  deliver "$S" a003 4003 "$TID" '{"Title":"No CTA"}'
  deliver "$S" a004 4004 "$TID" '{"Title":"Extra key","CTA text":"x"}' '' '{"f_unknown":"x"}'
  deliver "$S" a005 4005 "$TID" '{"Title":"Bad link","CTA text":"x","Booking link":"not a url"}'
  FOREIGN=$(fake /__fake/templates '{"name":"Staff template","page_type":"service","enabled":true,"definition":{"version":3,"instructions":{"mode":"inherit","text":""},"fields":[{"id":"f_one","label":"Title","purpose":"x","value_type":"text","required":true,"instructions":""}],"groups":[]},"mapping":{"version":3}}' | jq -r .id)
  deliver "$S" a006 4006 "$FOREIGN" '{"Title":"Foreign"}'
  admin "$S" check >/dev/null
  check "$S missing required value -> required_value_missing" '[[ $(last_event a003) == publication_failed:required_value_missing ]]'
  check "$S unknown content key -> template_drift" '[[ $(last_event a004) == publication_failed:template_drift ]]'
  check "$S invalid URL value -> invalid_value" '[[ $(last_event a005) == publication_failed:invalid_value ]]'
  check "$S template never synced here -> template_revision_unknown" '[[ $(last_event a006) == publication_failed:template_revision_unknown ]]'
  check "$S no article for any refused delivery" '[[ -z "$(article_id "$S" 4003)$(article_id "$S" 4004)$(article_id "$S" 4005)$(article_id "$S" 4006)" ]]'

  echo "-- resync after a change; a delivery for the older revision still uses its frozen layout"
  RULES2=$(echo "$RULES" | jq -c --arg k "field.$LINK" '.[$k] = {"purpose":"omit"}')
  admin "$S" layout-save "$LID" "{\"example_id\":$EX,\"instructions\":\"Friendly tone.\",\"rules\":$RULES2}" >/dev/null
  admin "$S" layout-sync "$LID" >/dev/null
  check "$S resync made template revision 2 (booking link no longer mapped)" '[[ $(api "/templates/$TID" | jq -r .revision) == 2 && $(api "/templates/$TID" | jq "[.definition.fields[] | select(.label==\"Booking link\")] | length") == 0 ]]'
  LINK_ID="f_$(printf 'field.%s' "$LINK" | shasum -a 256 | cut -c1-40)"
  deliver "$S" a007 4007 "$TID" '{"Title":"Old revision","CTA text":"x"}' 1 "{\"$LINK_ID\":\"https://example.test/old\"}"
  deliver "$S" a008 4008 "$TID" '{"Title":"New revision","CTA text":"y"}'
  admin "$S" check >/dev/null
  check "$S revision 1 delivery applied through revision 1 (booking link written)" '[[ $(last_event a007) == publication_succeeded && "$(fieldval "$S" 4007 booking-link)" == "https://example.test/old" ]]'
  check "$S revision 2 delivery: booking link left empty on the new article" '[[ $(last_event a008) == publication_succeeded && "$(fieldval "$S" 4008 booking-link)" == "" ]]'

  echo "-- custom fields lost after the article row: reconcile writes them again"
  deliver "$S" a009 4009 "$TID" '{"Title":"Crash fields","CTA text":"Saved later"}'
  fake /__fake/faults '{"drop_events":{"publication_succeeded":1}}' >/dev/null
  admin "$S" check >/dev/null
  A9=$(article_id "$S" 4009)
  sql "$S" "DELETE v FROM joom_fields_values v JOIN joom_fields f ON f.id=v.field_id WHERE f.name='cta-text' AND v.item_id='$A9'; UPDATE joom_novaposting_attempt SET op_state='started', target_id=NULL WHERE delivery_id LIKE '%a009'; DELETE FROM joom_novaposting_event WHERE delivery_id LIKE '%a009' AND kind='publication_succeeded'; DELETE FROM joom_novaposting_article WHERE url_id='4009'; UPDATE joom_novaposting_delivery SET next_try_at=NULL WHERE delivery_id LIKE '%a009'"
  admin "$S" check >/dev/null
  check "$S field written again on the same article, reported once" '[[ $(last_event a009) == publication_succeeded && "$(fieldval "$S" 4009 cta-text)" == "Saved later" && $(article_id "$S" 4009) == "$A9" && $(sql "$S" "SELECT COUNT(*) FROM joom_content WHERE alias=\"layout-4009\"") == 1 ]]'

  echo "-- sync safety"
  SVC=$(admin "$S" layout-create '{"name":"Service page","page_type":"service","catid":"2"}' | head -1)
  admin "$S" layout-save "$SVC" "{\"example_id\":$EX,\"rules\":{\"article.title\":{\"purpose\":\"h1\"}}}" >/dev/null
  fake /__fake/defaults "{\"defaults\":{\"informative\":\"$TID\",\"service\":\"$FOREIGN\"}}" >/dev/null
  B=$(templates); admin "$S" layout-sync "$SVC" >/dev/null
  check "$S default owned by another template: sync refused, nothing created" '[[ $(templates) == "$B" && -z "$(sql "$S" "SELECT IFNULL(template_id, \"\") FROM joom_novaposting_layout WHERE id=$SVC")" ]]'
  CAT=$(admin "$S" layout-create '{"name":"Category page","page_type":"category","catid":"2"}' | head -1)
  admin "$S" layout-save "$CAT" "{\"example_id\":$EX,\"rules\":{\"article.title\":{\"purpose\":\"h1\"},\"article.text\":{\"purpose\":\"top_content\"}}}" >/dev/null
  fake /__fake/faults '{"lose_create":1}' >/dev/null
  B=$(templates); admin "$S" layout-sync "$CAT" >/dev/null
  check "$S lost create response: sync reports failure, layout marked creating" '[[ $(sql "$S" "SELECT sync_state FROM joom_novaposting_layout WHERE id=$CAT") == creating ]]'
  fake /__fake/faults '{"lose_defaults":1}' >/dev/null
  admin "$S" layout-sync "$CAT" >/dev/null
  check "$S second sync adopted the created template (no duplicate) and confirmed the lost defaults change" '[[ $(templates) == $((B + 1)) && -n "$(sql "$S" "SELECT template_id FROM joom_novaposting_layout WHERE id=$CAT AND sync_state=\"\"")" && $(api /template-defaults | jq -r .defaults.category) == "$(sql "$S" "SELECT template_id FROM joom_novaposting_layout WHERE id=$CAT")" ]]'

  if [[ "$S" == j62 ]]; then
    echo "-- templated write from the command line (Joomla 6)"
    deliver "$S" a010 4010 "$TID" '{"Title":"From cron","CTA text":"Cron CTA"}'
    sql "$S" "UPDATE joom_novaposting_setting SET value='lost-webhook-pass' WHERE name='wake_generation'"
    $P exec -T -u www-data "$S" php cli/joomla.php scheduler:run --id="$(task_id "$S")" </dev/null >/dev/null 2>&1
    check "$S command-line pass wrote the templated article with its custom field" '[[ $(last_event a010) == publication_succeeded && "$(fieldval "$S" 4010 cta-text)" == "Cron CTA" ]]'
  fi

  check "$S no delivery held" '[[ $(sql "$S" "SELECT COUNT(*) FROM joom_novaposting_delivery WHERE state=\"held\"") == 0 ]]'
  fake /__fake/config-writes '' GET | jq -c '.[] | select(.method=="POST" and .path=="/templates") | {schema:"PublishingTemplateInputV3", label:"template create", body}' >> "$CAPTURE_DIR/items.jsonl"
  fake /__fake/config-writes '' GET | jq -c '.[] | select(.method=="PUT" and (.path|startswith("/templates/"))) | {schema:"PublishingTemplateInputV3", label:"template update", body}' >> "$CAPTURE_DIR/items.jsonl"
  fake /__fake/config-writes '' GET | jq -c '.[] | select(.path=="/template-defaults") | {schema:"PublishingTemplateDefaultsInput", label:"defaults", body}' >> "$CAPTURE_DIR/items.jsonl"
  fake /__fake/posts '' GET | jq -c '.[] | {schema:"ConnectorEventInput", label:.kind, body:(.body|fromjson)}' >> "$CAPTURE_DIR/items.jsonl"
done

echo "== contract check (independent validator)"
jq -c '{schema:"Delivery", label:"templated delivery", body:.}' "$CAPTURE_DIR/deliveries.jsonl" >> "$CAPTURE_DIR/items.jsonl"
jq -s . "$CAPTURE_DIR/items.jsonl" > "$CAPTURE_DIR/items.json"
docker run --rm -i -v "$PWD:/repo:ro" python:3.12-alpine \
  sh -c 'pip -q install --root-user-action=ignore openapi-schema-validator==0.6.3 >/dev/null 2>&1 && python -I /repo/tests/validate_contract.py' \
  < "$CAPTURE_DIR/items.json" && pass "every template, defaults and event body, and every templated delivery, matches the pinned contract" || fail "contract check"

echo
[[ $FAIL == 0 ]] && echo "ALL CHECKS PASSED" || echo "SOME CHECKS FAILED"
exit $FAIL
