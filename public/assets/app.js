// AI News front end: 7-day list (news + papers, recommended first), detail panel, settings page.
(function () {
  'use strict';

  // HTTPS only: the server can't redirect static pages, so the browser does it (local test servers excepted).
  if (location.protocol === 'http:' && !['localhost', '127.0.0.1', '[::1]'].includes(location.hostname)) {
    location.replace('https://' + location.host + location.pathname + location.search + location.hash);
    return;
  }

  const state = {
    range: null,      // {from, to}
    items: [],
    interests: null,  // {keywords, clickedItems, clicks, days}
    filter: 'all',
    sort: 'recommend',
    query: '',
    selectedId: null,
    settings: null,   // {settings, defaults, providers, outputFormat} from api/settings.php
    loaded: false,
  };

  const $ = (id) => document.getElementById(id);
  const el = {
    status: $('status'),
    settingsBtn: $('settings-btn'),
    logout: $('logout-btn'),
    loginView: $('login-view'),
    loginForm: $('login-form'),
    password: $('password'),
    loginError: $('login-error'),
    appView: $('app-view'),
    filters: $('filters'),
    sorts: $('sorts'),
    interests: $('interests'),
    search: $('search'),
    layout: document.querySelector('.layout'),
    listTitle: $('list-title'),
    list: $('news-list'),
    empty: $('empty'),
    detail: $('detail'),
    detailBody: $('detail-body'),
    detailClose: $('detail-close'),
    settingsView: $('settings-view'),
    settingsBack: $('settings-back'),
    settingsForm: $('settings-form'),
    promptPaper: $('prompt-paper'),
    promptNewsletter: $('prompt-newsletter'),
    senders: $('senders'),
    interestsReset: $('interests-reset'),
    interestsSummary: $('interests-summary'),
    interestsKeywords: $('interests-keywords'),
    interestsOpened: $('interests-opened'),
    outputFormat: $('output-format'),
    settingsMsg: $('settings-msg'),
  };

  const SOURCE_LABEL = { email: '뉴스', arxiv: '논문' };
  const FILTER_LABEL = { all: '전체', email: '뉴스', arxiv: '논문' };
  const RECOMMEND_TOP = 10;      // how many unread items get the 추천 mark
  const RECOMMEND_MIN = 0.05;    // below this similarity an item isn't recommended
  const WEEKDAYS = ['일', '월', '화', '수', '목', '금', '토'];
  const PROVIDERS = ['openai', 'gemini'];
  const PROVIDER_LABEL = { openai: 'ChatGPT', gemini: 'Gemini' };

  // ---------- API ----------

  async function api(path, options) {
    const opts = Object.assign({ credentials: 'same-origin', headers: {} }, options || {});
    if (opts.body && typeof opts.body !== 'string') {
      opts.body = JSON.stringify(opts.body);
      opts.headers['Content-Type'] = 'application/json';
    }
    const res = await fetch('api/' + path, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { /* non-JSON error page */ }
    if (res.status === 401 && path !== 'login.php') {
      showLogin();
      throw new Error('로그인이 필요합니다.');
    }
    if (!res.ok) {
      throw new Error((data && data.error) || '서버 오류 (HTTP ' + res.status + ')');
    }
    return data;
  }

  // ---------- helpers ----------

  function h(tag, attrs, children) {
    const node = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([key, value]) => {
      if (value === null || value === undefined || value === false) return;
      if (key === 'text') node.textContent = value;
      else if (key === 'class') node.className = value;
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else node.setAttribute(key, value === true ? '' : value);
    });
    (children || []).forEach((child) => {
      if (child) node.append(child);
    });
    return node;
  }

  function formatDate(iso, withWeekday) {
    const [y, m, d] = iso.split('-').map(Number);
    const weekday = WEEKDAYS[new Date(y, m - 1, d).getDay()];
    return withWeekday ? `${y}년 ${m}월 ${d}일 (${weekday})` : `${m}/${d} (${weekday})`;
  }

  function timeAgo(unixSeconds) {
    if (!unixSeconds) return null;
    const minutes = Math.round((Date.now() / 1000 - unixSeconds) / 60);
    if (minutes < 1) return '방금';
    if (minutes < 60) return minutes + '분 전';
    if (minutes < 60 * 24) return Math.round(minutes / 60) + '시간 전';
    return Math.round(minutes / 1440) + '일 전';
  }

  /** "Gemini · gemini-2.5-flash" for the default provider on the settings page. */
  function defaultModelLabel() {
    if (!state.settings) return '';
    const { provider, models } = state.settings.settings;
    return PROVIDER_LABEL[provider] + ' · ' + models[provider];
  }

  function defaultProviderMissingKey() {
    if (!state.settings) return false;
    const provider = state.settings.settings.provider;
    return !state.settings.providers[provider].configured;
  }

  // ---------- views / routing ----------

  function showLogin() {
    el.appView.hidden = true;
    el.settingsView.hidden = true;
    el.logout.hidden = true;
    el.settingsBtn.hidden = true;
    el.loginView.hidden = false;
    el.status.textContent = '';
    state.loaded = false;
    el.password.focus();
  }

  /** '#settings' shows the settings page, anything else the news. */
  async function route() {
    el.loginView.hidden = true;
    el.logout.hidden = false;
    el.settingsBtn.hidden = false;
    const onSettings = location.hash === '#settings';
    el.settingsView.hidden = !onSettings;
    el.appView.hidden = onSettings;
    el.settingsBtn.setAttribute('aria-pressed', String(onSettings));
    if (onSettings) {
      await openSettings();
    } else if (!state.loaded) {
      await loadNews();
    }
  }

  function renderStatus(status) {
    const parts = ['최근 7일'];
    const arxiv = timeAgo(status.arxivFetchedAt);
    parts.push('arXiv ' + (arxiv ? arxiv + ' 갱신' : '아직 가져오지 않음'));
    const email = timeAgo(status.emailIngestedAt);
    parts.push('뉴스 ' + (email ? email + ' 동기화' : '동기화 전'));
    if (status.arxivError) parts.push('arXiv 오류: ' + status.arxivError);
    el.status.textContent = parts.join(' · ');
  }

  function hasProfile() {
    return !!(state.interests && state.interests.clicks > 0);
  }

  function renderInterests() {
    const info = state.interests;
    if (!hasProfile()) {
      el.interests.replaceChildren(h('p', { class: 'hint', text: '항목을 열어 보면 제목·내용의 키워드가 최근 30일 동안 쌓여, 관심 있을 만한 항목을 위로 추천합니다.' }));
      return;
    }
    el.interests.replaceChildren(
      h('span', { class: 'interests-label', text: `관심 키워드 (최근 ${info.days}일, ${info.clickedItems}개 항목)` }),
      h('ul', { class: 'keywords' }, info.keywords.slice(0, 12).map((k) => h('li', { text: k.term }))),
    );
  }

  /** Newest first by publishedAt. */
  function byNewest(a, b) {
    return a.publishedAt < b.publishedAt ? 1 : a.publishedAt > b.publishedAt ? -1 : 0;
  }

  /**
   * 추천순: unread items by similarity to the click profile, then the rest newest first.
   * The top unread matches get the 추천 mark. Without clicks yet, the order is newest first.
   */
  function visibleItems() {
    const q = state.query.trim().toLowerCase();
    const items = state.items.filter((item) =>
      (state.filter === 'all' || item.source === state.filter) &&
      (!q || item.title.toLowerCase().includes(q)));
    const recommended = new Set();
    if (hasProfile()) {
      items.filter((item) => !item.read && item.score >= RECOMMEND_MIN)
        .sort((a, b) => b.score - a.score || byNewest(a, b))
        .slice(0, RECOMMEND_TOP)
        .forEach((item) => recommended.add(item.id));
    }
    items.forEach((item) => { item.recommended = recommended.has(item.id); });
    if (state.sort === 'recommend' && hasProfile()) {
      items.sort((a, b) => (a.read - b.read) || (b.score - a.score) || byNewest(a, b));
    } else {
      items.sort(byNewest);
    }
    return items;
  }

  function authorSummary(item) {
    if (!item.authors.length) return null;
    const more = item.authorCount > item.authors.length ? ` 외 ${item.authorCount - item.authors.length}명` : '';
    return item.authors.slice(0, 3).join(', ') + more;
  }

  // Observe titles only while the list can be seen. The server also deduplicates across tabs.
  const seenAt = new Map();
  const pending = new Map();
  let flushTimer;
  function flushViews() {
    clearTimeout(flushTimer);
    flushTimer = null;
    const rows = Array.from(pending.values());
    pending.clear();
    for (let i = 0; i < rows.length; i += 100) {
      const items = rows.slice(i, i + 100);
      api('views.php', { method: 'POST', body: { items }, keepalive: true })
        .catch(() => items.forEach(({ id }) => seenAt.delete(id)));
    }
  }

  const mobile = window.matchMedia('(max-width: 860px)');
  const observer = 'IntersectionObserver' in window ? new IntersectionObserver((entries) => {
    if (document.hidden || el.appView.hidden || (mobile.matches && !el.detail.hidden)) return;
    const now = Date.now();
    for (const entry of entries) {
      if (!entry.target.isConnected || entry.intersectionRatio < 0.5) continue;
      const { id, date } = entry.target.dataset;
      if (now - (seenAt.get(id) || 0) < 30 * 60 * 1000) continue;
      seenAt.set(id, now);
      pending.set(id, { id, date });
    }
    if (pending.size && !flushTimer) flushTimer = setTimeout(flushViews, 400);
  }, { threshold: 0.5 }) : null;

  function observeTitles() {
    if (!observer) return;
    observer.disconnect();
    if (!document.hidden && !(mobile.matches && !el.detail.hidden)) {
      el.list.querySelectorAll('.news-title').forEach((title) => observer.observe(title));
    }
  }
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) flushViews();
    observeTitles();
  });
  mobile.addEventListener('change', observeTitles);

  function renderList() {
    const items = visibleItems();
    const counts = { all: state.items.length, email: 0, arxiv: 0 };
    state.items.forEach((item) => { counts[item.source] = (counts[item.source] || 0) + 1; });
    el.filters.querySelectorAll('.chip').forEach((chip) => {
      const key = chip.dataset.filter;
      chip.setAttribute('aria-pressed', String(key === state.filter));
      chip.textContent = FILTER_LABEL[key] + ' ' + counts[key];
    });
    el.sorts.querySelectorAll('.chip').forEach((chip) => {
      chip.setAttribute('aria-pressed', String(chip.dataset.sort === state.sort));
    });

    const range = state.range ? ` (${formatDate(state.range.from, false)} ~ ${formatDate(state.range.to, false)})` : '';
    const order = state.sort === 'recommend' && hasProfile() ? '추천순' : '최신순';
    el.listTitle.textContent = `최근 7일${range} · ${order}`;
    el.empty.hidden = items.length > 0;
    el.list.replaceChildren(...items.map((item) => {
      const meta = [h('span', { class: 'badge ' + item.source, text: SOURCE_LABEL[item.source] || item.source })];
      if (item.recommended) meta.unshift(h('span', { class: 'badge rec', text: '추천' }));
      meta.push(h('span', { text: formatDate(item.date, false) }));
      if (item.sourceName && item.source === 'email') meta.push(h('span', { text: item.sourceName }));
      const authors = authorSummary(item);
      if (authors) meta.push(h('span', { text: authors }));
      if (item.recommended && item.matched.length) meta.push(h('span', { class: 'matched', text: '관심: ' + item.matched.join(', ') }));
      if (item.summarized) meta.push(h('span', { class: 'done', text: '요약됨' }));
      if (item.read) meta.push(h('span', { class: 'read-mark', text: '읽음' }));
      return h('li', {}, [
        h('button', {
          type: 'button',
          class: 'news-item' + (item.read ? ' is-read' : ''),
          'aria-current': item.id === state.selectedId ? 'true' : null,
          onclick: () => openItem(item),
        }, [
          h('span', { class: 'news-title', 'data-id': item.id, 'data-date': item.date, text: item.title }),
          h('span', { class: 'news-meta' }, meta),
        ]),
      ]);
    }));
    observeTitles();
  }

  // ---------- detail panel ----------

  function closeDetail() {
    state.selectedId = null;
    el.detail.hidden = true;
    el.layout.classList.remove('has-detail');
    renderList();
  }

  function detailHeader(item, detail) {
    const meta = [h('span', { class: 'badge ' + item.source, text: SOURCE_LABEL[item.source] || item.source })];
    if (item.sourceName) meta.push(h('span', { text: item.sourceName }));
    const links = [];
    if (item.url) {
      links.push(h('a', { class: 'original', href: item.url, target: '_blank', rel: 'noopener', text: item.source === 'arxiv' ? 'arXiv 페이지 ↗' : '원문 메일 (Gmail) ↗' }));
    }
    if (detail && detail.pdfUrl) links.push(h('a', { class: 'original', href: detail.pdfUrl, target: '_blank', rel: 'noopener', text: 'PDF ↗' }));
    if (detail && detail.details && detail.details.found) {
      links.push(h('a', { class: 'original', href: detail.details.url, target: '_blank', rel: 'noopener', text: 'HTML 본문 ↗' }));
    }
    const top = [h('div', { class: 'links' }, links)];
    if (detail) {
      // The full summary block sits at the bottom of a long panel; this button is always in view.
      top.push(h('button', {
        type: 'button',
        id: 'summary-jump',
        class: detail.summary ? 'secondary-btn' : 'primary-btn',
        text: detail.summary ? '번역·요약 보기 ↓' : '번역·요약',
        onclick: () => {
          const hasSummary = !!document.querySelector('#summary-area.summary-box');
          if (!hasSummary) summarize(item);
          const area = $('summary-area');
          if (area) area.scrollIntoView({ behavior: 'smooth', block: 'start' });
        },
      }));
    }
    return [
      h('div', { class: 'news-meta' }, meta),
      h('h2', { text: item.title }),
      h('div', { class: 'detail-actions' }, top),
    ];
  }

  function authorsSection(detail) {
    const d = detail.details || {};
    const nodes = [h('h3', { text: '저자 및 소속' })];
    if (d.found) {
      nodes.push(h('ul', { class: 'authors' }, d.authors.map((a) => h('li', {}, [
        h('div', { class: 'author-name', text: a.name }),
        ...a.lines.map((line) => h('div', { class: 'author-line', text: line })),
      ]))));
      if (d.notes && d.notes.length) {
        nodes.push(h('h3', { text: '소속 정보' }));
        nodes.push(h('ul', { class: 'authors' }, d.notes.map((n) => h('li', { class: 'author-line', text: n }))));
      }
    } else {
      if (detail.authors.length) {
        nodes.push(h('ul', { class: 'authors' }, detail.authors.map((name) => h('li', {}, [h('div', { class: 'author-name', text: name })]))));
      }
      nodes.push(h('p', { class: 'notice', text: (d.reason || '저자 소속 정보를 가져오지 못했습니다.') + ' 소속은 PDF에서 확인해 주세요.' }));
    }
    return nodes;
  }

  function summaryNodes(item, summary) {
    const section = (title, list, className) => list && list.length
      ? [h('h3', { text: title }), h('ul', { class: className || null }, list.map((t) => h('li', { text: t })))]
      : [];
    const created = summary.createdAt ? new Date(summary.createdAt).toLocaleString('ko-KR') : '';
    return h('div', { class: 'summary-box', id: 'summary-area' }, [
      h('h3', { text: '한국어 번역·요약' }),
      h('p', { text: summary.summary }),
      ...section('핵심 포인트', summary.keyPoints),
      ...section('시사점 (Implication)', summary.implications),
      ...section('키워드', summary.keywords, 'keywords'),
      h('div', { class: 'summary-foot' }, [
        h('span', { text: [PROVIDER_LABEL[summary.provider || 'openai'], summary.model, created].filter(Boolean).join(' · ') }),
        h('button', { type: 'button', class: 'secondary-btn', text: '다시 번역·요약', onclick: () => summarize(item) }),
      ]),
    ]);
  }

  function summaryCta(item, message, isError) {
    const label = defaultModelLabel();
    let text = message || `설정한 모델${label ? ' (' + label + ')' : ''}로 내용을 한국어로 번역해 요약합니다.`;
    if (!message && defaultProviderMissingKey()) {
      text += ' 이 모델의 API 키가 서버에 없어 요약이 실패합니다. 설정에서 다른 모델을 골라 주세요.';
    }
    return h('div', { class: 'summary-cta', id: 'summary-area' }, [
      h('p', { class: isError ? 'error' : null, text }),
      h('button', { type: 'button', class: 'primary-btn', text: isError ? '다시 시도' : '번역·요약', onclick: () => summarize(item) }),
    ]);
  }

  function replaceSummaryArea(node) {
    const area = $('summary-area');
    if (area) area.replaceWith(node);
  }

  async function summarize(item) {
    replaceSummaryArea(h('div', { class: 'summary-cta', id: 'summary-area' }, [
      h('p', { class: 'loading', text: `${defaultModelLabel() || '설정한 모델'}로 번역·요약하는 중` }),
    ]));
    try {
      const summary = await api('summarize.php', { method: 'POST', body: { id: item.id, date: item.date } });
      if (state.selectedId !== item.id) return; // user moved on
      item.summarized = true;
      replaceSummaryArea(summaryNodes(item, summary));
      const jump = $('summary-jump');
      if (jump) { jump.textContent = '번역·요약 보기 ↓'; jump.className = 'secondary-btn'; }
      renderList();
    } catch (err) {
      if (state.selectedId !== item.id) return;
      replaceSummaryArea(summaryCta(item, err.message, true));
    }
  }

  async function openItem(item) {
    state.selectedId = item.id;
    item.read = true; // the server records the click when the detail loads
    el.detail.hidden = false;
    el.layout.classList.add('has-detail');
    el.detail.scrollTop = 0;
    renderList();
    el.detailBody.replaceChildren(
      ...detailHeader(item, null),
      h('p', { class: 'loading', text: item.source === 'arxiv' ? '초록과 저자 정보를 불러오는 중' : '메일 내용을 불러오는 중' }),
    );
    let detail;
    try {
      detail = await api('item.php?id=' + encodeURIComponent(item.id) + '&date=' + encodeURIComponent(item.date));
    } catch (err) {
      if (state.selectedId !== item.id) return;
      el.detailBody.replaceChildren(...detailHeader(item, null), h('p', { class: 'error', text: err.message }));
      return;
    }
    if (state.selectedId !== item.id) return;

    const body = [...detailHeader(item, detail)];
    if (item.source === 'arxiv') {
      body.push(h('h3', { text: 'Abstract' }), h('p', { class: 'abstract', text: detail.abstract || '(초록 없음)' }));
      body.push(...authorsSection(detail));
    } else {
      body.push(h('h3', { text: '메일 내용' }), h('div', { class: 'preview', text: detail.preview || '(본문 없음)' }));
    }
    body.push(detail.summary ? summaryNodes(item, detail.summary) : summaryCta(item));
    el.detailBody.replaceChildren(...body);
  }

  // ---------- news data ----------

  async function loadNews() {
    el.status.textContent = '불러오는 중…';
    try {
      const data = await api('news.php');
      state.loaded = true;
      state.range = { from: data.from, to: data.to };
      state.items = data.items;
      state.interests = data.interests;
      if (!state.items.some((item) => item.id === state.selectedId)) closeDetail();
      renderStatus(data.status);
      renderInterests();
      renderList();
    } catch (err) {
      el.status.textContent = err.message;
    }
  }

  async function loadSettings() {
    state.settings = await api('settings.php');
    return state.settings;
  }

  // ---------- settings page ----------

  function providerInput(provider) { return $('provider-' + provider + '-radio'); }
  function modelInput(provider) { return $('model-' + provider); }

  function markSelectedProvider() {
    PROVIDERS.forEach((p) => $('provider-' + p).classList.toggle('selected', providerInput(p).checked));
  }

  function fillSettingsForm(data) {
    PROVIDERS.forEach((p) => {
      providerInput(p).checked = data.settings.provider === p;
      modelInput(p).value = data.settings.models[p];
      modelInput(p).placeholder = data.defaults.models[p];
      $('hint-' + p).textContent = '기본 모델: ' + data.defaults.models[p] + ' · 비워 두면 기본 모델을 사용합니다.';
      const status = $('key-' + p);
      const ok = data.providers[p].configured;
      status.textContent = ok ? 'API 키 설정됨' : 'API 키 없음';
      status.className = 'key-status ' + (ok ? 'ok' : 'missing');
    });
    markSelectedProvider();
    el.promptPaper.value = data.settings.prompts.paper;
    el.promptNewsletter.value = data.settings.prompts.newsletter;
    el.senders.value = data.settings.senders.join('\n');
    el.outputFormat.textContent = data.outputFormat;
  }

  function renderInterestsCard(data) {
    el.interestsSummary.textContent = data.clicks
      ? `최근 ${data.days}일 동안 ${data.clickedItems}개 항목을 ${data.clicks}번 열었습니다. 제목과 본문의 TF-IDF 유사도와 화면에 보인 항목의 키워드별 클릭률을 반영합니다.`
      : '아직 클릭 기록이 없습니다. 목록에서 항목을 열면 쌓입니다.';
    el.interestsKeywords.replaceChildren(...data.keywords.map((k) => h('li', { text: k.term, title: '가중치 ' + k.weight })));
    el.interestsOpened.replaceChildren(...data.opened.map((o) => h('li', {}, [
      h('span', { class: 'badge ' + o.source, text: SOURCE_LABEL[o.source] || o.source }),
      h('span', { text: ' ' + o.title }),
      h('span', { class: 'hint', text: ` · ${o.clicks}회 · ${timeAgo(o.lastAt)}` }),
    ])));
    el.interestsReset.disabled = !data.clicks && !data.hasViews;
  }

  async function loadInterestsCard(options) {
    try {
      renderInterestsCard(await api('interests.php', options));
    } catch (err) {
      el.interestsSummary.textContent = err.message;
    }
  }

  async function openSettings() {
    el.settingsMsg.textContent = '불러오는 중…';
    loadInterestsCard();
    try {
      fillSettingsForm(await loadSettings());
      const saved = state.settings.settings.updatedAt;
      el.settingsMsg.textContent = saved ? '마지막 저장: ' + new Date(saved * 1000).toLocaleString('ko-KR') : '아직 저장한 적 없음 (기본값 사용 중)';
    } catch (err) {
      el.settingsMsg.textContent = err.message;
    }
  }

  el.settingsForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = el.settingsForm.querySelector('button[type="submit"]');
    button.disabled = true;
    el.settingsMsg.textContent = '저장 중…';
    try {
      state.settings = await api('settings.php', {
        method: 'POST',
        body: {
          provider: PROVIDERS.find((p) => providerInput(p).checked) || 'openai',
          models: { openai: modelInput('openai').value.trim(), gemini: modelInput('gemini').value.trim() },
          prompts: { paper: el.promptPaper.value, newsletter: el.promptNewsletter.value },
          senders: el.senders.value.split(/[\s,]+/).map((s) => s.trim()).filter(Boolean),
        },
      });
      fillSettingsForm(state.settings);
      state.loaded = false; // the sender list changes what the news list shows
      el.settingsMsg.textContent = '저장했습니다. 다음 번역·요약과 Gmail 동기화부터 적용됩니다.';
    } catch (err) {
      el.settingsMsg.textContent = err.message;
    } finally {
      button.disabled = false;
    }
  });

  el.settingsForm.addEventListener('click', (event) => {
    const reset = event.target.closest('[data-reset]');
    if (!reset || !state.settings) return;
    const key = reset.dataset.reset;
    if (key === 'senders') el.senders.value = state.settings.defaults.senders.join('\n');
    else (key === 'paper' ? el.promptPaper : el.promptNewsletter).value = state.settings.defaults.prompts[key];
    el.settingsMsg.textContent = '기본값을 채웠습니다. 저장을 눌러야 적용됩니다.';
  });

  el.settingsForm.addEventListener('change', (event) => {
    if (event.target.name === 'provider') markSelectedProvider();
  });

  el.settingsForm.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-load-models]');
    if (!button) return;
    const provider = button.dataset.loadModels;
    const hint = $('hint-' + provider);
    button.disabled = true;
    hint.textContent = PROVIDER_LABEL[provider] + ' 모델 목록을 불러오는 중…';
    try {
      const data = await api('models.php?provider=' + provider + '&refresh=1');
      $('models-' + provider).replaceChildren(...data.models.map((id) => h('option', { value: id })));
      hint.textContent = `사용 가능한 모델 ${data.models.length}개를 불러왔습니다. 입력란을 눌러 고르세요.`;
      modelInput(provider).focus();
    } catch (err) {
      hint.textContent = err.message;
    } finally {
      button.disabled = false;
    }
  });

  // ---------- events ----------

  el.loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = el.loginForm.querySelector('button[type="submit"]');
    button.disabled = true;
    el.loginError.textContent = '';
    try {
      await api('login.php', { method: 'POST', body: { password: el.password.value } });
      el.password.value = '';
      loadSettings().catch(() => {});
      await route();
    } catch (err) {
      el.loginError.textContent = err.message;
    } finally {
      button.disabled = false;
    }
  });

  el.logout.addEventListener('click', async () => {
    try { await api('logout.php', { method: 'POST' }); } catch (e) { /* ignore */ }
    showLogin();
  });

  el.settingsBtn.addEventListener('click', () => {
    location.hash = location.hash === '#settings' ? '' : '#settings';
  });
  el.settingsBack.addEventListener('click', () => { location.hash = ''; });
  window.addEventListener('hashchange', () => { route(); });

  el.filters.addEventListener('click', (event) => {
    const chip = event.target.closest('.chip');
    if (!chip) return;
    state.filter = chip.dataset.filter;
    renderList();
  });

  el.sorts.addEventListener('click', (event) => {
    const chip = event.target.closest('.chip');
    if (!chip) return;
    state.sort = chip.dataset.sort;
    renderList();
  });

  el.interestsReset.addEventListener('click', async () => {
    if (!window.confirm('최근 30일 노출·클릭 기록을 모두 지울까요? 추천이 처음부터 다시 시작됩니다.')) return;
    pending.clear();
    seenAt.clear();
    el.interestsReset.disabled = true;
    await loadInterestsCard({ method: 'POST', body: { reset: true } });
    state.loaded = false;
  });

  el.search.addEventListener('input', () => {
    state.query = el.search.value;
    renderList();
  });

  el.detailClose.addEventListener('click', closeDetail);
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !el.detail.hidden) closeDetail();
  });

  // ---------- start ----------

  api('session.php')
    .then((s) => {
      if (!s.loggedIn) return showLogin();
      loadSettings().catch(() => {});
      return route();
    })
    .catch((err) => { el.status.textContent = err.message; });
})();
