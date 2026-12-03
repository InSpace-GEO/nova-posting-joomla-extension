#!/usr/bin/env bash
# Builds the installable package zip and the update-server XML.
#
#   ./build.sh                                   release build (GitHub Releases)
#   UPDATE_BASE_URL=http://... ./build.sh        another host, e.g. the local test server
#
# Output in dist/:
#   pkg_novaposting-<version>.zip   the file admins upload, and the update download
#   updates.xml                     the update-server file sites poll
#
# Release build: the package manifest points sites at
#   https://github.com/<repo>/releases/latest/download/updates.xml
# (always the newest published release) and updates.xml points at that version's zip,
#   https://github.com/<repo>/releases/download/v<version>/pkg_novaposting-<version>.zip
# With UPDATE_BASE_URL both live directly under that URL.
# Local test URLs (localhost, host.docker.internal) are refused unless
# ALLOW_LOCAL_UPDATE_URL=1, so a test build can't be released by mistake.
set -euo pipefail
cd "$(dirname "$0")"

GITHUB_REPO="InSpace-GEO/nova-posting-joomla-extension"
VERSION="$(tr -d '[:space:]' < VERSION)"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "VERSION must be x.y.z, got '$VERSION'" >&2; exit 1; }
ZIP="pkg_novaposting-$VERSION.zip"

if [[ -n "${UPDATE_BASE_URL:-}" ]]; then
  BASE="${UPDATE_BASE_URL%/}"
  if [[ "$BASE" =~ (localhost|127\.0\.0\.1|host\.docker\.internal) && "${ALLOW_LOCAL_UPDATE_URL:-0}" != 1 ]]; then
    echo "Refusing local UPDATE_BASE_URL without ALLOW_LOCAL_UPDATE_URL=1" >&2; exit 1
  fi
  [[ "$BASE" =~ ^https:// || "${ALLOW_LOCAL_UPDATE_URL:-0}" == 1 ]] || { echo "UPDATE_BASE_URL must be https" >&2; exit 1; }
  SERVER_URL="$BASE/updates.xml"
  DOWNLOAD_URL="$BASE/$ZIP"
else
  SERVER_URL="https://github.com/$GITHUB_REPO/releases/latest/download/updates.xml"
  DOWNLOAD_URL="https://github.com/$GITHUB_REPO/releases/download/v$VERSION/$ZIP"
fi

DATE="$(date -u +%Y-%m-%d)"
rm -rf build && mkdir -p build/pkg/packages dist

render() { # copy a source tree and fill the placeholders in its XML manifests
  cp -R "$1" "$2"
  find "$2" -name '*.xml' -print0 | xargs -0 perl -pi -e \
    "s/\@VERSION\@/$VERSION/g; s/\@DATE\@/$DATE/g; s#\@UPDATE_SERVER_URL\@#$SERVER_URL#g"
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
            <downloadurl type="full" format="zip">$DOWNLOAD_URL</downloadurl>
        </downloads>
        <sha512>$SHA512</sha512>
        <targetplatform name="joomla" version="(5|6)\..*"/>
        <php_minimum>8.1</php_minimum>
        <maintainer>InSpace</maintainer>
        <maintainerurl>https://inspace.io</maintainerurl>
    </update>
</updates>
XML

echo "Built dist/$ZIP and dist/updates.xml for $VERSION"
echo "  update server: $SERVER_URL"
echo "  download:      $DOWNLOAD_URL"
