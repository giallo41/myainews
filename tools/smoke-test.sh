#!/usr/bin/env bash
# Runs the API on PHP's built-in server with a throwaway config and exercises each endpoint.
# Used by the PR Check workflow. Needs php and curl.
set -euo pipefail
cd "$(dirname "$0")/.."

PORT=8089
BASE="http://127.0.0.1:$PORT"
JAR=$(mktemp)
LOG=$(mktemp)
DAY=$(TZ=Asia/Seoul date +%F)                # the list only shows the last 7 days
NOW=$(date -u +%Y-%m-%dT%H:%M:%SZ)
OLD=$(date -u -v-10d +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || date -u -d '10 days ago' +%Y-%m-%dT%H:%M:%SZ)

if [ -f public/api/config.php ]; then
  echo "public/api/config.php already exists; refusing to overwrite it" >&2
  exit 1
fi
APP_PASSWORD=test-pass OPENAI_API_KEY=sk-invalid-test-key GEMINI_API_KEY=invalid-gemini-test-key INGEST_TOKEN=test-token php tools/write-config.php

php -S "127.0.0.1:$PORT" -t public > "$LOG" 2>&1 &
SERVER=$!
cleanup() {
  kill "$SERVER" 2>/dev/null || true
  rm -f public/api/config.php "$JAR"
  find public/data -mindepth 1 ! -name .htaccess ! -name index.html -exec rm -rf {} + 2>/dev/null || true
}
trap cleanup EXIT

for _ in $(seq 1 40); do
  curl -s "$BASE/api/health.php" > /dev/null && break
  sleep 0.25
done

failures=0
check() {
  local name=$1 expect=$2
  shift 2
  local out
  out=$(curl -s --max-time 120 "$@" || true)
  if printf '%s' "$out" | grep -qF -- "$expect"; then
    echo "PASS  $name"
  else
    echo "FAIL  $name: expected '$expect', got: ${out:0:400}"
    echo "::error::Smoke test failed: $name"
    failures=$((failures + 1))
  fi
}
JSON=(-H 'Content-Type: application/json')

check "health" '"dataWritable":true' "$BASE/api/health.php"
check "logged out" '"loggedIn":false' -c "$JAR" -b "$JAR" "$BASE/api/session.php"
check "news needs login" '로그인이 필요' -b "$JAR" "$BASE/api/news.php"
check "wrong password" '올바르지' -c "$JAR" -b "$JAR" "${JSON[@]}" -d '{"password":"nope"}' "$BASE/api/login.php"
check "login" '"loggedIn":true' -c "$JAR" -b "$JAR" "${JSON[@]}" -d '{"password":"test-pass"}' "$BASE/api/login.php"
check "logged in" '"loggedIn":true' -c "$JAR" -b "$JAR" "$BASE/api/session.php"
check "ingest bad token" 'Unauthorized' -H 'X-Ingest-Token: wrong' "${JSON[@]}" -d '{"messages":[]}' "$BASE/api/ingest.php"
check "ingest lists senders" '"senders":["deeplearning.ai","aiweekly.co","substack.com","aimakerspace.io","tldrnewsletter.com","machinelearningmastery.com"],"days":7' -H 'X-Ingest-Token: test-token' "$BASE/api/ingest.php"
check "senders need token" 'Unauthorized' "$BASE/api/ingest.php"
check "ingest email" '"added":1' -H 'X-Ingest-Token: test-token' "${JSON[@]}" \
  -d "{\"messages\":[{\"id\":\"abc123\",\"subject\":\"TLDR AI agents\",\"from\":\"TLDR AI <dan@tldrnewsletter.com>\",\"date\":\"$NOW\",\"body\":\"OpenAI released a new model. <https://t.example/x>\",\"link\":\"https://mail.google.com/mail/u/0/#all/abc123\"}]}" \
  "$BASE/api/ingest.php"
