"use strict";

const chatPanels = document.querySelectorAll("#home .chat");

function resetChats() {
  for (const panel of chatPanels) panel.replaceChildren();
}
function startChats(providers) {
  for (const panel of chatPanels) {
    const provider = panel.dataset.widget;
    mountChat(panel, provider, providers[provider]);
  }
}

function mountChat(panel, provider, info) {
  const name = panel.getAttribute("aria-label");
  const path = "chat.php?provider=" + provider;
  const storageKey = "dashboard.chat.model." + provider;
  const header = node("div", null, "row");
  const title = node("h3", name);
  const icon = new Image(26, 26);
  icon.alt = "";
  icon.src = provider === "gemini" ? "assets/gemini.png" : "assets/chatgpt.png";
  title.prepend(icon);
  const reset = button("＋ 새 대화", "chat-action", clear);
  header.append(title, reset);

  const controls = node("div", null, "chat-model");
  const select = node("select");
  select.setAttribute("aria-label", name + " 채팅 모델");
  const reload = button("↻", "chat-action", () => loadModels(true));
  reload.title = name + " 모델 목록 갱신";
  reload.setAttribute("aria-label", reload.title);
  controls.append(select, reload);

  const log = node("div", null, "chat-log");
  log.setAttribute("role", "log");
  log.setAttribute("aria-label", name + " 대화");
  const form = node("form");
  const input = node("textarea");
  input.rows = 2;
  input.maxLength = 8000;
  input.placeholder = "업무 시키기";
  input.setAttribute("aria-label", name + "에게 업무 시키기");
  const status = node("small");
  status.setAttribute("role", "status");
  const send = node("button", "전송 ↑", "primary");
  send.type = "submit";
  const footer = node("div", null, "row");
  footer.append(status, send);
  form.append(input, footer);
  panel.replaceChildren(header, controls, log, form);

  let history = [];
  function clear() {
    history = [];
    input.value = "";
    log.replaceChildren(node("p", "새로고침하면 대화가 지워집니다.", "muted"));
    status.textContent = "메시지 전송 시 API 사용료 발생";
    reset.disabled = true;
    send.disabled = true;
  }
  clear();

  async function loadModels(refresh = false) {
    select.disabled = reload.disabled = send.disabled = true;
    const previous = select.value;
    select.replaceChildren(new Option("모델 확인 중…", ""));
    try {
      const data = await api(path + (refresh ? "&refresh=1" : ""));
      if (!header.isConnected) return;
      const models = data.models;
      let saved;
      try {
        saved = localStorage.getItem(storageKey);
      } catch {}
      const current = [previous, saved, data.preferred].find((id) =>
        models.includes(id),
      );
      select.replaceChildren(...models.map((id) => new Option(id, id)));
      if (current) select.value = current;
      else select.prepend(new Option("모델 선택", "", true, true));
      select.disabled = false;
      status.textContent = "메시지 전송 시 API 사용료 발생";
    } catch (e) {
      select.replaceChildren(new Option("모델 조회 실패", ""));
      status.textContent = e.message;
    } finally {
      reload.disabled = false;
      updateSend();
    }
  }
  function updateSend() {
    send.disabled = select.disabled || !select.value || !input.value.trim();
  }
  select.onchange = () => {
    try {
      localStorage.setItem(storageKey, select.value);
    } catch {}
    updateSend();
  };
  if (provider === "openai") {
    mountWorkspace(panel, reset, [controls, log, form], () => {
      if (info.configured) loadModels();
    });
  } else if (info.configured) loadModels();
  if (!info.configured) {
    select.disabled = reload.disabled = input.disabled = true;
    select.add(new Option("API 키 미설정", ""));
    status.textContent = name + " API 키를 서버에 등록하세요.";
  }
  input.oninput = updateSend;
  input.onkeydown = (e) => {
    if (e.key !== "Enter" || e.isComposing || e.keyCode === 229 || e.shiftKey)
      return;
    if (matchMedia("(pointer: coarse)").matches && !e.ctrlKey && !e.metaKey)
      return;
    e.preventDefault();
    if (!send.disabled) form.requestSubmit();
  };

  function bubble(text, model) {
    const item = node("div", null, model ? "chat-answer" : "chat-question");
    if (model) item.append(node("small", model));
    item.append(node("p", text));
    log.append(item);
    // Keep the start of a long answer visible without scrolling the dashboard.
    log.scrollTop =
      log.scrollHeight - Math.max(log.clientHeight, item.offsetHeight);
    return item;
  }

  form.onsubmit = async (e) => {
    e.preventDefault();
    if (send.disabled) return;
    const question = input.value.trim();
    const model = select.value;
    const messages = history.slice(-20);
    while (
      messages.length &&
      messages.join("").length + question.length > 32000
    )
      messages.splice(0, 2);
    messages.push(question);
    if (!history.length) log.replaceChildren();
    const pending = bubble(question);
    input.value = "";
    input.disabled =
      select.disabled =
      reload.disabled =
      reset.disabled =
      send.disabled =
        true;
    status.textContent = name + " 답변 작성 중…";
    try {
      const result = await api(path, { model, messages });
      if (!header.isConnected) return;
      history = [...messages, result.text];
      bubble(result.text, model);
      status.textContent = result.limited
        ? "출력 한도에 도달했습니다."
        : "최근 최대 10회 대화를 참고합니다.";
    } catch (err) {
      pending.remove();
      input.value = question;
      status.textContent = err.message;
    } finally {
      input.disabled = select.disabled = reload.disabled = false;
      reset.disabled = !history.length;
      updateSend();
    }
  };
}
