/* academics-colleges.js — live Colleges directory (client-ui/academics/colleges.html)
   Fetches live colleges, departments, programs, and campuses from PSUAcademics. */
(function () {
  'use strict';
  var D = window.PSUAcademics, U = window.PSUAcademicsUI;
  var grid = document.getElementById('collegeGrid');
  if (!grid) return;

  var searchEl = document.getElementById('collegeSearch');
  var campusEl = document.getElementById('collegeCampus');
  var emptyEl = document.getElementById('collegeEmpty');
  var statusEl = document.getElementById('collegeStatus');
  var pagerEl = document.getElementById('collegePager');
  var resetBtn = document.getElementById('collegeReset');

  // Show loading state immediately (no fake placeholder cards)
  grid.hidden = true;
  pagerEl.hidden = true;
  U.setEmptyState(emptyEl, 'Loading colleges…', 'Fetching the latest college records from the university CMS.', false);
  if (statusEl) statusEl.textContent = 'Loading colleges…';

  function card(c) {
    var s = D.collegeStats(c);
    var href = 'college-details.html?id=' + encodeURIComponent(c.id);
    var metaParts = [];
    if (s.programs !== null) metaParts.push(U.plural(s.programs, 'program'));
    if (s.departments !== null) metaParts.push(U.plural(s.departments, 'department'));

    return U.el('article', { class: 'ac-card ac-card--college' }, [
      U.collegeLogo(c),
      U.el('h2', { class: 'ac-card__title', text: c.name }),
      U.el('p', { class: 'ac-card__meta', text: 'Dean: ' + (c.deanName || 'To be announced') }),
      metaParts.length ? U.el('p', { class: 'ac-card__meta', text: metaParts.join(' · ') }) : null,
      U.el('a', { class: 'ac-card__link', href: href }, [
        'View college',
        U.el('span', { class: 'visually-hidden', text: ': ' + c.name }),
        U.icon('arrow-right')
      ])
    ]);
  }

  D.load().then(function () {
    var err = D.error('colleges');
    if (err) {
      grid.hidden = true;
      pagerEl.hidden = true;
      U.setEmptyState(emptyEl, 'Unable to load colleges', D.formatApiError('colleges', err), false);
      if (statusEl) statusEl.textContent = 'Unable to load colleges.';
      return;
    }

    var allColleges = D.colleges();
    var hasCampusData = allColleges.some(function (c) { return c.campuses && c.campuses.length > 0; });
    if (campusEl) {
      campusEl.hidden = !hasCampusData;
      var campusOptions = [{ value: '', label: 'All Campuses' }].concat(
        D.campuses().map(function (c) { return { value: c, label: c }; })
      );
      U.fillSelect(campusEl, campusOptions);
    }

    var controller = U.listController({
      fields: {
        q: U.textField(searchEl),
        campus: U.selectField(campusEl)
      },
      items: function () { return D.colleges(); },
      match: function (c, s) {
        var q = s.q.toLowerCase();
        if (hasCampusData && s.campus && c.campuses.indexOf(s.campus) === -1) return false;
        return !q ||
          c.name.toLowerCase().indexOf(q) !== -1 ||
          (c.code && c.code.toLowerCase().indexOf(q) !== -1) ||
          (c.deanName && c.deanName.toLowerCase().indexOf(q) !== -1);
      },
      pageSize: 12,
      render: function (list) {
        U.clear(grid);
        list.forEach(function (c) { grid.appendChild(card(c)); });
      },
      onEmpty: function (info) {
        if (info.total === 0) {
          U.setEmptyState(emptyEl, 'No colleges published yet', 'Active colleges added in the CMS will appear here automatically.', false);
        } else {
          U.setEmptyState(emptyEl, 'No colleges found', 'Try a different search or campus.', true);
        }
      },
      status: statusEl,
      pager: pagerEl,
      empty: emptyEl,
      listEl: grid
    });

    if (resetBtn) resetBtn.addEventListener('click', controller.reset);
  });
})();