check "IMAP skips known IDs" '"known":["abc123"]' -H 'X-Ingest-Token: test-token' "$BASE/api/ingest.php?known=1"
check "ingest is idempotent" '"added":0' -H 'X-Ingest-Token: test-token' "${JSON[@]}" \
  -d "{\"messages\":[{\"id\":\"abc123\",\"subject\":\"TLDR AI agents\",\"from\":\"TLDR AI <dan@tldrnewsletter.com>\",\"date\":\"$NOW\",\"body\":\"x\"}]}" \
  "$BASE/api/ingest.php"
check "ingest skips other senders" '"added":0,"skipped":1' -H 'X-Ingest-Token: test-token' "${JSON[@]}" \
  -d "{\"messages\":[{\"id\":\"spam1\",\"subject\":\"Sale\",\"from\":\"Shop <deals@notdeeplearning.ai>\",\"date\":\"$NOW\",\"body\":\"x\"}]}" \
  "$BASE/api/ingest.php"
check "ingest accepts sender subdomains and skips expired mail" '"added":1,"skipped":1' -H 'X-Ingest-Token: test-token' "${JSON[@]}" \
  -d "{\"messages\":[{\"id\":\"dlai1\",\"subject\":\"The Batch: robot agents\",\"from\":\"The Batch <thebatch@mail.deeplearning.ai>\",\"date\":\"$NOW\",\"body\":\"Robot agents learn manipulation.\"},{\"id\":\"old1\",\"subject\":\"Old issue\",\"from\":\"x@substack.com\",\"date\":\"$OLD\",\"body\":\"old\"}]}" \
  "$BASE/api/ingest.php"
check "news lists email" '"sourceName":"TLDR AI"' -b "$JAR" "$BASE/api/news.php"
check "news labels news items" '"source":"email"' -b "$JAR" "$BASE/api/news.php"
news=$(curl -s -b "$JAR" "$BASE/api/news.php")
if printf '%s' "$news" | grep -qF '"Old issue"'; then
  echo "FAIL  news leaves out items older than 7 days"; failures=$((failures + 1))
else
  echo "PASS  news leaves out items older than 7 days"
