"use strict";
const desk = {
  rows: [],
  today: "",
  feeds: {},
  tab: "history",
  noteDirty: false,
};
const won = (n) => n.toLocaleString("ko-KR") + "원";
const icons = {
  calendar: "M4 5h16v16H4z M4 10h16 M8 3v4 M16 3v4 M8 14h2 M14 14h2 M8 17h2",
  check: "M20 12v8H4V4h12 M8 11l4 4L22 4",
  wallet:
    "M20 7H5a2 2 0 0 1 0-4h12v4 M3 5v14a2 2 0 0 0 2 2h15V7 M21 12h-6v5h6z",
  news: "M3 4h14v16H5a2 2 0 0 1-2-2z M17 9h4v9a2 2 0 0 1-2 2h-2 M7 9h6 M7 13h6 M7 17h3",
  sun: "M2 17h20 M6 17a6 6 0 0 1 12 0 M12 3v4 M3 8l3 2 M21 8l-3 2 M6 21h12",
  note: "M20 13v8H3V4h10 M9 12L19 2l3 3-10 10-4 1z",
  pie: "M10 3A9 9 0 1 0 21 14H10z M14 2v8h8a9 9 0 0 0-8-8",
  chart: "M3 3v18h18 M8 16v-5 M13 16V5 M18 16V8",
};
for (const h of document.querySelectorAll("[data-icon]")) {
  const ns = "http://www.w3.org/2000/svg",
    svg = document.createElementNS(ns, "svg"),
    path = document.createElementNS(ns, "path");
  svg.setAttribute("viewBox", "0 0 24 24");
  svg.setAttribute("aria-hidden", "true");
  path.setAttribute("d", icons[h.dataset.icon]);
  svg.append(path);
  h.prepend(svg);
}
function emptyLine(text) {
  return node("p", text, "muted");
}
async function loadDesk() {
  const data = await api("organizer.php");
  desk.rows = data.items;
  desk.today = data.today;
  desk.categories = data.categories;
  showHomeSettings(data.home);
  $("month").value = data.today.slice(0, 7);
  $("note-day").value = data.today;
  desk.noteDirty = false;
  loadNote();
  loadConnections().catch(report);
}
async function change(input) {
  const data = await api("organizer.php", input);
  desk.rows = data.items;
  renderHome();
  renderLedger();
}
async function loadConnections(body) {
  const data = await api("dashboard.php", body);
  $("notion-link").value = data.notion;
  $("notion").href = data.notion || "https://www.notion.so/";
}
$("connections").onsubmit = async (e) => {
  e.preventDefault();
  const submit = e.currentTarget.querySelector("button");
  submit.disabled = true;
  resultMessage("connections", "연결 확인 중…");
  try {
    await loadConnections({
      personal: $("personal-feed").value,
      work: $("work-feed").value,
      notion: $("notion-link").value,
    });
    $("personal-feed").value = $("work-feed").value = "";
    resultMessage("connections", "연결을 저장했습니다.");
    refreshFeeds();
  } catch (e) {
    resultMessage("connections", e.message, true);
  } finally {
    submit.disabled = false;
  }
};
const marketInfo = {
  nasdaq: ["나스닥 종합", "%5EIXIC"],
  usd: ["미국 달러 · USD", "KRW%3DX"],
  eur: ["유로 · EUR", "EURKRW%3DX"],
};
function renderMarkets() {
  $("markets").replaceChildren();
  for (const [id, [label, symbol]] of Object.entries(marketInfo)) {
    const feed = desk.feeds[id],
      q = feed?.data;
    const a = node("a");
    a.target = "_blank";
    a.rel = "noopener";
    a.href = "https://finance.yahoo.com/quote/" + symbol + "/";
    const line = node("div", null, "price");
    line.append(
      node(
        "strong",
        q
          ? q.price.toLocaleString("ko-KR", {
              minimumFractionDigits: 2,
              maximumFractionDigits: 2,
            }) + (id === "nasdaq" ? "" : "원")
          : feed
            ? "조회 불가"
            : "…",
      ),
    );
    if (q?.change != null)
      line.append(
        node(
          "span",
          (q.change > 0 ? "+" : "") + q.change.toFixed(2) + "%",
          q.change < 0 ? "down" : "up",
        ),
      );
    a.append(
      node("small", label + " ↗"),
      line,
      node(
        "small",
        q
          ? (feed.stale ? "이전 값 · " : "") + q.asOf + " KST · Yahoo Finance"
          : "Yahoo Finance",
      ),
    );
    $("markets").append(a);
  }
}
function renderAgenda() {
  const agenda = $("agenda"),
    alert = $("feed-alert");
  agenda.replaceChildren();
  alert.replaceChildren();
  const sources = ["personal", "work"];
  const days = [
    desk.today,
    new Date(Date.parse(desk.today) + 86400000).toISOString().slice(0, 10),
  ];
  days.forEach((d, i) => {
    const events = sources
      .flatMap((k) =>
        (desk.feeds[k]?.data?.[d] || []).map((row) => ({ ...row, source: k })),
      )
      .sort((a, b) => a.time.localeCompare(b.time));
    const title = node("div", null, "daytitle");
    title.append(
      node("b", (i ? "내일" : "오늘") + " · " + d.slice(5).replace("-", "/")),
      node("small", events.length + "건"),
    );
    agenda.append(title);
    for (const event of events) {
      const line = node("div", null, "event");
      const time = node("span", event.time || "종일");
      if (event.end) time.append(node("small", event.end));
      line.append(
        time,
        node("span", event.title),
        node(
          "small",
          event.source === "personal" ? "개인" : "업무",
          "pill " + event.source,
        ),
      );
      agenda.append(line);
    }
    if (!events.length)
      agenda.append(
        emptyLine(
          sources.some((k) => !desk.feeds[k])
            ? "일정 확인 중…"
            : sources.every((k) => desk.feeds[k].error)
              ? "일정을 확인할 수 없습니다."
              : "연결된 캘린더에 일정이 없습니다.",
        ),
      );
  });
  for (const key of sources) {
    const name = key === "work" ? "업무" : "개인";
    if (desk.feeds[key]?.error) {
      const a = node("a", name + " 캘린더 연결 확인 →");
      a.href = "#settings";
      a.onclick = () => selectSettings("connections");
      alert.append(a);
    }
    if (desk.feeds[key]?.stale)
      alert.append(emptyLine(name + " 일정은 최근 저장된 값입니다."));
  }
}
function renderQt() {
  const qt = desk.feeds.qt?.data;
  $("bible").href = "https://bibleqt.org/#" + desk.today;
  $("qt").replaceChildren(
    ...(qt
      ? [
          node("b", qt.title),
          node("small", qt.reference),
          node("p", qt.passage),
        ]
      : [
          emptyLine(
            desk.feeds.qt
              ? "BibleQT에서 오늘의 말씀을 확인하세요."
              : "말씀을 불러오는 중…",
          ),
        ]),
  );
}
let feedVersion = 0;
async function refreshFeeds() {
  const version = ++feedVersion;
  desk.lastRefresh = Date.now();
  $("refresh").disabled = true;
  await Promise.all(
    ["work", "personal", "qt", ...Object.keys(marketInfo)].map(async (key) => {
      let data;
      try {
        data = await api("dashboard.php?feed=" + key);
      } catch {
        data = { error: true };
      }
      if (!state.logged || version !== feedVersion) return;
      desk.feeds[key] = data;
      if (key in marketInfo) renderMarkets();
      else if (key === "qt") renderQt();
      else renderAgenda();
    }),
  );
  if (version === feedVersion) $("refresh").disabled = false;
}
$("refresh").onclick = async () => {
  try {
    const [org, archive] = await Promise.all([
      api("organizer.php"),
      api("archive.php"),
    ]);
    if (org.today !== desk.today && !desk.noteDirty) {
      $("note-day").value = org.today;
      $("month").value = org.today.slice(0, 7);
    }
    desk.today = org.today;
    showHomeSettings(org.home);
    desk.rows = org.items;
    if (!desk.noteDirty) loadNote();
    showArchive(archive);
    loadTodos();
    refreshFeeds();
    renderHome();
  } catch (e) {
    report(e);
  }
};
function checkDate() {
  if (
    !state.logged ||
    document.hidden ||
    !desk.today ||
    $("home").hidden ||
    $("refresh").disabled
  )
    return;
  const day = new Date(Date.now() + 9 * 3600000).toISOString().slice(0, 10);
  if (day !== desk.today) $("refresh").click();
  else if (Date.now() - desk.lastRefresh > 600000) refreshFeeds();
}
setInterval(checkDate, 60000);
document.addEventListener("visibilitychange", checkDate);
function renderHome() {
  const day = new Date(desk.today + "T00:00:00+09:00");
  $("date-label").textContent = day.toLocaleDateString("ko-KR", {
    timeZone: "Asia/Seoul",
    year: "numeric",
    month: "long",
    day: "numeric",
    weekday: "long",
  });
  renderMarkets();
  renderAgenda();
  renderQt();
  if (!desk.lastRefresh || Date.now() - desk.lastRefresh > 600000)
    refreshFeeds();
  renderTodayTasks();
  const expense = monthly(desk.rows, desk.today.slice(0, 7)).filter(
    (r) => r.kind !== "income",
  );
  $("spent").textContent = won(sumMoney(expense));
  drawBars($("top-expenses"), expense, 3);
  $("recent").replaceChildren();
  for (const item of state.items.slice(0, 4)) {
    const b = button("", "news-preview", () => {
      $("search").value = $("kind").value = "";
      renderList();
      location.hash = "news";
      openItem(item.id);
    });
    const meta = node("div", null, "meta");
    meta.append(badge(item), node("small", item.date));
    b.append(
      meta,
      node("b", item.title),
      node("small", item.brief || "요약 보관 기간이 지났습니다."),
    );
    $("recent").append(b);
  }
  if (!state.items.length)
    $("recent").append(emptyLine("뉴스 메뉴에서 읽고 싶은 링크를 요약하세요."));
}
function loadNote() {
  desk.noteDate = $("note-day").value;
  const note = desk.rows.find(
    (r) => r.kind === "note" && r.date === desk.noteDate,
  );
  $("gratitude").value = note?.gratitude || "";
  $("work-note").value = note?.work || "";
  desk.noteDirty = false;
  $("note-status").textContent = "";
}
$("note-day").onchange = () => {
  if (
    !$("note-day").value ||
    (desk.noteDirty && !confirm("저장하지 않은 노트를 닫을까요?"))
  ) {
    $("note-day").value = desk.noteDate;
    return;
  }
  loadNote();
};
for (const id of ["gratitude", "work-note"])
  $(id).oninput = () => {
    desk.noteDirty = true;
    $("note-status").textContent = "저장 전";
  };
