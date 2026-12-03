# Releasing a new version

How a new version of NOVA Posting gets from this repo onto a client's Joomla site.

## How updates reach a site

Releases are **GitHub Releases of this (public) repo**. Each release carries two files: the package zip and `updates.xml`.

1. The package manifest (`src/pkg_novaposting/pkg_novaposting.xml`) names an **update server**: `https://github.com/InSpace-GEO/nova-posting-joomla-extension/releases/latest/download/updates.xml`. That address always serves the `updates.xml` of the newest published release. Joomla stores it when the package is first installed.
2. Joomla checks that URL when an admin clicks **Check for Updates** under **System → Update → Extensions** (tested). According to Joomla's docs it also checks on its own when the admin dashboard loads, at most every 6 hours by default (not tested here).
3. If `updates.xml` names a higher `<version>` for `pkg_novaposting`, and the site matches `<targetplatform>` (Joomla 5.x or 6.x) and `<php_minimum>` (8.1), the update is listed there.
4. **Someone with an admin login clicks Update.** Joomla downloads the zip from `<downloadurl>` (`…/releases/download/v<version>/pkg_novaposting-<version>.zip`) and installs it over the old version. We publish a `<sha512>` checksum for Joomla to verify the download against; we have not tested a mismatch. The component's options, the plugin's enabled or disabled state and the data in our tables are kept. Database changes in `sql/updates/mysql/<version>.sql` run automatically.

Joomla does not install extension updates by itself, and we cannot push them. Without a login on the client's site, the client's admin does step 4.

Sites on Joomla 4 or older, or on PHP below 8.1, are never offered an update (`targetplatform` / `php_minimum`). Uploading the zip by hand on Joomla 4.4 is refused by the install script (tested). Joomla 3 is untested: don't upload it there.

## Release steps

1. **Make the change** on a branch.
2. **Database change?** Add `src/com_novaposting/administrator/sql/updates/mysql/<new version>.sql` with the change, and put the same end state into `sql/install.mysql.utf8.sql`. A fresh install runs only the install file and skips every update file, so both paths must end in the same schema. Never edit an update file that has already been released.
3. **Set the version** in `VERSION` (`MAJOR.MINOR.PATCH`). It must be higher than the last release, and a version number is never reused. The build writes it into all three manifests.
4. **Add a `CHANGELOG.md` entry** for the version.
5. **Test locally:** `RESET=1 scripts/test-local.sh <previous release tag>`. It installs the previous release on the Docker test sites by uploading the zip and updates them to the working tree through **Check for Updates → Update**. It also checks that a fresh install of the new version ends in the same schema as the update. See the README.
6. **Pull request, review, merge** into `main`.
7. **Build the release** from the merge commit:
   ```sh
   git checkout main && git pull
   ./build.sh
   ```
   This writes `dist/pkg_novaposting-<version>.zip` and `dist/updates.xml`, pointing at GitHub Releases. Check that the two printed URLs end in `v<version>/pkg_novaposting-<version>.zip` and `latest/download/updates.xml`.
8. **Publish as a draft first, then make it live:**
   ```sh
   gh release create v<version> dist/pkg_novaposting-<version>.zip dist/updates.xml \
     --draft --target main --title "NOVA Posting <version>" --notes "<the CHANGELOG entry>"
   gh release edit v<version> --draft=false
   ```
   While it is a draft, sites still see the previous release. Publishing switches `releases/latest` to the new release with both files already in place, so `updates.xml` never points at a missing zip. This also creates the `v<version>` tag. Don't publish it as a pre-release: `releases/latest` skips pre-releases.
9. **Check it is live:** `curl -sL https://github.com/InSpace-GEO/nova-posting-joomla-extension/releases/latest/download/updates.xml` shows the new version. On a test site, **Check for Updates** lists it.
10. **Tell the CSMs** which clients should click Update, with the changelog entry.

## Rolling back

Joomla has no downgrade through the update server. To undo a bad release, ship a new, higher version that restores the old behaviour. In an emergency, an admin can upload an older zip (from an older GitHub release) by hand, but its database changes are not reversed. Don't delete releases: old zips are the only way back, and deleting the newest one makes `releases/latest` fall back to an older version.

## Things not to change casually

- **The update server URL** (repo name, or `GITHUB_REPO` in `build.sh`). Every installed site keeps polling the URL it got at install time. GitHub redirects renamed repos, but don't rely on it. If it ever has to move, keep the old URL working (for example with a redirect) until all sites run a version with the new URL, and check that the update actually rewrote the stored URL.
- **The package element `pkg_novaposting`** and the child names `com_novaposting` / task plugin `novaposting`. Updates are matched on them; renaming creates a second, unrelated extension.

## Local test builds

`scripts/test-local.sh` builds with `UPDATE_BASE_URL=http://host.docker.internal:8099` and serves `dist/` to the Docker sites. `build.sh` only accepts such a URL with `ALLOW_LOCAL_UPDATE_URL=1`, and a build without `UPDATE_BASE_URL` always points at GitHub. Nothing stops someone uploading a test build's `dist/` by hand, so always rebuild with `./build.sh` (step 7) and check its printed URLs before `gh release create`.

If downloads should ever need a per-client key, Joomla supports a **download key** (`<dlid>` in the manifest; the admin enters the key under Update Sites). That needs a host that checks the key, so not GitHub Releases.