fi
check "news: no interests yet" '"interests":{"keywords":[],"clickedItems":0,"clicks":0,"days":30}' -b "$JAR" "$BASE/api/news.php"
check "data file is not served" '404' -o /dev/null -w '%{http_code}' "$BASE/data/items/$DAY.php"
check "config prints nothing" 'size=0' -o /dev/null -w 'size=%{size_download}' "$BASE/api/config.php"
VIEWS="{\"items\":[{\"id\":\"gmail:abc123\",\"date\":\"$DAY\"},{\"id\":\"gmail:unknown\",\"date\":\"$DAY\"}]}"
check "views require login" '로그인이 필요' "${JSON[@]}" -d "$VIEWS" "$BASE/api/views.php"
check "records only known views" '"added":1' -b "$JAR" "${JSON[@]}" -d "$VIEWS" "$BASE/api/views.php"
check "same view counted once" '"added":0' -b "$JAR" "${JSON[@]}" -d "$VIEWS" "$BASE/api/views.php"
check "email detail without links" '"preview":"OpenAI released a new model."' -b "$JAR" "$BASE/api/item.php?id=gmail:abc123&date=$DAY"
check "email detail has no summary yet" '"summary":null' -b "$JAR" "$BASE/api/item.php?id=gmail:abc123&date=$DAY"
check "opening an item is a click" '"clickedItems":1,"clicks":1' -b "$JAR" "$BASE/api/interests.php"
check "click keywords come from the title" '"term":"agent"' -b "$JAR" "$BASE/api/interests.php"
check "opened item is read" '"read":true' -b "$JAR" "$BASE/api/news.php"
check "similar item is recommended" '"matched":["agent"]' -b "$JAR" "$BASE/api/news.php"
curl -s -o /dev/null -b "$JAR" "$BASE/api/item.php?id=gmail:dlai1&date=$DAY&track=0"
check "track=0 isn't a click" '"clicks":1' -b "$JAR" "$BASE/api/interests.php"
check "interests reset" '"clicks":0' -b "$JAR" "${JSON[@]}" -d '{"reset":true}' "$BASE/api/interests.php"
check "reset clears views" '"hasViews":false' -b "$JAR" "$BASE/api/interests.php"
check "interests need login" '로그인이 필요' "$BASE/api/interests.php"
check "settings default provider" '"provider":"openai"' -b "$JAR" "$BASE/api/settings.php"
check "settings default models" '"models":{"openai":"gpt-4o-mini","gemini":"gemini-2.5-flash"}' -b "$JAR" "$BASE/api/settings.php"
check "settings shows keys" '"gemini":{"label":"Gemini","vendor":"Google","configured":true}' -b "$JAR" "$BASE/api/settings.php"
check "settings output format" '출력 형식' -b "$JAR" "$BASE/api/settings.php"
check "settings rejects bad model" '모델 이름에는' -b "$JAR" "${JSON[@]}" -d '{"provider":"openai","models":{"openai":"gpt 4; rm -rf"},"prompts":{}}' "$BASE/api/settings.php"
check "settings rejects bad provider" 'ChatGPT 또는 Gemini' -b "$JAR" "${JSON[@]}" -d '{"provider":"claude","models":{},"prompts":{}}' "$BASE/api/settings.php"
check "settings default senders" '"senders":["deeplearning.ai",' -b "$JAR" "$BASE/api/settings.php"
check "settings rejects bad sender" '발신 도메인 형식' -b "$JAR" "${JSON[@]}" -d '{"provider":"openai","models":{},"prompts":{},"senders":["not a domain"]}' "$BASE/api/settings.php"
check "settings rejects empty senders" '하나 이상' -b "$JAR" "${JSON[@]}" -d '{"provider":"openai","models":{},"prompts":{},"senders":[]}' "$BASE/api/settings.php"
check "settings save senders" '"senders":["tldrnewsletter.com","example.org"]' -b "$JAR" "${JSON[@]}" -d '{"provider":"openai","models":{},"prompts":{},"senders":["TLDRnewsletter.com","news@example.org"]}' "$BASE/api/settings.php"
news=$(curl -s -b "$JAR" "$BASE/api/news.php")
if printf '%s' "$news" | grep -qF '"The Batch: robot agents"'; then
  echo "FAIL  news hides senders removed from the list"; failures=$((failures + 1))
else
  echo "PASS  news hides senders removed from the list"
fi
check "removed sender detail hidden" '찾을 수 없습니다' -b "$JAR" "$BASE/api/item.php?id=gmail:dlai1&date=$DAY"
check "settings save" '"models":{"openai":"gpt-test-model","gemini":"gemini-test-model"}' -b "$JAR" "${JSON[@]}" -d '{"provider":"openai","models":{"openai":"gpt-test-model","gemini":"gemini-test-model"},"prompts":{"paper":"테스트 프롬프트","newsletter":""}}' "$BASE/api/settings.php"
check "settings keep prompt" '"paper":"테스트 프롬프트"' -b "$JAR" "$BASE/api/settings.php"
check "settings keep senders when left out" '"senders":["tldrnewsletter.com","example.org"]' -b "$JAR" "$BASE/api/settings.php"
check "settings empty prompt = default" '뉴스레터 이메일을 읽고' -b "$JAR" "$BASE/api/settings.php"
check "settings need login" '로그인이 필요' "$BASE/api/settings.php"
check "models reaches OpenAI" 'OpenAI 모델 목록 오류' -b "$JAR" "$BASE/api/models.php?provider=openai"
check "models reaches Gemini" 'Gemini 모델 목록 오류' -b "$JAR" "$BASE/api/models.php?provider=gemini"
check "models rejects provider" 'Unknown provider' -b "$JAR" "$BASE/api/models.php?provider=nope"
check "summarize uses ChatGPT model" 'OpenAI API 오류 (gpt-test-model)' -b "$JAR" "${JSON[@]}" -d "{\"id\":\"gmail:abc123\",\"date\":\"$DAY\"}" "$BASE/api/summarize.php"
check "switch default to Gemini" '"provider":"gemini"' -b "$JAR" "${JSON[@]}" -d '{"provider":"gemini","models":{"openai":"gpt-test-model","gemini":"gemini-test-model"},"prompts":{}}' "$BASE/api/settings.php"
check "summarize uses Gemini model" 'Gemini API 오류 (gemini-test-model)' -b "$JAR" "${JSON[@]}" -d "{\"id\":\"gmail:abc123\",\"date\":\"$DAY\"}" "$BASE/api/summarize.php"
check "unknown item" '찾을 수 없습니다' -b "$JAR" "${JSON[@]}" -d "{\"id\":\"gmail:nope\",\"date\":\"$DAY\"}" "$BASE/api/summarize.php"
# HTTPS enforcement: local requests are exempt; any other host is redirected or refused.
check "http GET redirects to https" '301 https://news.example/api/health.php' -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: news.example' "$BASE/api/health.php"
check "http POST is refused" 'HTTPS로 접속해 주세요' -H 'Host: news.example' "${JSON[@]}" -d '{"password":"test-pass"}' "$BASE/api/login.php"
check "https gets HSTS" 'max-age=31536000' -sI -H 'Host: news.example' -H 'X-Forwarded-Proto: https' "$BASE/api/health.php"
check "logout" '"loggedIn":false' -c "$JAR" -b "$JAR" -X POST "$BASE/api/logout.php"

