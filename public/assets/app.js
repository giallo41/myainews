"use strict";
const $ = (id) => document.getElementById(id);
const nav = document.querySelector("nav");
const pages = ["home", "agent", "knowledge", "todo", "ledger", "news", "stats", "settings"];
const state = {
  items: [],
  today: "",
  selected: "",
  term: "",
  bucket: "",
  logged: false,
};
function node(tag, text, cls) {
  const el = document.createElement(tag);
  if (text != null) el.textContent = text;
  if (cls) el.className = cls;
  return el;
}
function button(label, cls, fn) {
  const b = node("button", label, cls);
  b.type = "button";
  b.onclick = fn;
  return b;
}
function notice(text = "", error = false) {
  $("notice").textContent = text;
  $("notice").className = error ? "error" : "";
}
function report(e) {
  notice(e.message, true);
}
async function api(path, body) {
  const r = await fetch("api/" + path, {
    cache: "no-store",
    ...(body
      ? {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(body),
        }
      : {}),
  });
  if (r.status === 401) loginView();
  const data = await r.json().catch(() => null);
  if (!r.ok || !data)
    throw new Error(
      data?.error ||
        "서버 응답을 확인하지 못했습니다. 잠시 후 다시 시도하세요.",
    );
  return data;
}
function loginView() {
  $("editor").close();
  $("wealth").close();
  $("layout-editor").close();
  $("todo-editor").close();
  resetTodos();
  resetChats();
  morning.reset();
  personalAgent.reset();
  knowledge.reset();
  selectSettings("prefs");
  state.logged = false;
  nav.hidden = $("compose").hidden = true;
  for (const id of pages) $(id).hidden = true;
  $("login").hidden = false;
  $("password").focus();
}
function route() {
  if (!state.logged) return;
  const [tab, key, turn] = location.hash.slice(1).split("/");
  const page = pages.includes(tab) ? tab : "home";
  $("compose").hidden = page !== "news";
  if (page === "home") {
    renderHome();
    knowledge.widget();
    queueMicrotask(checkDate);
  }
  if (page === "todo" || page === "home") loadTodos();
  if (page === "ledger") {
    renderLedger();
    refreshStocks();
  }
  pages.forEach((id) => ($(id).hidden = id !== page));
  for (const a of nav.querySelectorAll("a")) {
    if (a.hash === "#" + page) a.setAttribute("aria-current", "page");
    else a.removeAttribute("aria-current");
  }
  if (page === "home") morning.open();
  if (page === "knowledge") knowledge.open(key);
  if (page === "agent") {
    personalAgent.open();
    if (key) personalAgent.read(key, turn);
    else personalAgent.recall();
  }
  if (page === "stats") renderStats();
  if (page !== "settings") selectSettings("prefs");
  else selectSettings(key === "morning" ? "brief-model" : key === "rag" ? "rag" : "prefs");
}
window.addEventListener("hashchange", () => {
  notice();
  route();
});
$("login").onsubmit = async (e) => {
  e.preventDefault();
  try {
    await api("login.php", { password: $("password").value });
    $("password").value = "";
    await start();
  } catch (e) {
    report(e);
  }
};
$("logout").onclick = async () => {
  try {
    await api("logout.php", {});
    location.replace(location.pathname);
    location.reload();
  } catch (e) {
    report(e);
  }
};
async function start() {
  state.logged = true;
  $("login").hidden = true;
  notice();
  const [settings, data] = await Promise.all([
    api("settings.php"),
    api("archive.php"),
    loadDesk(),
  ]);
  if (!state.logged) return;
  nav.hidden = false;
  renderSettings(settings);
  startChats(settings.providers);
  showArchive(data);
  route();
}
function showArchive(data, id) {
  state.items = data.items;
  state.today = data.today;
  state.selected = id || data.items[0]?.id || "";
  $("news").classList.toggle("selected", !!id);
  renderList();
  if (state.selected) detail(state.selected);
  else $("detail").replaceChildren($("empty").content.cloneNode(true));
}
function badge(item) {
  return node(
    "span",
    item.kind === "paper" ? "논문" : "뉴스",
    "badge " + item.kind,
  );
}
function host(item) {
  return new URL(item.url).hostname.replace(/^www\./, "");
}
function renderList() {
  const q = $("search").value.trim().toLowerCase();
  const rows = state.items.filter(
    (i) =>
      (!$("kind").value || i.kind === $("kind").value) &&
      [i.title, ...i.keywords].join(" ").toLowerCase().includes(q),
  );
  $("total").textContent = rows.length + "건";
  const list = $("list");
  list.replaceChildren();
  let last = "";
  for (const item of rows) {
    if (last !== item.date) {
      last = item.date;
      list.append(
        node(
          "h3",
          (last === state.today ? "오늘 · " : "") + last.replaceAll("-", ". "),
        ),
      );
    }
    const b = button("", "item", () => openItem(item.id));
    b.dataset.id = item.id;
    if (item.id === state.selected) b.setAttribute("aria-current", "true");
    const meta = node("div", null, "meta");
    meta.append(badge(item), node("span", host(item)));
    if (!item.available) meta.append(node("span", "요약 만료"));
    b.append(meta, node("span", item.title));
    list.append(b);
  }
  if (!rows.length)
    list.append(
      node(
        "p",
        state.items.length
          ? "검색 결과가 없습니다."
          : "저장한 링크가 여기에 쌓입니다.",
        "hint",
      ),
    );
}
$("search").oninput = renderList;
$("kind").onchange = renderList;
function openItem(id) {
  state.selected = id;
  $("news").classList.add("selected");
  $("list").querySelector("[aria-current]")?.removeAttribute("aria-current");
  $("list")
    .querySelector('[data-id="' + id + '"]')
    ?.setAttribute("aria-current", "true");
  if (matchMedia("(max-width:760px)").matches) window.scrollTo(0, 0);
  detail(id);
}
async function detail(id) {
  const target = $("detail");
  const back = button("← 목록으로", "back", () => {
    $("news").classList.remove("selected");
    $("list").querySelector("[aria-current]")?.focus();
  });
  target.replaceChildren(back, node("p", "요약을 불러오는 중…"));
  try {
    const row = await api("archive.php?id=" + encodeURIComponent(id));
    if (id !== state.selected || !state.logged) return;
    const summary = row.summary;
    const meta = node("div", null, "meta");
    const link = node("a", "원문 보기 ↗");
    link.href = row.url;
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    meta.append(
      badge(row),
      node("span", row.date),
      node("span", host(row)),
      link,
    );
    const tags = node("div", null, "tags");
    for (const key of row.keywords)
      tags.append(
        button(key, "tag", () => {
          state.term = key.toLowerCase();
          state.bucket = "";
          $("period").value = "0";
          $("term").value = "";
          location.hash = "stats";
        }),
      );
    target.replaceChildren(back, meta, node("h2", row.title), tags);
    if (summary) {
      target.append(
        node("small", summary.model + " · " + summary.scope + " 기준"),
      );
      for (const [field, title] of [
        ["english", "English summary"],
        ["korean", "한국어 요약"],
        ["implications", "AI 업계 시사점"],
        ["actions", "실무 적용점"],
      ]) {
        target.append(node("h3", title));
        if (Array.isArray(summary[field])) {
          const ul = node("ul");
          summary[field].forEach((t) => ul.append(node("li", t)));
          target.append(ul);
        } else target.append(node("p", summary[field]));
      }
    } else
      target.append(
        node(
          "p",
          "30일 보관 기간이 지나 요약이 삭제되었습니다. 원문을 다시 요약할 수 있습니다.",
        ),
      );
    const again = button("다시 요약하기", "tag", () => {
      if (
        confirm(
          "현재 모델로 다시 요약할까요? 기존 결과가 교체되고 보관일과 통계가 오늘로 갱신됩니다.",
        )
      )
        summarize({ url: row.url, refresh: true });
    });
    target.append(node("h3", ""), again);
    target.scrollTop = 0;
  } catch (e) {
    if (state.selected === id)
      target.replaceChildren(back, node("p", e.message));
  }
}
$("compose").onsubmit = (e) => {
  e.preventDefault();
  const manual = $("manual").open;
  summarize({
    url: $("url").value.trim(),
    title: manual ? $("title").value : "",
    text: manual ? $("text").value : "",
  });
};
async function summarize(input) {
  if ($("submit").disabled) return;
  $("submit").disabled = true;
  $("submit").textContent = "요약 중…";
  notice("원문을 읽고 두 언어로 요약하고 있습니다.");
  try {
    const result = await api("archive.php", input);
    const data = await api("archive.php");
    if (!state.logged) return;
    if (!input.refresh && $("url").value.trim() === input.url) {
      $("compose").reset();
      $("manual").open = false;
    }
    $("search").value = $("kind").value = "";
    showArchive(data, result.id);
    history.replaceState(null, "", "#news");
    route();
    $("list")
      .querySelector("[aria-current]")
      ?.scrollIntoView({ block: "nearest" });
    notice(
      result.cached
        ? "이미 저장된 링크입니다. 기존 요약을 열었습니다."
        : "요약을 저장했습니다.",
    );
  } catch (e) {
    report(e);
  } finally {
    $("submit").disabled = false;
    $("submit").textContent = "요약하기";
  }
}
function resultMessage(form, message = "", error = false) {
  const output = $(form + "-result");
  output.textContent = message;
  output.classList.toggle("error", error);
}
function selectSettings(id) {
  for (const tab of document.querySelectorAll(".settings-menu button")) {
    const panel = tab.getAttribute("aria-controls");
    $(panel).hidden = id !== panel;
    tab.setAttribute("aria-pressed", String(id === panel));
    resultMessage(panel);
  }
  if (id !== "security") $("security").reset();
  if (state.logged && location.hash.split("/")[0] === "#settings") {
    const route = { "brief-model": "/morning", rag: "/rag" }[id] || "";
    history.replaceState(null, "", "#settings" + route);
  }
  if (id === "brief-model") morning.loadModels();
  if (id === "rag") knowledge.settings();
}
for (const tab of document.querySelectorAll(".settings-menu button")) {
  tab.onclick = () => selectSettings(tab.getAttribute("aria-controls"));
}
$("security").onsubmit = async (e) => {
  e.preventDefault();
  const form = e.currentTarget;
  const password = $("new-password").value;
  const confirm = $("confirm-password").value;
  if (password !== confirm) {
    resultMessage("security", "새 비밀번호가 일치하지 않습니다.", true);
    $("confirm-password").focus();
    return;
  }
  const submit = form.querySelector("button");
  submit.disabled = true;
  resultMessage("security", "변경 중…");
  try {
    await api("password.php", {
      current: $("current-password").value,
      password,
      confirm,
    });
    form.reset();
    resultMessage(
      "security",
      "비밀번호를 변경했습니다. 이 브라우저에서는 로그인이 유지됩니다.",
    );
  } catch (e) {
    if (!state.logged) report(e);
    else resultMessage("security", e.message, true);
  } finally {
    submit.disabled = false;
  }
};
$("prefs").oninput = () => resultMessage("prefs");
$("security").oninput = () => resultMessage("security");
function renderSettings(data) {
  $("prompt").value = data.settings.prompt;
  $("restore-prompt").onclick = () => {
    $("prompt").value = data.defaultPrompt;
    resultMessage("prefs", "설정 저장을 누르면 기본 프롬프트가 적용됩니다.");
  };
  const selected = data.settings.provider;
  $("model").textContent =
    data.providers[selected].label + " · " + data.settings.models[selected];
  $("choices").replaceChildren();
  for (const [id, provider] of Object.entries(data.providers)) {
    const label = node("label"),
      radio = node("input"),
      input = node("input"),
      list = node("datalist");
    radio.type = "radio";
    radio.name = "provider";
    radio.value = id;
    radio.checked = id === selected;
    label.append(
      radio,
      node("span", provider.label),
      node("small", provider.configured ? "키 설정됨" : "API 키 없음"),
    );
    input.id = "model-" + id;
    input.value = data.settings.models[id];
    input.placeholder = data.defaults[id];
    input.setAttribute("aria-label", provider.label + " 모델");
    list.id = "options-" + id;
    input.setAttribute("list", list.id);
    const load = button("모델 목록", "", async () => {
      try {
        const result = await api("models.php?provider=" + id);
        list.replaceChildren(...result.models.map((m) => new Option(m, m)));
        input.focus();
        input.select();
        input.showPicker?.();
      } catch (e) {
        report(e);
      }
    });
    const row = node("div", null, "row");
    row.append(input, list, load);
    $("choices").append(label, row);
  }
}
$("prefs").onsubmit = async (e) => {
  e.preventDefault();
  const provider = new FormData(e.currentTarget).get("provider");
  const controls = Array.from(e.currentTarget.elements);
  controls.forEach((control) => (control.disabled = true));
  resultMessage("prefs", "저장 중…");
  try {
    const models = {
      openai: $("model-openai").value,
      gemini: $("model-gemini").value,
    };
    renderSettings(
      await api("settings.php", {
        models,
        prompt: $("prompt").value,
        provider,
      }),
    );
    resultMessage("prefs", "모델과 요약 프롬프트를 저장했습니다.");
  } catch (e) {
    if (!state.logged) report(e);
    else resultMessage("prefs", e.message, true);
  } finally {
    controls.forEach((control) => (control.disabled = false));
  }
};
function renderStats() {
  const days = Number($("period").value);
  const end = new Date(state.today + "T00:00:00Z"),
    start = new Date(end);
  if (days) start.setUTCDate(start.getUTCDate() - days + 1);
  else {
    start.setUTCFullYear(start.getUTCFullYear() - 2);
  }
  const date = (d) => d.toISOString().slice(0, 10);
  const rows = state.items.filter((r) => r.date >= date(start));
  const terms = new Map();
  for (const row of rows)
    for (const word of row.keywords) {
      const k = word.toLowerCase();
      if (!terms.has(k)) terms.set(k, { word, rows: [] });
      terms.get(k).rows.push(row);
    }
  $("range").textContent =
    date(start) +
    " ~ " +
    state.today +
    " · 문서 " +
    rows.length +
    "건 · 키워드 " +
    terms.size +
    "개 · 같은 문서에서는 한 번만 집계합니다.";
  const q = $("term").value.trim().toLowerCase();
  const ranks = [...terms]
    .filter(([k]) => k.includes(q))
    .sort((a, b) => b[1].rows.length - a[1].rows.length);
  if (!ranks.some(([k]) => k === state.term)) {
    state.term = ranks[0]?.[0];
    state.bucket = "";
  }
  $("ranks").replaceChildren();
  $("trend").replaceChildren();
  if (!ranks.length) {
    $("ranks").append(node("p", "해당 키워드가 없습니다.", "hint"));
    return;
  }
  for (const [key, item] of ranks) {
    const b = button("", "rank", () => {
      state.term = key;
      state.bucket = "";
      renderStats();
    });
    b.setAttribute("aria-pressed", String(key === state.term));
    b.append(node("span", item.word), node("span", item.rows.length + "건"));
    $("ranks").append(b);
  }
  const data = terms.get(state.term);
  const unit = !days || days > 90 ? "월" : days > 30 ? "주" : "일";
  const bins = new Map();
  const bucket = (day) =>
    unit === "월"
      ? day.slice(0, 7)
      : unit === "일"
        ? day
        : date(
            new Date(
              +start +
                Math.floor((Date.parse(day) - start) / 604800000) * 604800000,
            ),
          );
  for (const d = new Date(start); d <= end; d.setUTCDate(d.getUTCDate() + 1))
    bins.set(bucket(date(d)), []);
  for (const row of data.rows) bins.get(bucket(row.date)).push(row);
  const max = Math.max(...[...bins.values()].map((arr) => arr.length));
  const chart = node("div", null, "chart");
  for (const [key, items] of bins) {
    const b = button("", "barcol", () => {
      state.bucket = state.bucket === key ? "" : key;
      renderStats();
    });
    b.setAttribute(
      "aria-label",
      key + (unit === "주" ? " 주간" : "") + " · " + items.length + "건",
    );
    b.setAttribute("aria-pressed", String(state.bucket === key));
    const bar = node("span");
    bar.style.height = items.length ? (100 * items.length) / max + "%" : "2px";
    b.append(bar);
    chart.append(b);
  }
  const axis = node("div", null, "row");
  axis.append(node("small", date(start)), node("small", state.today));
  const related = bins.get(state.bucket) || data.rows;
  const counts = related
    .map((row) => row.mentions?.[state.term])
    .filter(Number.isFinite);
  const mentions = counts.reduce((sum, count) => sum + count, 0);
  $("trend").append(
    node("h3", data.word + " · " + unit + "별 추이 (최대 " + max + "건)"),
    chart,
    axis,
    node(
      "h3",
      (state.bucket || "전체 기간") + " · 관련 문서 " + related.length + "건",
    ),
  );
  if (counts.length)
    $("trend").append(
      node(
        "small",
        "제목·본문에서 " +
          mentions +
          "회 언급 · 텍스트 자료 " +
          counts.length +
          "건 기준 (PDF 제외)",
      ),
    );
  if (state.bucket)
    $("trend").append(
      button("기간 선택 해제", "tag", () => {
        state.bucket = "";
        renderStats();
      }),
    );
  for (const row of related) {
    const b = button("", "related", () => {
      $("search").value = $("kind").value = "";
      renderList();
      location.hash = "news";
      openItem(row.id);
    });
    b.append(
      node(
        "small",
        row.date +
          " · " +
          host(row) +
          (row.mentions?.[state.term]
            ? " · " + row.mentions[state.term] + "회 언급"
            : ""),
      ),
      node("span", row.title),
    );
    $("trend").append(b);
  }
}
$("period").onchange = () => {
  state.bucket = "";
  renderStats();
};
$("term").oninput = renderStats;
