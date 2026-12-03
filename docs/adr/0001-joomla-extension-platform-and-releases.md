# ADR-0001: Joomla extension on Joomla 5+, released through GitHub Releases

**Status:** accepted (3 Dec 2026, NOVA-1441)

## Context

NOVA publishes approved content into client websites. For Joomla sites, NOVA-1441 asks for an extension like the WordPress plug-in: it will pull approved content from posting-service and write it into Joomla articles. The first Joomla clients ran Joomla 3.10 (end of life since August 2023, no REST API) and Joomla 6.2.

Two questions had to be settled before any publishing code:

1. Which Joomla and PHP versions to support.
2. How the extension reaches a site and how updates reach it, given that we have no access to client servers.

## Decision

1. **Joomla 5.x and 6.x only.** The floor is Joomla 5.0, which itself requires PHP 8.1. Sites on older Joomla versions upgrade first. The package's install script refuses Joomla below 5.0. The update file's `targetplatform` (`(5|6)\..*`) and `php_minimum` (8.1) keep older sites from being offered updates.
2. **No deprecated Joomla APIs**, so the same code runs on 5.0 and 6.x without depending on Joomla's backward-compatibility plugins. Where 5.0 and later versions differ (the plugin constructor's dispatcher argument), the code detects the running signature and does not compare version numbers.
3. **One package, `pkg_novaposting`.** It holds an admin component (`com_novaposting`: status page, options) and a Scheduled Tasks plugin (`plg_task_novaposting`), which will run the pull. Installing it needs only an administrator login: **System → Install → Extensions → Upload Package File**.
4. **Updates use Joomla's update server, hosted on GitHub Releases of this public repo.** The manifest points sites at `releases/latest/download/updates.xml`, and `updates.xml` points at the versioned zip of that release. An admin clicks **Update** in the Joomla admin. Joomla never installs extension updates by itself.
5. **Releases are created as drafts and then published.** The `releases/latest` address switches only once both files are attached, so `updates.xml` never names a zip that is not there yet.

## Consequences

- The extension's code is public. No secrets live in the repo; per-site credentials are entered on each site.
- Every update needs someone with an admin login on the client site to click Update. We cannot push fixes.
- A client on Joomla 3 or 4 is blocked until they upgrade. On Joomla 3 this is a migration that the client's developer has to do.
- Each new Joomla major (7.0) needs a test and possibly a release, because Joomla removes deprecated APIs at majors.
- Downloads are anonymous. A per-client download key (Joomla `<dlid>`) would need a different host.

## Rejected alternatives

- **Support Joomla 4.4 as well.** It is possible with a few more version checks, but Joomla 4 has had no security fixes since October 2025, and no current client runs it.
- **A separate Joomla 3 build.** It needs a different extension structure, has no Scheduled Tasks, and Joomla 3 has had no security fixes since 2023.
- **No extension, posting through the Joomla Web Services API from nova-connectors** (the route chosen for Drupal). This is not possible on Joomla 3. On Joomla 4+ it needs an API token per site and allow-listing of our IPs, and it cannot reach page-builder layouts. It remains an option for sites where an extension is unwanted.
- **Private repo and a public storage bucket.** This would keep the code private, but it adds infrastructure and a release workflow; it was rejected in favour of the same public GitHub Releases model the WordPress Bridge Suite uses.