# arXiv is an outside service: report, don't fail the PR on it.
curl -s -c "$JAR" -b "$JAR" "${JSON[@]}" -d '{"password":"test-pass"}' "$BASE/api/login.php" > /dev/null
paper=$(curl -s --max-time 180 -b "$JAR" "$BASE/api/news.php" | php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach ($d["items"] ?? [] as $i) { if ($i["source"] === "arxiv") { echo $i["id"], " ", $i["date"]; break; } }')
if [ -n "$paper" ]; then
  detail=$(curl -s --max-time 60 -b "$JAR" "$BASE/api/item.php?id=${paper%% *}&date=${paper##* }")
  echo "arXiv detail (${paper%% *}): $(printf '%s' "$detail" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo json_encode(["abstract" => isset($d["abstract"]) ? mb_substr($d["abstract"], 0, 60) : null, "found" => $d["details"]["found"] ?? null, "authors" => count($d["details"]["authors"] ?? []), "emails" => $d["details"]["emails"] ?? [], "reason" => $d["details"]["reason"] ?? null], JSON_UNESCAPED_UNICODE);')"
  printf '%s' "$detail" | grep -q '"abstract":' || echo "::warning::arXiv item detail did not return an abstract"
  if printf '%s' "$detail" | php -r '$d = json_decode(stream_get_contents(STDIN), true); unset($d["abstract"]); exit(preg_match("/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\\.[A-Za-z]{2,}/", json_encode($d["details"] ?? [])) ? 0 : 1);'; then
    echo "FAIL  arXiv detail shows email addresses"; echo "::error::arXiv detail still contains email addresses"; failures=$((failures + 1))
  else
    echo "PASS  arXiv detail has no email addresses"
  fi
else
  echo "::warning::No arXiv items to test the detail endpoint with"
fi

status=$(curl -s -c "$JAR" -b "$JAR" "${JSON[@]}" -d '{"password":"test-pass"}' "$BASE/api/login.php" > /dev/null; curl -s -b "$JAR" "$BASE/api/news.php")
echo "arXiv status: $(printf '%s' "$status" | grep -o '"status":{[^}]*}' || echo "$status" | head -c 300)"
printf '%s' "$status" | grep -q '"arxivFetchedAt":[0-9]' || echo "::warning::arXiv fetch did not succeed in the smoke test (see status above)"

if grep -qiE 'fatal|warning|notice|deprecated' "$LOG"; then
  echo "PHP server log:"; cat "$LOG"
  echo "::error::PHP reported errors or warnings (see log above)"
  failures=$((failures + 1))
fi

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed"; exit 1; }
echo "All smoke checks passed"
