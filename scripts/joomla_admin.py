#!/usr/bin/env python3
"""Drive a Joomla administrator the way a person clicks through it.

Used by scripts/test-local.sh against the Docker test sites. Standard library only.

  joomla_admin.py SITE_URL install ZIP          System > Install > Extensions > Upload Package File
  joomla_admin.py SITE_URL find-updates         System > Update > Extensions > Check for Updates
  joomla_admin.py SITE_URL update ELEMENT       ... select the row for ELEMENT > Update
  joomla_admin.py SITE_URL uninstall EXT_ID     System > Manage > Extensions > Uninstall
  joomla_admin.py SITE_URL configure JSON       Components > NOVA Posting > Save (JSON = connection form fields)
  joomla_admin.py SITE_URL check                Components > NOVA Posting > Check deliveries
  joomla_admin.py SITE_URL layout-create JSON   Layouts > New layout ({"name","page_type","catid"}); prints the new id
  joomla_admin.py SITE_URL layout-save ID JSON  Layout > Save ({"example_id","instructions","rules":{dest:{purpose,label,instructions,required}}})
  joomla_admin.py SITE_URL layout-sync ID       Layout > Sync as default for this content type
  joomla_admin.py SITE_URL page QUERY           print the text of an admin page (e.g. option=com_novaposting)

Login comes from JOOMLA_ADMIN_USERNAME / JOOMLA_ADMIN_PASSWORD.
Prints the messages Joomla shows after the action; exits 1 on an error message.
"""
import html
import http.cookiejar
import json
import os
import re
import sys
import urllib.parse
import urllib.request
import uuid

TOKEN_RE = re.compile(r'"csrf\.token":"([0-9a-f]{32})"')