window.addEventListener("beforeunload", (e) => {
  if (desk.noteDirty) {
    e.preventDefault();
    e.returnValue = "";
  }
});
$("daily").onsubmit = async (e) => {
  e.preventDefault();
  const form = e.currentTarget;
  Array.from(form.elements).forEach((c) => (c.disabled = true));
  try {
    await change({
      action: "save",
      kind: "note",
      date: desk.noteDate,
      gratitude: $("gratitude").value,
      work: $("work-note").value,
    });
    desk.noteDirty = false;
    $("note-status").textContent = "저장 완료";
  } catch (e) {
    $("note-status").textContent = e.message;
  } finally {
    Array.from(form.elements).forEach((c) => (c.disabled = false));
  }
};
const palette = [
  "#16775f",
  "#e8a94a",
  "#6386cb",
  "#a680bd",
  "#69afa9",
  "#d97765",
  "#96a54e",
  "#ac8776",
];
function drawBars(container, rows, limit = Infinity) {
  const data = byCategory(rows);
  container.replaceChildren();
  if (!data.length)
    container.append(emptyLine("이달에 기록한 지출이 없습니다."));
  for (const [category, total] of data.slice(0, limit)) {
    const label = node("div", null, "row bar-label");
    label.append(node("span", category), node("b", won(total)));
    const track = node("div", null, "meter"),
      bar = node("span");
    bar.style.width = (100 * total) / data[0][1] + "%";
    track.append(bar);
    container.append(label, track);
  }
}
function drawHistory(month) {
  const data = [];
  for (let i = 5; i >= 0; i--) {
    const d = new Date(month + "-01T00:00:00Z");
    d.setUTCMonth(d.getUTCMonth() - i);
    const key = d.toISOString().slice(0, 7);
    if (key < $("month").min) continue;
    const rows = monthly(desk.rows, key);
    const income = sumMoney(rows.filter((row) => row.kind === "income"));
    data.push({ key, income, expense: sumMoney(rows) - income });
  }
  const max = Math.max(1, ...data.map((d) => Math.max(d.income, d.expense)));
  $("cashflow").replaceChildren();
  for (const d of data) {
    const column = button("", "flow-col", () => {
      $("month").value = d.key;
      desk.tab = "history";
      renderLedger();
    });
    const bars = node("div", null, "flow-bars");
    for (const amount of [d.income, d.expense]) {
      const bar = node("span");
      bar.style.height = amount ? (100 * amount) / max + "%" : "2px";
      bars.append(bar);
    }
    column.title =
      d.key + " 수입 " + won(d.income) + " · 지출 " + won(d.expense);
    column.setAttribute("aria-label", column.title);
    column.setAttribute("aria-pressed", String(month === d.key));
    column.append(bars, node("small", d.key.slice(2).replace("-", ".")));
    $("cashflow").append(column);
  }
  const legend = node("div", null, "row");
  legend.append(node("small", "● 수입"), node("small", "● 지출"));
  $("cashflow").append(legend);
}
function drawFixedForecast(rules) {
  const forecast = fixedForecast(rules, desk.today);
  const entries = forecast.flatMap((d) => d.entries);
  const totals = new Map(byCategory(entries));
  const filter = $("fixed-category");
  const selected = filter.value;
  const categories = [...new Set(rules.map((r) => r.category))].sort((a, b) =>
    a.localeCompare(b, "ko"),
  );
  filter.replaceChildren(
    new Option("전체 카테고리", ""),
    ...categories.map((name) =>
      new Option(name + " · " + won(totals.get(name) || 0), name),
    ),
  );
  if (categories.includes(selected)) filter.value = selected;
  const matches = (r) => !filter.value || r.category === filter.value;
  const amounts = forecast.map((d) => sumMoney(d.entries.filter(matches)));
  const max = Math.max(1, ...amounts);
  $("forecast-total").textContent = won(sumMoney(entries.filter(matches)));
  const chart = $("forecast-bars");
  chart.replaceChildren();
  forecast.forEach(({ month }, i) => {
    const track = node("div", null, "meter");
    const bar = node("span");
    bar.style.width = (100 * amounts[i]) / max + "%";
    track.append(bar);
    chart.append(node("span", month.replace("-", ".")), track, node("b", won(amounts[i])));
  });
  return rules.filter(matches);
}
$("fixed-category").onchange = renderLedger;

