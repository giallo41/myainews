"use strict";

// No raw HTML, remote images or relative links in private note previews.
function renderWorkMarkdown(container, source) {
  if (!window.markdownit) {
    container.replaceChildren(
      Object.assign(document.createElement("pre"), { textContent: source }),
    );
    return;
  }
  const md = window.markdownit({ html: false, breaks: true }).disable("image");
  md.validateLink = (url) => /^https?:\/\//i.test(url);
  container.innerHTML = md.render(source);
  for (const link of container.querySelectorAll("a")) {
    link.target = "_blank";
    link.rel = "noopener noreferrer";
  }
  for (const li of container.querySelectorAll("li")) {
    // Blank lines in a Markdown list wrap each item in a paragraph.
    const first =
      li.firstElementChild?.matches("p") &&
      (li.firstChild === li.firstElementChild ||
        !li.firstChild.textContent.trim())
        ? li.firstElementChild.firstChild
        : li.firstChild;
    if (first?.nodeType !== Node.TEXT_NODE || !/^\[[ xX]\] /.test(first.data))
      continue;
    li.classList.add("work-task");
    const check = document.createElement("input");
    check.type = "checkbox";
    check.disabled = true;
    check.checked = first.data[1] !== " ";
    first.deleteData(0, 4);
    first.before(check);
  }
}

function showWorkPreview(preview) {
  const input = $("work-note");
  const output = $("work-preview");
  const toggle = $("work-toggle");
  input.hidden = preview;
  output.hidden = !preview;
  toggle.setAttribute("aria-expanded", String(preview));
  $("work-preview-label").hidden = !preview;
  toggle.textContent = preview ? "편집" : "미리보기";
  for (const tool of document.querySelectorAll(".work-tools [data-format]"))
    tool.hidden = preview;
  if (preview) {
    renderWorkMarkdown(output, input.value);
    output.scrollTop = 0;
  } else output.replaceChildren();
}

function formatWorkNote(input, format) {
  let start = input.selectionStart;
  let end = input.selectionEnd;
  const prefix = { heading: "## ", list: "- ", task: "- [ ] " }[format];
  let value;
  let selectFrom;
  let selectTo;
  if (prefix) {
    // Apply a line marker once to each selected line, preserving indentation.
    start = input.value.slice(0, start).lastIndexOf("\n") + 1;
    if (end > start && input.value[end - 1] === "\n") end--;
    const lines = input.value.slice(start, end).split("\n");
    const remove = lines.every((line) => line.trimStart().startsWith(prefix));
    value = lines
      .map((line) => {
        const text = line.trimStart();
        const indent = line.slice(0, line.length - text.length);
        return indent + (remove ? text.slice(prefix.length) : prefix + text);
      })
      .join("\n");
    selectFrom = selectTo = start + value.length;
  } else {
    const mark = format === "bold" ? "**" : "`";
    const selected = input.value.slice(start, end);
    value = mark + selected + mark;
    selectFrom = start + mark.length;
    selectTo = selectFrom + selected.length;
  }
  input.focus();
  if (input.value.length - (end - start) + value.length > input.maxLength) {
    $("work-sync").textContent =
      "서식을 포함해 8,000자까지 입력할 수 있습니다.";
    return;
  }
  input.setRangeText(value, start, end);
  input.setSelectionRange(selectFrom, selectTo);
  input.dispatchEvent(new Event("input", { bubbles: true }));
}

function initWorkEditor() {
  const input = $("work-note");
  $("work-toggle").onclick = () => {
    if (input.hidden) {
      showWorkPreview(false);
      input.focus();
    } else if (input.value.trim()) showWorkPreview(true);
    else {
      $("work-sync").textContent = "미리 볼 내용을 입력하세요.";
      input.focus();
    }
  };
  for (const tool of document.querySelectorAll(".work-tools [data-format]"))
    tool.onclick = () => formatWorkNote(input, tool.dataset.format);
  input.addEventListener("keydown", (event) => {
    if (
      !event.isComposing &&
      (event.metaKey || event.ctrlKey) &&
      event.key.toLowerCase() === "b"
    ) {
      event.preventDefault();
      formatWorkNote(input, "bold");
    }
  });
}
