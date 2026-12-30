/* academics-departments.js — live Departments directory (client-ui/academics/departments.html)
   Fetches live departments, colleges, programs, faculty, and campuses from PSUAcademics. */
(function () {
  'use strict';
  var D = window.PSUAcademics, U = window.PSUAcademicsUI;
  var grid = document.getElementById('departmentGrid');
  if (!grid) return;

  var searchEl = document.getElementById('departmentSearch');
  var collegeEl = document.getElementById('departmentCollege');
  var campusEl = document.getElementById('departmentCampus');
  var emptyEl = document.getElementById('departmentEmpty');
  var statusEl = document.getElementById('departmentStatus');
  var pagerEl = document.getElementById('departmentPager');
  var resetBtn = document.getElementById('departmentReset');

  grid.hidden = true;
  pagerEl.hidden = true;
  U.setEmptyState(emptyEl, 'Loading departments…', 'Fetching the latest department records from the university CMS.', false);
  if (statusEl) statusEl.textContent = 'Loading departments…';

  function card(d) {
    var college = D.college(d.collegeId);
    var s = D.departmentStats(d);
    var href = 'department-details.html?id=' + encodeURIComponent(d.id);
    var collegeName = college ? college.name : (d.collegeName || 'University');
    var collegeBadge = d.collegeCode || (college ? U.collegeBadgeText(college) : U.collegeBadgeText({ name: collegeName }));
    var metaParts = [];
    if (s.faculty !== null) metaParts.push(U.plural(s.faculty, 'faculty', 'faculty'));
    if (s.programs !== null) metaParts.push(U.plural(s.programs, 'program'));

    return U.el('article', { class: 'ac-card ac-card--department' }, [
      U.el('span', { class: 'ac-pill', title: collegeName, text: collegeBadge }),
      U.el('h2', { class: 'ac-card__title', text: d.name }),
      U.el('p', { class: 'ac-card__meta', text: 'Chairperson: ' + (d.chairperson || 'To be announced') }),
      metaParts.length ? U.el('p', { class: 'ac-card__meta', text: metaParts.join(' · ') }) : null,
      U.el('a', { class: 'ac-card__link', href: href }, [
        'View department',
        U.el('span', { class: 'visually-hidden', text: ': ' + d.name }),
        U.icon('arrow-right')
      ])
    ]);
  }

  D.load().then(function () {
    var err = D.error('departments');
    if (err) {
      grid.hidden = true;
      pagerEl.hidden = true;
      U.setEmptyState(emptyEl, 'Unable to load departments', D.formatApiError('departments', err), false);
      if (statusEl) statusEl.textContent = 'Unable to load departments.';
      return;
    }

    var allDepts = D.departments();
    var collegeItems = D.colleges().map(function (c) {
      return { value: c.id, label: c.name };
    });
    if (!collegeItems.length) {
      var seenCollege = {};
      allDepts.forEach(function (d) {
        if (d.collegeId && d.collegeName && !seenCollege[d.collegeId]) {
          seenCollege[d.collegeId] = true;
          collegeItems.push({ value: d.collegeId, label: d.collegeName });
        }
      });
      collegeItems.sort(function (a, b) { return a.label.localeCompare(b.label); });
    }
    U.fillSelect(collegeEl, [{ value: '', label: 'All colleges' }].concat(collegeItems));

    var hasCampusData = allDepts.some(function (d) { return D.departmentCampuses(d).length > 0; });
    if (campusEl) {
      campusEl.hidden = !hasCampusData;
      U.fillSelect(campusEl, [{ value: '', label: 'All Campuses' }].concat(
        D.campuses().map(function (c) { return { value: c, label: c }; })
      ));
    }

    var controller = U.listController({
      fields: {
        q: U.textField(searchEl),
        college: U.selectField(collegeEl),
        campus: U.selectField(campusEl)
      },
      items: function () { return D.departments(); },
      match: function (d, s) {
        if (s.college && d.collegeId !== s.college) return false;
        if (hasCampusData && s.campus && D.departmentCampuses(d).indexOf(s.campus) === -1) return false;
        if (!s.q) return true;
        var q = s.q.toLowerCase();
        return d.name.toLowerCase().indexOf(q) !== -1 ||
          (d.code && d.code.toLowerCase().indexOf(q) !== -1) ||
          (d.chairperson && d.chairperson.toLowerCase().indexOf(q) !== -1) ||
          (d.collegeName && d.collegeName.toLowerCase().indexOf(q) !== -1);
      },
      pageSize: 12,
      render: function (list) {
        U.clear(grid);
        list.forEach(function (d) { grid.appendChild(card(d)); });
      },
      onEmpty: function (info) {
        if (info.total === 0) {
          U.setEmptyState(emptyEl, 'No departments published yet', 'Active departments added in the CMS will appear here automatically.', false);
        } else {
          U.setEmptyState(emptyEl, 'No departments found', 'Try a different search, college or campus.', true);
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
