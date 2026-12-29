"use strict";

const noteFields = { gratitude: $("gratitude") };
let workVersion = 0;
let workKey = "";
function markDraft() {
  desk.noteDirty =
    $("gratitude").value !== previousNote.gratitude ||
    $("work-note").value !== "";
}
function noteHref(page) {
  return "https://www.notion.so/" + page.replaceAll("-", "");
}
let noteVersion = 0;
let previousNote = {};

function showNoteResult(field, item) {
  const link = $(field + "-page");
  link.hidden = !item.page;
  if (item.page) link.href = noteHref(item.page);
  const box = $(field + "-sync");
  box.textContent =
    {
      synced: "✓ Notion 동기화 완료",
      pending: "사이트에 저장됨 · 감사 저장으로 전송",
      error: item.message,
      conflict: "내용이 다릅니다. 유지할 내용을 선택하세요.",
    }[item.status] || "";
  if (item.status !== "conflict") return;
  const preview = node("details");
  preview.append(
    node("summary", "Notion 내용 확인"),
    node("p", item.remote || "(빈 문단)"),
  );
  box.append(preview);
  for (const [choice, title] of [
    ["local", "사이트 내용 유지"],
    ["remote", "Notion 내용 유지"],
  ]) {
    box.append(
      button(title, "outline", async () => {
        if (desk.noteBusy || $("gratitude").value !== previousNote.gratitude)
          return;
        if (
          !confirm(title + "를 선택하면 다른 쪽 본문을 덮어씁니다. 계속할까요?")
        )
          return;
        lockNote(true);
        try {
          await syncNote("resolve", {
            field,
            choice,
            local: previousNote[field],
            remote: item.remote,
          });
        } finally {
          lockNote(false);
        }
      }),
    );
  }
}

function lockNote(busy) {
  desk.noteBusy = busy;
  for (const form of [$("daily"), $("work-form")])
    for (const el of form.elements) el.disabled = busy;
  $("work-list").inert = busy;
  $("work-refresh").disabled = busy;
}

async function syncNote(action, extra = {}) {
  const version = ++noteVersion;
  const date = desk.noteDate;
  try {
    const data = await api("notion.php", {
      action,
      date,
      field: "gratitude",
      ...extra,
    });
    if (version !== noteVersion || !state.logged) return;
    if (!data.connected) {
      $("note-status").textContent =
        (action === "sync" ? "저장 완료 · " : "") + data.message;
      return;
    }
    let row = desk.rows.find((r) => r.kind === "note" && r.date === date);
    for (const [field, item] of Object.entries(data.notes)) {
      if (!noteFields[field]) continue;
      if (item.status === "synced") {
        if (!row) {
          row = { id: "note-" + date, kind: "note", date, ...previousNote };
          desk.rows.push(row);
        }
        row[field] = previousNote[field] = noteFields[field].value = item.value;
      }
      showNoteResult(field, item);
    }
    $("note-status").textContent = action === "sync" ? "사이트 저장 완료" : "";
  } catch (e) {
    if (version === noteVersion)
      $("note-status").textContent =
        (action === "sync" ? "사이트 저장 완료 · " : "") + e.message;
  }
}

