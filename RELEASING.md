# Releasing a new version

How a new version of NOVA Posting gets from this repo onto a client's Joomla site.

## How updates reach a site

1. The package manifest (`src/pkg_novaposting/pkg_novaposting.xml`) names an **update server**: `<UPDATE_BASE_URL>/updates.xml`. Joomla stores that URL when the package is first installed.
2. Joomla checks that URL when an admin clicks **Check for Updates** under **System → Update → Extensions** (tested). According to Joomla's docs it also checks on its own when the admin dashboard loads, at most every 6 hours by default (not tested here).
3. If `updates.xml` names a higher `<version>` for `pkg_novaposting`, and the site matches `<targetplatform>` (Joomla 5.x or 6.x) and `<php_minimum>` (8.1), the update is listed there.
4. **Someone with an admin login clicks Update.** Joomla downloads the zip from `<downloadurl>` and installs it over the old version. We publish a `<sha512>` checksum for Joomla to verify the download against; we have not tested a mismatch. The component's options, the plugin's enabled or disabled state and the data in our tables are kept. Database changes in `sql/updates/mysql/<version>.sql` run automatically.

Joomla does not install extension updates by itself, and we cannot push them. Without a login on the client's site, the client's admin does step 4.

Sites on Joomla 4 or older, or on PHP below 8.1, are never offered an update (`targetplatform` / `php_minimum`). Uploading the zip by hand on Joomla 4.4 is refused by the install script (tested). Joomla 3 is untested: don't upload it there.

## Release steps

1. **Make the change** on a branch.
2. **Database change?** Add `src/com_novaposting/administrator/sql/updates/mysql/<new version>.sql` with the change, and put the same end state into `sql/install.mysql.utf8.sql`. A fresh install runs only the install file and skips every update file, so both paths must end in the same schema. Never edit an update file that has already been released.
3. **Set the version** in `VERSION` (`MAJOR.MINOR.PATCH`). It must be higher than the last release, and a version number is never reused. The build writes it into all three manifests.
4. **Add a `CHANGELOG.md` entry** for the version.
5. **Test locally:** `RESET=1 scripts/test-local.sh <previous release tag>`. It installs the previous release on the Docker test sites by uploading the zip and updates them to the working tree through **Check for Updates → Update**. It also checks that a fresh install of the new version ends in the same schema as the update. See the README.
6. **Pull request, review, merge.** Then tag the merge commit `v<version>` and push the tag.
7. **Build the release** from the tag:
   ```sh
   git checkout v<version>
   UPDATE_BASE_URL=<production base URL> ./build.sh
   ```
   This writes `dist/pkg_novaposting-<version>.zip` and `dist/updates.xml`. The build refuses local or non-https URLs.
8. **Publish in this order:**
   1. Upload `dist/pkg_novaposting-<version>.zip` to `<UPDATE_BASE_URL>/`.
   2. Then replace `<UPDATE_BASE_URL>/updates.xml`.

   In that order, `updates.xml` never points at a zip that isn't there yet. Keep old zips; they are the only way back.
9. **Check it is live:** `curl -s <UPDATE_BASE_URL>/updates.xml` shows the new version. On a test site, **Check for Updates** lists it.
10. **Tell the CSMs** which clients should click Update, with the changelog entry.

## Rolling back

Joomla has no downgrade through the update server. To undo a bad release, ship a new, higher version that restores the old behaviour. In an emergency, an admin can upload an older zip by hand, but its database changes are not reversed.

## Things not to change casually

- **`UPDATE_BASE_URL`.** Every installed site keeps polling the URL it got at install time. If it ever has to move, keep the old URL working (for example with a redirect) until all sites run a version with the new URL, and check that the update actually rewrote the stored URL.
- **The package element `pkg_novaposting`** and the child names `com_novaposting` / task plugin `novaposting`. Updates are matched on them; renaming creates a second, unrelated extension.

## Open decision: where `UPDATE_BASE_URL` points

`updates.xml` and the zips must be downloadable by client servers without logging in. Options:

- **Public GitHub repo, releases + GitHub Pages**: no infrastructure. This is how NOVA Bridge Suite (WordPress) ships; that repo is public. The code becomes public.
- **Private repo + a public bucket** (for example a Google Cloud Storage bucket behind a fixed https URL) written by a release workflow. The code stays private.
- Either can add a Joomla **download key** (`<dlid>` in the manifest; the admin enters a key under Update Sites) if downloads should need a per-client key.

The local test serves `dist/` from `http://host.docker.internal:8099`. That is only allowed with `ALLOW_LOCAL_UPDATE_URL=1` and must never be released.
