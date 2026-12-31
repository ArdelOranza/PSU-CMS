/* ==========================================================================
   event-details.js — Event Details page (opened with ?id=...).
   Backed by the plain-PHP API (/api/events/{id}).
   ========================================================================== */
(function () {
  var ui = CMS.ui, el = ui.el, rules = CMS.eventRules;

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
        actionLabel: actionLabel || 'Back to All Events',
        actionHref: actionHref || 'all-events.html'
      });
    }

    function render(ev) {
      if (!ev || typeof ev !== 'object') {
        showState('Event not found', 'It may have been deleted.');
        return;
      }
      if (stateBox) stateBox.hidden = true;
      if (card) card.hidden = false;

      var status = rules.effectiveStatus(ev);
      var label = rules.statusLabel(status);
      document.title = (ev.title || 'Event Details') + ' | PSU CMS';

      var thumb = document.getElementById('detailThumb');
      if (thumb) {
        ui.clear(thumb);
        var src = safeImageUrl(ev.banner);
        if (src) {
          var img = el('img', { src: src, alt: '' });
          img.addEventListener('error', function () {
            ui.clear(thumb);
            thumb.hidden = true;
          });
          thumb.appendChild(img);
          thumb.hidden = false;
        } else {
          thumb.hidden = true;
        }
      }

      put('detailTitle', ev.title || '');
      var headBadge = document.getElementById('detailHeadBadge');
      if (headBadge) {
        ui.clear(headBadge);
        headBadge.appendChild(ui.badge(status, label));
      }

      var dateRange = ui.formatDate(ev.startDate)
        + (ev.endDate && ev.endDate !== ev.startDate ? ' \u2013 ' + ui.formatDate(ev.endDate) : '');
      put('detailDate', dateRange || '\u2014');
      put('detailTime', rules.timeText(ev) || '\u2014');
      put('detailVenue', ev.venue || '\u2014');
      put('detailOrganizer', ev.organizer || '\u2014');

      var statusEl = document.getElementById('detailStatus');
      if (statusEl) {
        ui.clear(statusEl);
        statusEl.appendChild(ui.badge(status, label));
      }

      put('detailCategory', ev.categoryName || 'Uncategorized');

      if (ev.description) {
        put('detailDescription', ev.description);
        var descField = document.getElementById('detailDescriptionField');
        if (descField) descField.hidden = false;
      }

      if (editLink) {
        editLink.href = 'add-event.html?id=' + encodeURIComponent(ev.id);
        editLink.hidden = false;
      }
      if (delBtn) {
        delBtn.hidden = false;
        delBtn.addEventListener('click', function () {
          ui.confirmDialog({
            title: 'Delete event',
            message: 'Delete \u201C' + (ev.title || 'this event') + '\u201D? This cannot be undone.',
            confirmLabel: 'Delete'
          }).then(function (yes) {
            if (!yes) return;
            delBtn.disabled = true;
            return CMS.api.remove('/events/' + encodeURIComponent(ev.id)).then(function () {
              ui.flash('Event deleted.', 'success');
              window.location.href = 'all-events.html';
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
        showState('No event selected', 'Select an event from All Events to view its details.');
      } else {
        showState('Invalid event ID', 'The requested event ID is invalid.');
      }
      return;
    }

    CMS.api.get('/events/' + encodeURIComponent(parsed.id)).then(render).catch(function (error) {
      if (error && error.status === 404) {
        showState('Event not found', 'It may have been deleted.');
      } else if (error && error.status === 401) {
        showState('Sign-in required', 'Please sign in to view this event.', 'Go to Sign In', '../login/login-sc.html');
      } else {
        showState('Unable to load event', (error && error.message) || 'Please try again later.');
      }
    });
  }

  document.addEventListener('DOMContentLoaded', init);
})();
