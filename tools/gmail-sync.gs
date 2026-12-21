/**
 * Gmail → mydimage.com sync (Google Apps Script).
 *
 * Once an hour, sends the newsletters from the news senders to https://mydimage.com/api/ingest.php.
 * The sender domains are edited on the app's settings page; this script asks the server for them.
 * Install this file and tools/appsscript.json in a dedicated Apps Script project.
 * Set INGEST_TOKEN in Script Properties and run setup from the newsletter account.
 */

const ENDPOINT = 'https://mydimage.com/api/ingest.php';
const BODY_LIMIT = 30000; // characters per email sent to the server
const BATCH = 20;         // emails per request

function setup() {
  syncAiNews(7);
  ScriptApp.getProjectTriggers()
    .filter((t) => t.getHandlerFunction() === 'syncAiNews')
    .forEach((t) => ScriptApp.deleteTrigger(t));
  ScriptApp.newTrigger('syncAiNews').timeBased().everyHours(1).create();
}

function token_() {
  const token = PropertiesService.getScriptProperties().getProperty('INGEST_TOKEN');
  if (!token) throw new Error('Script property INGEST_TOKEN is not set');
  return token;
}

/** {senders: ['deeplearning.ai', ...], days: 7} from the server. */
function serverConfig_(token) {
  const res = UrlFetchApp.fetch(ENDPOINT, { headers: { 'X-Ingest-Token': token }, muteHttpExceptions: true });
  if (res.getResponseCode() !== 200) {
    throw new Error('Sender list failed: HTTP ' + res.getResponseCode() + ' ' + res.getContentText().slice(0, 300));
  }
  return JSON.parse(res.getContentText());
}

// A matching thread can contain private replies from other senders.
function allowedSender_(from, senders) {
  const address = from.match(/<([^<>]+)>\s*$/);
  const match = (address ? address[1] : from).trim().toLowerCase().match(/^[^@<>\s]+@([a-z0-9.-]+)$/);
  return !!match && senders.some((domain) => match[1] === domain || match[1].endsWith('.' + domain));
}

// Only use inline text. Do not read attached messages or files.
function messageText_(payload) {
  const plain = [];
  const html = [];
  function collect(part) {
    if (part.filename || /^attachment/i.test(header_(part, 'Content-Disposition'))) return;
    if (part.mimeType.startsWith('multipart/')) {
      (part.parts || []).forEach(collect);
      return;
    }
    if (!['text/plain', 'text/html'].includes(part.mimeType) || !part.body || !part.body.data) return;
    const blob = Utilities.newBlob(Utilities.base64DecodeWebSafe(part.body.data));
    const charset = header_(part, 'Content-Type').match(/charset=["']?([^;"'\s]+)/i);
    let text;
    try {
      text = blob.getDataAsString(charset ? charset[1] : 'UTF-8');
    } catch (e) {
      text = blob.getDataAsString();
    }
    (part.mimeType === 'text/plain' ? plain : html).push(text);
  }
  collect(payload);
  return plain.join('\n').trim() || html.join('\n')
    .replace(/<(style|script)\b[^>]*>[\s\S]*?<\/\1>/gi, '')
    .replace(/<\/?(?:p|div|br|li|tr|h[1-6])\b[^>]*>/gi, '\n')
    .replace(/<[^>]+>/g, '')
    .replace(/&(amp|nbsp|lt|gt|quot|#39);/g, (_, key) =>
      ({ amp: '&', nbsp: ' ', lt: '<', gt: '>', quot: '"', '#39': "'" })[key])
    .trim();
}

function header_(part, name) {
  const header = (part.headers || []).find((h) => h.name.toLowerCase() === name.toLowerCase());
  return header ? header.value : '';
}

function newsletter_(id, senders, after, started) {
  const meta = Gmail.Users.Messages.get('me', id, {
    format: 'metadata', metadataHeaders: ['From', 'Subject'],
  });
  const received = Number(meta.internalDate);
  if (!Number.isFinite(received) || received < after || received > started) return null;
  if ((meta.labelIds || []).some((label) => ['DRAFT', 'TRASH', 'SPAM', 'SENT'].includes(label))) return null;
  const from = header_(meta.payload, 'From');
  if (!allowedSender_(from, senders)) return null;
  const full = Gmail.Users.Messages.get('me', id, { format: 'full' });
  return {
    id, from, subject: header_(meta.payload, 'Subject'),
    date: new Date(received).toISOString(),
    body: (messageText_(full.payload) || full.snippet || '').slice(0, BODY_LIMIT),
    link: 'https://mail.google.com/mail/u/0/#all/' + id,
  };
}

function syncAiNews(days) {
  const token = token_();
  const config = serverConfig_(token);
  if (!config.senders || !config.senders.length) throw new Error('No news senders configured on the server');

  const since = Math.min(7, config.days || 7);
  const today = Utilities.formatDate(new Date(), 'Asia/Seoul', 'yyyy-MM-dd');
  const cutoff = Date.parse(today + 'T00:00:00+09:00') - (since - 1) * 86400000;
  const props = PropertiesService.getScriptProperties();
  const lastSync = Number(props.getProperty('LAST_SYNC') || 0);
  const started = Date.now();
  const after = typeof days === 'number' ? cutoff : Math.max(cutoff, lastSync - 2 * 86400000);
  // from:(deeplearning.ai OR aiweekly.co ...) also matches subdomains such as mail.deeplearning.ai
  const query = 'from:(' + config.senders.join(' OR ') + ') after:' + (Math.floor(after / 1000) - 1) + ' -in:spam -in:trash';
  const messages = [];
  const options = { q: query, maxResults: 100 };
  do {
    const page = Gmail.Users.Messages.list('me', options);
    for (const row of page.messages || []) {
      const message = newsletter_(row.id, config.senders, after, started);
      if (message) messages.push(message);
    }
    options.pageToken = page.nextPageToken;
  } while (options.pageToken);

  let added = 0;
  let skipped = 0;
  for (let i = 0; i < messages.length; i += BATCH) {
    const res = UrlFetchApp.fetch(ENDPOINT, {
      method: 'post',
      contentType: 'application/json',
      headers: { 'X-Ingest-Token': token },
      payload: JSON.stringify({ messages: messages.slice(i, i + BATCH) }),
      muteHttpExceptions: true,
    });
    if (res.getResponseCode() !== 200) {
      throw new Error('Ingest failed: HTTP ' + res.getResponseCode() + ' ' + res.getContentText().slice(0, 300));
    }
    const result = JSON.parse(res.getContentText());
    added += result.added;
    skipped += result.skipped || 0;
  }
  props.setProperty('LAST_SYNC', String(started));
  console.log('Query: ' + query);
  console.log('Sent ' + messages.length + ' emails, ' + added + ' new, ' + skipped + ' skipped (sender not on the list)');
}
