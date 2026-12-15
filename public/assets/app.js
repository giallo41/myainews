// AI News front end: date list, source filter, news list, detail panel, settings page.
(function () {
  'use strict';

  // HTTPS only: the server can't redirect static pages, so the browser does it (local test servers excepted).
  if (location.protocol === 'http:' && !['localhost', '127.0.0.1', '[::1]'].includes(location.hostname)) {
    location.replace('https://' + location.host + location.pathname + location.search + location.hash);
    return;
  }

  const state = {
    date: null,
    dates: [],
    items: [],
    filter: 'all',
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
    dateList: $('date-list'),
    filters: $('filters'),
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
    outputFormat: $('output-format'),
    settingsMsg: $('settings-msg'),
  };

  const SOURCE_LABEL = { email: '뉴스레터', arxiv: 'arXiv' };
  const FILTER_LABEL = { all: '전체', email: '뉴스레터', arxiv: 'arXiv 논문' };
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
    const parts = [];
    const arxiv = timeAgo(status.arxivFetchedAt);
    parts.push('arXiv ' + (arxiv ? arxiv + ' 갱신' : '아직 가져오지 않음'));
    const email = timeAgo(status.emailIngestedAt);
    parts.push('뉴스레터 ' + (email ? email + ' 동기화' : '동기화 전'));
    if (status.arxivError) parts.push('arXiv 오류: ' + status.arxivError);
    el.status.textContent = parts.join(' · ');
  }

  function renderDates() {
    el.dateList.replaceChildren(...state.dates.map((d) => h('li', {}, [
      h('button', {
        type: 'button',
        class: 'date-btn',
        'aria-current': d.date === state.date ? 'date' : null,
        onclick: () => loadNews(d.date),
      }, [
        h('span', { class: 'day', text: formatDate(d.date, false) }),
        h('span', { class: 'count', text: d.count + '건' }),
      ]),
    ])));
  }

  function visibleItems() {
    const q = state.query.trim().toLowerCase();
    return state.items.filter((item) =>
      (state.filter === 'all' || item.source === state.filter) &&
      (!q || item.title.toLowerCase().includes(q)));
  }

  function authorSummary(item) {
    if (!item.authors.length) return null;
    const more = item.authorCount > item.authors.length ? ` 외 ${item.authorCount - item.authors.length}명` : '';
    return item.authors.slice(0, 3).join(', ') + more;
  }

  function renderList() {
    const items = visibleItems();
    const counts = { all: state.items.length, email: 0, arxiv: 0 };
    state.items.forEach((item) => { counts[item.source] = (counts[item.source] || 0) + 1; });
    el.filters.querySelectorAll('.chip').forEach((chip) => {
      const key = chip.dataset.filter;
      chip.setAttribute('aria-pressed', String(key === state.filter));
      chip.textContent = FILTER_LABEL[key] + ' ' + counts[key];
    });

    el.listTitle.textContent = state.date ? formatDate(state.date, true) : '뉴스';
    el.empty.hidden = items.length > 0;
    el.list.replaceChildren(...items.map((item) => {
      const meta = [h('span', { class: 'badge ' + item.source, text: SOURCE_LABEL[item.source] || item.source })];
      if (item.sourceName && item.source === 'email') meta.push(h('span', { text: item.sourceName }));
      const authors = authorSummary(item);
      if (authors) meta.push(h('span', { text: authors }));
      if (item.summarized) meta.push(h('span', { class: 'done', text: '요약됨' }));
      return h('li', {}, [
        h('button', {
          type: 'button',
          class: 'news-item',
          'aria-current': item.id === state.selectedId ? 'true' : null,
          onclick: () => openItem(item),
        }, [
          h('span', { class: 'news-title', text: item.title }),
          h('span', { class: 'news-meta' }, meta),
        ]),
      ]);
    }));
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
      links.push(h('a', { class: 'original', href: item.url, target: '_blank', rel: 'noopener', text: item.source === 'arxiv' ? 'arXiv 페이지 ↗' : '원문 메일 ↗' }));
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
        text: detail.summary ? '요약 보기 ↓' : '요약하기',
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
      h('h3', { text: '한글 요약' }),
      h('p', { text: summary.summary }),
      ...section('핵심 포인트', summary.keyPoints),
      ...section('시사점 (Implication)', summary.implications),
      ...section('키워드', summary.keywords, 'keywords'),
      h('div', { class: 'summary-foot' }, [
        h('span', { text: [PROVIDER_LABEL[summary.provider || 'openai'], summary.model, created].filter(Boolean).join(' · ') }),
        h('button', { type: 'button', class: 'secondary-btn', text: '다시 요약', onclick: () => summarize(item) }),
      ]),
    ]);
  }

  function summaryCta(item, message, isError) {
    const label = defaultModelLabel();
    let text = message || `기본 요약 모델${label ? ' (' + label + ')' : ''}로 한글 요약을 만듭니다.`;
    if (!message && defaultProviderMissingKey()) {
      text += ' 이 모델의 API 키가 서버에 없어 요약이 실패합니다. 설정에서 다른 모델을 골라 주세요.';
    }
    return h('div', { class: 'summary-cta', id: 'summary-area' }, [
      h('p', { class: isError ? 'error' : null, text }),
      h('button', { type: 'button', class: 'primary-btn', text: isError ? '다시 시도' : '요약하기', onclick: () => summarize(item) }),
    ]);
  }

  function replaceSummaryArea(node) {
    const area = $('summary-area');
    if (area) area.replaceWith(node);
  }

  async function summarize(item) {
    replaceSummaryArea(h('div', { class: 'summary-cta', id: 'summary-area' }, [
      h('p', { class: 'loading', text: `${defaultModelLabel() || '기본 모델'}로 한글 요약을 만드는 중` }),
    ]));
    try {
      const summary = await api('summarize.php', { method: 'POST', body: { id: item.id, date: item.date } });
      if (state.selectedId !== item.id) return; // user moved on
      item.summarized = true;
      replaceSummaryArea(summaryNodes(item, summary));
      const jump = $('summary-jump');
      if (jump) { jump.textContent = '요약 보기 ↓'; jump.className = 'secondary-btn'; }
      renderList();
    } catch (err) {
      if (state.selectedId !== item.id) return;
      replaceSummaryArea(summaryCta(item, err.message, true));
    }
  }

  async function openItem(item) {
    state.selectedId = item.id;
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
      body.push(...authorsSection(detail));
      body.push(h('h3', { text: 'Abstract' }), h('p', { class: 'abstract', text: detail.abstract || '(초록 없음)' }));
    } else {
      body.push(h('h3', { text: '본문 미리보기' }), h('div', { class: 'preview', text: detail.preview || '(본문 없음)' }));
    }
    body.push(detail.summary ? summaryNodes(item, detail.summary) : summaryCta(item));
    el.detailBody.replaceChildren(...body);
  }

  // ---------- news data ----------

  async function loadNews(date) {
    el.status.textContent = '불러오는 중…';
    try {
      const data = await api('news.php' + (date ? '?date=' + encodeURIComponent(date) : ''));
      state.loaded = true;
      state.date = data.date;
      state.dates = data.dates;
      state.items = data.items;
      if (!state.items.some((item) => item.id === state.selectedId)) closeDetail();
      renderStatus(data.status);
      renderDates();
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
    el.outputFormat.textContent = data.outputFormat;
  }

  async function openSettings() {
    el.settingsMsg.textContent = '불러오는 중…';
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
        },
      });
      fillSettingsForm(state.settings);
      el.settingsMsg.textContent = '저장했습니다. 다음 요약부터 적용됩니다.';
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
    (key === 'paper' ? el.promptPaper : el.promptNewsletter).value = state.settings.defaults.prompts[key];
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
