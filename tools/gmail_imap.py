"""Read Gmail newsletters over TLS and post them to the existing private ingest API."""
import argparse
from datetime import datetime, timedelta, timezone
from email import policy
from email.parser import BytesParser
from email.utils import parsedate_to_datetime
from getpass import getpass
from html.parser import HTMLParser
import imaplib
import json
import os
import re
import ssl
import sys
from urllib.error import HTTPError
from urllib.request import build_opener, HTTPRedirectHandler, Request

KST = timezone(timedelta(hours=9))
ENDPOINT = "https://mydimage.com/api/ingest.php"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def api(token, messages=None):
    data = None if messages is None else json.dumps({"messages": messages}, ensure_ascii=False).encode()
    req = Request(ENDPOINT + ("?known=1" if data is None else ""), data=data,
                  headers={"X-Ingest-Token": token, "Content-Type": "application/json"})
    with build_opener(NoRedirect).open(req, timeout=40) as res:
        return json.load(res)


class TextOnly(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []
        self.hidden = 0

    def handle_starttag(self, tag, attrs):
        if tag in ("script", "style", "head"):
            self.hidden += 1
        elif tag in ("br", "div", "p", "li", "tr", "h1", "h2", "h3"):
            self.parts.append("\n")

    def handle_endtag(self, tag):
        if tag in ("script", "style", "head"):
            self.hidden = max(0, self.hidden - 1)

    def handle_data(self, data):
        if not self.hidden:
            self.parts.append(data)


def body_text(raw):
    msg = BytesParser(policy=policy.default).parsebytes(raw)
    part = msg.get_body(preferencelist=("plain", "html"))
    if not part or part.get_filename():
        return ""
    try:
        text = part.get_content()
    except LookupError:
        text = part.get_payload(decode=True).decode("utf-8", "replace")
    if part.get_content_type() == "text/html":
        parser = TextOnly()
        parser.feed(text)
        parser.close()
        text = "".join(parser.parts)
    return re.sub(r"\n\s*\n", "\n\n", text).strip()[:30000]


def checked(response):
    status, rows = response
    if status != "OK":
        raise RuntimeError("IMAP command failed")
    return rows


def select_all(mail):
    # Gmail localizes the mailbox name. Use the IMAP special-use flag.
    for row in checked(mail.list()):
        if not row:
            continue
        match = re.match(rb'^\(([^)]*)\) (?:"[^"]*"|NIL) (.+)$', row)
        if match and b'\\all' in match[1].lower().split():
            checked(mail.select(match[2].decode("ascii"), readonly=True))
            return
    raise RuntimeError("Enable All Mail in Gmail IMAP settings")


def fetch(mail, uid, fields):
    rows = checked(mail.uid("FETCH", uid, fields))
    return next(row for row in rows if isinstance(row, tuple))


def newsletters(mail, config, now):
    domains = config["senders"]
    if not domains or any(not re.fullmatch(r"[a-z0-9.-]+", d) for d in domains):
        raise ValueError("Invalid senders")
    known = set(config.get("known", []))
    start = now.astimezone(KST).replace(hour=0, minute=0, second=0, microsecond=0) - timedelta(days=6)
    query = "{" + " ".join("from:" + d for d in domains) + "}"
    query += f" after:{int(start.timestamp()) - 1} -in:sent -in:drafts -in:spam -in:trash"
    rows = checked(mail.uid("SEARCH", None, "X-GM-RAW", '"' + query + '"'))
    for uid in rows[0].split():
        info, raw = fetch(mail, uid, "(X-GM-MSGID INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM SUBJECT)])")
        key = format(int(re.search(rb"X-GM-MSGID (\d+)", info)[1]), "x")
        if key in known:
            continue
        date = re.search(rb'INTERNALDATE "([^"]+)"', info)[1].decode("ascii")
        received = parsedate_to_datetime(date.replace("-", " ", 2))
        if not start <= received <= now:
            continue
        headers = BytesParser(policy=policy.default).parsebytes(raw, headersonly=True)
        if len(headers.get_all("From", [])) != 1:
            continue
        sender = headers["From"]
        if sender.defects or len(sender.addresses) != 1:
            continue
        address = sender.addresses[0]
        domain = address.domain.lower()
        if not any(domain == d or domain.endswith("." + d) for d in domains):
            continue
        name = re.sub(r'[<>"]', '', address.display_name) or domain
        _, raw = fetch(mail, uid, "(BODY.PEEK[])")
        yield {"id": key, "from": f"{name} <{address.addr_spec}>",
               "subject": str(headers["Subject"] or "(제목 없음)"),
               "date": received.isoformat(), "body": body_text(raw),
               "link": "https://mail.google.com/mail/u/0/#all/" + key}


def secret(name):
    value = os.getenv(name, "")
    if not value and sys.stdin.isatty():
        value = getpass(name + ": ")
    if not value:
        raise ValueError("Missing secret")
    return value


def run():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true", help="Test IMAP login without reading messages")
    args = parser.parse_args()
    user = os.getenv("GMAIL_ADDRESS") or (input("Gmail address: ").strip() if sys.stdin.isatty() else "")
    if not user:
        sys.exit("Set GMAIL_ADDRESS")
    password = "".join(secret("GMAIL_APP_PASSWORD").split())
    if not args.check:
        token = secret("INGEST_TOKEN")
        config = api(token)
    with imaplib.IMAP4_SSL("imap.gmail.com", 993, ssl_context=ssl.create_default_context(), timeout=40) as mail:
        mail.login(user, password)
        select_all(mail)
        if args.check:
            print("Gmail IMAP read-only connection OK")
            return
        batch = []
        added = sent = skipped = 0
        for item in newsletters(mail, config, datetime.now(KST)):
            batch.append(item)
            if len(batch) == 10:
                result = api(token, batch)
                added += result["added"]
                skipped += result["skipped"]
                sent += len(batch)
                batch.clear()
        if batch or not sent:
            result = api(token, batch)
            added += result["added"]
            skipped += result["skipped"]
            sent += len(batch)
        print(f"Sent {sent}, added {added}, skipped {skipped}")


if __name__ == "__main__":
    try:
        run()
    except HTTPError as error:
        sys.exit(f"Ingest HTTP {error.code}. Check INGEST_TOKEN and server.")
    except imaplib.IMAP4.error:
        sys.exit("Gmail IMAP failed. Check account, app password and IMAP access.")
    except RuntimeError as error:
        sys.exit(str(error))
    except Exception as error:
        # Raw exception messages may contain private mail or credentials.
        sys.exit(f"Sync failed ({type(error).__name__}). Check settings and connectivity.")
