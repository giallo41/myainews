"use strict";
const planner = {
  remote: [],
  connected: null,
  month: "",
  busy: false,
  seq: 0,
  events: {},
  eventStart: "",
  today: "",
};
const priorities = ["", "낮음", "보통", "높음"];
const dayPlus = (day, n) =>
  new Date(Date.parse(day) + 86400000 * n).toISOString().slice(0, 10);
function resetTodos() {
  planner.seq++;
  Object.assign(planner, {
    remote: [],
    connected: null,
    month: "",
    events: {},
    eventStart: "",
    today: "",
  });
}
function todoItems() {
  const local = desk.rows
    .filter((r) => r.kind === "todo")
    .map((r) => ({ ...r, local: true, due_date: r.undated ? null : r.date }));
  return [...planner.remote, ...local].sort(
    (a, b) =>
      Number(a.done) - Number(b.done) ||
      (a.due_date || "").localeCompare(b.due_date || "") ||
      (a.due_time || "99").localeCompare(b.due_time || "99") ||
      b.priority - a.priority,
  );
}
function todoMessage(message) {
  $("todo-status").textContent = $("task-status").textContent = message;
}
async function loadTodos(afterSave = false) {
  if (!state.logged || (planner.busy && !afterSave)) return;
  const seq = ++planner.seq;
  if (planner.connected === null) todoMessage("할 일 확인 중…");
  try {
    const data = await api("todos.php");
    if (seq !== planner.seq || !state.logged) return;
    if (
      !planner.month ||
      (planner.today !== data.today &&
        planner.month === planner.today.slice(0, 7))
    )
      planner.month = data.today.slice(0, 7);
    planner.today = data.today;
    planner.connected = data.connected;
    planner.remote = data.items.map((t) => ({
      ...t,
      id: String(t.id),
      due_time: t.due_time?.slice(0, 5),
      done: !!t.done,
    }));
    todoMessage(
      data.connected
        ? "AST Plan 연결됨 · 30초마다 갱신"
        : "AST Plan 연결 전 · 이 사이트에만 저장됩니다.",
    );
    renderTodayTasks();
    if (location.hash === "#todo") renderPlanner();
  } catch (e) {
    if (seq === planner.seq)
      todoMessage((afterSave ? "저장은 완료했습니다. " : "") + e.message);
  }
}
function visibleTodos() {
  if (
    state.logged &&
    desk.today &&
    !document.hidden &&
    (!$("home").hidden || !$("todo").hidden) &&
    !$("todo-editor").open &&
    !planner.drag
  )
    loadTodos();
}
setInterval(visibleTodos, 30000);
document.addEventListener("visibilitychange", visibleTodos);
window.addEventListener("focus", visibleTodos);
$("sync-todos").onclick = () => {
  planner.eventStart = "";
  loadTodos();
};