function loadNote() {
  desk.noteDate = $("note-day").value;
  $("work-note").value = $("work-sync").textContent = "";
  showWorkPreview(false);
  workKey = "";
  $("work-list").replaceChildren();
  $("work-range").textContent = "";
  loadWork();
  const note = desk.rows.find(
    (r) => r.kind === "note" && r.date === desk.noteDate,
  );
  previousNote = {};
  for (const [field, el] of Object.entries(noteFields)) {
    el.value = previousNote[field] = note?.[field] || "";
    showNoteResult(field, {});
  }
  desk.noteDirty = false;
  $("note-status").textContent = "";
  syncNote("pull");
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
for (const el of Object.values(noteFields))
  el.oninput = () => {
    noteVersion++;
    markDraft();
    $("note-status").textContent = "저장 전";
    for (const field of Object.keys(noteFields))
      $(field + "-sync").replaceChildren();
  };
window.addEventListener("beforeunload", (e) => {
  if (desk.noteDirty) {
    e.preventDefault();
    e.returnValue = "";
  }
});
$("daily").onsubmit = async (e) => {
  e.preventDefault();
  if (desk.noteBusy) return;
  noteVersion++;
  lockNote(true);
  try {
    await change({
      action: "save",
      kind: "note",
      date: desk.noteDate,
      gratitude: noteFields.gratitude.value,
      field: "gratitude",
      previous: previousNote,
    });
    const row = desk.rows.find(
      (r) => r.kind === "note" && r.date === desk.noteDate,
    );
    for (const [field, el] of Object.entries(noteFields))
      el.value = previousNote[field] = row[field];
    markDraft();
    $("note-status").textContent = "사이트 저장 완료 · Notion 동기화 중…";
    await syncNote("sync");
  } catch (e) {
    $("note-status").textContent = e.message;
  } finally {
    lockNote(false);
  }
};
$("notion-check").onclick = async () => {
  $("notion-check").disabled = true;
  $("notion-result").textContent = "접근 권한 확인 중…";
  try {
    const result = await api("notion.php", { action: "check" });
    $("notion-result").textContent = result.message;
    if (result.connected) {
      loadWork();
      if (!desk.noteDirty && !desk.noteBusy) syncNote("pull");
    }
  } catch (e) {
    $("notion-result").textContent = e.message;
  } finally {
    $("notion-check").disabled = false;
  }
};
setInterval(() => {
  if (
    state.logged &&
    !document.hidden &&
    !$("home").hidden &&
    desk.noteDate &&
    !desk.noteBusy
  ) {
    loadWork();
    if (!desk.noteDirty) syncNote("pull");
  }
}, 300000);

function workRow(item) {
  const box = node("div", null, "work-row");
  const title = node("span", item.title, "work-title");
  const time = node("time", item.time?.slice(0, 5) || "기존");
  if (item.page) {
    const link = node("a");
    link.href = noteHref(item.page);
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    link.title = item.title + " · Notion에서 열기";
    link.append(title, node("span", "↗"));
    box.append(time, link);
  } else {
    const details = node("details");
    const summary = node("summary");
    summary.append(title);
    const body = node("div", null, "work-markdown");
    if (item.format === "markdown") renderWorkMarkdown(body, item.text);
    else body.append(node("p", item.text));
    details.append(summary, body);
    const retry = button("Notion에 전송", "chat-action", async () => {
      if (desk.noteBusy) return;
      lockNote(true);
      try {
        await sendWork(item);
      } finally {
        lockNote(false);
      }
    });
    box.append(time, details, retry);
  }
  return box;
}

async function loadWork() {
  const version = ++workVersion;
  const status = $("work-list-status");
  const list = $("work-list");
  status.textContent = "업무노트를 불러오는 중…";
  try {
    const data = await api("work-notes.php", {
      action: "list",
      date: desk.noteDate,
    });
    if (version !== workVersion || !state.logged) return;
    const short = (d) => d.slice(5).replace("-", ".");
    $("work-range").textContent =
      short(data.start) +
      " – " +
      short(data.date) +
      " · " +
      data.items.length +
      "건";
    status.textContent = data.message;
    list.replaceChildren();
    let day = "";
    for (const item of data.items) {
      if (item.date !== day) {
        day = item.date;
        list.append(
          node("h5", (day === desk.today ? "오늘 · " : "") + short(day)),
        );
      }
      list.append(workRow(item));
    }
    if (!day)
      list.append(node("p", "이 기간에 작성한 업무노트가 없습니다.", "muted"));
  } catch (e) {
    if (version === workVersion) status.textContent = e.message;
  }
}

async function sendWork(item) {
  const status = $("work-sync");
  status.textContent = "Notion에 전송 중…";
  try {
    if (item.legacy) {
      const data = await api("notion.php", {
        action: "sync",
        date: item.date,
        field: "work",
      });
      const work = data.notes?.work;
      if (work?.status !== "synced")
        throw new Error(
          work?.message ||
            data.message ||
            "기존 페이지와 내용이 다릅니다. Notion에서 확인하세요.",
        );
    } else {
      await api("work-notes.php", {
        action: "send",
        date: item.date,
        key: item.key,
      });
    }
    status.textContent = "✓ Notion에 저장했습니다.";
  } catch (e) {
    status.textContent = "사이트 저장 완료 · " + e.message;
  }
  loadWork();
}

initWorkEditor();
$("work-refresh").onclick = loadWork;
$("work-note").oninput = () => {
  workKey = "";
  markDraft();
  $("work-sync").textContent = "";
};
$("work-form").onsubmit = async (e) => {
  e.preventDefault();
  const input = $("work-note");
  if (desk.noteBusy || !input.value.trim()) return;
  lockNote(true);
  const date = desk.noteDate;
  try {
    workKey ||= Array.from(crypto.getRandomValues(new Uint8Array(16)), (v) =>
      v.toString(16).padStart(2, "0"),
    ).join("");
    $("work-sync").textContent = "저장 중…";
    const { key } = await api("work-notes.php", {
      action: "add",
      date,
      key: workKey,
      text: input.value,
      format: "markdown",
    });
    input.value = workKey = "";
    showWorkPreview(false);
    markDraft();
    await sendWork({ key, date });
  } catch (err) {
    $("work-sync").textContent = err.message;
  } finally {
    lockNote(false);
  }
};
