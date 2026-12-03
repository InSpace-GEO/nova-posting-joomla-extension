# NOVA Posting for Joomla

Joomla extension that will publish approved NOVA content into Joomla articles (NOVA-1441).
**This version only proves installation and updates.** It does not talk to NOVA yet.

Supports **Joomla 5.x and 6.x on PHP 8.1 or newer** ([ADR-0001](docs/adr/0001-joomla-extension-platform-and-releases.md)). Sites on older Joomla versions have to upgrade first.
They are never offered updates. Uploading the zip on Joomla 4.4 is refused cleanly (tested). Joomla 3 has
not been tested: do not upload the zip there.

## What is in the package

`pkg_novaposting` installs two extensions:

| Extension | What it does now |
|---|---|
| `com_novaposting` (admin component) | **Components → NOVA Posting**: shows the installed versions and schema steps; **Options** holds the NOVA site ID. Table `#__novaposting_state`. |
| `plg_task_novaposting` (task plugin) | Adds the Scheduled Tasks routine **NOVA Posting - pull approved content**, which only logs for now. Enabled on first install; an update never changes an admin's choice. |

The package's install script refuses Joomla below 5.0 before anything is written; Joomla 5 itself does not run below PHP 8.1. The refusal is tested on Joomla 4.4; the script needs Joomla 4.2 or newer to run at all.

## Installing on a site

Needs an administrator login with install rights. No FTP, SSH or server access.

1. **System → Install → Extensions → Upload Package File**, then drop in `pkg_novaposting-<version>.zip`.
2. Optional: **System → Scheduled Tasks → New → NOVA Posting - pull approved content**.

Updates are clicked through in the admin; see [RELEASING.md](RELEASING.md).

## Building

```sh
./build.sh   # dist/pkg_novaposting-<version>.zip + dist/updates.xml, for GitHub Releases
```

Releases are published as GitHub Releases of this repo; see [RELEASING.md](RELEASING.md). `UPDATE_BASE_URL=<url> ./build.sh` builds for another host instead (the local test uses this).

The version comes from `VERSION`; manifests hold `@VERSION@` / `@UPDATE_SERVER_URL@` placeholders that the build fills.

## Local testing

`docker-compose.yml` runs four Joomla sites on one MariaDB, reachable from this machine only (local test login `admin` / `nova-local-admin-123`):

| Service | Joomla / PHP | URL |
|---|---|---|
| `j50` | 5.0.3 / 8.1 (the minimum) | http://localhost:8150/administrator |
| `j54` | 5.4 / 8.3 | http://localhost:8154/administrator |
| `j62` | 6.2.2 / 8.4 | http://localhost:8162/administrator |
| `j44` | 4.4 / 8.1 (must be refused) | http://localhost:8144/administrator |

```sh
RESET=1 scripts/test-local.sh <previous release ref>
```

This installs the previous release by **uploading the zip in the admin**, then updates to the working tree through **Check for Updates → Update**, the way an admin would. It checks versions, schema steps, kept settings, kept plugin state and that the scheduled task runs. Finally it uninstalls on the 6.2 site, installs the working tree fresh, and checks that the fresh install ends in exactly the same tables and rows as the updated 5.4 site. `dist/` is served to the sites from `http://host.docker.internal:8099`. `RESET=1` deletes all test-site data. `scripts/joomla_admin.py` drives the admin pages; `scripts/db-state.sh <site>` prints what Joomla recorded.

Stop the sites with `docker compose -p novajoomla down` (add `-v` to delete their data).

## Compatibility notes

- No deprecated Joomla APIs that we know of. Checked on 5.4 and 6.2 with **Log Deprecated API** on: our admin page logs no kind of deprecation message that the admin home page doesn't already log, and the Scheduled Tasks type list logs the same kinds with our plugin on and off. That compares kinds of messages, not counts, so a call that core also makes would not show. The task's run path was not checked this way, because the Joomla CLI does not write that log. Joomla's own plugin loader logs `CMSPlugin: Use of DispatcherAwareInterface over CMSPlugin` for every plugin; that goes away in 7.0.
- The one spot where 5.0 and 5.4+ differ is the plugin constructor: 5.0 requires the event dispatcher as first argument, while 5.4+ deprecates passing it (removed in 7.0). `plg_task_novaposting/services/provider.php` detects the signature at runtime.
- Use `$db->createQuery()` (not `getQuery(true)`) and `$this->getDocument()->getToolbar()` (not `ToolbarHelper` buttons). Both exist from 5.0 on.
- MySQL/MariaDB only for now. There are no PostgreSQL schema files.
- `script.php` is kept to PHP 7.2 syntax so an unsupported site (Joomla 4 can run on PHP 7.2) shows the refusal message instead of a parse error.
