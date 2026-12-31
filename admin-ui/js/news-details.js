/* ==========================================================================
   news-details.js — News Article Details page (opened with ?id=...).
   Backed by the plain-PHP API (/api/news/{id}).
   ========================================================================== */
(function () {
  var cfg = CMS.config, ui = CMS.ui, el = ui.el;

  function parsePositiveId(raw) {
    if (raw === null || raw === undefined) return { ok: false, reason: 'missing' };
    var value = String(raw).trim();
    if (!value) return { ok: false, reason: 'missing' };
    if (!/^\d+$/.test(value)) return { ok: false, reason: 'invalid' };
    var num = Number(value);
    if (!isFinite(num) || num <= 0 || num > Number.MAX_SAFE_INTEGER) return { ok: false, reason: 'invalid' };
    return { ok: true, id: String(num) };
  }

  function safeImageUrl(url) {
    var value = String(url || '').trim();
    if (!value) return '';
    if (/^https?:\/\//i.test(value)) return value;
    if (/^\/(?!\/)/.test(value)) return value;
    if (/^data:image\/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$/i.test(value)) return value;
    return '';
  }

  function put(id, value) {
    var node = document.getElementById(id);
    if (node) node.textContent = value;
  }

  function statusLabel(value) {
    for (var i = 0; i < cfg.newsStatuses.length; i++) {
      if (cfg.newsStatuses[i].value === value) return cfg.newsStatuses[i].label;
    }
    return value || '';
  }

  function init() {
    var card = document.getElementById('detailCard');
    var stateBox = document.getElementById('detailState');
    var editLink = document.getElementById('detailEdit');
    var delBtn = document.getElementById('detailDelete');

    function showState(title, text, actionLabel, actionHref) {
      if (card) card.hidden = true;
      if (editLink) editLink.hidden = true;
      if (delBtn) delBtn.hidden = true;
      if (!stateBox) return;
      stateBox.hidden = false;
      ui.renderEmpty(stateBox, {
        title: title,
        text: text,
        actionLabel: actionLabel || 'Back to All News',
        actionHref: actionHref || 'all-news.html'
      });
    }

    function render(n) {
      if (!n || typeof n !== 'object') {
        showState('News article not found', 'It may have been deleted.');
        return;
      }
      if (stateBox) stateBox.hidden = true;
      if (card) card.hidden = false;
      document.title = (n.title || 'News Article Details') + ' | PSU CMS';

      var thumb = document.getElementById('detailThumb');
      if (thumb) {
        ui.clear(thumb);
        var src = safeImageUrl(n.image);
        if (src) {
          var img = el('img', { src: src, alt: '' });
          img.addEventListener('error', function () {
            ui.clear(thumb);
            thumb.textContent = 'Image Placeholder';
          });
          thumb.appendChild(img);
        } else {
          thumb.textContent = 'Image Placeholder';
        }
      }

      put('detailTitle', n.title || '');
      var headBadge = document.getElementById('detailHeadBadge');
      if (headBadge) {
        ui.clear(headBadge);
        headBadge.appendChild(ui.badge(n.status, statusLabel(n.status)));
      }
      put('detailCategory', n.category || '\u2014');
      put('detailAuthor', n.author || '\u2014');
      put('detailDate', n.publishedAt ? ui.formatWithAgo(n.publishedAt) : '\u2014');
      if (cfg.features.campus) put('detailCampus', n.campus || '\u2014');

      var statusEl = document.getElementById('detailStatus');
      if (statusEl) {
        ui.clear(statusEl);
        statusEl.appendChild(ui.badge(n.status, statusLabel(n.status)));
      }

      if (n.shortDescription) {
        put('detailSummary', n.shortDescription);
        var summaryField = document.getElementById('detailSummaryField');
        if (summaryField) summaryField.hidden = false;
      }

      var content = document.getElementById('detailContent');
      if (content) {
        CMS.sanitize.render(content, n.content || '');
        if (content.textContent.trim() || content.querySelector('img')) {
          var contentField = document.getElementById('detailContentField');
          if (contentField) contentField.hidden = false;
        }
      }

      if (editLink) {
        editLink.href = 'add-news.html?id=' + encodeURIComponent(n.id);
        editLink.hidden = false;
      }
      if (delBtn) {
        delBtn.hidden = false;
        delBtn.addEventListener('click', function () {
          ui.confirmDialog({
            title: 'Delete news article',
            message: 'Delete \u201C' + (n.title || 'this article') + '\u201D? This cannot be undone.',
            confirmLabel: 'Delete'
          }).then(function (yes) {
            if (!yes) return;
            delBtn.disabled = true;
            return CMS.api.remove('/news/' + encodeURIComponent(n.id)).then(function () {
              ui.flash('News article deleted.', 'success');
              window.location.href = 'all-news.html';
            }).catch(function (error) {
              delBtn.disabled = false;
              ui.toast(error.message, 'error');
            });
          });
        });
      }
    }

    var parsed = parsePositiveId(ui.getParam('id'));
    if (!parsed.ok) {
      if (parsed.reason === 'missing') {
        showState('No news article selected', 'Select a news article from All News to view its details.');
      } else {
        showState('Invalid news article ID', 'The requested news article ID is invalid.');
      }
      return;
    }

    CMS.api.get('/news/' + encodeURIComponent(parsed.id)).then(render).catch(function (error) {
      if (error && error.status === 404) {
        showState('News article not found', 'It may have been deleted.');
      } else if (error && error.status === 401) {
        showState('Sign-in required', 'Please sign in to view this news article.', 'Go to Sign In', '../login/login-sc.html');
      } else {
        showState('Unable to load news article', (error && error.message) || 'Please try again later.');
      }
    });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
