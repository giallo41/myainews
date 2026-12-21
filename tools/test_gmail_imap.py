import unittest
from datetime import datetime
from unittest.mock import Mock, patch
import gmail_imap as sync


class GmailTests(unittest.TestCase):
    def test_filter(self):
        mail = Mock()
        mail.list.return_value = ("OK", [b'(\\HasNoChildren) "/" INBOX', b'(\\All) "/" "[Gmail]/All Mail"'])
        mail.select.return_value = ("OK", [])
        sync.select_all(mail)
        mail.select.assert_called_once_with('"[Gmail]/All Mail"', readonly=True)

    def test_messages(self):
        mail = Mock()
        def uid(command, key, fields, *args):
            if command == "SEARCH":
                self.assertIn('after:', args[0])
                self.assertIn('from:example.org', args[0])
                return "OK", [b"1 2 3 4 5"]
            if fields == "(BODY.PEEK[])":
                self.assertEqual(key, b"1")
                return "OK", [(b"", b"Content-Type: text/html; charset=utf-8\r\n\r\n<style>ad</style><p>AI &amp; data</p>")]
            self.assertIn("BODY.PEEK[HEADER", fields)
            domain = b"news.example.org" if key != b"2" else b"badexample.org"
            when = b"13-Dec-2026 15:00:00 +0000"
            if key == b"3":
                when = b"13-Dec-2026 14:59:59 +0000"
            if key == b"5":
                when = b"21-Dec-2026 00:00:00 +0000"
            info = b'1 (X-GM-MSGID 1' + key + b' INTERNALDATE "' + when + b'"'
            return "OK", [(info, b"From: News <test@" + domain + b">\r\nSubject: AI\r\n\r\n")]
        mail.uid.side_effect = uid
        config = {"senders": ["example.org"], "known": ["e"]}
        items = list(sync.newsletters(mail, config, datetime(2026, 12, 20, tzinfo=sync.KST)))
        self.assertEqual([x["id"] for x in items], ["b"])
        self.assertEqual(items[0]["body"], "AI & data")

    def test_mime(self):
        self.assertEqual(sync.body_text(b'Content-Type: multipart/mixed; boundary=x\r\n\r\n'
            b'--x\r\nContent-Type: text/plain\r\nContent-Disposition: attachment\r\n\r\nsecret\r\n'
            b'--x\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n'
            b'64m07Iqk\r\n--x--\r\n'), '뉴스')

    @patch.object(sync, 'api')
    @patch.object(sync.imaplib, 'IMAP4_SSL')
    def test_connection_only(self, client, api):
        mail = client.return_value.__enter__.return_value
        mail.list.return_value = ("OK", [b'(\\All) "/" "All"'])
        mail.select.return_value = ("OK", [])
        with patch.dict(sync.os.environ, GMAIL_ADDRESS="test@example.org", GMAIL_APP_PASSWORD="test pass"), \
                patch.object(sync.sys, "argv", ["gmail_imap.py", "--check"]):
            sync.run()
        mail.login.assert_called_once_with("test@example.org", "testpass")
        mail.uid.assert_not_called()
        api.assert_not_called()


if __name__ == "__main__":
    unittest.main()