function renderLedger() {
  const month = $("month").value || desk.today.slice(0, 7);
  const rows = monthly(desk.rows, month);
  const expenses = rows.filter((r) => r.kind !== "income");
  const income = sumMoney(rows) - sumMoney(expenses);
  const fixed = sumMoney(rows.filter((r) => r.kind === "fixed"));
  $("totals").replaceChildren();
  for (const [label, value] of [
    ["수입", income],
    ["지출", sumMoney(expenses)],
    ["수입 − 지출", income - sumMoney(expenses)],
    ["지출 중 고정비", fixed],
  ]) {
    const box = node("div");
    box.append(node("small", label), node("strong", won(value)));
    $("totals").append(box);
  }
  drawBars($("categories"), expenses);
  drawHistory(month);
  const allPositions = desk.rows
    .filter((r) => r.kind === "asset")
    .map(valueStock);
  const positions = allPositions.filter((r) => matchesAssetGroup(r.category));
  $("portfolio-title").textContent = groupLabels[activeGroup] || "전체 자산";
  showStockStatus(allPositions);
  const assets = positions.filter((r) => r.amount !== null);
  const total = sumMoney(assets);
  const debt = sumMoney(desk.rows.filter((r) => r.kind === "loan"));
  $("debt").textContent = won(debt);
  $("net").textContent = allPositions.some((r) => r.amount === null)
    ? "평가 대기"
    : won(sumMoney(allPositions) - debt);
  const pie = node("div", null, "pie"),
    legend = node("div", null, "legend");
  let percent = 0;
  const segments = [];
  const slices =
    activeGroup === "all"
      ? Object.entries(groupLabels)
          .map(([group, name]) => [
            name,
            sumMoney(assets.filter((r) => assetGroup(r.category) === group)),
            "var(--group-" + group + ")",
          ])
          .filter(([, amount]) => amount > 0)
      : byCategory(assets);
  slices.forEach(([name, amount, groupColor], i) => {
    const part = total ? (100 * amount) / total : 0,
      color = groupColor || palette[i % palette.length];
    segments.push(color + " " + percent + "% " + (percent + part) + "%");
    percent += part;
    const label = node("div", null, "row"),
      key = node("span", name + " " + part.toFixed(1) + "%");
    key.style.borderLeft = "8px solid " + color;
    label.append(key, node("b", won(amount)));
    legend.append(label);
  });
  if (segments.length)
    pie.style.background = "conic-gradient(" + segments.join(",") + ")";
  const caption = node("div");
  caption.append(
    node(
      "small",
      assets.length === positions.length ? "현재 평가액" : "확인된 평가액",
    ),
    node("b", positions.length && !assets.length ? "—" : won(total)),
  );
  pie.append(caption);
  if (!positions.length)
    legend.append(
      emptyLine("이 분류에 등록된 자산이 없습니다. ＋ 자산을 눌러 추가하세요."),
    );
  $("allocation").replaceChildren(pie, legend);
  const history = desk.tab === "history";
  $("history-controls").hidden = !history;
  for (const b of $("ledger-tabs").children)
    b.setAttribute("aria-pressed", String(b.dataset.tab === desk.tab));
  const type = $("filter-type").value,
    q = $("find-record").value.trim().toLowerCase();
  let items = history
    ? rows.filter(
        (r) =>
          (!type || (r.kind === "income" ? "income" : "expense") === type) &&
          (r.title + " " + r.category).toLowerCase().includes(q),
      )
    : desk.tab === "asset"
      ? allPositions.reverse()
      : desk.rows.filter((r) => r.kind === desk.tab).reverse();
  $("fixed-forecast").hidden = desk.tab !== "fixed";
  if (desk.tab === "fixed") items = drawFixedForecast(items);
  const records = $("records");
  records.replaceChildren();
  if (!history)
    records.append(
      emptyLine(
        desk.tab === "asset"
          ? "주식은 시세로, USD·EUR 잔액은 조회한 환율로 원화 평가합니다. 예금·채권·펀드 등은 항목을 눌러 평가액을 수정하세요."
          : desk.tab === "loan"
            ? "남은 원금을 입력하세요. 상환 후 잔액을 수정하고 완납 시 0원으로 표시할 수 있습니다. 월별 지출에는 별도로 기록하세요."
            : "목록에는 종료된 항목도 표시됩니다. 그래프에는 각 항목의 반복 기간만 반영됩니다.",
      ),
      button(
        {
          asset: "＋ 자산 등록",
          loan: "＋ 대출 등록",
          fixed: "＋ 고정 지출 등록",
        }[desk.tab],
        "outline",
        () => editRecord(desk.tab),
      ),
    );
  if (!items.length) records.append(emptyLine("표시할 내역이 없습니다."));
  for (const r of items) {
    const line = button("", "transaction", () => editRecord(r.kind, r));
    const info = node("div");
    info.append(
      node("b", r.title),
      node(
        "small",
        r.currency
          ? currencyDescription(r)
          : r.market
            ? stockDescription(r)
            : (r.displayDate || r.date) +
              " · " +
              r.category +
              (r.kind === "fixed"
                ? " · 고정 " +
                  (r.cycle ? r.cycle + "/" : "") +
                  r.months +
                  "개월"
                : ""),
      ),
    );
    line.append(
      info,
      node(
        "b",
        r.amount === null
          ? r.pending
            ? "조회 중"
            : "시세 미확인"
          : (r.kind === "income" ? "+ " : history ? "− " : "") + won(r.amount),
        r.kind,
      ),
      node("span", "수정"),
    );
    records.append(line);
  }
}
$("month").onchange = () => {
  if (!/^20\d{2}-(0[1-9]|1[0-2])$/.test($("month").value))
    $("month").value = desk.today.slice(0, 7);
  renderLedger();
};
for (const id of ["prev", "next"])
  $(id).onclick = () => {
    const month = $("month"),
      next = new Date(month.value + "-01T00:00:00Z");
    next.setUTCMonth(next.getUTCMonth() + (id === "prev" ? -1 : 1));
    const value = next.toISOString().slice(0, 7);
    if (value < month.min || value > month.max) return;
    month.value = value;
    desk.tab = "history";
    renderLedger();
  };
