"use strict";

const laneNames = ["상단", "왼쪽", "가운데", "오른쪽", "하단"];
const widgetNames = {
  markets: "지수·환율",
  agenda: "일정",
  tasks: "오늘 할 일",
  money: "이번 달 지출",
  memory: "AI Memory",
  news: "최근 뉴스·논문",
  scripture: "오늘의 묵상",
  notes: "오늘의 노트",
  gemini: "Gemini Agent",
  openai: "Open AI Agent",
};
const widgets = new Map(
  Array.from(document.querySelectorAll("#home [data-widget]"), (el) => [
    el.dataset.widget,
    el,
  ]),
);
let savedLayout, defaultLayout, draftLayout, dragging;

function showHomeSettings(home) {
  if (!home) return;
  $("memory-text").textContent = home.verse.text;
  $("memory-ref").textContent = home.verse.ref;
  defaultLayout = home.defaults;
  applyLayout(home.layout);
}

function applyLayout(layout) {
  if (JSON.stringify(savedLayout) === JSON.stringify(layout)) return;
  savedLayout = layout;
  layout.forEach((ids, index) => {
    const lane = $("lane-" + index);
    for (const id of ids) lane.append(widgets.get(id));
    lane.hidden = !ids.length;
  });
  const count = layout.slice(1, 4).filter((ids) => ids.length).length;
  $("home-columns").hidden = !count;
  $("home-columns").dataset.count = count;
}

function startLayout(layout) {
  draftLayout = layout.map((ids) => [...ids]);
  $("layout-status").textContent = "";
  drawLayout();
}

function moveWidget(id, index, before) {
  if (!widgets.has(id) || id === before) return;
  draftLayout = draftLayout.map((ids) => ids.filter((key) => key !== id));
  const destination = draftLayout[index];
  destination.splice(
    before ? destination.indexOf(before) : destination.length,
    0,
    id,
  );
  drawLayout();
  const row = document.querySelector('[data-tile="' + id + '"]');
  row.querySelector("select").focus({ preventScroll: true });
  row.scrollIntoView({ block: "nearest" });
  $("layout-status").textContent =
    widgetNames[id] +
    " · " +
    laneNames[index] +
    " " +
    (destination.indexOf(id) + 1) +
    "번째";
}

function drawLayout() {
  const board = $("layout-board");
  board.replaceChildren();
  draftLayout.forEach((ids, index) => {
    const zone = node("div", null, "layout-zone");
    zone.append(node("h3", laneNames[index]));
    if (!ids.length) zone.append(node("small", "여기에 놓기"));
    for (const [pos, id] of ids.entries()) {
      const tile = node("div", null, "layout-tile");
      tile.dataset.tile = id;
      tile.draggable = true;
      tile.ondragstart = (e) => {
        dragging = id;
        e.dataTransfer.setData("text/plain", id);
        e.dataTransfer.effectAllowed = "move";
      };
      tile.ondragend = clearDrag;
      const name = widgetNames[id];
      const select = node("select");
      select.setAttribute("aria-label", name + " 위치");
      laneNames.forEach((label, i) =>
        select.add(new Option(label, String(i), false, i === index)),
      );
      select.onchange = () => moveWidget(id, Number(select.value));
      tile.append(node("b", name), select);
      for (const step of [-1, 1]) {
        const up = step < 0;
        const action = button(up ? "↑" : "↓", "", () =>
          moveWidget(id, index, ids[up ? pos - 1 : pos + 2]),
        );
        action.setAttribute("aria-label", name + (up ? " 위로" : " 아래로"));
        action.disabled = up ? pos === 0 : pos === ids.length - 1;
        tile.append(action);
      }
      zone.append(tile);
    }
    zone.ondragover = (e) => {
      if (!dragging) return;
      e.preventDefault();
      clearHighlight();
      zone.classList.add("target");
      const tile = dropBefore(zone, e.clientY);
      if (tile) tile.classList.add("insert");
    };
    zone.ondrop = (e) => {
      e.preventDefault();
      const id = dragging;
      clearDrag();
      if (id) moveWidget(id, index, dropBefore(zone, e.clientY)?.dataset.tile);
    };
    board.append(zone);
  });
}
function dropBefore(zone, y) {
  return [...zone.querySelectorAll("[data-tile]")].find((el) => {
    const box = el.getBoundingClientRect();
    return y < box.top + box.height / 2;
  });
}
function clearHighlight() {
  for (const el of $("layout-board").querySelectorAll(".target,.insert"))
    el.classList.remove("target", "insert");
}
function clearDrag() {
  dragging = null;
  clearHighlight();
}
$("arrange").onclick = () => {
  if (!savedLayout) return;
  startLayout(savedLayout);
  $("layout-editor").showModal();
};
$("layout-reset").onclick = () => startLayout(defaultLayout);
$("layout-cancel").onclick = $("layout-close").onclick = () =>
  $("layout-editor").close();
$("layout-save").onclick = async () => {
  const editor = $("layout-editor");
  editor.inert = true;
  $("layout-status").textContent = "저장 중…";
  try {
    const result = await api("organizer.php", {
      action: "layout",
      layout: draftLayout,
    });
    applyLayout(result.layout);
    editor.close();
  } catch (e) {
    $("layout-status").textContent = e.message;
  } finally {
    editor.inert = false;
  }
};
