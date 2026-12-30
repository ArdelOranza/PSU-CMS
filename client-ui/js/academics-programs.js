/* academics-programs.js — live Academic Programs directory
   (client-ui/academics/academic-programs.html).
   All / Undergraduate / Graduate tabs + search + college + campus filters. */
(function () {
  'use strict';
  var D = window.PSUAcademics, U = window.PSUAcademicsUI;
  var body = document.getElementById('programBody');
  if (!body) return;

  var tableCard = document.getElementById('programTableCard');
  var searchEl = document.getElementById('programSearch');
  var collegeEl = document.getElementById('programCollege');
  var campusEl = document.getElementById('programCampus');
  var emptyEl = document.getElementById('programEmpty');
  var statusEl = document.getElementById('programStatus');
  var pagerEl = document.getElementById('programPager');
  var resetBtn = document.getElementById('programReset');

  tableCard.hidden = true;
  pagerEl.hidden = true;
  U.setEmptyState(emptyEl, 'Loading academic programs…', 'Fetching the latest program offerings from the university CMS.', false);
  if (statusEl) statusEl.textContent = 'Loading academic programs…';

  /* Degree-level tabs: '' (All) | 'Undergraduate' | 'Graduate' */
  var tabs = Array.prototype.slice.call(document.querySelectorAll('[data-level]'));
  var level = '';
  var levelField = {
    get: function () { return level; },
    set: function (v) {
      level = D.levels.indexOf(v) === -1 ? '' : v;
      tabs.forEach(function (t) {
        var on = t.getAttribute('data-level') === level;
        t.classList.toggle('is-active', on);
        t.setAttribute('aria-pressed', String(on));
      });
    },
    bind: function (cb) {
      tabs.forEach(function (t) {
        t.addEventListener('click', function () {
          levelField.set(t.getAttribute('data-level'));
          cb();
        });
      });
    }
  };

  function row(p) {
    var college = D.college(p.collegeId);
    var collegeName = college ? college.name : (p.collegeName || '—');
    var href = 'program-details.html?id=' + encodeURIComponent(p.id);
    return U.el('tr', { class: 'ac-row', 'data-href': href }, [
      U.el('td', { class: 'ac-cell ac-cell--program', 'data-label': 'Program' }, [
        U.el('a', { class: 'ac-row__link', href: href, text: p.name })
      ]),
      U.el('td', { class: 'ac-cell ac-cell--college', 'data-label': 'College', text: collegeName }),
      U.el('td', { class: 'ac-cell ac-cell--level', 'data-label': 'Level', text: p.degreeLevel || '—' }),
      U.el('td', { class: 'ac-cell ac-cell--go' }, [U.icon('arrow-right')])
    ]);
  }

  // Whole row is clickable; the program-name link stays the keyboard/screen-reader target.
  body.addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-href]');
    if (tr && !e.target.closest('a')) {
      var target = U.safeUrl(tr.getAttribute('data-href'));
      if (target) window.location.href = target;
    }
  });

  function matchesLevel(p, selected) {
    if (!selected) return true;
    if (p.levelGroup && p.levelGroup === selected) return true;
    return String(p.degreeLevel || '').toLowerCase() === selected.toLowerCase();
  }

  D.load().then(function () {
    var err = D.error('programs');
    if (err) {
      tableCard.hidden = true;
      pagerEl.hidden = true;
      U.setEmptyState(emptyEl, 'Unable to load academic programs', D.formatApiError('programs', err), false);
      if (statusEl) statusEl.textContent = 'Unable to load academic programs.';
      return;
    }

    var allPrograms = D.programs();
    var collegeItems = D.colleges().map(function (c) {
      return { value: c.id, label: c.name };
    });
    if (!collegeItems.length) {
      var seenCollege = {};
      allPrograms.forEach(function (p) {
        if (p.collegeId && p.collegeName && !seenCollege[p.collegeId]) {
          seenCollege[p.collegeId] = true;
          collegeItems.push({ value: p.collegeId, label: p.collegeName });
        }
      });
      collegeItems.sort(function (a, b) { return a.label.localeCompare(b.label); });
    }
    U.fillSelect(collegeEl, [{ value: '', label: 'All colleges' }].concat(collegeItems));

    var hasCampusData = allPrograms.some(function (p) { return p.campuses && p.campuses.length > 0; });
    if (campusEl) {
      campusEl.hidden = !hasCampusData;
      U.fillSelect(campusEl, [{ value: '', label: 'All Campuses' }].concat(
        D.campuses().map(function (c) { return { value: c, label: c }; })
      ));
    }

    var controller = U.listController({
      fields: {
        level: levelField,
        q: U.textField(searchEl),
        college: U.selectField(collegeEl),
        campus: U.selectField(campusEl)
      },
      items: function () { return D.programs(); },
      match: function (p, s) {
        if (!matchesLevel(p, s.level)) return false;
        if (s.college && p.collegeId !== s.college) return false;
        if (hasCampusData && s.campus && p.campuses.indexOf(s.campus) === -1) return false;
        if (!s.q) return true;
        var q = s.q.toLowerCase();
        return p.name.toLowerCase().indexOf(q) !== -1 ||
          (p.code && p.code.toLowerCase().indexOf(q) !== -1) ||
          (p.degreeLevel && p.degreeLevel.toLowerCase().indexOf(q) !== -1) ||
          (p.collegeName && p.collegeName.toLowerCase().indexOf(q) !== -1) ||
          (p.departmentName && p.departmentName.toLowerCase().indexOf(q) !== -1);
      },
      pageSize: 8,
      render: function (list) {
        U.clear(body);
        list.forEach(function (p) { body.appendChild(row(p)); });
      },
      onEmpty: function (info) {
        if (info.total === 0) {
          U.setEmptyState(emptyEl, 'No academic programs published yet', 'Active academic programs added in the CMS will appear here automatically.', false);
        } else {
          U.setEmptyState(emptyEl, 'No programs found', 'Try a different search, level, college or campus.', true);
        }
      },
      status: statusEl,
      pager: pagerEl,
      empty: emptyEl,
      listEl: tableCard
    });

    if (resetBtn) resetBtn.addEventListener('click', controller.reset);
  });
})();