$("filter-type").onchange = renderLedger;
$("find-record").oninput = renderLedger;
$("ledger-tabs").onclick = (e) => {
  if (e.target.dataset.tab) {
    desk.tab = e.target.dataset.tab;
    renderLedger();
  }
};
const suggestions = {
  loan: [
    "주택담보대출",
    "전세대출",
    "신용대출",
    "학자금대출",
    "자동차대출",
    "기타",
  ],
  asset: [
    "현금",
    "예금",
    "주식",
    "펀드",
    "채권",
    "연금",
    "부동산",
    "토지",
    "차량",
    "기타",
  ],
};
function updateKind() {
  const kind = $("record-kind").value;
  $("record-amount").min = kind === "loan" ? "0" : "1";
  $("repeat").hidden = $("months").disabled = kind !== "fixed";
  $("day-label").textContent =
    kind === "fixed"
      ? "시작일"
      : kind === "loan"
        ? "잔액 기준일"
        : kind === "asset"
          ? "평가기준일"
          : "날짜";
  $("amount-label").textContent =
    kind === "fixed"
      ? "매월 금액 (원)"
      : kind === "asset"
        ? "현재 평가액 (원)"
        : kind === "loan"
          ? "남은 대출 원금 (원)"
          : "금액 (원)";
  const categories =
    desk.categories[kind === "fixed" ? "expense" : kind] ??
    new Set([
      ...suggestions[kind],
      ...desk.rows
        .filter((r) => r.kind === kind && !r.currency)
        .map((r) => r.category),
    ]);
  $("suggestions").replaceChildren(
    ...Array.from(categories, (x) => new Option(x, x)),
  );
  stockFields();
  $("scan").hidden = kind !== "expense" || !!desk.editId;
}
function editRecord(kind, record) {
  const form = $("record-form");
  form.reset();
  desk.editId = record?.id || "";
  $("record-error").textContent = $("ocr-status").textContent = "";
  $("editor-title").textContent = record ? "내역 수정" : "내역 추가";
  $("record-kind").value = kind;
  $("record-kind").disabled = !!record;
  const month =
    $("ledger").hidden || ["asset", "loan"].includes(kind)
      ? desk.today.slice(0, 7)
      : $("month").value;
  $("record-day").value =
    record?.date || (desk.today.startsWith(month) ? desk.today : month + "-01");
  $("asset-mode").value =
    record?.market ||
    record?.currency ||
    (!record && kind === "asset" && activeGroup === "foreign" ? "USD" : "");
  $("currency-balance").value = record?.balance ?? "";
  $("ticker").value = record?.ticker || "";
  $("quantity").value = record?.quantity ?? "";
  $("months").value = record?.months || 12;
  for (const field of ["title", "category", "amount"])
    $("record-" + field).value = record?.[field] ?? "";
  if (record?.currency) {
    $("record-category").value = "";
    $("record-amount").value = "";
  }
  if (!record && kind === "fixed" && desk.tab === "fixed")
    $("record-category").value = $("fixed-category").value;
  if (!record && kind === "asset")
    $("record-category").value =
      { property: "부동산", vehicle: "차량" }[activeGroup] || "";
  $("remove-record").hidden = !record;
  updateKind();
  $("editor").showModal();
}
$("record-kind").onchange = () => {
  $("record-category").value = "";
  updateKind();
};
$("new-record").onclick = () =>
  editRecord(desk.tab === "history" ? "expense" : desk.tab);
