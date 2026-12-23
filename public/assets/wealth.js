"use strict";
let wealthData;
const wealthLabels = { gross: "전체 자산", debt: "대출 잔액", net: "순자산" };

function wealthRow(date, data) {
  const row = node("div", null, "wealth-row");
  row.append(node("span", date));
  for (const key of Object.keys(wealthLabels))
    row.append(node("span", data ? won(data[key]) : wealthLabels[key]));
  return row;
}

function drawWealth() {
  if (!wealthData) return;
  const { days, today, complete } = wealthData;
  const groups = wealthMonths(days, today, Number($("wealth-period").value));
  const content = $("wealth-content");
  content.replaceChildren();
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
  const metric = $("wealth-metric").value;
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
  const chart = node("div", null, "wealth-chart");
  const values = groups.map((group) => group[0][metric]);
  const low = Math.min(0, ...values),
    high = Math.max(0, ...values);
  const scale = 100 / (high - low || 1);
  const list = node("div", null, "wealth-list");
  list.append(wealthRow("기준일"));
  for (const [index, group] of groups.entries()) {
    const last = group[0],
      value = last[metric];
    const month = node("details");
    const heading = node("summary");
    heading.append(wealthRow(last.date, last));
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
      ["대출", last.loans],
    ]) {
      for (const [category, amount] of Object.entries(items)) {
        const line = node("div", null, "row");
        line.append(
          node("span", name + " · " + category),
          node("b", won(amount)),
        );
        composition.append(line);
      }
    }
    month.append(composition);
    if (group.length > 1) {
      month.append(node("small", "같은 달의 이전 기록"));
      for (const day of group.slice(1)) month.append(wealthRow(day.date, day));
    }
    list.append(month);
    const bar = button("", "wealth-bar", () => {
      month.open = true;
      heading.focus();
      month.scrollIntoView({ block: "nearest" });
    });
    bar.title = last.date + " · " + won(value);
    bar.setAttribute("aria-label", bar.title + " 상세 보기");
    const fill = node("span");
    fill.style.bottom = (Math.min(0, value) - low) * scale + "%";
    fill.style.height = Math.abs(value) * scale + "%";
    if (value < 0) fill.style.background = "#b75541";
    bar.append(fill);
    chart.prepend(bar);
  }
  chart.style.setProperty("--zero", -low * scale + "%");
  const dates = node("div", null, "row");
  dates.append(
    node("small", first.date.slice(0, 7)),
    node("small", latest.date.slice(0, 7)),
  );
  if (groups.length > 1) content.append(chart, dates);
  content.append(
    emptyLine("월별 마지막 기록 · 행을 눌러 구성과 일별 내역 확인"),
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
      drawWealth();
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
$("wealth-period").onchange = $("wealth-metric").onchange = drawWealth;
$("portfolio").onclick = (event) => {
  if (!event.target.closest("button")) $("open-wealth").click();
};
