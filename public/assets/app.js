// AI News front end: date list, source filter, news list, Korean summary panel.
(function () {
  'use strict';

  const state = {
    date: null,
    dates: [],
    items: [],
    filter: 'all',
    query: '',
    selectedId: null,
  };

  const $ = (id) => document.getElementById(id);
  const el = {
    status: $('status'),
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
  };

  const SOURCE_LABEL = { email: '뉴스레터', arxiv: 'arXiv' };
  const WEEKDAYS = ['일', '월', '화', '수', '목', '금', '토'];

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

  // ---------- views ----------

  function showLogin() {
    el.appView.hidden = true;
    el.logout.hidden = true;
    el.loginView.hidden = false;
    el.status.textContent = '';
    el.password.focus();
  }

  function showApp() {
    el.loginView.hidden = true;
    el.appView.hidden = false;
    el.logout.hidden = false;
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

  function renderList() {
    const items = visibleItems();
    const counts = { all: state.items.length, email: 0, arxiv: 0 };
    state.items.forEach((item) => { counts[item.source] = (counts[item.source] || 0) + 1; });
    el.filters.querySelectorAll('.chip').forEach((chip) => {
      const key = chip.dataset.filter;
      chip.setAttribute('aria-pressed', String(key === state.filter));
      chip.textContent = { all: '전체', email: '뉴스레터', arxiv: 'arXiv 논문' }[key] + ' ' + counts[key];
    });

    el.listTitle.textContent = state.date ? formatDate(state.date, true) : '뉴스';
    el.empty.hidden = items.length > 0;
    el.list.replaceChildren(...items.map((item) => {
      const meta = [h('span', { class: 'badge ' + item.source, text: SOURCE_LABEL[item.source] || item.source })];
      if (item.sourceName && item.source === 'email') meta.push(h('span', { text: item.sourceName }));
      if (item.authors.length) {
        const more = item.authorCount > item.authors.length ? ` 외 ${item.authorCount - item.authors.length}명` : '';
        meta.push(h('span', { text: item.authors.slice(0, 3).join(', ') + more }));
      }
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

  function closeDetail() {
    state.selectedId = null;
    el.detail.hidden = true;
    el.layout.classList.remove('has-detail');
    renderList();
  }

  function detailHeader(item) {
    const meta = [h('span', { class: 'badge ' + item.source, text: SOURCE_LABEL[item.source] || item.source })];
    if (item.sourceName) meta.push(h('span', { text: item.sourceName }));
    if (item.authors.length) meta.push(h('span', { text: item.authors.join(', ') + (item.authorCount > item.authors.length ? ' 외' : '') }));
    return [
      h('div', { class: 'news-meta' }, meta),
      h('h2', { text: item.title }),
      item.url ? h('a', { class: 'original', href: item.url, target: '_blank', rel: 'noopener', text: '원문 보기 ↗' }) : null,
    ];
  }

  function renderSummary(item, summary) {
    const section = (title, list, className) => list && list.length
      ? [h('h3', { text: title }), h('ul', { class: className || null }, list.map((t) => h('li', { text: t })))]
      : [];
    const created = summary.createdAt ? new Date(summary.createdAt).toLocaleString('ko-KR') : '';
    el.detailBody.replaceChildren(
      ...detailHeader(item),
      h('h3', { text: '요약' }),
      h('p', { text: summary.summary }),
      ...section('핵심 포인트', summary.keyPoints),
      ...section('시사점 (Implication)', summary.implications),
      ...section('키워드', summary.keywords, 'keywords'),
      h('div', { class: 'summary-foot' }, [
        h('span', { text: [summary.model, created].filter(Boolean).join(' · ') }),
        h('button', { type: 'button', class: 'text-btn', text: '다시 요약', onclick: () => summarize(item, true) }),
      ]),
    );
  }

  async function summarize(item, refresh) {
    el.detailBody.replaceChildren(
      ...detailHeader(item),
      h('p', { class: 'loading', text: 'ChatGPT로 한글 요약을 만드는 중' }),
    );
    try {
      const summary = await api('summarize.php', { method: 'POST', body: { id: item.id, date: item.date, refresh: !!refresh } });
      if (state.selectedId !== item.id) return; // user moved on
      item.summarized = true;
      renderSummary(item, summary);
      renderList();
    } catch (err) {
      if (state.selectedId !== item.id) return;
      el.detailBody.replaceChildren(
        ...detailHeader(item),
        h('p', { class: 'error', text: err.message }),
        h('button', { type: 'button', class: 'primary-btn', text: '다시 시도', onclick: () => summarize(item, refresh) }),
      );
    }
  }

  function openItem(item) {
    state.selectedId = item.id;
    el.detail.hidden = false;
    el.layout.classList.add('has-detail');
    el.detail.scrollTop = 0;
    renderList();
    summarize(item, false);
  }

  // ---------- data ----------

  async function loadNews(date) {
    el.status.textContent = '불러오는 중…';
    try {
      const data = await api('news.php' + (date ? '?date=' + encodeURIComponent(date) : ''));
      state.date = data.date;
      state.dates = data.dates;
      state.items = data.items;
      if (!state.items.some((item) => item.id === state.selectedId)) closeDetail();
      renderStatus(data.status);
      renderDates();
      renderList();
      showApp();
    } catch (err) {
      el.status.textContent = err.message;
    }
  }

  // ---------- events ----------

  el.loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = el.loginForm.querySelector('button[type="submit"]');
    button.disabled = true;
    el.loginError.textContent = '';
    try {
      await api('login.php', { method: 'POST', body: { password: el.password.value } });
      el.password.value = '';
      await loadNews();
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
    .then((s) => (s.loggedIn ? loadNews() : showLogin()))
    .catch((err) => { el.status.textContent = err.message; });
})();
