"use strict";
let wealthData;
const groupLabels = {
  property: "부동산",
  vehicle: "차량",
  liquid: "유동자산",
  foreign: "외화자산",
};
const wealthLabels = {
  gross: "전체 자산",
  debt: "대출 잔액",
  net: "순자산",
  ...groupLabels,
};
let activeGroup = "all";

function matchesAssetGroup(category) {
  return activeGroup === "all" || assetGroup(category) === activeGroup;
}

function selectAssetGroup(group) {
  activeGroup = group;
  for (const tab of document.querySelectorAll("[data-asset-group]"))
    tab.setAttribute("aria-pressed", String(group === tab.dataset.assetGroup));
  $("wealth-metric").hidden = group !== "all";
  renderLedger();
  if ($("wealth").open) drawWealth();
}

for (const id of ["portfolio-groups", "wealth-groups"]) {
  for (const [group, label] of Object.entries({
    ...groupLabels,
    all: "전체",
  })) {
    const tab = button(label, "", () => selectAssetGroup(group));
    tab.dataset.assetGroup = group;
    tab.setAttribute("aria-pressed", String(group === activeGroup));
    $(id).append(tab);
  }
}

function wealthRow(date, data, columns) {
  const row = node("div", null, "wealth-row");
  row.append(node("span", date));
  if (columns.length === 4) row.classList.add("four");
  if (columns.length === 1) row.classList.add("single");
  for (const key of columns) {
    const cell = node("span", data ? won(data[key]) : wealthLabels[key]);
    cell.dataset.label = wealthLabels[key];
    row.append(cell);
  }
  return row;
}

function setWealthPeriod() {
  const count = Number($("wealth-period").value);
  if (!count || !wealthData) return;
  const months = wealthCalendar(wealthData.today);
  $("wealth-from").value = months.at(-count);
  $("wealth-to").value = months.at(-1);
  drawWealth();
}

function setupWealthRange() {
  const months = wealthCalendar(wealthData.today);
  for (const id of ["wealth-from", "wealth-to"]) {
    $(id).replaceChildren(
      ...months.map((m) => new Option(m.replace("-", "."), m)),
    );
    $(id).onchange = () => {
      $("wealth-period").value = "";
      drawWealth();
    };
  }
  $("wealth-period").value = "6";
  $("wealth-metric").value = "all";
  setWealthPeriod();
}

function wealthPlot(range, keys, details) {
  const plot = node("div", null, "wealth-plot");
  const legend = node("div", null, "wealth-legend");
  for (const key of keys) {
    const item = node("span", wealthLabels[key]);
    item.dataset.series = key;
    legend.append(item);
  }
  const values = range.flatMap(({ records }) =>
    records.length ? keys.map((key) => records[0][key]) : [],
  );
  const high = Math.max(0, ...values),
    low = Math.min(0, ...values);
  const target = (high - low || 1) / 4;
  const power = 10 ** Math.floor(Math.log10(target));
  const step = Math.max(
    1,
    [1, 2, 2.5, 5, 10].find((n) => n * power >= target) * power,
  );
  const min = Math.floor(low / step),
    max = Math.ceil(high / step) || (min ? 0 : 1);
  const scale = 100 / (max - min);
  const axis = node("div", null, "wealth-axis");
  const scroll = node("div", null, "wealth-scroll");
  const chart = node("div", null, "wealth-chart");
  const format = new Intl.NumberFormat("ko-KR", {
    notation: "compact",
    maximumFractionDigits: 2,
  });
  for (let i = min; i <= max; i++) {
    const label = node("span", format.format(i * step));
    label.style.top = (max - i) * scale + "%";
    axis.append(label);
  }
  chart.style.setProperty("--grid", scale + "%");
  chart.style.setProperty("--zero", -min * scale + "%");
  for (const { month, records } of range) {
    const last = records[0];
    const group = last
      ? button("", "wealth-group", () => {
          const detail = details.get(month);
          detail.open = true;
          detail.querySelector("summary").focus();
          detail.scrollIntoView({ block: "nearest" });
        })
      : node("div", null, "wealth-group");
    group.append(node("small", month.slice(2).replace("-", ".")));
    if (!last) {
      group.append(node("span", "—", "wealth-missing"));
      group.title = month + " 기록 없음";
    } else {
      group.title = [
        last.date,
        ...keys.map((k) => wealthLabels[k] + " " + won(last[k])),
      ].join(" · ");
      group.setAttribute("aria-label", group.title + " 상세 보기");
      for (const key of keys) {
        const value = last[key];
        const bar = node("span", null, "wealth-bar");
        bar.dataset.series = key;
        bar.style.bottom = (Math.min(0, value) / step - min) * scale + "%";
        bar.style.height = (Math.abs(value) / step) * scale + "%";
        group.append(bar);
      }
    }
    chart.append(group);
  }
  scroll.append(chart);
  plot.append(legend, axis, scroll);
  requestAnimationFrame(() => {
    scroll.scrollLeft = scroll.scrollWidth;
  });
  return plot;
}

