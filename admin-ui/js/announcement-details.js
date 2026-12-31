/* ==========================================================================
   announcement-details.js — Announcement Details page (opened with ?id=...).
   Backed by the plain-PHP API (/api/announcements/{id}).
   Shows the full announcement, its attachment and an information card.
   ========================================================================== */
(function () {
  var cfg = CMS.config, ui = CMS.ui, el = ui.el, rules = CMS.announcementRules;
  var VISIBILITY = 'Public \u2013 Homepage';

  function parsePositiveId(raw) {
    if (raw === null || raw === undefined) return { ok: false, reason: 'missing' };
    var value = String(raw).trim();
    if (!value) return { ok: false, reason: 'missing' };
    if (!/^\d+$/.test(value)) return { ok: false, reason: 'invalid' };
    var num = Number(value);
    if (!isFinite(num) || num <= 0 || num > Number.MAX_SAFE_INTEGER) return { ok: false, reason: 'invalid' };
    return { ok: true, id: String(num) };
  }

  function safeUrl(url) {
    var value = String(url || '').trim();
    if (!value) return '';
    if (/^https?:\/\//i.test(value)) return value;
    if (/^\/(?!\/)/.test(value)) return value;
    return '';
  }

  function priorityLabel(v) {
    return ({ low: 'Low', normal: 'Normal', high: 'High', urgent: 'Urgent' })[v] || 'Normal';
  }

  function put(id, value) {
    var node = document.getElementById(id);
    if (node) node.textContent = value;
  }

  function init() {
    var grid = document.getElementById('detailGrid');
    var stateBox = document.getElementById('detailState');
    var editLink = document.getElementById('detailEdit');
    var delBtn = document.getElementById('detailDelete');

    function showState(title, text, actionLabel, actionHref) {
      if (grid) grid.hidden = true;
      if (editLink) editLink.hidden = true;
      if (delBtn) delBtn.hidden = true;
      if (!stateBox) return;
      stateBox.hidden = false;
      ui.renderEmpty(stateBox, {
        title: title,
        text: text,
        actionLabel: actionLabel || 'Back to All Announcements',
        actionHref: actionHref || 'all-announcements.html'
      });
    }

    function render(a) {
      if (!a || typeof a !== 'object') {
        showState('Announcement not found', 'It may have been deleted.');
        return;
      }
      if (stateBox) stateBox.hidden = true;
      if (grid) grid.hidden = false;

      var status = rules.effectiveStatus(a);

      /* badges: category (blue) + status (+ Urgent when priority is on) */
      var badges = document.getElementById('detailBadges');
      if (badges) {
        ui.clear(badges);
        if (a.category) badges.appendChild(el('span', { class: 'cms-status cms-status-blue', text: a.category }));
        badges.appendChild(ui.badge(status, rules.statusLabel(status)));
        if (cfg.features.priority && a.priority === 'urgent') badges.appendChild(ui.badge('urgent', 'Urgent'));
      }

      put('detailTitle', a.title || '');
      var posted = a.publishedAt ? ui.formatWithAgo(a.publishedAt) : '';
      var bylineParts = [];
      if (a.author) bylineParts.push('Posted by ' + a.author);
      if (posted) bylineParts.push(posted);
      put('detailByline', bylineParts.join(' \u00B7 ') || '\u2014');
      document.title = (a.title || 'Announcement Details') + ' | PSU CMS';

      var body = document.getElementById('detailBody');
      if (body) {
        CMS.sanitize.render(body, a.content || '');
        if (!body.textContent.trim() && !body.querySelector('img')) {
          body.appendChild(el('p', { text: 'No description was provided.' }));
        }
      }

      /* attachment */
      var att = a.attachment;
      if (att && att.name) {
        var ext = (String(att.name).split('.').pop() || String(att.type || '') || 'FILE').toUpperCase().slice(0, 4);
        put('detailFileType', ext);
        put('detailFileName', att.name);
        put('detailFileSize', att.size ? ui.formatSize(att.size) : '');
        var attSection = document.getElementById('detailAttachment');
        if (attSection) attSection.hidden = false;
        var downloadBtn = document.getElementById('detailDownload');
        if (downloadBtn) {
          downloadBtn.addEventListener('click', function () {
            var href = safeUrl(att.url);
            if (!href) {
              ui.toast('This attachment file is unavailable.', 'info');
              return;
            }
            var link = el('a', { href: href, download: att.name, rel: 'noopener' });
            document.body.appendChild(link);
            link.click();
            link.remove();
            ui.toast('Download started.', 'success');
          });
        }
      }

      /* information card */
      var infoStatus = document.getElementById('infoStatus');
      if (infoStatus) {
        ui.clear(infoStatus);
        infoStatus.appendChild(ui.badge(status, rules.statusLabel(status)));
      }
      put('infoCategory', a.category || '\u2014');
      put('infoAuthor', a.author || '\u2014');
      put('infoPosted', posted || '\u2014');
      put('infoExpires', a.expiresAt ? ui.formatDate(a.expiresAt) : 'No expiration');
      if (cfg.features.campus) put('infoCampus', a.campus || '\u2014');
      if (cfg.features.priority) put('infoPriority', priorityLabel(a.priority));
      put('infoVisibility', a.visibility || VISIBILITY);
      var updated = a.updatedAt || a.createdAt || '';
      put('infoUpdated', updated ? (ui.formatWithAgo(updated) || '\u2014') : '\u2014');

      if (editLink) {
        editLink.href = 'add-announcement.html?id=' + encodeURIComponent(a.id);
        editLink.hidden = false;
      }
      if (delBtn) {
        delBtn.hidden = false;
        delBtn.addEventListener('click', function () {
          ui.confirmDialog({
            title: 'Delete announcement',
            message: 'Delete \u201C' + (a.title || 'this announcement') + '\u201D? This cannot be undone.',
            confirmLabel: 'Delete'
          }).then(function (yes) {
            if (!yes) return;
            delBtn.disabled = true;
            return CMS.api.remove('/announcements/' + encodeURIComponent(a.id)).then(function () {
              ui.flash('Announcement deleted.', 'success');
              window.location.href = 'all-announcements.html';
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
        showState('No announcement selected', 'Select an announcement from All Announcements to view its details.');
      } else {
        showState('Invalid announcement ID', 'The requested announcement ID is invalid.');
      }
      return;
    }

    CMS.api.get('/announcements/' + encodeURIComponent(parsed.id)).then(render).catch(function (error) {
      if (error && error.status === 404) {
        showState('Announcement not found', 'It may have been deleted.');
      } else if (error && error.status === 401) {
        showState('Sign-in required', 'Please sign in to view this announcement.', 'Go to Sign In', '../login/login-sc.html');
      } else {
        showState('Unable to load announcement', (error && error.message) || 'Please try again later.');
      }
    });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
