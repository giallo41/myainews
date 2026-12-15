/**
 * Gmail → mydimage.com sync (Google Apps Script).
 *
 * Sends emails labelled AI_News to https://mydimage.com/api/ingest.php once an hour.
 * Runs inside your own Google account, so no Google Cloud project or OAuth app is needed.
 *
 * Setup (once):
 *  1. https://script.google.com → 새 프로젝트 → paste this file.
 *  2. 프로젝트 설정 → 스크립트 속성 → add INGEST_TOKEN = the same value as the INGEST_TOKEN GitHub Secret.
 *  3. Pick `setup` in the function list and run it. Approve the Gmail permission prompt.
 *     It installs the hourly trigger and runs the first sync (last 14 days).
 */

const ENDPOINT = 'https://mydimage.com/api/ingest.php';
const LABEL = 'AI_News';
const BODY_LIMIT = 30000; // characters per email sent to the server
const BATCH = 20;         // emails per request

function setup() {
  ScriptApp.getProjectTriggers()
    .filter((t) => t.getHandlerFunction() === 'syncAiNews')
    .forEach((t) => ScriptApp.deleteTrigger(t));
  ScriptApp.newTrigger('syncAiNews').timeBased().everyHours(1).create();
  syncAiNews(14);
}

function syncAiNews(days) {
  const token = PropertiesService.getScriptProperties().getProperty('INGEST_TOKEN');
  if (!token) throw new Error('Script property INGEST_TOKEN is not set');

  const query = 'label:' + LABEL + ' newer_than:' + (typeof days === 'number' ? days : 2) + 'd';
  const threads = GmailApp.search(query, 0, 200);
  const messages = [];
  threads.forEach((thread) => {
    thread.getMessages().forEach((m) => {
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
    added += JSON.parse(res.getContentText()).added;
  }
  console.log('Sent ' + messages.length + ' emails, ' + added + ' new');
}
