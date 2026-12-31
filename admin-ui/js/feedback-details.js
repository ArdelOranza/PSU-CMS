/* ==========================================================================
   feedback-details.js — Feedback Details screen, chosen by ?id=... in the URL.
   Shows name, status, category, rating, message and date. Actions (as in the
   design): Back and Delete. Opening a record does not change its status.
   If the id belongs to an inquiry (not feedback) it opens Message Details.
   Same dataset as the Feedback list (CMS.messages), so nothing is duplicated.
   PHP: feedback-details.php?id=... and load the row with a prepared statement.
   ========================================================================== */
(function () {
  var ui = CMS.ui, el = ui.el, store = CMS.messages;
  var box = document.getElementById('feedbackDetail');
  var backLink = document.getElementById('feedbackBack');
  var delBtn = document.getElementById('feedbackDelete');
  var deleteBound = false;

  /* api/messages.php accepts prefixed IDs: c-<positiveInt> or f-<positiveInt>. */
  function parseMessageId(raw) {
    if (raw === null || raw === undefined) return { ok: false, reason: 'missing' };
    var value = String(raw).trim();
    if (!value) return { ok: false, reason: 'missing' };
    var match = /^([cf])-(\d+)$/.exec(value);
    if (!match) return { ok: false, reason: 'invalid' };
    var num = Number(match[2]);
    if (!isFinite(num) || num <= 0 || num > Number.MAX_SAFE_INTEGER) return { ok: false, reason: 'invalid' };
    return { ok: true, id: match[1] + '-' + num };
  }

  function showState(title, text, actionLabel, actionHref) {
    if (delBtn) delBtn.hidden = true;
    ui.clear(box);
    var empty = el('div', { class: 'cms-card' });
    box.appendChild(empty);
    ui.renderEmpty(empty, {
      title: title,
      text: text,
      actionLabel: actionLabel || 'Back to Feedback',
      actionHref: actionHref || 'feedback.html'
    });
  }

  /* Back returns to the Feedback list (keeps its page / filter when possible) */
  if (backLink) backLink.addEventListener('click', function (e) {
    if (document.referrer && document.referrer.indexOf('/messages/feedback.html') !== -1 && window.history.length > 1) { e.preventDefault(); window.history.back(); }
  });

  function render(m) {
    if (!m) {
      showState('Feedback not found', 'It may have been deleted.');
      return;
    }
    if (m.type !== 'feedback') {
      window.location.replace('message-details.html?id=' + encodeURIComponent(m.id));
      return;
    }
    ui.clear(box);
    if (delBtn) delBtn.hidden = false;

    function item(label, content) {
      return el('div', {}, [
        el('p', { class: 'feedback-detail-label', text: label }),
        typeof content === 'string' ? el('p', { class: 'feedback-detail-value', text: content }) : content
      ]);
    }

    var rating = m.rating
      ? el('p', { class: 'feedback-detail-value' }, [el('span', { class: 'feedback-stars', 'aria-label': m.rating + ' out of 5', text: store.stars(m.rating) })])
      : '\u2014';

    box.appendChild(el('article', { class: 'cms-card feedback-detail-card' }, [
      el('h2', { class: 'feedback-detail-name', text: m.fullName }),                 // textContent: never HTML
      el('div', { class: 'feedback-detail-badge' }, [store.statusBadge(m, true)]),
      el('div', { class: 'feedback-detail-grid' }, [
        item('Category', m.category || '\u2014'),
        item('Rating', rating),
        item('Message', m.message),
        item('Date', ui.formatWithAgo(m.submittedAt) || '\u2014'),
        item('Status', el('div', {}, [store.statusBadge(m, true)]))
      ])
    ]));

    if (delBtn && !deleteBound) {
      deleteBound = true;
      delBtn.addEventListener('click', function () {
        store.confirmDelete()
          .then(function (yes) {
            if (!yes) return;
            delBtn.disabled = true;
            return store.remove(m.id).then(function () {
              ui.flash('Feedback deleted.', 'success');
              window.location.href = 'feedback.html';
            }).catch(function (error) {
              delBtn.disabled = false;
              ui.toast(error.message, 'error');
            });
          });
      });
    }
  }

  var parsed = parseMessageId(ui.getParam('id'));
  if (!parsed.ok) {
    if (parsed.reason === 'missing') {
      showState('No feedback selected', 'Select a feedback entry from Feedback to view its details.');
    } else {
      showState('Invalid feedback ID', 'The requested feedback ID is invalid.');
    }
    return;
  }

  store.get(parsed.id).then(render).catch(function (error) {
    if (error && error.status === 404) {
      showState('Feedback not found', 'It may have been deleted.');
    } else if (error && error.status === 401) {
      showState('Sign-in required', 'Please sign in to view this feedback.', 'Go to Sign In', '../login/login-sc.html');
    } else {
      showState('Unable to load feedback', (error && error.message) || 'Please try again later.');
    }
  });
})();
