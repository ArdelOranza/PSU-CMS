(function () {
  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase) ? CMS.config.apiBase : 'http://127.0.0.1:8001/api';
  var state = { items: [] };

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
    var n = Number(bytes);
    if (!n || n <= 0) return '';
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
    return (n / (1024 * 1024)).toFixed(1) + ' MB';
  }

  function formatDate(iso) {
    if (!iso) return '';
    var d = new Date(String(iso).replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function formatExt(item) {
    var name = String(item.fileName || '');
    var idx = name.lastIndexOf('.');
    if (idx !== -1 && idx < name.length - 1) return name.slice(idx + 1).toUpperCase().slice(0, 4);
    var mime = String(item.mimeType || '').split('/').pop() || 'IMG';
    return mime.toUpperCase().slice(0, 4);
  }

  function openLightbox(item) {
    var lb = document.getElementById('media-lightbox');
    var img = document.getElementById('media-lightbox-img');
    var title = document.getElementById('media-lightbox-title');
    var meta = document.getElementById('media-lightbox-meta');
    var dl = document.getElementById('media-lightbox-download');
    img.src = item.url || '';
    img.alt = item.altText || item.title || item.fileName || '';
    title.textContent = item.title || item.fileName || 'Media asset';
    meta.textContent = [item.caption || item.description, formatExt(item), formatSize(item.fileSize), formatDate(item.createdAt)].filter(Boolean).join(' \u00B7 ');
    var dlUrl = item.url ? (item.url + (item.url.indexOf('?') === -1 ? '?download=1' : '&download=1')) : '#';
    dl.href = dlUrl;
    dl.setAttribute('download', item.fileName || '');
    if (item.available === false) dl.setAttribute('aria-disabled', 'true'); else dl.removeAttribute('aria-disabled');
    lb.hidden = false;
  }

  function closeLightbox() {
    var lb = document.getElementById('media-lightbox');
    if (lb) lb.hidden = true;
  }

  function buildCard(item) {
    var isImage = String(item.mimeType || '').indexOf('image/') === 0 && item.url;
    var thumb;
    if (isImage) {
      thumb = el('button', { type: 'button', class: 'media-thumb', 'aria-label': 'Preview ' + (item.title || item.fileName || 'image') }, [
        el('img', { src: item.url, alt: item.altText || item.title || '', loading: 'lazy' })
      ]);
      thumb.addEventListener('click', function () { openLightbox(item); });
    } else {
      thumb = el('div', { class: 'media-thumb media-thumb--placeholder', 'aria-hidden': 'true' }, [
        el('span', { class: 'resource-badge', text: formatExt(item) })
      ]);
    }

    var metaText = [formatExt(item), formatSize(item.fileSize), formatDate(item.createdAt)].filter(Boolean).join(' \u00B7 ');
    return el('article', { class: 'media-card' }, [
      thumb,
      el('div', { class: 'media-card__body' }, [
        el('h2', { class: 'media-card__title', text: item.title || item.fileName || 'Untitled Media' }),
        item.caption ? el('p', { class: 'media-card__caption', text: item.caption }) : null,
        el('p', { class: 'media-card__meta', text: metaText }),
        el('div', { class: 'media-card__actions' }, [
          isImage ? (function () {
            var b = el('button', { type: 'button', class: 'resource-btn media-btn-sm', text: 'Preview' });
            b.addEventListener('click', function () { openLightbox(item); });
            return b;
          })() : null,
          el('a', { class: 'resource-btn media-btn-sm', href: item.url ? (item.url + (item.url.indexOf('?') === -1 ? '?download=1' : '&download=1')) : '#', download: item.fileName || '', 'aria-disabled': item.available === false ? 'true' : null, text: 'Download' })
        ])
      ])
    ]);
  }

  function filterMedia() {
    var q = (document.getElementById('media-search').value || '').trim().toLowerCase();
    var mime = document.getElementById('media-type').value;
    var terms = q ? q.split(/\s+/).filter(Boolean) : [];

    var visible = state.items.filter(function (item) {
      if (mime && String(item.mimeType || '').toLowerCase() !== mime) return false;
      if (!terms.length) return true;
      var hay = [item.title, item.fileName, item.caption, item.description, item.altText].filter(Boolean).join(' ').toLowerCase();
      return terms.every(function (w) { return hay.indexOf(w) !== -1; });
    });

    var grid = document.getElementById('media-grid');
    var empty = document.getElementById('media-empty');
    while (grid.firstChild) grid.removeChild(grid.firstChild);

    if (!visible.length) {
      empty.hidden = false;
      document.getElementById('media-empty-title').textContent = state.items.length ? 'No matching media items' : 'No media uploaded yet';
      document.getElementById('media-empty-text').textContent = state.items.length
        ? 'Try a different keyword or reset the format filter.'
        : 'Images uploaded in the CMS Media Library will appear here automatically.';
      return;
    }

    empty.hidden = true;
    visible.forEach(function (item) { grid.appendChild(buildCard(item)); });
  }

  function init() {
    var form = document.getElementById('media-filter-form');
    var search = document.getElementById('media-search');
    var typeSelect = document.getElementById('media-type');
    if (!form || !search || !typeSelect) return;

    form.addEventListener('submit', function (e) { e.preventDefault(); filterMedia(); });
    search.addEventListener('input', filterMedia);
    typeSelect.addEventListener('change', filterMedia);

    document.querySelectorAll('[data-lightbox-close]').forEach(function (node) {
      node.addEventListener('click', closeLightbox);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeLightbox();
    });

    fetch(apiBase + '/public/media', { headers: { Accept: 'application/json' } })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (rows) {
        state.items = Array.isArray(rows) ? rows : [];
        filterMedia();
      })
      .catch(function () {
        var empty = document.getElementById('media-empty');
        empty.hidden = false;
        document.getElementById('media-empty-title').textContent = 'Unable to load media library';
        document.getElementById('media-empty-text').textContent = 'Make sure the Laravel API server is running on port 8001 and refresh the page.';
      });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