class Admin:
    def __init__(self, site):
        self.base = site.rstrip("/") + "/administrator/index.php"
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )

    def get(self, query=""):
        url = self.base + ("?" + query if query else "")
        with self.opener.open(url, timeout=120) as r:
            return r.read().decode("utf-8", "replace")

    def post(self, fields, files=None):
        if files:
            boundary = uuid.uuid4().hex
            body = b""
            for k, v in fields.items():
                body += (f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n').encode()
            for k, path in files.items():
                with open(path, "rb") as f:
                    data = f.read()
                body += (
                    f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"; '
                    f'filename="{os.path.basename(path)}"\r\nContent-Type: application/zip\r\n\r\n'
                ).encode() + data + b"\r\n"
            body += f"--{boundary}--\r\n".encode()
            ctype = f"multipart/form-data; boundary={boundary}"
        else:
            body = urllib.parse.urlencode(fields, doseq=True).encode()
            ctype = "application/x-www-form-urlencoded"
        req = urllib.request.Request(self.base, data=body, headers={"Content-Type": ctype})
        with self.opener.open(req, timeout=300) as r:
            return r.read().decode("utf-8", "replace")

    @staticmethod
    def token(page):
        m = TOKEN_RE.search(page)
        if not m:
            raise SystemExit("no CSRF token on page")
        return m.group(1)

    def login(self):
        page = self.get()
        page = self.post({
            "username": os.environ.get("JOOMLA_ADMIN_USERNAME", "admin"),
            "passwd": os.environ["JOOMLA_ADMIN_PASSWORD"],
            "option": "com_login",
            "task": "login",
            "return": "aW5kZXgucGhw",
            self.token(page): "1",
        })
        if 'name="passwd"' in page:
            raise SystemExit("login failed")
        return page


def messages(page):
    """Messages Joomla renders after a redirect, as (type, text) pairs."""
    out = []
    m = re.search(r'<script type="application/json" class="joomla-script-options[^>]*>(.*?)</script>', page, re.S)
    if m:
        try:
            for kind, texts in (json.loads(m.group(1)).get("joomla.messages") or [{}])[0].items():
                out += [(kind, re.sub(r"<[^>]+>", " ", t).strip()) for t in texts]
        except (ValueError, AttributeError, IndexError):
            pass
    for kind, body in re.findall(r'<joomla-alert type="(\w+)"[^>]*>(.*?)</joomla-alert>', page, re.S):
        out.append((kind, " ".join(html.unescape(re.sub(r"<[^>]+>", " ", body)).split())))
    return out


def report(page):
    msgs = messages(page)
    for kind, text in msgs:
        print(f"  [{kind}] {text}")
    return 1 if any(k in ("error", "danger") for k, _ in msgs) else 0


def main():
    site, cmd, *args = sys.argv[1:]
    a = Admin(site)
    a.login()

    if cmd == "install":
        page = a.get("option=com_installer&view=install")
        page = a.post(
            {"installtype": "upload", "task": "install.install", "option": "com_installer", a.token(page): "1"},
            files={"install_package": args[0]},
        )
        return report(page)

    if cmd == "find-updates":
        page = a.get("option=com_installer&view=update")
        page = a.get(f"option=com_installer&task=update.find&{a.token(page)}=1")
        rc = report(page)
        rows = re.findall(r'name="cid\[\]" value="(\d+)"[\s\S]{0,4000}?</tr>', page)
        print(f"  update rows offered: {len(rows)}")
        return rc

    if cmd == "update":
        page = a.get("option=com_installer&view=update")
        # each row: checkbox with update_id, then the extension name / element further on
        ids = []
        for uid, row in re.findall(r'name="cid\[\]" value="(\d+)"([\s\S]*?)</tr>', page):
            if args[0] in row or "NOVA Posting" in row:
                ids.append(uid)
        if not ids:
            print(f"  no update row for {args[0]}")
            return 1
        page = a.post({"option": "com_installer", "task": "update.update", "cid[]": ids, a.token(page): "1"})
        return report(page)

    if cmd == "uninstall":  # System > Manage > Extensions > select row > Uninstall
        page = a.get("option=com_installer&view=manage")
        page = a.post({"option": "com_installer", "task": "manage.remove", "cid[]": [args[0]], a.token(page): "1"})
        return report(page)

    if cmd == "configure":
        page = a.get("option=com_novaposting")
        fields = {f"jform[{k}]": str(v) for k, v in json.loads(args[0]).items()}
        page = a.post({"option": "com_novaposting", "task": "connection.save", a.token(page): "1", **fields})
        return report(page)

    if cmd == "check":
        page = a.get("option=com_novaposting")
        page = a.post({"option": "com_novaposting", "task": "connection.check", a.token(page): "1"})
        return report(page)

    if cmd == "layout-create":
        page = a.get("option=com_novaposting&view=layouts")
        fields = {f"jform[{k}]": str(v) for k, v in json.loads(args[0]).items()}
        page = a.post({"option": "com_novaposting", "task": "layout.create", a.token(page): "1", **fields})
        m = re.search(r'name="id" value="(\d+)"', page)
        print(m.group(1) if m else "")
        return report(page)

    if cmd == "layout-save":
        layout_id, spec = args[0], json.loads(args[1])
        page = a.get(f"option=com_novaposting&view=layout&id={layout_id}")
        fields = {"option": "com_novaposting", "task": "layout.save", "id": layout_id, a.token(page): "1",
                  "example_id": str(spec.get("example_id", 0)), "instructions": spec.get("instructions", "")}
        for key, rule in spec.get("rules", {}).items():
            for name, value in rule.items():
                if name == "required" and not value:
                    continue
                fields[f"rules[{key}][{name}]"] = "1" if value is True else str(value)
        page = a.post(fields)
        # After a failed save the page must show what was entered, with the failing fields marked.
        typed = [r.get("instructions") for r in spec.get("rules", {}).values() if r.get("instructions")]
        print(f"  invalid={len(re.findall(r'class=\"[^\"]*is-invalid', page))} kept={'all' if all(html.escape(t) in page for t in typed) else 'missing'}")
        return report(page)

    if cmd == "layout-sync":
        page = a.get(f"option=com_novaposting&view=layout&id={args[0]}")
        page = a.post({"option": "com_novaposting", "task": "layout.sync", "id": args[0], a.token(page): "1"})
        return report(page)

    if cmd == "page":
        page = a.get(args[0])
        text = re.sub(r"<(script|style)[\s\S]*?</\1>", " ", page)
        print(" ".join(html.unescape(re.sub(r"<[^>]+>", " ", text)).split()))
        return report(page)

    raise SystemExit(f"unknown command {cmd}")


if __name__ == "__main__":
    sys.exit(main())
