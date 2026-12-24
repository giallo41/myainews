"use strict";

// Keep a real link for mobile, modified clicks and blocked desktop popups.
function openWorkspaceLink(event) {
  const link = event.target.closest("a");
  if (
    !link ||
    event.ctrlKey ||
    event.metaKey ||
    event.shiftKey ||
    event.altKey ||
    !matchMedia("(min-width: 901px) and (pointer: fine)").matches
  )
    return;
  const width = Math.min(
    980,
    Math.max(560, Math.round(screen.availWidth * 0.43)),
  );
  const height = Math.max(500, screen.availHeight - 90);
  const popup = window.open(
    "about:blank",
    "_blank",
    "popup,width=" +
      width +
      ",height=" +
      height +
      ",left=" +
      Math.max(0, screen.availWidth - width) +
      ",top=40",
  );
  if (!popup) return;
  popup.opener = null;
  popup.location.replace(link.href);
  event.preventDefault();
}

function mountWorkspace(panel, reset, apiElements, loadModels) {
  const fragment = $("workspace-template").content.cloneNode(true);
  const web = fragment.querySelector(".workspace-web");
  const [webTab, apiTab] = fragment.querySelectorAll(".workspace-tabs button");
  const add = web.querySelector(".workspace-add");
  const status = web.querySelector(".workspace-status");
  const form = web.querySelector("form");
  const title = form.elements.namedItem("title");
  const address = form.elements.namedItem("url");
  const remove = form.querySelector(".workspace-remove");
  let editing = "",
    loaded = false;
  panel.insertBefore(fragment, apiElements[0]);

  function setMode(useApi) {
    web.hidden = useApi;
    for (const element of [reset, ...apiElements]) element.hidden = !useApi;
    webTab.setAttribute("aria-pressed", String(!useApi));
    apiTab.setAttribute("aria-pressed", String(useApi));
    if (useApi && !loaded) {
      loaded = true;
      loadModels();
    }
  }
  webTab.onclick = () => setMode(false);
  apiTab.onclick = () => setMode(true);
  setMode(false);
  web.onclick = openWorkspaceLink;

  function edit(item) {
    editing = item?.id || "";
    title.value = item?.title || "";
    address.value = item?.url || "";
    remove.hidden = !editing;
    form.hidden = false;
    add.hidden = true;
    status.textContent = "";
    title.focus();
  }
  function closeEditor() {
    form.hidden = true;
    add.hidden = false;
    status.textContent = "";
    add.focus({ preventScroll: true });
  }
  add.onclick = () => edit();
  form.querySelector(".chat-action").onclick = closeEditor;
  form.onkeydown = (e) => {
    if (e.key === "Escape" && !e.isComposing) closeEditor();
  };

  function draw(links) {
    for (const list of web.querySelectorAll("[data-links]")) {
      list.replaceChildren();
      for (const item of links.filter(
        (link) => link.kind === list.dataset.links,
      )) {
        const row = node("div", null, "workspace-item");
        const link = node("a", item.title);
        link.href = item.url;
        link.target = "_blank";
        link.rel = "noopener noreferrer";
        const change = button("편집", "chat-action", () => edit(item));
        change.setAttribute("aria-label", item.title + " 바로가기 편집");
        row.append(link, change);
        list.append(row);
      }
      if (!list.childElementCount)
        list.append(
          node(
            "p",
            list.dataset.links === "project"
              ? "자주 쓰는 프로젝트를 등록하세요."
              : "이어갈 대화를 등록하세요.",
            "muted",
          ),
        );
    }
  }

  async function request(body) {
    web.inert = true;
    status.textContent = body ? "저장 중…" : "바로가기 불러오는 중…";
    try {
      const result = await api("workspace.php", body);
      draw(result.links);
      status.textContent = "";
      if (body) closeEditor();
    } catch (err) {
      status.textContent = err.message;
      if (!body)
        status.append(button("다시 시도", "chat-action", () => request()));
    } finally {
      web.inert = false;
    }
  }
  form.onsubmit = (e) => {
    e.preventDefault();
    request({
      action: "save",
      id: editing,
      title: title.value,
      url: address.value,
    });
  };
  remove.onclick = () => {
    if (
      confirm(
        "대시보드에서 이 바로가기를 삭제할까요? ChatGPT 원본은 유지됩니다.",
      )
    )
      request({ action: "delete", id: editing });
  };
  request();
}
