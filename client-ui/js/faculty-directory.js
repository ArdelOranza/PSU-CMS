(function () {
  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase) ? CMS.config.apiBase : 'http://127.0.0.1:8001/api';
  var state = {
    allPeople: [],
    departments: [],
    campuses: []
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

  function initials(person) {
    var first = String(person.firstName || '').trim();
    var last = String(person.lastName || '').trim();
    if (first && last) {
      var cleanFirst = first.replace(/^(Dr\.|Prof\.|Engr\.|Mr\.|Ms\.|Mrs\.|Atty\.)\s+/i, '').trim();
      var a = (cleanFirst || first).charAt(0);
      var b = last.charAt(0);
      return (a + b).toUpperCase();
    }
    var parts = String(person.name || '').replace(/^(Dr\.|Prof\.|Engr\.|Mr\.|Ms\.|Mrs\.|Atty\.)\s+/i, '').trim().split(/\s+/).filter(Boolean);
    if (parts.length >= 2) return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
    return (parts[0] || 'PS').slice(0, 2).toUpperCase();
  }

  function buildAvatar(person) {
    var wrap = el('div', { class: 'person-avatar', 'aria-hidden': 'true' });
    if (person.photoUrl) {
      var img = el('img', { class: 'person-avatar__img', src: person.photoUrl, alt: '' });
      img.addEventListener('error', function () {
        wrap.textContent = initials(person);
      });
      wrap.appendChild(img);
    } else {
      wrap.textContent = initials(person);
    }
    return wrap;
  }

  function buildCard(person) {
    var isActive = String(person.status || 'active').toLowerCase() === 'active';
    var unit = person.college || person.department || '';
    return el('a', { class: 'person-card', href: 'profile.html?id=' + encodeURIComponent(person.id) }, [
      buildAvatar(person),
      el('h2', { class: 'person-name', text: person.name || 'Unnamed Personnel' }),
      person.position ? el('p', { class: 'person-role', text: person.position }) : null,
      unit ? el('p', { class: 'person-unit', text: unit }) : null,
      person.email ? el('p', { class: 'person-email', text: person.email }) : null,
      el('span', {
        class: 'person-status ' + (isActive ? 'person-status--active' : 'person-status--inactive'),
        text: isActive ? 'Active' : 'Inactive'
      })
    ]);
  }

  function populateSelect(select, defaultLabel, items) {
    while (select.firstChild) select.removeChild(select.firstChild);
    select.appendChild(el('option', { value: '', text: defaultLabel }));
    items.forEach(function (item) {
      select.appendChild(el('option', { value: item.value, text: item.label }));
    });
  }

  function filterPeople() {
    var q = (document.getElementById('people-search').value || '').trim().toLowerCase();
    var dept = document.getElementById('people-department').value;
    var campus = document.getElementById('people-campus').value;
    var terms = q ? q.split(/\s+/).filter(Boolean) : [];

    var filtered = state.allPeople.filter(function (person) {
      if (dept && String(person.departmentId || '') !== dept && String(person.department || '') !== dept) {
        return false;
      }
      if (campus && String(person.campusId || '') !== campus && String(person.campus || '') !== campus) {
        return false;
      }
      if (!terms.length) return true;
      var hay = [
        person.name, person.firstName, person.middleName, person.lastName,
        person.position, person.department, person.college, person.campus,
        person.email, person.biography, person.education
      ].filter(Boolean).join(' ').toLowerCase();
      return terms.every(function (word) { return hay.indexOf(word) !== -1; });
    });

    renderGrid(filtered);
  }

  function renderGrid(list) {
    var grid = document.getElementById('people-grid');
    var empty = document.getElementById('people-empty');
    var emptyTitle = document.getElementById('people-empty-title');
    var emptyText = document.getElementById('people-empty-text');
    while (grid.firstChild) grid.removeChild(grid.firstChild);

    if (!list.length) {
      empty.hidden = false;
      emptyTitle.textContent = state.allPeople.length ? 'No matching faculty or staff' : 'No faculty or staff records yet';
      emptyText.textContent = state.allPeople.length
        ? 'Try a different search term or reset the department and campus filters.'
        : 'Directory entries added in the CMS will appear here automatically.';
      return;
    }

    empty.hidden = true;
    list.forEach(function (person) {
      grid.appendChild(buildCard(person));
    });
  }

  function showError() {
    var grid = document.getElementById('people-grid');
    var empty = document.getElementById('people-empty');
    var emptyTitle = document.getElementById('people-empty-title');
    var emptyText = document.getElementById('people-empty-text');
    while (grid.firstChild) grid.removeChild(grid.firstChild);
    empty.hidden = false;
    emptyTitle.textContent = 'Unable to load directory';
    emptyText.textContent = 'Make sure the Laravel API server is running and try refreshing the page.';
  }

  function init() {
    var form = document.getElementById('people-filter-form');
    var search = document.getElementById('people-search');
    var deptSelect = document.getElementById('people-department');
    var campusSelect = document.getElementById('people-campus');
    if (!form || !search || !deptSelect || !campusSelect) return;

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      filterPeople();
    });
    search.addEventListener('input', filterPeople);
    deptSelect.addEventListener('change', filterPeople);
    campusSelect.addEventListener('change', filterPeople);

    var fetchJson = function (path) {
      return CMS.fetchAll(apiBase + path, { headers: { Accept: 'application/json' } }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      });
    };

    Promise.all([fetchJson('/public/faculty'), fetchJson('/public/options')])
      .then(function (results) {
        state.allPeople = Array.isArray(results[0]) ? results[0] : [];
        var opts = results[1] || {};

        var deptItems = (opts.departments || []).map(function (d) {
          return { value: String(d.id), label: d.name };
        });
        if (!deptItems.length) {
          var seenDept = {};
          state.allPeople.forEach(function (p) {
            if (p.department && !seenDept[p.department]) {
              seenDept[p.department] = true;
              deptItems.push({ value: p.departmentId ? String(p.departmentId) : p.department, label: p.department });
            }
          });
          deptItems.sort(function (a, b) { return a.label.localeCompare(b.label); });
        }

        var campusItems = (opts.campuses || []).map(function (c) {
          return { value: String(c.id), label: c.name };
        });
        if (!campusItems.length) {
          var seenCampus = {};
          state.allPeople.forEach(function (p) {
            if (p.campus && !seenCampus[p.campus]) {
              seenCampus[p.campus] = true;
              campusItems.push({ value: p.campusId ? String(p.campusId) : p.campus, label: p.campus });
            }
          });
          campusItems.sort(function (a, b) { return a.label.localeCompare(b.label); });
        }

        populateSelect(deptSelect, 'All departments', deptItems);
        populateSelect(campusSelect, 'All Campuses', campusItems);
        filterPeople();

        // Navbar dropdown: ?filter=department or ?filter=campus jumps to that filter
        var wanted = new URLSearchParams(window.location.search).get('filter');
        if (wanted === 'department') deptSelect.focus();
        if (wanted === 'campus') campusSelect.focus();
      })
      .catch(showError);
  }

  document.addEventListener('DOMContentLoaded', init);
})();
