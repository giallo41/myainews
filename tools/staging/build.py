"""Package only the checked-in site and installed dependencies into a fresh tree."""
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path

root = Path(sys.argv[1]).resolve()
root.mkdir()
rev = subprocess.check_output(["git", "rev-parse", "--short=10", "HEAD"], text=True).strip()
password_hash = os.environ["STAGING_PASSWORD_HASH"]
if not re.fullmatch(r"\$2y\$\d\d\$[./a-zA-Z0-9]{53}", password_hash):
    sys.exit("Expected a staging bcrypt verifier")

for name in subprocess.check_output(["git", "ls-files", "public/"], text=True).splitlines():
    path = Path(name).relative_to("public")
    if path.parts[0] == "data" and str(path) not in ("data/.htaccess", "data/index.html"):
        sys.exit("Refusing to include runtime data")
    if path == Path("api/config.php") or Path(name).is_symlink():
        sys.exit("Unexpected server file")
    (root / path.parent).mkdir(parents=True, exist_ok=True)
    shutil.copyfile(name, root / path)

shutil.copytree("public/api/vendor", root / "api/vendor")
(root / "api/vendor/.htaccess").write_text("Require all denied\n")
(root / "api/config.php").write_text(
    "<?php return ['app_password_hash'=>'" + password_hash + "',"
    "'openai_api_key'=>'offline','gemini_api_key'=>'offline',"
    "'openai_model'=>'gpt-4o-mini','gemini_model'=>'gemini-2.5-flash'];\n")
(root / "staging-owner.txt").write_text("mydimage-staging-v1\n")


def replace(path, old, new):
    file = root / path
    text = file.read_text()
    if text.count(old) != 1:
        sys.exit(f"Check staging adapter for {path}: {old}")
    file.write_text(text.replace(old, new))


# Only the package is modified. A changed transport must be reviewed before publishing.
shutil.copyfile("tools/fixtures/notion.php", root / "api/lib/staging-notion.php")
shutil.copyfile("tools/staging/transport.php", root / "api/lib/http.php")
for path, start, end, adapter in [
    ("dashboard.php", "function dashboard_fetch(", "function dashboard_quote(", "dashboard_fetch"),
    ("source.php", "function source_download(", "function source_text(", "source_download"),
]:
    file = root / "api/lib" / path
    text = file.read_text()
    replace(file, text[text.index(start):text.index(end)], f"// {adapter} provided by staging transport.\n")
for file in (root / "api").rglob("*.php"):
    if "vendor" not in file.parts and "curl_exec(" in file.read_text():
        sys.exit(f"Unexpected network transport: {file.name}")

boot = "api/_bootstrap.php"
replace(boot, "session_name('myainews');", "session_name('myainews_staging');")
replace(boot, "'path' => '/',", "'path' => '/staging/',")
replace(boot, "session_write_close();", "session_write_close();\n    staging_init();\n   ")
replace(boot, "enforce_https();", """enforce_https();
if (PHP_SAPI !== 'cli' && !str_starts_with($_SERVER['SCRIPT_NAME'], '/staging/api/')) {
    fail('Wrong staging path', 404);
}
header('X-Robots-Tag: noindex, nofollow');""")
# Populate the demo search once, including when an earlier preview has saved data.
replace("api/knowledge.php", "require __DIR__.'/lib/knowledge_search.php';", """require __DIR__.'/lib/knowledge_search.php';
if (!store_exists('stage-rag-ready')) {
    store_update('stage-rag-ready',function($ready) {
        if ($ready) return $ready;
        kb_tasks(todo_call('offline','GET'));
        rag_sync_work();
        $next = '';
        do { $next = kb_sync_notes($next)['next']; } while ($next);
        return true;
    });
}""")
replace("api/lib/rag.php", "'url'=>$item['url']", "'url'=>'#knowledge/'.$key")
replace("api/lib/agent_sources.php", "'url'=>'https://ast-plan.teia.kr/'", "'url'=>'#knowledge/'.($event['key'] ?? '')")
replace("assets/notes.js", 'return "https://www.notion.so/" + page.replaceAll("-", "");',
        'return "api/sample.php?id=" + encodeURIComponent(page);')
replace("assets/chat.js", '"dashboard.chat.model."', '"stage.dashboard.chat.model."')
replace("assets/agent.js", 'localStorage.setItem(key, value)', 'localStorage.setItem("stage." + key, value)')
replace("assets/agent.js", 'localStorage.getItem(key)', 'localStorage.getItem("stage." + key)')
replace("assets/agent.js", 'a.href = row.url;', '''a.href = row.url.startsWith("https://www.notion.so/")
      ? "api/sample.php?id=" + encodeURIComponent(row.url.split("/").pop())
      : row.url.startsWith("#") ? row.url : row.url.includes("#/todo") ? "#todo" : "#home";''')
replace("assets/knowledge.js", 'a.href = url;', '''a.href = url.startsWith("https://www.notion.so/")
      ? "api/sample.php?id=" + encodeURIComponent(url.split("/").pop())
      : url.includes("#/todo") ? "#todo" : url;''')
replace("assets/knowledge.js", 'el("explain").textContent =', 'el("explain").textContent = "스테이징에서는 예시 연관어로 검색합니다."; const productionNotice =')
replace("index.html", "예시 할 일 한 건으로 응답 형식을 확인합니다. 실제 업무 자료는 전송하지 않으며 API 비용이 발생할 수 있습니다.",
        "스테이징은 예시 모델과 모의 응답을 사용합니다. 실제 API 연결이나 모델 권한은 검사하지 않습니다.")
replace("assets/morning.js", "응답 확인 완료.", "모의 응답 확인 완료.")
replace("assets/morning.js", "API 비용이 발생할 수 있습니다.", "스테이징에서는 예시 데이터만 사용합니다.")
replace("index.html", "OpenAI에 전송합니다. API 비용이 발생하며 결과는 AI Agent 대화에 저장됩니다.",
        "사용해 모의 응답을 만듭니다. 결과는 스테이징 AI Agent 대화에만 저장됩니다.")
replace("index.html", "<title>", "<title>[STAGING] ")
replace("index.html", '<body>', f'''<body>
    <div class="stage-notice"><strong>STAGING</strong> 테스트 전용 · 예시 데이터와 모의 AI 응답 <small>{rev}</small></div>''')
replace("index.html", '개인 대시보드 로그인', '스테이징 로그인')
replace("index.html", '선택 자료와 요청을 선택한 AI에 전송합니다. API 사용료가 발생하며 문답은 사이트에 저장됩니다.',
        '모의 응답을 생성합니다. 대화와 승인한 할 일은 스테이징에만 저장됩니다.')
replace("index.html", 'autocomplete="current-password">', 'autocomplete="off">')
with (root / "assets/style.css").open("a") as css:
    css.write("""
.stage-notice { background:#fee9b7;color:#523708;text-align:center;padding:7px 12px;font-size:13px; }
.stage-notice strong { margin-right:6px;letter-spacing:.08em }
.stage-notice small { margin-left:6px;font-family:monospace }
""")
for file in ["index.html", "reset.php", "site.webmanifest"]:
    path = root / file
    text = path.read_text().replace('href="/', 'href="/staging/').replace('"src": "/', '"src": "/staging/')
    text = text.replace('"start_url": "/"', '"start_url": "/staging/", "scope": "/staging/"')
    text = text.replace("N's Agent\"", "N's Agent STG\"") if file.endswith("manifest") else text
    path.write_text(re.sub(r'\?v=\d+', '?v=' + rev, text))
shutil.copyfile("tools/staging/sample.php", root / "api/sample.php")
