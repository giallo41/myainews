"""Run the packaged site under /staging/ with a throwaway password and data."""
import http.cookiejar
import json
import os
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path

with tempfile.TemporaryDirectory() as folder:
    stage = Path(folder) / "staging"
    verifier = subprocess.check_output(["php", "-r", 'echo password_hash("local-test",PASSWORD_BCRYPT);'], text=True)
    subprocess.run([sys.executable, "tools/staging/build.py", str(stage)], check=True,
                   env=dict(os.environ, STAGING_PASSWORD_HASH=verifier))
    server = subprocess.Popen(["php", "-S", "127.0.0.1:8093", "-t", folder])
    try:
        time.sleep(1)
        assert server.poll() is None
        jar = http.cookiejar.CookieJar()
        client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
        base = "http://127.0.0.1:8093/staging/"

        def api(endpoint, **body):
            req = urllib.request.Request(base+"api/"+endpoint+".php",
                json.dumps(body).encode() if body else None, {"Content-Type":"application/json"})
            with client.open(req, timeout=10) as response:
                return json.load(response)

        page = client.open(base).read().decode()
        assert "STAGING" in page and "/staging/site.webmanifest" in page
        try:
            api("agent", action="list")
            raise AssertionError("unprotected API")
        except urllib.error.HTTPError as e:
            assert e.code == 401
        assert api("login", password="local-test")["loggedIn"]
        assert [(c.name,c.path) for c in jar] == [("myainews_staging","/staging/")]
        assert not (Path(folder)/"data").exists()
        settings = api("knowledge",action="rag")["settings"]
        assert settings["news"] == 0
        search = dict(action="search",filter="news",query="온보딩",rag=True)
        assert api("knowledge",**search)["total"] == 1
        api("knowledge",action="rag",settings=dict(settings,news=30))
        assert api("knowledge",**search)["total"] == 0
        api("knowledge",action="rag",settings=settings)
        assert api("knowledge",**search)["total"] == 1
        selection = {}
        for key in ["notes","todos","personal","work"]:
            data = api("agent", action="source", source=key)
            assert data["rows"], key
            if key != "personal":
                selection[key] = dict(revision=data["revision"],indices=[0])
        assert api("knowledge",action="notes")["total"] == 2
        result = api("knowledge",action="search",query="고객",expand=True,provider="openai")
        assert result["expanded"] and result["total"] >= 1
        api("knowledge",action="save",kind="선호",title="보고서",text="결론을 먼저 작성")
        item = api("knowledge",action="search",auto=True,query="보고서")["rows"][0]
        chosen = [{k:item[k] for k in ("id","revision","offset")}]
        chat = api("agent",action="run",mode="ask",question="보고서",knowledge=chosen,
                   provider="gemini",model="gemini-2.5-flash")
        turn = chat["turns"][0]
        assert "결론을 먼저 작성" in turn["answer"] and turn["memories"]
        assert api("knowledge",action="widget")["pending"] == 1
        api("knowledge",action="accept",approved=True,thread=chat["id"],turn=turn["id"],index=0,
            kind="선호",title="보고서 제목",text="짧게 작성")
        assert api("knowledge",action="widget")["total"] == 2
        thread = api("agent", action="run", mode="brief", provider="openai", model="gpt-4o-mini",selection=selection)
        assert "모의 응답" in thread["turns"][0]["answer"]
        thread = api("agent", action="run", mode="suggest", provider="gemini", model="gemini-2.5-flash",
                     selection=selection,id=thread["id"])
        turn = thread["turns"][-1]
        count = len(api("todos")["items"])
        assert turn["todos"][0]["status"] == "suggested"
        api("agent",action="approve",approved=True,id=thread["id"],turn=turn["id"],index=0,title="테스트 등록")
        assert len(api("todos")["items"]) == count+1
        assert (stage/"data/stage-tasks.php").is_file()
        day = api("organizer")["today"]
        ids = []
        for key, note in [("a"*32,"기획 회의"),("b"*32,"세부 일정")]:
            api("work-notes",action="add",date=day,key=key,text=note)
            page_id = api("work-notes",action="send",date=day,key=key)["page"]
            assert api("work-notes",action="send",date=day,key=key)["page"] == page_id
            assert note in client.open(base+"api/sample.php?id="+page_id).read().decode()
            ids.append(page_id)
        items = api("work-notes",action="list",date=day)["items"]
        assert len(items) == 4 and len(set(ids)) == 2
        assert [row["page"] for row in items[:2]] == ids[::-1]
        api("work-notes",action="add",date=day,key="c"*32,format="markdown",text="## 회의록\n- [ ] 자료 <준비>")
        md_id = api("work-notes",action="send",date=day,key="c"*32)["page"]
        sample = client.open(base+"api/sample.php?id="+md_id).read().decode()
        assert "renderWorkMarkdown" in sample and "&lt;준비&gt;" in sample
        assert "gpt-4.1" in api("morning-model")["models"]
        assert api("morning-model",action="test",model="gpt-4.1")["model"] == "gpt-4.1"
        assert not api("morning-model")["selected"]
        api("morning-model",action="save",model="gpt-4.1")
        assert api("morning-model")["selected"] == "gpt-4.1"
        brief = api("morning",action="open")
        if brief["status"] == "early":
            brief = api("morning",action="refresh")
        assert brief["model"] == "gpt-4.1"
        assert brief["status"] == "ready" and len(brief["focus"]) == 3
        assert len(brief["overdue"]) == brief["counts"]["late"] == 4 and brief["counts"]["today"] >= 2
        due_dates = [item["due"] for item in brief["overdue"]]
        assert due_dates == sorted(due_dates) and all(d < day for d in due_dates)
        assert api("morning",action="open")["overdue"] == brief["overdue"]
        assert "아침 산책" not in str(brief) and "제품 검토 회의" in str(brief)
        assert api("morning",action="open")["thread"] == brief["thread"]
        turn = api("agent",action="read",id=brief["thread"])["turns"][0]
        assert turn["sources"] and turn["provider"] == "openai" and not turn["todos"]
        assert api("morning",action="configure",enabled=False)["status"] == "off"
        assert api("morning",action="open")["status"] == "off"
        assert not api("logout",action="logout")["loggedIn"]
        print("Staging package checks passed")
    finally:
        server.terminate()
        server.wait()
