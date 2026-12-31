(function () {
  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase) ? CMS.config.apiBase : 'http://127.0.0.1:8001/api';
  var state = {
    allDocs: [],
    categories: [],
    activeCategory: '',
    staffUser: null
  };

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

  function formatSize(bytes) {
    var num = Number(bytes);
    if (!num || num <= 0) return '';
    if (num < 1024) return num + ' B';
    if (num < 1024 * 1024) return Math.round(num / 1024) + ' KB';
    return (num / (1024 * 1024)).toFixed(1) + ' MB';
  }

  function formatDate(iso) {
    if (!iso) return '';
    var d = new Date(String(iso).replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function fileExt(doc) {
    var name = String(doc.fileName || '');
    var idx = name.lastIndexOf('.');
    if (idx !== -1 && idx < name.length - 1) {
      return name.slice(idx + 1).toUpperCase().slice(0, 4);
    }
    var mime = String(doc.mimeType || '').toLowerCase();
    if (mime.indexOf('pdf') !== -1) return 'PDF';
    if (mime.indexOf('word') !== -1) return 'DOC';
    if (mime.indexOf('sheet') !== -1 || mime.indexOf('excel') !== -1) return 'XLS';
    return 'FILE';
  }

  function matchesDateRange(createdAt, range) {
    if (!range) return true;
    if (!createdAt) return false;
    var d = new Date(String(createdAt).replace(' ', 'T'));
    if (isNaN(d.getTime())) return false;
    var now = new Date();
    if (range === 'year') return d.getFullYear() === now.getFullYear();
    var days = parseInt(range, 10);
    if (!days) return true;
    var cutoff = new Date(now.getTime() - days * 86400000);
    return d >= cutoff;
  }

  function renderChips() {
    var box = document.getElementById('document-chips');
    while (box.firstChild) box.removeChild(box.firstChild);

    var items = [{ value: '', label: 'All' }].concat(state.categories);
    items.forEach(function (item) {
      var active = state.activeCategory === item.value;
      var btn = el('button', {
        type: 'button',
        class: 'resource-chip' + (active ? ' is-active' : ''),
        'aria-pressed': active ? 'true' : 'false',
        text: item.label
      });
      btn.addEventListener('click', function () {
        state.activeCategory = item.value;
        document.getElementById('document-category').value = item.value;
        renderChips();
        filterDocs();
      });
      box.appendChild(btn);
    });
  }

  function buildRow(doc) {
    var ext = fileExt(doc);
    var isPublic = String(doc.accessLevel || 'public').toLowerCase() === 'public';
    var canDownload = isPublic || Boolean(state.staffUser);
    var downloads = Number(doc.downloadCount || 0);
    var downloadLabel = downloads.toLocaleString('en-US') + (downloads === 1 ? ' download' : ' downloads');

    var metaParts = [
      doc.categoryName || 'Uncategorized',
      ext,
      formatSize(doc.fileSize),
      formatDate(doc.createdAt),
      downloadLabel
    ].filter(Boolean);
    if (!isPublic) metaParts.push('Staff only');

    var actionEl;
    if (canDownload) {
      actionEl = el('a', {
        class: 'resource-btn',
        href: doc.url ? (doc.url + (doc.url.indexOf('?') === -1 ? '?download=1' : '&download=1')) : '#',
        download: doc.fileName || '',
        'aria-disabled': doc.available === false ? 'true' : null,
        text: 'Download'
      });
      if (doc.available !== false) {
        actionEl.addEventListener('click', function () {
          doc.downloadCount = Number(doc.downloadCount || 0) + 1;
          setTimeout(filterDocs, 350);
        });
      }
    } else {
      actionEl = el('a', {
        class: 'resource-btn',
        href: 'staff-login.html?redirect=documents.html',
        text: 'Login to download'
      });
    }

    return el('article', { class: 'resource-item' }, [
      el('div', { class: 'resource-badge', 'aria-hidden': 'true', text: ext }),
      el('div', { class: 'resource-info' }, [
        el('h2', { class: 'resource-title', text: doc.title || doc.fileName || 'Untitled Document' }),
        el('p', { class: 'resource-meta', text: metaParts.join(' · ') })
      ]),
      actionEl
    ]);
  }

  function filterDocs() {
    var q = (document.getElementById('document-search').value || '').trim().toLowerCase();
    var cat = document.getElementById('document-category').value;
    var dateRange = document.getElementById('document-date').value;
    var terms = q ? q.split(/\s+/).filter(Boolean) : [];

    var filtered = state.allDocs.filter(function (doc) {
      if (cat && String(doc.categoryId || '') !== cat && String(doc.categoryName || '') !== cat) {
        return false;
      }
      if (!matchesDateRange(doc.createdAt, dateRange)) return false;
      if (!terms.length) return true;
      var hay = [doc.title, doc.fileName, doc.description, doc.categoryName].filter(Boolean).join(' ').toLowerCase();
      return terms.every(function (word) { return hay.indexOf(word) !== -1; });
    });

    renderList(filtered);
  }

  function renderList(list) {
    var box = document.getElementById('document-list');
    var empty = document.getElementById('document-empty');
    var emptyTitle = document.getElementById('document-empty-title');
    var emptyText = document.getElementById('document-empty-text');
    while (box.firstChild) box.removeChild(box.firstChild);

    if (!list.length) {
      empty.hidden = false;
      emptyTitle.textContent = state.allDocs.length ? 'No matching documents' : 'No documents published yet';
      emptyText.textContent = state.allDocs.length
        ? 'Try a different title, category, or upload date range.'
        : 'Official documents uploaded in the CMS will appear here automatically.';
      return;
    }

    empty.hidden = true;
    list.forEach(function (doc) {
      box.appendChild(buildRow(doc));
    });
  }

  function renderStaffBar() {
    var bar = document.getElementById('resource-staff-bar');
    var label = document.getElementById('resource-staff-label');
    if (!state.staffUser) {
      bar.hidden = true;
      return;
    }
    bar.hidden = false;
    label.textContent = 'Signed in as ' + (state.staffUser.fullName || state.staffUser.email || 'PSU Staff') + ' (staff-only downloads unlocked)';
  }

  function checkSession() {
    if (!window.CMS || !CMS.api) return Promise.resolve(null);
    return CMS.api.get('/auth/me')
      .then(function (res) { return res && res.user ? res.user : null; })
      .catch(function () { return null; });
  }

  function showError() {
    var box = document.getElementById('document-list');
    var empty = document.getElementById('document-empty');
    while (box.firstChild) box.removeChild(box.firstChild);
    empty.hidden = false;
    document.getElementById('document-empty-title').textContent = 'Unable to load documents';
    document.getElementById('document-empty-text').textContent = 'Make sure the Laravel API server is running and try refreshing the page.';
  }

  function init() {
    var form = document.getElementById('document-filter-form');
    var search = document.getElementById('document-search');
    var catSelect = document.getElementById('document-category');
    var dateSelect = document.getElementById('document-date');
    var logoutBtn = document.getElementById('resource-staff-logout');
    if (!form || !search || !catSelect || !dateSelect) return;

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      filterDocs();
    });
    search.addEventListener('input', filterDocs);
    catSelect.addEventListener('change', function () {
      state.activeCategory = catSelect.value;
      renderChips();
      filterDocs();
    });
    dateSelect.addEventListener('change', filterDocs);

    if (logoutBtn) {
      logoutBtn.addEventListener('click', function () {
        CMS.api.post('/auth/logout', {}).catch(function () {}).finally(function () {
          CMS.api.clearCsrf();
          state.staffUser = null;
          renderStaffBar();
          filterDocs();
        });
      });
    }

    var fetchJson = function (path) {
      return CMS.fetchAll(apiBase + path, { headers: { Accept: 'application/json' } }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      });
    };

    Promise.all([fetchJson('/public/documents'), fetchJson('/public/options'), checkSession()])
      .then(function (results) {
        state.allDocs = Array.isArray(results[0]) ? results[0] : [];
        var opts = results[1] || {};
        state.staffUser = results[2];

        var cats = (opts.documentCategories || []).map(function (c) {
          return { value: String(c.id), label: c.name };
        });
        if (!cats.length) {
          var seen = {};
          state.allDocs.forEach(function (d) {
            if (d.categoryName && !seen[d.categoryName]) {
              seen[d.categoryName] = true;
              cats.push({ value: d.categoryId ? String(d.categoryId) : d.categoryName, label: d.categoryName });
            }
          });
        }
        state.categories = cats;

        while (catSelect.firstChild) catSelect.removeChild(catSelect.firstChild);
        catSelect.appendChild(el('option', { value: '', text: 'All categories' }));
        state.categories.forEach(function (c) {
          catSelect.appendChild(el('option', { value: c.value, text: c.label }));
        });

        var params = new URLSearchParams(window.location.search);
        var qParam = params.get('q');
        var catParam = params.get('category');
        if (qParam) search.value = qParam;
        if (catParam) {
          state.activeCategory = catParam;
          catSelect.value = catParam;
        }
        renderStaffBar();
        renderChips();
        filterDocs();
      })
      .catch(showError);
  }

  document.addEventListener('DOMContentLoaded', init);
})();
