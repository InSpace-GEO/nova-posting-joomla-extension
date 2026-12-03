#!/usr/bin/env bash
# Builds the installable package zip and the update-server XML.
#
#   UPDATE_BASE_URL=https://example.org/nova-joomla ./build.sh
#
# Output in dist/:
#   pkg_novaposting-<version>.zip   the file admins upload, and the update download
#   updates.xml                     the update-server file sites poll
# The package manifest points sites at $UPDATE_BASE_URL/updates.xml, and
# updates.xml points at $UPDATE_BASE_URL/pkg_novaposting-<version>.zip.
# Local test URLs (localhost, host.docker.internal) are refused unless
# ALLOW_LOCAL_UPDATE_URL=1, so a test build can't be released by mistake.
set -euo pipefail
cd "$(dirname "$0")"

VERSION="$(tr -d '[:space:]' < VERSION)"
BASE="${UPDATE_BASE_URL:?set UPDATE_BASE_URL (where updates.xml and the zip will be served)}"
BASE="${BASE%/}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "VERSION must be x.y.z, got '$VERSION'" >&2; exit 1; }
if [[ "$BASE" =~ (localhost|127\.0\.0\.1|host\.docker\.internal) && "${ALLOW_LOCAL_UPDATE_URL:-0}" != 1 ]]; then
  echo "Refusing local UPDATE_BASE_URL without ALLOW_LOCAL_UPDATE_URL=1" >&2; exit 1
fi
[[ "$BASE" =~ ^https:// || "${ALLOW_LOCAL_UPDATE_URL:-0}" == 1 ]] || { echo "UPDATE_BASE_URL must be https" >&2; exit 1; }

DATE="$(date -u +%Y-%m-%d)"
ZIP="pkg_novaposting-$VERSION.zip"
rm -rf build && mkdir -p build/pkg/packages dist

render() { # copy a source tree and fill the placeholders in its XML manifests
  cp -R "$1" "$2"
  find "$2" -name '*.xml' -print0 | xargs -0 perl -pi -e \
    "s/\@VERSION\@/$VERSION/g; s/\@DATE\@/$DATE/g; s#\@UPDATE_SERVER_URL\@#$BASE/updates.xml#g"
}

for child in com_novaposting plg_task_novaposting; do
  render "src/$child" "build/$child"
  (cd "build/$child" && zip -qrX "../pkg/packages/$child.zip" .)
done
render src/pkg_novaposting build/pkg_src
cp -R build/pkg_src/. build/pkg/
(cd build/pkg && zip -qrX "../../dist/$ZIP" .)

if grep -rq '@[A-Z_]*@' build/pkg_src build/com_novaposting build/plg_task_novaposting; then
  echo "Unfilled placeholder left in a manifest" >&2; exit 1
fi

SHA512="$(shasum -a 512 "dist/$ZIP" | cut -d' ' -f1)"
cat > dist/updates.xml <<XML
<?xml version="1.0" encoding="utf-8"?>
<updates>
    <update>
        <name>NOVA Posting</name>
        <description>NOVA Posting $VERSION</description>
        <element>pkg_novaposting</element>
        <type>package</type>
        <client>site</client>
        <version>$VERSION</version>
        <infourl title="NOVA Posting">https://inspace.io</infourl>
        <downloads>
            <downloadurl type="full" format="zip">$BASE/$ZIP</downloadurl>
        </downloads>
        <sha512>$SHA512</sha512>
        <targetplatform name="joomla" version="(5|6)\..*"/>
        <php_minimum>8.1</php_minimum>
        <maintainer>InSpace</maintainer>
        <maintainerurl>https://inspace.io</maintainerurl>
    </update>
</updates>
XML

echo "Built dist/$ZIP and dist/updates.xml for $VERSION (update server $BASE/updates.xml)"