$("quick-expense").onclick = () => editRecord("expense");
$("new-loan").onclick = () => editRecord("loan");
$("asset-shortcuts").onclick = (event) => {
  if (event.target.matches("button"))
    $("record-category").value = event.target.textContent;
};
$("new-asset").onclick = () => editRecord("asset");
$("close-editor").onclick = () => $("editor").close();
async function saveRecord(remove) {
  const input = {
    action: remove ? "delete" : "save",
    id: desk.editId,
    kind: $("record-kind").value,
    date: $("record-day").value,
    amount: Number($("record-amount").value),
    months: Number($("months").value),
    title: $("record-title").value,
    category: $("record-category").value,
  };
  if (
    remove &&
    !confirm(
      input.kind === "fixed"
        ? "이 고정 지출의 전체 회차를 삭제할까요?"
        : "이 내역을 삭제할까요?",
    )
  )
    return;
  $("save-record").disabled =
    $("remove-record").disabled =
    $("close-editor").disabled =
      true;
  try {
    if (!remove && selectedCurrency()) {
      input.currency = selectedCurrency();
      input.balance = Number($("currency-balance").value);
      input.date = desk.today;
      await fetchRate(input.currency);
    } else if (!remove && selectedMarket()) {
      input.market = selectedMarket();
      input.ticker = $("ticker").value.trim();
      input.quantity = Number($("quantity").value);
      const old = desk.rows.find((r) => r.id === input.id);
      const same =
        old?.market === input.market &&
        stockKey(old.market, old.ticker) ===
          stockKey(input.market, input.ticker);
      await fetchStock(input.market, input.ticker);
      const r = valueStock(input);
      if (!r.quote && !same)
        throw new Error(
          "시세를 조회하지 못했습니다. 시장 및 티커를 확인하세요.",
        );
      if (
        !input.title.trim() ||
        (!same && old?.market && old.title === input.title)
      )
        input.title = (r.quote?.name || input.ticker).slice(0, 100);
      input.date = desk.today;
    }
    await change(input);
    if (!remove && input.kind === "asset" && activeGroup !== "all")
      selectAssetGroup(
        input.currency
          ? "foreign"
          : input.market
            ? "liquid"
            : assetGroup(input.category),
      );
    if (["asset", "loan"].includes(input.kind)) saveWealth();
    if (!remove) {
      if (!["asset", "loan"].includes(input.kind))
        $("month").value = input.date.slice(0, 7);
      desk.tab = ["asset", "loan"].includes(input.kind)
        ? input.kind
        : input.kind === "fixed" && desk.tab === "fixed"
          ? "fixed"
          : "history";
      if (desk.tab === "fixed" && $("fixed-category").value !== input.category)
        $("fixed-category").value = "";
      $("filter-type").value = $("find-record").value = "";
    }
    renderLedger();
    $("editor").close();
  } catch (e) {
    $("record-error").textContent = e.message;
  } finally {
    $("save-record").disabled =
      $("remove-record").disabled =
      $("close-editor").disabled =
        false;
  }
}
$("record-form").onsubmit = (e) => {
  e.preventDefault();
  saveRecord(false);
};
$("remove-record").onclick = () => saveRecord(true);
$("shoot").onclick = () => $("camera").click();
$("choose").onclick = () => $("photo").click();
async function scan(file) {
  if (!file) return;
  const form = $("record-form");
  const locked = Array.from(form.elements).filter(
    (e) => !e.disabled && e.id !== "close-editor",
  );
  locked.forEach((el) => (el.disabled = true));
  $("ocr-status").textContent = "영수증을 인식하고 있습니다…";
  const controller = new AbortController();
  const cancel = () => controller.abort();
  $("editor").addEventListener("close", cancel, { once: true });
  try {
    if (file.size > 25000000) throw new Error("25MB 이하의 사진을 선택하세요.");
    const image = await createImageBitmap(file, {
      imageOrientation: "from-image",
    });
    const scale = Math.min(1, 2000 / Math.max(image.width, image.height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(image.width * scale);
    canvas.height = Math.round(image.height * scale);
    canvas.getContext("2d").drawImage(image, 0, 0, canvas.width, canvas.height);
    image.close();
    const blob = await new Promise((resolve) =>
      canvas.toBlob(resolve, "image/jpeg", 0.86),
    );
    const data = new FormData();
    data.append("receipt", blob, "receipt.jpg");
    const response = await fetch("api/receipt.php", {
      method: "POST",
      headers: { "X-Receipt": "confirm" },
      body: data,
      signal: controller.signal,
    });
    if (response.status === 401) loginView();
    const fields = await response.json();
    if (!response.ok) throw new Error(fields.error);
    for (const key of ["title", "category", "amount"])
      $("record-" + key).value = fields[key] || "";
    $("record-day").value = fields.date || "";
    $("ocr-status").textContent =
      "결제일·금액·분류를 확인하고 빠진 정보를 입력한 후 저장하세요.";
  } catch (e) {
    $("ocr-status").textContent =
      e.name === "Error"
        ? e.message
        : "사진을 처리하지 못했습니다. 다른 사진을 선택하세요.";
  } finally {
    locked.forEach((el) => (el.disabled = false));
    $("editor").removeEventListener("close", cancel);
  }
}
for (const id of ["camera", "photo"])
  $(id).onchange = (e) => {
    scan(e.target.files[0]);
    e.target.value = "";
  };
api("session.php")
  .then((s) => (s.loggedIn ? start() : loginView()))
  .catch(report);
