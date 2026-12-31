"use strict";
const morning = (() => {
  const el = (id) => $("morning-" + id);
  let enabled = false, pending = false, version = 0, timer, checked, result;

  const foldKey = "morning.fold." + location.pathname;
  function folded(thread) {
    try { return sessionStorage.getItem(foldKey) === thread; }
    catch { return false; }
  }
  function expand(value) {
    el("toggle").setAttribute("aria-expanded", String(value));
    el("toggle").textContent = value ? "접기" : "펼치기";
    el("content").hidden = !value;
    $("morning").classList.toggle("compact", !value);
    if (result && !value)
      el("status").textContent = result.focus.map((f) => f.title).join("  ·  ") || result.summary;
    else el("status").textContent = "";
  }
  function options(show) {
    el("options").hidden = !show;
    el("config").setAttribute("aria-expanded", String(show));
  }
  function renderOverdue(tasks, year) {
    const list = el("overdue-list");
    if (!list) return; // A tab opened during deployment can still have the old HTML.
    const more = el("overdue-more");
    const limit = 3;
    list.replaceChildren();
    el("overdue").hidden = !tasks?.length;
    more.onclick = null;
    if (!tasks?.length) return;
    for (const { due, title } of tasks) {
      const item = node("li");
      const date = node("time", (due.startsWith(year) ? due.slice(5) : due).replaceAll("-", "/"));
      date.dateTime = due;
      item.append(date, node("span", title));
      list.append(item);
    }
    more.hidden = tasks.length <= limit;
    if (more.hidden) return;
    function showAll(expanded) {
      more.setAttribute("aria-expanded", String(expanded));
      more.textContent = expanded ? "목록 접기" : "나머지 " + (tasks.length - limit) + "건 보기";
      for (let i = limit; i < list.children.length; i++) list.children[i].hidden = !expanded;
    }
    showAll(false);
    more.onclick = () => showAll(more.getAttribute("aria-expanded") !== "true");
  }
  function render(data) {
    enabled = data.status !== "off";
    result = data.status === "ready" ? data : null;
    el("config").textContent = "자동 브리핑 설정";
    el("save").textContent = enabled ? "자동 브리핑 끄기" : "자동 브리핑 켜기";
    el("refresh").hidden = !enabled;
    el("refresh").textContent = result ? "↻ 다시 생성" : "지금 생성";
    el("toggle").hidden = el("thread").hidden = !result;
    el("used").textContent = result ? "이 브리핑에 사용한 모델 · " + data.model : "";
    el("time").textContent = result ? data.date.slice(11) + " 기준" : "";
    if (result && data.noteInfo) {
      const {weeks, count} = data.noteInfo;
      el("time").textContent += " · 최근 " + weeks + "주 업무노트 " + count + "건 반영";
    }
    $("morning").classList.toggle("inactive", !result);
    renderOverdue(result?.overdue, result?.date.slice(0, 4));
    if (!result) {
      el("content").hidden = true;
      el("thread").removeAttribute("href");
      for (const part of ["lead", "focus", "counts", "events", "follow", "warning"])
        el(part).replaceChildren();
      el("status").textContent = {
        off: "",
        early: "오전 5시부터 자동으로 생성합니다.",
        deleted: "오늘의 브리핑 대화가 삭제되었습니다.",
        empty: ["분석할 자료가 없습니다.", ...(data.warnings || [])].join(" "),
        failed: "생성에 실패했습니다. 연결을 확인하고 다시 시도하세요.",
      }[data.status];
      return;
    }
    el("thread").href = "#agent/" + data.thread;
    el("lead").textContent = data.summary;
    const list = el("focus");
    list.replaceChildren();
    for (const f of data.focus) {
      const li = node("li");
      const line = node("div");
      line.append(node("b", f.title));
      if (f.due) {
        const today = data.date.slice(0, 10);
        const label = f.due < today ? "기한 경과" : f.due === today ? "오늘" : f.due.slice(5).replace("-", "/");
        line.append(node("span", label + (f.time && f.due >= today ? " " + f.time : ""), f.due < today ? "late" : ""));
      }
      li.append(line, node("p", f.reason));
      list.append(li);
    }
    if (!data.focus.length) list.append(node("li", "추천할 업무가 없습니다."));
    const counts = el("counts");
    counts.replaceChildren();
    for (const [key, title] of [["late","기한 경과"],["today","오늘 마감"],["week","이번 주 미완료"]]) {
      const part = node("div");
      part.append(node("b", data.counts?.[key] ?? "–"), node("small", title));
      counts.append(part);
    }
    const related = el("related");
    related.hidden = !data.related?.length;
    related.replaceChildren();
    if (!related.hidden) {
      related.append(node("b", "추가 참고 자료 · " + data.related.length + "건"));
      for (const item of data.related) {
        const label = item.source === "news" ? "뉴스 요약" : "업무 일정";
        const a = node("a", label + " · " + item.title + " ↗");
        a.href = item.url;
        a.target = "_blank";
        a.rel = "noopener noreferrer";
        related.append(a);
      }
    }
    const events = el("events");
    events.replaceChildren();
    for (const event of data.events || []) {
      const row = node("p");
      row.append(node("b", event.time || "종일"), node("span", event.title));
      events.append(row);
    }
    if (!events.childElementCount)
      events.textContent = data.events ? "오늘은 등록된 업무 일정이 없습니다." : "일정 확인 불가";
    el("follow").hidden = !data.follow;
    el("follow").replaceChildren(node("b", "확인할 사항"), document.createTextNode(data.follow));
    el("warning").textContent = data.warnings.join(" ");
    expand(!folded(data.thread));
  }
  function period() {
    const now = new Date(Date.now() + 9 * 3600000);
    return now.toISOString().slice(0, 10) + (now.getUTCHours() < 5 ? "-early" : "");
  }
  async function open(action = "open") {
    if (!state.logged || document.hidden || $("home").hidden || pending) return;
    clearTimeout(timer);
    const token = ++version;
    if (checked?.slice(0,10) !== period().slice(0,10)) render({status:"off"});
    checked = period();
    pending = true;
    $("morning").hidden = false;
    el("save").disabled = el("refresh").disabled = el("toggle").disabled = true;
    el("status").textContent = "오늘의 업무를 확인하고 있습니다…";
    try {
      const data = await api("morning.php", {action, enabled: !enabled});
      if (token !== version) return;
      if (data.status === "busy") {
        checked = null;
        if (data.remaining)
          el("status").textContent = "업무노트 확인 중 · " + data.remaining + "건 남음";
        timer = setTimeout(() => open(), data.remaining ? 400 : 2500);
        return;
      }
      if (result && data.thread === result.thread && data.counts?.week === result.counts?.week &&
          Boolean(data.overdue) === Boolean(result.overdue)) {
        expand(!el("content").hidden);
        return;
      }
      render(data);
    } catch (e) {
      if (token === version) {
        if (!result && !enabled && action === "configure") render({status:"failed"});
        el("status").textContent = e.message;
      }
    } finally {
      if (token === version) {
        pending = false;
        el("save").disabled = el("refresh").disabled = el("toggle").disabled = false;
      }
    }
  }
  el("toggle").onclick = () => {
    expand(el("content").hidden);
    try {
      if (el("content").hidden) sessionStorage.setItem(foldKey, result.thread);
      else sessionStorage.removeItem(foldKey);
    } catch { /* Folding still works when storage is unavailable. */ }
  };
  el("config").onclick = () => options(el("options").hidden);
  el("save").onclick = () => {
    options(false);
    open("configure");
  };
  el("refresh").onclick = () => {
    if (confirm("최신 업무 자료로 브리핑을 생성할까요? 기존 대화는 유지됩니다. API 비용이 발생할 수 있습니다."))
      open("refresh");
  };
  const picker = $("brief-select");
  const weeks = $("brief-weeks");
  function showRange() {
    const days = Number(weeks.value) * 7;
    const today = weeks.dataset.today;
    $("brief-range").textContent = dayPlus(today, 1 - days) + " ~ " + today + " · 한국 시간";
  }
  weeks.onchange = () => {
    showRange();
    modelMessage("");
  };
  const modelMessage = (text, error = false) => resultMessage("brief-model", text, error);
  const currentModel = (name, span) => {
    $("brief-current").textContent = "현재 설정 · " + name + " · 최근 " + span + "주";
  };
  let modelVersion = 0;
  function modelBusy(busy) {
    $("brief-reload").disabled = busy;
    weeks.disabled = busy || !weeks.options.length;
    picker.disabled = busy || !picker.options.length;
    $("brief-test").disabled = $("brief-save").disabled =
      picker.disabled || !picker.selectedOptions.length || picker.selectedOptions[0].disabled;
  }
  async function loadModels(refresh = false) {
    const token = ++modelVersion;
    const pendingWeeks = refresh ? weeks.value : "";
    picker.replaceChildren();
    weeks.replaceChildren();
    $("brief-range").textContent = "";
    $("brief-current").textContent = "";
    modelBusy(true);
    modelMessage("OpenAI 모델 목록을 불러오는 중…");
    try {
      const data = await api("morning-model.php" + (refresh ? "?refresh=1" : ""));
      if (token !== modelVersion) return;
      const {models, selected, fallback} = data;
      currentModel(selected || fallback, data.noteWeeks);
      for (let i = 1; i <= data.maxWeeks; i++)
        weeks.add(new Option("최근 " + i + "주 (" + i * 7 + "일)", String(i)));
      weeks.dataset.today = data.today;
      weeks.value = pendingWeeks || String(data.noteWeeks);
      showRange();
      const inherit = new Option("요약용 OpenAI 모델 사용 · " + fallback, "");
      inherit.disabled = !models.includes(fallback);
      picker.add(inherit);
      for (const id of models) picker.add(new Option(id, id));
      const missing = !models.includes(selected || fallback);
      if (missing) picker.selectedIndex = -1;
      else picker.value = selected;
      modelMessage(missing ? "현재 모델이 목록에 없습니다. 다른 모델을 선택하세요." : "", missing);
    } catch (e) {
      if (token === modelVersion) modelMessage(e.message, true);
    } finally {
      if (token === modelVersion) modelBusy(false);
    }
  }
  async function applyModel(action) {
    const token = ++modelVersion;
    const testing = action === "test";
    const model = picker.value;
    modelBusy(true);
    modelMessage(testing ? "예시 브리핑을 확인하는 중…" : "저장 중…");
    try {
      const body = {action, model};
      if (!testing) body.noteWeeks = Number(weeks.value);
      const data = await api("morning-model.php", body);
      if (token !== modelVersion) return;
      if (testing) {
        modelMessage(data.model + " 응답 확인 완료. 선택을 적용하려면 저장하세요.");
      } else {
        currentModel(data.model, weeks.value);
        modelMessage("저장했습니다. 오늘 브리핑에도 적용하려면 대시보드에서 ‘지금 생성’ 또는 ‘다시 생성’을 누르세요.");
      }
    } catch (e) {
      if (token === modelVersion) modelMessage(e.message, true);
    } finally {
      if (token === modelVersion) modelBusy(false);
    }
  }
  picker.onchange = () => {
    modelBusy(false);
    modelMessage("");
  };
  $("brief-reload").onclick = () => loadModels(true);
  $("brief-test").onclick = () => applyModel("test");
  $("brief-model").onsubmit = (event) => {
    event.preventDefault();
    if (!$("brief-save").disabled) applyModel("save");
  };
  function reset() {
    modelVersion++;
    picker.replaceChildren();
    weeks.replaceChildren();
    $("brief-range").textContent = "";
    $("brief-current").textContent = "";
    clearTimeout(timer);
    version++;
    pending = false;
    checked = null;
    options(false);
    render({status:"off"});
    $("morning").hidden = true;
  }
  return {open, reset, loadModels, check() { if (checked !== period()) open(); }};
})();