async function writeTodo(item, fields, remove = false) {
  if (planner.connected === null)
    throw new Error("목록을 먼저 새로고침하세요.");
  if (item?.local || (!item && !planner.connected)) {
    const task = { ...item, ...fields };
    await change(
      remove
        ? { action: "delete", id: item.id }
        : {
            ...task,
            kind: "todo",
            action: "save",
            date: task.due_date || planner.today,
            undated: !task.due_date,
          },
    );
  } else {
    await api("todos.php", {
      action: remove ? "delete" : item ? "edit" : "create",
      id: item?.id,
      ...fields,
    });
  }
}
async function saveTodo(work) {
  if (planner.busy) return;
  planner.busy = true;
  const controls = document.querySelectorAll(
    "#todo-edit button,#todo-quick button,#task-form button",
  );
  controls.forEach((el) => (el.disabled = true));
  planner.seq++;
  $("todo-error").textContent = "";
  try {
    await work();
    await loadTodos(true);
  } catch (e) {
    if ($("todo-editor").open) $("todo-error").textContent = e.message;
    else todoMessage(e.message);
    renderTodayTasks();
    if (location.hash === "#todo") renderPlanner();
  } finally {
    controls.forEach((el) => (el.disabled = false));
    planner.busy = false;
  }
}
function taskCheck(task) {
  const check = node("input");
  check.type = "checkbox";
  check.checked = task.done;
  check.setAttribute("aria-label", task.title + " 완료");
  check.onchange = () => {
    const done = check.checked;
    if (planner.busy) {
      check.checked = task.done;
      return;
    }
    saveTodo(() => writeTodo(task, { done }));
  };
  return check;
}
function taskText(t) {
  return [
    t.due_time,
    t.title,
    t.local && planner.connected ? "(로컬)" : "",
    t.links?.length ? "↗" : "",
  ]
    .filter(Boolean)
    .join(" ");
}
function renderTodayTasks() {
  const items = todoItems().filter(
    (t) => t.due_date === (planner.today || desk.today),
  );
  const done = items.filter((t) => t.done).length;
  $("progress").textContent = done + " / " + items.length + " 완료";
  $("done").style.width =
    (items.length ? (100 * done) / items.length : 0) + "%";
  $("tasks").replaceChildren();
  for (const task of items) {
    const line = node("div", null, "row task"),
      label = node("label");
    label.append(taskCheck(task), node("span", taskText(task)));
    line.append(label);
    $("tasks").append(line);
  }
}
function quickTask(text) {
  let due_date = planner.today,
    due_time = null,
    priority = 0;
  const title = text
    .replace(
      /(?:^|\s)(오전|오후)?\s*([01]?\d|2[0-3])시(?:\s*([0-5]?\d)분)?(?=\s|$)/g,
      (_, period, h, m) => {
        const hour = period
          ? (Number(h) % 12) + (period === "오후" ? 12 : 0)
          : Number(h);
        return (
          " " +
          String(hour).padStart(2, "0") +
          ":" +
          String(m || 0).padStart(2, "0")
        );
      },
    )
    .replace(
      /(?:^|\s)(오늘|내일|\d{4}-\d\d-\d\d|(?:[01]?\d|2[0-3]):[0-5]\d|!(?:높음|보통|낮음))(?=\s|$)/g,
      (_, token) => {
        if (token.startsWith("!"))
          priority = priorities.indexOf(token.slice(1));
        else if (token.includes(":")) due_time = token.padStart(5, "0");
        else
          due_date =
            token === "오늘"
              ? planner.today
              : token === "내일"
                ? dayPlus(planner.today, 1)
                : token;
        return "";
      },
    )
    .trim();
  if (!title || title.length > 200)
    throw new Error("할 일 내용을 1~200자로 입력하세요.");
  return { title, due_date, due_time, priority };
}
for (const [form, id] of [
  ["task-form", "task-input"],
  ["todo-quick", "quick-title"],
]) {
  $(form).onsubmit = (e) => {
    e.preventDefault();
    saveTodo(async () => {
      const input = $(id);
      const lines = input.value
        .split(/\n/)
        .map((t) => t.trim())
        .filter(Boolean);
      if (!lines.length) throw new Error("할 일 내용을 입력하세요.");
      input.readOnly = true;
      try {
        while (lines.length) {
          const task =
            form === "task-form"
              ? { title: lines[0], due_date: planner.today }
              : quickTask(lines[0]);
          await writeTodo(null, task);
          if (form === "todo-quick") planner.month = task.due_date.slice(0, 7);
          lines.shift();
          input.value = lines.join("\n");
        }
      } finally {
        input.readOnly = false;
      }
    });
  };
}
$("task-input").onkeydown = (e) => {
  if (e.key === "Enter" && !e.shiftKey && !e.isComposing) {
    e.preventDefault();
    $("task-form").requestSubmit();
  }
};

