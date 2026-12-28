(function () {
  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase) ? CMS.config.apiBase : 'http://127.0.0.1:8001/api';
  var state = {
    query: '',
    activeType: 'all',
    items: []
  };

  var TYPES = [
    { key: 'all', label: 'All' },
    { key: 'news', label: 'News' },
    { key: 'announcements', label: 'Announcements' },
    { key: 'events', label: 'Events' },
    { key: 'faculty', label: 'Faculty & Staff' },
    { key: 'documents', label: 'Documents' }
  ];

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (key) {
        var val = attrs[key];
        if (val === null || val === undefined || val === false) return;
        if (key === 'text') node.textContent = String(val);
        else node.setAttribute(key, String(val));
      });
    }
    (children || []).forEach(function (child) {
      if (child) node.appendChild(child);
    });
    return node;
  }

  function stripHtml(html) {
    var div = document.createElement('div');
    div.innerHTML = '';
    return String(html || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  }

  function excerpt(text, max) {
    var clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (clean.length <= max) return clean;
    return clean.slice(0, max).replace(/\s+\S*$/, '') + '\u2026';
  }

  function normalizeResults(data) {
    var out = [];
    (data.news || []).forEach(function (n) {
      out.push({
        type: 'news',
        typeLabel: 'News',
        title: n.title || 'Untitled News',
        meta: [n.category, n.campus, window.CMS.ui.formatWithAgo(n.publishedAt)].filter(Boolean).join(' \u00B7 '),
        desc: excerpt(n.shortDescription || stripHtml(n.content), 170),
        href: '../news/news-details.php?id=' + encodeURIComponent(n.id),
        action: 'Read article'
      });
    });
    (data.announcements || []).forEach(function (a) {
      out.push({
        type: 'announcements',
        typeLabel: 'Announcement',
        title: a.title || 'Untitled Announcement',
        meta: [a.category, a.campus, window.CMS.ui.formatWithAgo(a.publishedAt)].filter(Boolean).join(' \u00B7 '),
        desc: excerpt(stripHtml(a.content), 170),
        href: '../announcements/announcement-details.php?id=' + encodeURIComponent(a.id),
        action: 'View announcement'
      });
    });
    (data.events || []).forEach(function (e) {
      out.push({
        type: 'events',
        typeLabel: 'Event',
        title: e.title || 'Untitled Event',
        meta: [e.categoryName, e.startDate, e.venue || e.campus].filter(Boolean).join(' \u00B7 '),
        desc: excerpt(e.description, 170),
        href: '../events/event-details.php?id=' + encodeURIComponent(e.id),
        action: 'View event'
      });
    });
    (data.faculty || []).forEach(function (f) {
      out.push({
        type: 'faculty',
        typeLabel: 'Faculty & Staff',
        title: f.name || 'Personnel Record',
        meta: [f.position, f.college || f.department, f.campus].filter(Boolean).join(' \u00B7 '),
        desc: excerpt(f.biography || f.email || '', 170),
        href: '../faculty/profile.html?id=' + encodeURIComponent(f.id),
        action: 'View profile'
      });
    });
    (data.documents || []).forEach(function (d) {
      out.push({
        type: 'documents',
        typeLabel: 'Document',
        title: d.title || d.fileName || 'Official Document',
        meta: [d.categoryName, d.accessLevel && d.accessLevel !== 'public' ? 'Staff only' : 'Public'].filter(Boolean).join(' \u00B7 '),
        desc: excerpt(d.description || d.fileName || '', 170),
        href: '../resources/documents.html?q=' + encodeURIComponent(d.title || d.fileName || ''),
        action: 'Open library'
      });
    });
    return out;
  }

  function renderChips() {
    var box = document.getElementById('search-chips');
    while (box.firstChild) box.removeChild(box.firstChild);
    TYPES.forEach(function (t) {
      var count = t.key === 'all'
        ? state.items.length
        : state.items.filter(function (it) { return it.type === t.key; }).length;
      var active = state.activeType === t.key;
      var btn = el('button', {
        type: 'button',
        class: 'search-chip' + (active ? ' is-active' : ''),
        'aria-pressed': active ? 'true' : 'false',
        text: t.label + ' (' + count + ')'
      });
      btn.addEventListener('click', function () {
        state.activeType = t.key;
        renderChips();
        renderResults();
      });
      box.appendChild(btn);
    });
  }

  function renderResults() {
    var box = document.getElementById('search-results');
    var empty = document.getElementById('search-empty');
    var summary = document.getElementById('search-summary');
    while (box.firstChild) box.removeChild(box.firstChild);

    var visible = state.activeType === 'all'
      ? state.items
      : state.items.filter(function (it) { return it.type === state.activeType; });

    summary.textContent = state.query
      ? (visible.length + (visible.length === 1 ? ' result' : ' results') + ' for "' + state.query + '"')
      : ('Showing ' + visible.length + ' recent entries across the university site.');

    if (!visible.length) {
      empty.hidden = false;
      document.getElementById('search-empty-title').textContent = state.query ? 'No results for "' + state.query + '"' : 'No content available yet';
      document.getElementById('search-empty-text').textContent = 'Try another keyword or switch to a different section tab above.';
      return;
    }

    empty.hidden = true;
    visible.forEach(function (item) {
      box.appendChild(el('a', { class: 'search-card', href: item.href }, [
        el('div', { class: 'search-card__body' }, [
          el('div', { class: 'search-card__top' }, [
            el('span', { class: 'search-card__badge', text: item.typeLabel }),
            item.meta ? el('span', { class: 'search-card__meta', text: item.meta }) : null
          ]),
          el('h2', { class: 'search-card__title', text: item.title }),
          item.desc ? el('p', { class: 'search-card__desc', text: item.desc }) : null
        ]),
        el('span', { class: 'search-card__arrow', text: item.action })
      ]));
    });
  }

  function runSearch(q) {
    state.query = String(q || '').trim();
    var url = new URL(window.location.href);
    if (state.query) url.searchParams.set('q', state.query);
    else url.searchParams.delete('q');
    try { window.history.replaceState(null, '', url.pathname + url.search); } catch (e) {}

    fetch(apiBase + '/public/search?q=' + encodeURIComponent(state.query), { headers: { Accept: 'application/json' } })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (data) {
        state.items = normalizeResults(data || {});
        renderChips();
        renderResults();
      })
      .catch(function () {
        state.items = [];
        renderChips();
        var empty = document.getElementById('search-empty');
        empty.hidden = false;
        document.getElementById('search-empty-title').textContent = 'Unable to load search results';
        document.getElementById('search-empty-text').textContent = 'Make sure the Laravel API server is running on port 8001 and try again.';
      });
  }

  function init() {
    var form = document.getElementById('search-page-form');
    var input = document.getElementById('search-page-input');
    if (!form || !input) return;

    var params = new URLSearchParams(window.location.search);
    var initial = params.get('q') || '';
    input.value = initial;

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      state.activeType = 'all';
      runSearch(input.value);
    });

    runSearch(initial);
  }

  document.addEventListener('DOMContentLoaded', init);
})();
