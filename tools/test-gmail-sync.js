// Exercise Apps Script without connecting to Gmail or sending real mail.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const now = Date.parse('2026-12-20T03:00:00Z');
const props = { INGEST_TOKEN: 'test' };
const sent = [];
function mail(id, from, date = now, draft = false) {
  return {
    id, internalDate: String(date), labelIds: draft ? ['DRAFT'] : [],
    payload: { headers: [{ name: 'From', value: from }, { name: 'Subject', value: 'AI news' }] },
  };
}
const messages = [
  mail('allowed', 'The Batch <news@MAIL.deeplearning.ai>', Date.parse('2026-12-13T15:00:00Z')),
  mail('expired', 'news@deeplearning.ai', Date.parse('2026-12-13T14:59:59Z')),
  mail('reply', 'reader@example.com'),
  mail('lookalike', 'x@notdeeplearning.ai'),
  mail('draft', 'news@deeplearning.ai', now, true),
];
const context = {
  Date: class extends Date { static now() { return now; } },
  Utilities: {
    formatDate: () => '2026-12-20',
    base64DecodeWebSafe: (s) => Buffer.from(s, 'base64url'),
    newBlob: (bytes) => ({ getDataAsString: () => bytes.toString() }),
  },
  PropertiesService: { getScriptProperties: () => ({
    getProperty: (key) => props[key], setProperty: (key, value) => { props[key] = value; },
  }) },
  Gmail: { Users: { Messages: {
    list(user, options) {
      return options.pageToken ? { messages: messages.slice(0, 1) }
        : { messages: messages.slice(1), nextPageToken: 'next' };
    },
    get(user, id, options) {
      if (options.format === 'metadata') return messages.find((m) => m.id === id);
      assert.equal(id, 'allowed', 'excluded message bodies must never be read');
      return { payload: { mimeType: 'multipart/mixed', parts: [
        { mimeType: 'text/plain', filename: 'private.txt', body: { data: 'YWJj' } },
        { mimeType: 'text/html', body: { data: Buffer.from('<style>body{}</style><p>AI &amp; 뉴스</p>').toString('base64url') } },
      ] } };
    },
  } } },
  UrlFetchApp: { fetch(url, options) {
    if (options.payload) sent.push(...JSON.parse(options.payload).messages);
    return { getResponseCode: () => 200, getContentText: () => JSON.stringify({
      senders: ['deeplearning.ai'], days: 7, added: 1,
    }) };
  } },
};
vm.runInNewContext(fs.readFileSync(__dirname + '/gmail-sync.gs', 'utf8'), context);
context.syncAiNews(7);
context.syncAiNews();
assert.deepEqual(sent.map((message) => message.id), ['allowed']);
assert.equal(sent[0].body, 'AI & 뉴스');
assert.equal(context.messageText_({ mimeType: 'multipart/alternative', parts: [
  { mimeType: 'text/html', body: { data: 'YWJj' } },
  { mimeType: 'text/plain', body: { data: 'ZGVm' } },
] }), 'def');
const scopes = require('./appsscript.json').oauthScopes;
assert.deepEqual(scopes.filter(s => s.includes('gmail') || s.includes('mail.google.com')),
  ['https://www.googleapis.com/auth/gmail.readonly']);
console.log('Gmail sender and date checks passed');
