"use strict";

const noteFields = { gratitude: $("gratitude"), work: $("work-note") };
let noteVersion = 0;
let previousNote = {};

function showNoteResult(field, item) {
  const link = $(field + "-page");
  link.hidden = !item.page;
  if (item.page)
    link.href = "https://www.notion.so/" + item.page.replaceAll("-", "");
  const box = $(field + "-sync");
  box.textContent =
    {
      synced: "✓ Notion 동기화 완료",
      pending: "사이트에 저장됨 · 저장 및 동기화로 전송",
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
        if (desk.noteBusy || desk.noteDirty) return;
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
  for (const el of $("daily").elements) el.disabled = busy;
}

async function syncNote(action, extra = {}) {
  const version = ++noteVersion;
  const date = desk.noteDate;
  try {
    const data = await api("notion.php", { action, date, ...extra });
    if (version !== noteVersion || !state.logged) return;
    if (!data.connected) {
      $("note-status").textContent =
        (action === "sync" ? "저장 완료 · " : "") + data.message;
      return;
    }
    let row = desk.rows.find((r) => r.kind === "note" && r.date === date);
    for (const [field, item] of Object.entries(data.notes)) {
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
    desk.noteDirty = true;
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
      work: noteFields.work.value,
      previous: previousNote,
    });
    const row = desk.rows.find(
      (r) => r.kind === "note" && r.date === desk.noteDate,
    );
    for (const [field, el] of Object.entries(noteFields))
      el.value = previousNote[field] = row[field];
    desk.noteDirty = false;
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
    if (result.connected && !desk.noteDirty && !desk.noteBusy) syncNote("pull");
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
    !desk.noteDirty &&
    !desk.noteBusy
  )
    syncNote("pull");
}, 300000);
