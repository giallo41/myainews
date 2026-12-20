/**
 * Gmail → mydimage.com sync (Google Apps Script).
 *
 * Once an hour, sends the newsletters from the news senders to https://mydimage.com/api/ingest.php.
 * The sender domains are edited on the app's settings page; this script asks the server for them.
 * Runs inside your own Google account, so no Google Cloud project or OAuth app is needed.
 *
 * Setup (once, in the Google account that receives the newsletters):
 *  1. https://script.google.com → 새 프로젝트 → paste this file.
 *  2. 프로젝트 설정 → 스크립트 속성 → add INGEST_TOKEN = the same value as the INGEST_TOKEN GitHub Secret.
 *  3. Pick `setup` in the function list and run it. Approve the Gmail permission prompt.
 *     It installs the hourly trigger and runs the first sync (last 7 days).
 */

const ENDPOINT = 'https://mydimage.com/api/ingest.php';
const BODY_LIMIT = 30000; // characters per email sent to the server
const BATCH = 20;         // emails per request

function setup() {
  ScriptApp.getProjectTriggers()
    .filter((t) => t.getHandlerFunction() === 'syncAiNews')
    .forEach((t) => ScriptApp.deleteTrigger(t));
  ScriptApp.newTrigger('syncAiNews').timeBased().everyHours(1).create();
  syncAiNews(7);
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

function syncAiNews(days) {
  const token = token_();
  const config = serverConfig_(token);
  if (!config.senders || !config.senders.length) throw new Error('No news senders configured on the server');

  const since = typeof days === 'number' ? days : 2;
  // from:(deeplearning.ai OR aiweekly.co ...) also matches subdomains such as mail.deeplearning.ai
  const query = 'from:(' + config.senders.join(' OR ') + ') newer_than:' + since + 'd -in:spam -in:trash';
  const threads = GmailApp.search(query, 0, 300);
  const cutoff = Date.now() - since * 86400 * 1000;
  const messages = [];
  threads.forEach((thread) => {
    thread.getMessages().forEach((m) => {
      if (m.getDate().getTime() < cutoff) return; // older messages in the same thread
      messages.push({
        id: m.getId(),
        subject: m.getSubject(),
        from: m.getFrom(),
        date: m.getDate().toISOString(),
        body: m.getPlainBody().slice(0, BODY_LIMIT),
        link: 'https://mail.google.com/mail/u/0/#all/' + m.getId(),
      });
    });
  });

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
  console.log('Query: ' + query);
  console.log('Sent ' + messages.length + ' emails, ' + added + ' new, ' + skipped + ' skipped (sender not on the list)');
}
