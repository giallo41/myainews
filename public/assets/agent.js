"use strict";

const personalAgent = (() => {
  const el = (id) => $("agent-" + id);
  const sources = {
    notes: "Notion 업무노트 · 30일",
    todos: "AST Plan 할 일",
    work: "업무 일정",
    personal: "개인 일정",
  };
  const modes = {
    brief: [
      "브리핑 생성",
      "오늘의 일정과 마감, 집중할 업무, 내일 준비를 정리합니다.",
    ],
    suggest: [
      "추천 받기",
      "자료에서 누락된 후속 업무를 찾습니다. 승인한 항목만 AST Plan에 등록합니다.",
    ],
    weekly: [
      "초안 작성",
      "이번 주 월요일부터 오늘까지의 성과와 이슈, 다음 주 계획을 정리합니다.",
    ],
    ask: ["전송 ↑", "선택한 자료와 업무 프로필을 바탕으로 답변합니다."],
  };
  const profileFields = ["role", "projects", "rules"];
  const groups = {};
  let ready = false,
    busy = false,
    mode = "brief",
    thread = null;
  let session = 0,
    searchVersion = 0,
    modelVersion = 0,
    timer;
  const message = (text) => (el("message").textContent = text);
  async function request(action, body = {}) {
    const version = session;
    const data = await api("agent.php", { action, ...body });
    if (version !== session || !state.logged)
      throw new Error("로그인 상태를 확인하세요.");
    return data;
  }
  let picks = [],
    pinned = null,
    lookup = 0,
    finding = false,
    delay;
  const rejected = new Set();
  const rag = el("rag");
  let syncing = false, syncVersion = 0, syncStatus = "";
  function configureRag(enabled) {
    if (!ready || busy) return;
    rag.checked = enabled;
    if (enabled) el("previous").checked = false;
    pinned = null;
    rejected.clear();
    refresh();
  }
  rag.onchange = () => configureRag(rag.checked);
  function drawPicks(rows) {
    const box = $("kb-matches");
    box.replaceChildren();
    picks = rows.map((row) => {
      const label = node("label");
      const input = node("input");
      input.type = "checkbox";
      input.checked = !rejected.has(row.id);
      input.onchange = () => {
        if (input.checked) rejected.delete(row.id);
        else rejected.add(row.id);
        update();
      };
      const detail = node("details");
      detail.append(node("summary", row.title), node("p", row.text));
      label.append(
        input,
        node(
          "span",
          {
            memory: "AI Memory",
            news: "뉴스 요약",
            work: "업무 일정",
            notes: "Notion",
            todos: "AST Plan",
            chat: "AI 대화",
          }[row.source],
        ),
      );
      box.append(label, detail);
      return { row, input };
    });
    if (!rows.length && (rag.checked || $("kb-auto-check").checked))
      box.textContent = "관련 지식이 없습니다.";
    update();
  }
  function recall() {
    clearTimeout(delay);
    const version = ++lookup;
    finding = false;
    if (!ready || !state.logged || syncing) return;
    if (pinned) {
      drawPicks([pinned]);
      return;
    }
    if (!rag.checked && !$("kb-auto-check").checked) {
      drawPicks([]);
      return;
    }
    finding = true;
    picks = [];
    $("kb-matches").textContent = "관련 지식 찾는 중…";
    update();
    delay = setTimeout(async () => {
      try {
        const omit = rag.checked ? [] : Object.values(groups).flatMap((g) =>
          (g.data?.rows || []).map((r) => r.key).filter(Boolean),
        );
        const data = await knowledge.request("search", {
          auto: true,
          rag: rag.checked,
          mode,
          query: Array.from(el("question").value.trim()).slice(0, 300).join(""),
          thread: thread?.id || "",
          omit,
        });
        if (version === lookup) {
          if (rag.checked) {
            el("rag-hint").textContent = "검색 " + data.total + "건 · 추천 " + data.rows.length + "건" +
              syncStatus + (data.notesPending ? " · 업무노트 동기화 필요" : "");
          }
          drawPicks(data.rows);
        }
      } catch (e) {
        if (version === lookup) $("kb-matches").textContent = e.message;
      } finally {
        if (version === lookup) {
          finding = false;
          update();
        }
      }
    }, 320);
  }
  $("kb-auto-check").onchange = () => {
    pinned = null;
    recall();
  };
  el("question").oninput = recall;
  function attach(row) {
    if (busy) throw new Error("진행 중인 작업을 마친 뒤 다시 시도하세요.");
    if (!ready) open();
    syncVersion++;
    syncing = false;
    rag.checked = false;
    rag.disabled = false;
    el("sources").hidden = $("kb-auto-label").hidden = $("kb-auto-help").hidden = false;
    el("rag-hint").textContent = "";
    for (const g of Object.values(groups)) if (!g.data) g.count.textContent = "선택 시 조회";
    pinned = row;
    rejected.clear();
    $("kb-auto-check").checked = false;
    display(null);
    for (const g of Object.values(groups)) {
      g.toggle.checked = g.toggle.indeterminate = false;
      for (const c of g.checks) c.checked = false;
    }
    setMode("ask");
    el("question").value = "";
    recall();
    setTimeout(() => el("question").focus(), 100);
  }
  function reset() {
    lookup++;
    syncVersion++;
    syncing = false;
    rag.checked = false;
    clearTimeout(delay);
    picks = [];
    pinned = null;
    finding = false;
    rejected.clear();
    $("kb-auto-check").checked = true;
    ready = busy = false;
    session++;
    modelVersion++;
    searchVersion++;
    clearTimeout(timer);
    thread = null;
    for (const key of Object.keys(groups)) delete groups[key];
    el("previous-label").hidden = el("delete").hidden = true;
    el("previous").checked = false;
    el("profile-status").textContent = "";
    el("profile").close();
    for (const field of profileFields) el(field).defaultValue = "";
    el("profile-form").reset();
    for (const id of ["results", "sources", "history"])
      el(id).replaceChildren();
    el("search").value = el("question").value = "";
    lock(false);
    message("");
  }
  function lock(value) {
    busy = value;
    $("kb-auto").inert = value;
    rag.disabled = value || syncing;
    for (const id of [
      "form",
      "results",
      "history",
      "settings",
      "new",
      "delete",
      "refresh",
      "sources",
      "use-profile",
    ])
      el(id).inert = value;
    update();
  }
  function selected() {
    const selection = {};
    if (rag.checked) return selection;
    for (const [key, group] of Object.entries(groups)) {
      if (!group.toggle.checked || !group.data) continue;
      const indices = group.checks.flatMap((check, i) =>
        check.checked ? [i] : [],
      );
      if (indices.length)
        selection[key] = { revision: group.data.revision, indices };
    }
    return selection;
  }
  function update() {
    const count =
      picks.filter((p) => p.input.checked).length +
      Object.values(selected()).reduce((sum, g) => sum + g.indices.length, 0);
    const loading = syncing || (!rag.checked && Object.values(groups).some((g) => g.loading));
    el("refresh").disabled = loading;
    el("count").textContent = loading
      ? "자료 확인 중…"
      : "선택한 자료 " + count + "건";
    el("send").disabled =
      busy ||
      finding ||
      loading ||
      !el("model").value ||
      (mode !== "ask" && !count);
  }
  function link(row) {
    const a = node("a", row.title + " ↗");
    a.href = row.url;
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    return a;
  }
  function makeGroup(key) {
    const detail = node("details");
    const summary = node("summary");
    const toggle = node("input");
    toggle.type = "checkbox";
    toggle.checked = key !== "personal";
    toggle.setAttribute("aria-label", sources[key] + " 포함");
    const count = node("small", "조회 중");
    const list = node("div", null, "agent-records");
    summary.append(toggle, node("span", sources[key]), count);
    detail.append(summary, list);
    el("sources").append(detail);
    const group = { toggle, count, list, checks: [] };
    groups[key] = group;
    toggle.onchange = () => {
      for (const check of group.checks) check.checked = toggle.checked;
      if (toggle.checked && !group.data && !group.loading) loadGroup(key);
      update();
    };
  }
  async function loadGroup(key) {
    const g = groups[key];
    const keep = g.toggle.indeterminate
      ? new Set(
          g.data.rows
            .filter((_, i) => g.checks[i].checked)
            .map((row) => JSON.stringify(row)),
        )
      : null;
    g.toggle.disabled = true;
    g.loading = true;
    g.count.textContent = "조회 중";
    g.list.replaceChildren();
    g.data = null;
    update();
    try {
      let next = "",
        data;
      do {
        data = await request("source", { source: key, next });
        next = data.revision;
        g.count.textContent = data.rows.length + "건";
      } while (data.remaining);
      g.data = data;
      if (data.skipped) {
        g.list.append(
          node("p", data.skipped + "개 페이지를 읽지 못했습니다.", "error"),
        );
        g.count.textContent += " · 일부 누락";
      }
      if (!data.rows.length)
        g.list.append(node("p", "표시할 자료가 없습니다.", "muted"));
      g.checks = data.rows.map((row) => {
        const check = node("input");
        check.type = "checkbox";
        check.checked = keep ? keep.has(JSON.stringify(row)) : g.toggle.checked;
        check.setAttribute("aria-label", row.title + " 포함");
        check.onchange = () => {
          syncGroup(g);
          update();
        };
        const box = node("div");
        box.append(check, link(row), node("p", row.text));
        g.list.append(box);
        return check;
      });
      syncGroup(g);
    } catch (e) {
      g.count.textContent = "조회 실패";
      g.toggle.indeterminate = false;
      g.toggle.checked = false;
      g.list.replaceChildren(node("p", e.message, "error"));
    } finally {
      g.loading = false;
      g.toggle.disabled = false;
      if (groups[key] === g) recall();
      update();
    }
  }
  function syncGroup(g) {
    const n = g.checks.filter((c) => c.checked).length;
    if (g.checks.length) g.toggle.checked = n > 0;
    g.toggle.indeterminate = n > 0 && n < g.checks.length;
  }
  async function refresh() {
    const current = ++syncVersion;
    el("sources").hidden = $("kb-auto-label").hidden = $("kb-auto-help").hidden = rag.checked;
    el("rag-hint").textContent = "";
    if (!rag.checked) {
      syncing = rag.disabled = false;
      for (const key of Object.keys(sources)) loadGroup(key);
      return;
    }
    lookup++;
    clearTimeout(delay);
    picks = [];
    syncing = rag.disabled = true;
    $("kb-matches").textContent = "할 일과 업무 일정 확인 중…";
    update();
    const results = await Promise.allSettled(["todos", "work"].map((id) => knowledge.request(id)));
    if (current !== syncVersion) return;
    const failed = results.flatMap((r, i) => r.status === "rejected" ? [["할 일","업무 일정"][i]] : []);
    syncStatus = failed.length ? " · " + failed.join(", ") + " 갱신 실패, 이전 자료 사용 가능" : "";
    syncing = rag.disabled = false;
    recall();
    update();
  }
  el("refresh").onclick = refresh;
  el("use-profile").onchange = update;
  function setMode(value) {
    mode = value;
    for (const b of el("form").querySelectorAll("[data-mode]"))
      b.setAttribute("aria-pressed", String(b.dataset.mode === mode));
    el("send").textContent = modes[mode][0];
    el("hint").textContent = modes[mode][1];
    el("question").placeholder =
      mode === "ask"
        ? "예) 지난 회의에서 결정한 사항과 남은 업무를 정리해 줘."
        : "추가 요청을 입력하세요 (선택)";
    el("question").required = mode === "ask";
    if (rag.checked) recall();
    update();
  }
  for (const b of el("form").querySelectorAll("[data-mode]"))
    b.onclick = () => setMode(b.dataset.mode);
  const provider = el("provider"),
    model = el("model");
  const modelKey = () => "agent-model-" + provider.value;
  function remember(key, value) {
    try {
      localStorage.setItem(key, value);
    } catch {}
  }
  function preference(key) {
    try {
      return localStorage.getItem(key);
    } catch {
      return null;
    }
  }
  async function models(force = false) {
    const seq = ++modelVersion;
    model.replaceChildren(new Option("조회 중…", ""));
    update();
    try {
      const result = await api(
        "chat.php?provider=" + provider.value + (force ? "&refresh=1" : ""),
      );
      if (seq !== modelVersion) return;
      model.replaceChildren(
        new Option("모델 선택", ""),
        ...result.models.map((m) => new Option(m, m)),
      );
      model.value =
        [preference(modelKey()), result.preferred].find((m) =>
          result.models.includes(m),
        ) || "";
    } catch (e) {
      if (seq !== modelVersion) return;
      model.replaceChildren(new Option("조회 실패", ""));
      message(e.message);
    }
    update();
  }
  provider.onchange = () => {
    remember("agent-provider", provider.value);
    message("");
    models();
  };
  model.onchange = () => {
    remember(modelKey(), model.value);
    update();
  };
  el("reload").onclick = () => models(true);
  async function read(id, turn) {
    if (busy) return;
    lock(true);
    try {
      const data = await request("read", { id });
      pinned = null;
      display(data);
      setMode("ask");
      message("");
      (document.getElementById("turn-" + turn) || el("results")).scrollIntoView(
        { block: "start" },
      );
    } catch (e) {
      message(e.message);
    } finally {
      lock(false);
    }
  }
  function renderHistory(rows) {
    const box = el("history");
    box.replaceChildren();
    if (!rows.length) box.append(node("p", "표시할 대화가 없습니다.", "muted"));
    for (const row of rows) {
      const b = button("", "", () => read(row.id));
      b.dataset.id = row.id;
      b.setAttribute("aria-pressed", String(thread?.id === row.id));
      b.append(
        node("b", row.title),
        node("small", row.date + " · " + row.count + "회"),
      );
      box.append(b);
    }
  }
  async function history(initial = false) {
    const seq = ++searchVersion;
    try {
      const data = await request("list", { search: el("search").value });
      if (initial) {
        el("date").textContent = data.today + " · 한국 시간";
        for (const field of profileFields)
          el(field).defaultValue = data.profile[field] || "";
        el("settings").disabled = false;
      }
      if (seq === searchVersion) renderHistory(data.history);
    } catch (e) {
      message(e.message);
    }
  }
  el("search").oninput = () => {
    clearTimeout(timer);
    timer = setTimeout(() => history(), 220);
  };
  el("settings").onclick = () => {
    el("profile-form").reset();
    el("profile-status").textContent = "";
    el("profile").showModal();
  };
  el("close").onclick = () => el("profile").close();
  el("profile-form").onsubmit = async (e) => {
    e.preventDefault();
    const submit = e.submitter;
    submit.disabled = true;
    try {
      const data = await request(
        "profile",
        Object.fromEntries(profileFields.map((f) => [f, el(f).value])),
      );
      for (const field of profileFields)
        el(field).defaultValue = data.profile[field] || "";
      el("profile").close();
      message("업무 프로필을 저장했습니다.");
    } catch (err) {
      el("profile-status").textContent = err.message;
    } finally {
      submit.disabled = false;
    }
  };
  function taskCard(turn, task, index) {
    const card = node("div", null, "agent-task");
    const reason = node("p", task.reason + " [" + task.source + "]", "muted");
    if (task.status !== "suggested") {
      const a = node(
        "a",
        task.status === "registered"
          ? "AST Plan 등록 완료 →"
          : "등록 여부 확인 필요 →",
      );
      a.href = "#todo";
      card.append(node("b", task.title), reason, a);
      return card;
    }
    const title = node("input");
    title.value = task.title;
    title.maxLength = 200;
    title.setAttribute("aria-label", "추천 할 일 제목");
    const date = node("input");
    date.type = "date";
    date.value = task.due_date || "";
    date.setAttribute("aria-label", "추천 마감일");
    const priority = node("select");
    for (const [i, name] of priorities.entries())
      if (i) priority.add(new Option(name, String(i)));
    priority.value = String(task.priority);
    priority.setAttribute("aria-label", "추천 중요도");
    const row = node("div", null, "row");
    const problem = node("p", null, "error");
    const approve = button("승인 후 등록", "primary", async () => {
      if (
        busy ||
        !confirm(
          "AST Plan에 다음 할 일을 등록할까요?\n" +
            title.value +
            "\n" +
            (date.value || "마감 없음") +
            " · " +
            priorities[priority.value] +
            "\n추천 이유를 메모로 저장합니다." +
            (turn.sources[task.source]?.source === "notes"
              ? "\nNotion 업무노트 링크도 함께 등록합니다."
              : ""),
        )
      )
        return;
      lock(true);
      try {
        const result = await request("approve", {
          id: thread.id,
          turn: turn.id,
          index,
          approved: true,
          title: title.value,
          due_date: date.value || null,
          priority: Number(priority.value),
        });
        const updated = result.turns.find((t) => t.id === turn.id).todos[index];
        turn.todos[index] = updated;
        card.replaceWith(taskCard(turn, updated, index));
        loadTodos(true);
        if (updated.status === "registered" && !groups.todos.loading) {
          if (rag.checked) refresh();
          else loadGroup("todos");
        }
      } catch (e) {
        problem.textContent = e.message;
      } finally {
        lock(false);
      }
    });
    row.append(date, priority, approve);
    card.append(title, reason, row, problem);
    return card;
  }
  function display(data) {
    if (thread?.id !== data?.id) el("previous").checked = !!data && !rag.checked;
    thread = data;
    recall();
    el("previous-label").hidden = el("delete").hidden = !data;
    el("results").replaceChildren();
    for (const b of el("history").querySelectorAll("button"))
      b.setAttribute("aria-pressed", String(b.dataset.id === data?.id));
    for (const turn of [...(data?.turns || [])].reverse()) {
      const box = node("article", null, "card panel agent-turn");
      box.id = "turn-" + turn.id;
      const head = node("div", null, "row");
      const copy = button("본문 복사", "chat-action", async () => {
        try {
          await navigator.clipboard.writeText(turn.answer);
          copy.textContent = "복사 완료";
        } catch {
          copy.textContent = "본문을 선택해 복사하세요";
        }
      });
      head.append(node("small", turn.date + " · " + turn.model), copy);
      box.append(
        head,
        node("h3", turn.question),
        node("p", turn.answer, "agent-answer"),
      );
      const entries = Object.entries(turn.sources);
      const refs = node("div", null, "agent-refs");
      refs.append(
        node(
          "b",
          entries.length
            ? turn.cited
              ? "참조 자료"
              : "입력 자료 · 인용 미표시"
            : "외부 참조 자료 없음",
        ),
      );
      for (const [id, ref] of entries) {
        const a = link(ref);
        const name = { notes: "Notion", todos: "AST Plan", news: "뉴스 요약", work: "업무 일정" }[ref.source];
        a.prepend("[" + id + "] " + (name ? name + " · " : ""));
        refs.append(a);
      }
      box.append(refs);
      if (turn.todos.length) {
        box.append(node("h3", "추천 할 일"));
        turn.todos.forEach((task, i) => box.append(taskCard(turn, task, i)));
      }
      (turn.memories || []).forEach((row, index) => {
        if (!row) return;
        const proposal = knowledge.proposal(
          { ...row, thread: data.id, turn: turn.id, index },
          () => {
            turn.memories[index] = null;
            proposal.remove();
          },
        );
        box.append(proposal);
      });
      el("results").append(box);
    }
  }
  el("new").onclick = () => {
    pinned = null;
    rejected.clear();
    display(null);
    el("question").value = "";
    setMode("ask");
    recall();
    message("");
    el("question").focus();
  };
  el("delete").onclick = async () => {
    if (
      !thread ||
      !confirm(
        "이 대화와 추천 기록을 삭제할까요? AST Plan에 등록한 할 일은 유지됩니다.",
      )
    )
      return;
    lock(true);
    try {
      await request("delete", { id: thread.id });
      display(null);
      history();
      message("대화를 삭제했습니다.");
    } catch (e) {
      message(e.message);
    } finally {
      lock(false);
    }
  };
  el("form").onsubmit = async (e) => {
    e.preventDefault();
    if (busy || el("send").disabled) return;
    lock(true);
    message("선택한 자료를 분석하고 있습니다…");
    try {
      const result = await request("run", {
        id: thread?.id || "",
        mode,
        provider: provider.value,
        model: model.value,
        question: el("question").value,
        profile: el("use-profile").checked,
        continue: el("previous").checked,
        selection: selected(),
        rag: rag.checked,
        knowledge: picks
          .filter((p) => p.input.checked)
          .map(({ row }) => ({
            id: row.id,
            revision: row.revision,
            offset: row.offset,
          })),
      });
      el("question").value = el("search").value = "";
      display(result);
      message("");
      history();
      el("results").scrollIntoView({ block: "start" });
    } catch (err) {
      message(err.message);
    } finally {
      lock(false);
    }
  };
  function open() {
    if (ready) return;
    ready = true;
    el("settings").disabled = true;
    history(true);
    for (const key of Object.keys(sources)) makeGroup(key);
    setMode("brief");
    provider.value =
      preference("agent-provider") === "gemini" ? "gemini" : "openai";
    models();
    const current = ++syncVersion;
    syncing = rag.disabled = true;
    update();
    knowledge.request("rag").then(({settings}) => {
      if (current !== syncVersion) return;
      syncing = rag.disabled = false;
      rag.checked = settings.agent;
      if (rag.checked) el("previous").checked = false;
      refresh();
    }).catch((err) => {
      if (current !== syncVersion) return;
      syncing = rag.disabled = false;
      message(err.message);
      update();
    });
  }
  return { reset, open, read, recall, attach, configureRag };
})();
