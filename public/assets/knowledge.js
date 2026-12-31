"use strict";

const knowledge = (() => {
  const el = (id) => $("kb-" + id);
  const sources = {
    memory: "AI Memory",
    news: "뉴스 요약",
    notes: "Notion 업무노트",
    work: "업무 캘린더",
    todos: "AST Plan 할 일",
    chat: "AI 대화",
  };
  const tabs = { rag: "RAG 통합 검색", "": "전체 자료", ...sources, blocked: "AI 참조 제외" };
  let filter = "",
    key = "",
    seq = 0,
    session = 0,
    timer,
    editing,
    expanded = [],
    syncing = false;
  const say = (text) => (el("message").textContent = text);
  async function request(action, body = {}) {
    const current = session;
    const data = await api("knowledge.php", { action, ...body });
    if (current !== session || !state.logged)
      throw new Error("로그인 상태를 확인하세요.");
    return data;
  }
  function reset() {
    seq++;
    session++;
    clearTimeout(timer);
    editing = null;
    syncing = false;
    filter = key = "";
    el("query").value = "";
    el("editor").close();
    el("form").reset();
    for (const name of [
      "list",
      "pending",
      "widget",
      "terms",
      "progress",
      "message",
      "tabs",
      "sync-dates",
      "matches",
      "error",
      "summary",
    ])
      el(name).replaceChildren();
    el("expand").disabled = false;
    el("sync").disabled = false;
    expanded = [];
  }
  function link(name, url) {
    const a = node("a", name);
    a.href = url;
    if (!url.startsWith("#")) {
      a.target = "_blank";
      a.rel = "noopener noreferrer";
    }
    return a;
  }
  const go = (id) => "#knowledge/" + id;
  function drawTabs(data) {
    const container = el("tabs");
    container.replaceChildren();
    for (const [id, name] of Object.entries(tabs)) {
      const b = button("", "", () => {
        filter = id;
        key = "";
        history.replaceState(null, "", id === "rag" ? "#knowledge/rag" : "#knowledge");
        load();
      });
      b.append(node("span", name));
      const count = id
        ? data.counts[id]
        : Object.values(data.counts).reduce((a, b) => a + b, 0);
      if (count !== undefined) b.append(node("small", String(count)));
      b.setAttribute("aria-pressed", String(filter === id));
      container.append(b);
    }
    el("sync-dates").replaceChildren(
      ...["notes", "todos", "work"].map((id) =>
        node(
          "p",
          sources[id] +
            " · " +
            (data.updated[id] || "동기화 전"),
        ),
      ),
    );
    el("expand").dataset.provider = data.provider;
    el("explain").textContent =
      "의미 검색 시 검색어만 " +
      (data.provider === "openai" ? "OpenAI" : "Gemini") +
      "에 전송됩니다. API 비용이 발생할 수 있습니다.";
  }
  function edit(row = {}, after = null) {
    editing = { row, after };
    el("heading").textContent = row.turn
      ? "기억 제안 검토"
      : row.id
        ? "기억 수정"
        : "기억 추가";
    el("save").textContent = row.turn ? "승인 후 저장" : "저장";
    el("error").textContent = "";
    for (const name of ["title", "text", "tags", "kind"])
      el(name).value = row[name] || (name === "kind" ? "프로젝트" : "");
    el("editor").showModal();
    el("title").focus();
  }
  for (const type of [
    "프로필",
    "프로젝트",
    "의사결정",
    "선호",
    "관계자",
    "목표",
    "교훈",
    "미결 사항",
  ])
    el("kind").add(new Option(type, type));
  el("close").onclick = () => el("editor").close();
  el("add").onclick = () => edit();
  el("form").onsubmit = async (e) => {
    e.preventDefault();
    const { row, after } = editing;
    const payload = Object.fromEntries(
      ["kind", "title", "text", "tags"].map((k) => [k, el(k).value]),
    );
    el("save").disabled = true;
    try {
      const result = await request(
        row.turn ? "accept" : "save",
        row.turn
          ? {
              ...payload,
              thread: row.thread,
              turn: row.turn,
              index: row.index,
              approved: true,
            }
          : { ...payload, id: row.id, version: row.version },
      );
      el("editor").close();
      if (after) after();
      if (!$("knowledge").hidden) {
        if (result.id && !row.id) {
          filter = "memory";
          key = "";
          el("query").value = "";
        }
        await load();
        say("기억을 저장했습니다.");
      }
    } catch (err) {
      el("error").textContent = err.message;
    } finally {
      el("save").disabled = false;
    }
  };
  function proposal(row, after) {
    const card = node("article", null, "kb-proposal");
    const actions = node("div", null, "kb-actions");
    const ignore = button("무시", "chat-action", async () => {
      ignore.disabled = true;
      try {
        await request("dismiss", {
          thread: row.thread,
          turn: row.turn,
          index: row.index,
        });
        after();
      } catch (e) {
        card.append(node("p", e.message, "error"));
        ignore.disabled = false;
      }
    });
    if (row.origin) actions.append(link("원본 대화 ↗", row.origin));
    actions.append(
      ignore,
      button("검토하고 저장", "outline", () => edit(row, after)),
    );
    card.append(
      node("small", "기억 제안 · " + row.kind),
      node("h4", row.title),
      node("p", row.text),
      actions,
    );
    return card;
  }
  async function change(row, action) {
    if (
      action === "remove" &&
      !confirm(
        row.source === "memory"
          ? "이 기억을 삭제할까요?"
          : "사이트에 저장된 사본을 삭제할까요? 원본은 유지되고 다음 동기화 때 다시 가져올 수 있습니다.",
      )
    )
      return;
    try {
      await request(action, { id: row.id, blocked: !row.blocked });
      if (action === "remove") key = "";
      await load();
      say(
        action === "remove"
          ? "삭제했습니다."
          : row.blocked
            ? "AI 참조를 허용했습니다."
            : "이 자료를 AI 참조에서 제외했습니다.",
      );
    } catch (e) {
      say(e.message);
    }
  }
  function card(row) {
    const box = node("article", null, "card panel kb-result");
    const top = node("div", null, "kb-meta");
    top.append(
      node("span", row.kind || sources[row.source], "kb-badge"),
      node(
        "small",
        (row.source === "todos" && row.date ? "마감 " : "") + row.date,
      ),
    );
    if (row.blocked) top.append(node("small", "AI 참조 제외", "kb-off"));
    const title = node("h3", row.title);
    const text = node("p", row.text, "kb-body");
    const actions = node("div", null, "kb-actions");
    box.append(top, title, text);
    if (row.tags) box.append(node("small", row.tags, "kb-tags"));
    if (key) box.classList.add("expanded");
    else actions.append(link("자세히 보기", go(row.id)));
    if (row.origin) actions.append(link("원본 대화 ↗", row.origin));
    if (row.source !== "memory" && row.url !== go(row.id))
      actions.append(
        link(row.source === "chat" ? "대화 열기 ↗" : "원본 ↗", row.url),
      );
    if (!row.blocked)
      actions.append(
        button("AI에 질문", "outline", async () => {
          try {
            const data = await request("search", { id: row.id });
            const full = data.rows[0];
            if (!full || full.blocked)
              throw new Error("자료를 다시 확인해 주세요.");
            if (row.revision !== full.revision)
              throw new Error("자료가 변경되었습니다. 다시 검색하세요.");
            personalAgent.attach({
              ...full,
              offset: row.offset,
              text:
                (row.offset ? "… " : "") +
                Array.from(full.text)
                  .slice(row.offset, row.offset + 1600)
                  .join(""),
            });
            location.hash = "agent";
          } catch (e) {
            say(e.message);
          }
        }),
      );
    if (!row.private && !row.restricted)
      actions.append(
        button(row.blocked ? "참조 허용" : "참조 제외", "chat-action", () =>
          change(row, "block"),
        ),
      );
    else
      box.append(
        node(
          "small",
          row.restricted
            ? "참조 제외 또는 삭제한 기억을 사용한 대화입니다."
            : "개인 일정이 포함됐거나 포함 여부를 확인할 수 없는 대화입니다.",
          "muted",
        ),
      );
    if (row.source === "memory")
      actions.append(button("수정", "chat-action", () => edit(row)));
    if (["notes", "todos", "memory"].includes(row.source))
      actions.append(
        button("삭제", "chat-action kb-remove", () => change(row, "remove")),
      );
    box.append(actions);
    return box;
  }
  async function load(start = 0, expand = false) {
    clearTimeout(timer);
    const version = ++seq;
    const query = el("query").value.trim();
    if (expand && !query) {
      el("query").focus();
      say("의미를 찾을 검색어를 입력하세요.");
      return;
    }
    if (!start) expanded = [];
    el("expand").disabled = true;
    say(expand ? "연관 표현을 찾는 중…" : "");
    try {
      const data = await request("search", {
        filter: filter === "rag" ? "" : filter,
        rag: filter === "rag",
        query,
        start,
        expand,
        provider: el("expand").dataset.provider,
        id: key,
        terms: expanded,
      });
      if (seq !== version) return;
      drawTabs(data);
      el("scope").textContent = filter === "rag"
        ? "설정한 기간과 자료만 검색합니다. 할 일은 마감일 기준입니다."
        : "";
      expanded = data.expanded;
      el("terms").textContent = expanded.length
        ? "연관 표현 · " + expanded.join(" · ")
        : "";
      const pend = el("pending");
      pend.replaceChildren();
      if (
        !query &&
        !key &&
        (!filter || filter === "memory") &&
        data.pending.length
      ) {
        const details = node("details");
        details.open = true;
        details.append(
          node("summary", "검토할 기억 " + data.pending.length + "건"),
        );
        for (const row of data.pending)
          details.append(proposal(row, () => load()));
        pend.append(details);
      }
      const list = el("list");
      if (!start) list.replaceChildren();
      el("summary").textContent =
        (key ? "자료 상세" : tabs[filter]) + " · " + data.total + "건";
      for (const row of data.rows) list.append(card(row));
      if (!data.total) {
        const empty = node("div", null, "card panel kb-empty");
        empty.append(
          node(
            "h3",
            key
              ? "자료를 찾을 수 없습니다."
              : query
                ? "검색 결과가 없습니다."
                : "아직 자료가 없습니다.",
          ),
          node(
            "p",
            key
              ? "삭제되었거나 동기화되지 않은 자료입니다."
              : query
                ? "검색어를 바꾸거나 AI 의미 검색으로 관련 표현을 찾아보세요."
                : "기억을 직접 추가하거나 외부 자료를 동기화하세요.",
            "muted",
          ),
        );
        list.append(empty);
      }
      const next = start + data.rows.length;
      el("more").hidden = next >= data.total;
      el("more").onclick = () => load(next);
    } catch (e) {
      if (version === seq) say(e.message);
    } finally {
      if (version === seq) el("expand").disabled = false;
    }
  }
  function open(id = "") {
    key = id === "rag" ? "" : id;
    filter = id === "rag" ? "rag" : "";
    el("query").value = "";
    load();
  }
  el("search").onsubmit = (e) => {
    e.preventDefault();
    key = "";
    load();
  };
  el("query").oninput = () => {
    key = "";
    clearTimeout(timer);
    timer = setTimeout(() => load(), 280);
  };
  el("expand").onclick = () => {
    key = "";
    load(0, true);
  };
  el("reset").onclick = () => {
    if (location.hash !== "#knowledge") location.hash = "knowledge";
    else open();
  };
  el("sync").onclick = async () => {
    if (syncing) return;
    const version = session;
    syncing = el("sync").disabled = true;
    const status = el("progress");
    status.textContent = "AST Plan 조회 중…";
    const results = [];
    try {
      try {
        await request("todos");
        results.push("할 일 완료");
      } catch (e) {
        results.push(e.message);
      }
      if (session !== version) return;
      try {
        status.textContent = results.join(" · ") + " · 업무 일정 조회 중…";
        await request("work");
        results.push("일정 완료");
      } catch (e) {
        results.push(e.message);
      }
      if (session !== version) return;
      let next = "";
      do {
        status.textContent = results.join(" · ") + " · 업무노트 조회 중…";
        const data = await request("notes", { next });
        next = data.next;
        status.textContent =
          "업무노트 " + (data.total - data.remaining) + " / " + data.total;
        if (next) await new Promise((resolve) => setTimeout(resolve, 1300));
      } while (next && session === version);
      results.push("업무노트 완료");
    } catch (e) {
      results.push(e.message);
    } finally {
      if (session === version) {
        syncing = el("sync").disabled = false;
        status.textContent = results.join(" · ");
        await load();
      }
    }
  };
  async function widget() {
    const box = el("widget");
    try {
      const data = await request("widget");
      box.replaceChildren(
        node(
          "p",
          "저장한 기억 " + data.total + "건 · 검토 대기 " + data.pending + "건",
          "muted",
        ),
      );
      for (const row of data.recent) box.append(link(row.title, go(row.id)));
      if (!data.recent.length)
        box.append(link("업무 지식 살펴보기 →", "#knowledge"));
    } catch (e) {
      if (state.logged) box.textContent = e.message;
    }
  }
  let settingsVersion = 0;
  async function settings() {
    const version = ++settingsVersion;
    $("rag-save").disabled = true;
    $("rag-sources").replaceChildren();
    resultMessage("rag", "검색 설정을 불러오는 중…");
    try {
      const data = await request("rag");
      if (version !== settingsVersion) return;
      const help = {
        news: "저장일 기준 · 요약은 3개월간 보관",
        notes: "Notion 동기화 기준 · 오늘 포함",
        todos: "마감일 기준 · 기한 미정은 전체에 포함",
        work: "업무 일정만 · 한국 시간 기준",
      };
      for (const [id, periods] of Object.entries(data.periods)) {
        const line = node("div", null, "rag-line");
        const box = node("div");
        const label = node("label");
        const check = node("input");
        check.type = "checkbox";
        check.id = "rag-use-" + id;
        check.checked = data.settings[id] !== false;
        label.append(check, document.createTextNode(" " + sources[id]));
        box.append(label, node("p", help[id]));
        const select = node("select");
        select.id = "rag-" + id;
        select.setAttribute("aria-label", sources[id] + " 검색 기간");
        for (const days of periods) {
          const name = ["todos", "work"].includes(id) ? "전후 " : "최근 ";
          const full = id === "news" ? "최근 3개월" : "전체";
          select.add(new Option(days ? name + days + "일" : full, String(days)));
        }
        if (check.checked) select.value = String(data.settings[id]);
        select.disabled = !check.checked;
        check.onchange = () => { select.disabled = !check.checked; };
        line.append(box, select);
        $("rag-sources").append(line);
      }
      $("rag-agent").checked = data.settings.agent;
      $("rag-morning").checked = data.settings.morning;
      $("rag-limit").value = String(data.settings.limit);
      $("rag-save").disabled = false;
      resultMessage("rag");
    } catch (e) {
      if (version === settingsVersion) resultMessage("rag", e.message, true);
    }
  }
  $("rag").onsubmit = async (event) => {
    event.preventDefault();
    if ($("rag-save").disabled) return;
    const version = ++settingsVersion;
    const settings = {
      agent: $("rag-agent").checked,
      morning: $("rag-morning").checked,
      limit: Number($("rag-limit").value),
    };
    for (const id of ["news", "notes", "todos", "work"])
      settings[id] = $("rag-use-" + id).checked && Number($("rag-" + id).value);
    $("rag-save").disabled = true;
    try {
      await request("rag", { settings });
      if (version !== settingsVersion) return;
      personalAgent.configureRag(settings.agent);
      resultMessage("rag", "저장했습니다. 오늘 브리핑은 다시 생성할 때 반영됩니다.");
    } catch (e) {
      if (version === settingsVersion) resultMessage("rag", e.message, true);
    } finally {
      if (version === settingsVersion) $("rag-save").disabled = false;
    }
  };
  return { open, request, widget, reset, proposal, settings };
})();