function editTodo(task, date = planner.today) {
  planner.edit = task;
  $("todo-heading").textContent = task
    ? task.local
      ? "할 일 수정 · 로컬"
      : "할 일 수정"
    : "할 일 추가";
  $("todo-error").textContent = "";
  $("todo-title").value = task?.title || "";
  $("todo-url").value = "";
  $("todo-url-field").hidden = !planner.connected || !!task?.local;
  $("todo-title").maxLength = task?.local ? 300 : 200;
  $("todo-date").value = task ? task.due_date || "" : date;
  $("todo-time").value = task?.due_time || "";
  $("todo-time").disabled = !$("todo-date").value;
  $("todo-memo").value = task?.memo || "";
  $("todo-priority").value = task?.priority || 0;
  $("todo-done").checked = !!task?.done;
  $("todo-finished").hidden = $("todo-delete").hidden = !task;
  $("todo-links").replaceChildren();
  for (const link of task?.links || []) {
    const a = node(
      "a",
      (link.role === "result" ? "결과 · " : "") + link.label + " ↗",
    );
    a.href = link.url;
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    $("todo-links").append(a);
  }
  $("todo-editor").showModal();
  $("todo-title").focus();
}
$("todo-date").onchange = () => {
  $("todo-time").disabled = !$("todo-date").value;
};
$("add-todo").onclick = () => editTodo(null);
$("todo-close").onclick = () => $("todo-editor").close();
$("todo-edit").onsubmit = (e) => {
  e.preventDefault();
  saveTodo(async () => {
    const task = planner.edit;
    const due_date = $("todo-date").value || null;
    const fields = {
      title: $("todo-title").value.trim(),
      due_date,
      due_time: (due_date && $("todo-time").value) || null,
      priority: Number($("todo-priority").value),
      memo: $("todo-memo").value,
    };
    if (task) {
      fields.done = $("todo-done").checked;
      // Send only edits so a concurrent change to an unrelated field survives.
      for (const key of Object.keys(fields))
        if ((task[key] ?? null) === fields[key]) delete fields[key];
    }
    const url = $("todo-url").value.trim();
    if (url && !task) fields.url = url;
    if (Object.keys(fields).length) await writeTodo(task, fields);
    if (url && task && !task.local)
      await api("todos.php", {
        action: "link",
        id: task.id,
        url,
        result: $("todo-done").checked,
      });
    if (due_date) planner.month = due_date.slice(0, 7);
    $("todo-editor").close();
  });
};
$("todo-delete").onclick = () => {
  if (
    confirm(
      planner.edit.local
        ? "로컬 할 일을 삭제할까요?"
        : "AST Plan에서도 이 할 일을 삭제할까요?",
    )
  )
    saveTodo(async () => {
      await writeTodo(planner.edit, {}, true);
      $("todo-editor").close();
    });
};
function taskLine(t, compact = false) {
  const line = node(
    "div",
    null,
    "todo-item p" +
      (t.priority || 0) +
      (t.done ? " finished" : "") +
      (compact ? " chip" : ""),
  );
  const text = button("", "todo-name", () => editTodo(t));
  text.append(node("span", compact ? taskText(t) : t.title));
  text.title = taskText(t);
  if (!compact) {
    const info = [
      t.due_date !== planner.today ? t.due_date : "",
      t.due_time,
      priorities[t.priority],
      t.local && planner.connected ? "로컬" : "",
      t.memo ? "메모" : "",
      t.links?.length ? "연결 문서 ↗" : "",
    ].filter(Boolean);
    if (info.length) text.append(node("small", info.join(" · ")));
    if (t.done && !t.local && !t.links?.some((l) => l.role === "result"))
      text.append(node("small", "＋ 결과 연결", "todo-result"));
  }
  line.append(taskCheck(t), text);
  line.draggable = true;
  line.ondragstart = (e) => {
    planner.drag = t;
    e.dataTransfer.setData("text/plain", t.id);
  };
  line.ondragend = () => {
    planner.drag = null;
  };
  return line;
}
function todoList(id, list) {
  const box = $(id);
  box.replaceChildren(...list.map((t) => taskLine(t)));
  if (!list.length) box.append(emptyLine("없음"));
}
function renderPlanner() {
  if (!planner.today) return;
  const today = planner.today,
    month = planner.month,
    items = todoItems();
  const current = items.filter((t) => t.due_date === today),
    done = current.filter((t) => t.done).length;
  $("todo-count").textContent = done + " / " + current.length + " 완료";
  $("todo-progress").max = current.length || 1;
  $("todo-progress").value = done;
  const visible = items.filter((t) => !t.done || $("todo-show").checked);
  todoList(
    "todo-today",
    visible.filter((t) => t.due_date === today),
  );
  const late = items.filter((t) => !t.done && t.due_date && t.due_date < today);
  $("late-card").hidden = !late.length;
  todoList("todo-late", late);
  todoList(
    "todo-soon",
    items.filter(
      (t) => !t.done && t.due_date > today && t.due_date <= dayPlus(today, 7),
    ),
  );
  todoList(
    "todo-later",
    visible.filter((t) => !t.due_date),
  );
  const due = items.filter((t) => t.due_date?.startsWith(month));
  const count = due.filter((t) => t.done).length;
  $("todo-stats").textContent =
    "이달 마감 " +
    due.length +
    "개 · 완료 " +
    count +
    "개 · 남은 일 " +
    (due.length - count) +
    "개";
  $("todo-month").textContent =
    month.slice(0, 4) + "년 " + Number(month.slice(5)) + "월";
  const first = month + "-01",
    start = dayPlus(first, -new Date(first).getUTCDay());
  const grid = $("todo-grid");
  grid.replaceChildren();
  for (const name of "일월화수목금토") grid.append(node("b", name));
  const team = $("todo-events").checked;
  if (team && planner.eventStart !== start) loadTeam(start);
  for (let i = 0; i < 42; i++) {
    const date = dayPlus(start, i);
    if (i >= 28 && i % 7 === 0 && !date.startsWith(month)) break;
    const cell = node(
      "div",
      null,
      "todo-cell" +
        (date === today ? " now" : "") +
        (!date.startsWith(month) ? " outside" : ""),
    );
    const add = button(String(Number(date.slice(8))), "todo-day", () =>
      editTodo(null, date),
    );
    add.setAttribute("aria-label", date + " 할 일 추가");
    cell.append(add);
    cell.onclick = (e) => {
      if (e.target === cell) editTodo(null, date);
    };
    cell.ondragover = (e) => {
      if (planner.drag) {
        e.preventDefault();
        cell.classList.add("over");
      }
    };
    cell.ondragleave = () => cell.classList.remove("over");
    cell.ondrop = (e) => {
      e.preventDefault();
      cell.classList.remove("over");
      const task = planner.drag;
      planner.drag = null;
      if (task && task.due_date !== date)
        saveTodo(() => writeTodo(task, { due_date: date }));
    };
    if (team)
      for (const event of planner.events[date] || [])
        cell.append(
          node("div", [event.time, event.title].join(" "), "team-event"),
        );
    for (const t of visible.filter((t) => t.due_date === date))
      cell.append(taskLine(t, true));
    grid.append(cell);
  }
}
async function loadTeam(start) {
  planner.eventStart = start;
  planner.events = {};
  try {
    const result = await api("dashboard.php?feed=work&start=" + start);
    if (planner.eventStart === start && state.logged) {
      planner.events = result.data;
      renderPlanner();
    }
  } catch (e) {
    if (planner.eventStart !== start) return;
    $("todo-events").checked = false;
    planner.eventStart = "";
    todoMessage(e.message);
  }
}
$("todo-show").onchange = $("todo-events").onchange = renderPlanner;
$("todo-now").onclick = () => {
  planner.month = planner.today.slice(0, 7);
  renderPlanner();
};
for (const [id, step] of [
  ["todo-prev", -1],
  ["todo-next", 1],
])
  $(id).onclick = () => {
    if (!planner.month) return;
    const date = new Date(planner.month + "-01");
    date.setUTCMonth(date.getUTCMonth() + step);
    if (date.getUTCFullYear() >= 2000 && date.getUTCFullYear() < 2100)
      planner.month = date.toISOString().slice(0, 7);
    renderPlanner();
  };