function drawWealth() {
  if (!wealthData) return;
  const { days, today, complete } = wealthData;
  const from = $("wealth-from").value,
    to = $("wealth-to").value;
  const range = wealthRange(days, today, from, to);
  const groups = range
    .map((item) => item.records)
    .filter((group) => group.length)
    .reverse();
  const content = $("wealth-content");
  content.replaceChildren();
  if (from > to) {
    content.append(emptyLine("종료월을 시작월과 같거나 이후로 설정하세요."));
    return;
  }
  if (!complete)
    content.append(
      emptyLine("최신 평가액을 확인하지 못해 이전 기록만 표시합니다."),
    );
  if (!groups.length) {
    content.append(
      emptyLine(
        "이 기간에 기록이 없습니다. 자산이나 대출을 등록하면 기록이 시작됩니다.",
      ),
    );
    return;
  }
  const selected =
    activeGroup === "all" ? $("wealth-metric").value : activeGroup;
  const split = selected === "groups";
  const keys = split
    ? Object.keys(groupLabels)
    : selected === "all"
      ? ["gross", "net", "debt"]
      : [selected];
  const columns =
    split || activeGroup !== "all" ? keys : ["gross", "debt", "net"];
  const metric = split ? "gross" : selected === "all" ? "net" : selected;
  for (const group of groups)
    for (const day of group) Object.assign(day, assetTotals(day.assets));
  const latest = groups[0][0],
    first = groups.at(-1).at(-1);
  const diff = latest[metric] - first[metric];
  const summary = node("div", null, "wealth-summary");
  summary.append(
    node("small", latest.date + " 기준 · " + wealthLabels[metric]),
    node("strong", won(latest[metric])),
    node(
      "span",
      first === latest
        ? "첫 기록입니다. 다음 기록부터 변화를 비교할 수 있습니다."
        : first.date + " 대비 " + (diff > 0 ? "+" : "") + won(diff),
    ),
  );
  content.append(summary);
  const details = new Map();
  const list = node("div", null, "wealth-list");
  list.append(wealthRow("기준일", null, columns));
  for (const [index, group] of groups.entries()) {
    const last = group[0],
      value = last[metric];
    const month = node("details");
    const heading = node("summary");
    heading.append(wealthRow(last.date, last, columns));
    const previous = groups[index + 1]?.[0];
    if (previous) {
      const change = value - previous[metric];
      heading.append(
        node(
          "small",
          wealthLabels[metric] +
            " · " +
            previous.date.slice(0, 7) +
            " 대비 " +
            (change > 0 ? "+" : "") +
            won(change),
        ),
      );
    }
    month.append(heading);
    const composition = node("div", null, "wealth-composition");
    for (const [name, items] of [
      ["자산", last.assets],
      ["대출", activeGroup === "all" && !split ? last.loans : {}],
    ]) {
      for (const [category, amount] of Object.entries(items)) {
        if (name === "자산" && !matchesAssetGroup(category)) continue;
        const line = node("div", null, "row");
        line.append(
          node("span", name + " · " + category),
          node("b", won(amount)),
        );
        composition.append(line);
      }
    }
    if (!composition.childElementCount)
      composition.textContent =
        "해당 월의 마지막 기록에 등록된 항목이 없습니다.";
    month.append(composition);
    if (group.length > 1) {
      month.append(node("small", "같은 달의 이전 기록"));
      for (const day of group.slice(1))
        month.append(wealthRow(day.date, day, columns));
    }
    list.append(month);
    details.set(last.date.slice(0, 7), month);
  }
  content.append(wealthPlot(range, keys, details));
  content.append(
    emptyLine(
      "월별 마지막 기록(원) · — 기록 없음 · 월을 누르면 상세 내역이 열립니다.",
    ),
    list,
  );
}

let wealthRequest = 0;
async function saveWealth() {
  const request = ++wealthRequest;
  try {
    const data = await api(
      $("wealth").open ? "wealth.php" : "wealth.php?save=1",
      {},
    );
    if (request !== wealthRequest) return;
    if ($("wealth").open) {
      wealthData = data;
      setupWealthRange();
    }
  } catch (e) {
    if (request !== wealthRequest) return;
    if ($("wealth").open) $("wealth-content").textContent = e.message;
    else notice("자산은 저장했지만 일별 기록을 갱신하지 못했습니다.", true);
  }
}
$("open-wealth").onclick = () => {
  wealthData = null;
  $("wealth-content").textContent = "평가액을 확인하고 있습니다…";
  $("wealth").showModal();
  saveWealth();
};
$("close-wealth").onclick = () => $("wealth").close();
$("wealth-period").onchange = setWealthPeriod;
$("wealth-metric").onchange = drawWealth;
$("portfolio").onclick = (event) => {
  if (!event.target.closest("button, .asset-groups")) $("open-wealth").click();
};
