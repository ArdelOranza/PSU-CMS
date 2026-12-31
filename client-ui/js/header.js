/* Behaviour for the shared header: active link, dropdowns, mobile menu, search overlay. */
(function () {
  'use strict';

  var DEFAULT_SUGGESTIONS = [
    'enrollment schedule',
    'enrollment form',
    'enrollment requirements',
    'student handbook',
    'academic calendar',
    'college of computing'
  ];

  function createSearchSvg() {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    var circle = document.createElementNS(ns, 'circle');
    circle.setAttribute('cx', '11');
    circle.setAttribute('cy', '11');
    circle.setAttribute('r', '6.5');
    circle.setAttribute('fill', 'none');
    circle.setAttribute('stroke', 'currentColor');
    circle.setAttribute('stroke-width', '2');
    var path = document.createElementNS(ns, 'path');
    path.setAttribute('d', 'M16 16l4.5 4.5');
    path.setAttribute('fill', 'none');
    path.setAttribute('stroke', 'currentColor');
    path.setAttribute('stroke-width', '2');
    path.setAttribute('stroke-linecap', 'round');
    svg.appendChild(circle);
    svg.appendChild(path);
    return svg;
  }

  /* Campus dropdown: open/close, selection, and the optional saved choice. */
  function initCampus(header, closeOthers) {
    var item = header.querySelector('.site-nav__campus');
    if (!item) return;
    var trigger = item.querySelector('.campus__trigger');
    var panel = item.querySelector('.campus__panel');
    var label = item.querySelector('.campus__label');
    var remember = item.querySelector('.campus__switch');
    var radios = Array.prototype.slice.call(item.querySelectorAll('.campus__radio'));
    var CHOICE_KEY = 'psu.campus';
    var REMEMBER_KEY = 'psu.campus.remember';

    function selected() {
      return radios.filter(function (r) { return r.checked; })[0];
    }

    function showLabel() {
  var current = selected();

  if (!label) return;

  if (!current && radios.length) {
    radios[0].checked = true;
    current = radios[0];
  }

  var option = current ? current.closest('.campus__option') : null;
  var campusName = option ? option.querySelector('.campus__name') : null;

  label.textContent = campusName
    ? campusName.textContent.trim()
    : 'All Campuses';
}

    function save() {
      try {
        window.localStorage.setItem(REMEMBER_KEY, remember.checked ? '1' : '0');
        if (remember.checked) window.localStorage.setItem(CHOICE_KEY, selected().value);
        else window.localStorage.removeItem(CHOICE_KEY);
      } catch (e) {}
    }

    function setOpen(open) {
      panel.hidden = !open;
      item.classList.toggle('is-open', open);
      trigger.setAttribute('aria-expanded', String(open));
    }

    try {
      remember.checked = window.localStorage.getItem(REMEMBER_KEY) !== '0';
      var saved = remember.checked && window.localStorage.getItem(CHOICE_KEY);
      radios.forEach(function (r) { if (r.value === saved) r.checked = true; });
    } catch (e) {}
    showLabel();

    trigger.addEventListener('click', function () {
      var open = panel.hidden;
      if (open) closeOthers();
      setOpen(open);
    });

    radios.forEach(function (radio) {
      radio.addEventListener('change', function () { showLabel(); save(); });
      radio.addEventListener('click', function (e) {
        // Arrow keys also fire click (detail 0); only a real click or tap closes.
        if (e.detail > 0) { setOpen(false); trigger.focus(); }
      });
      radio.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); setOpen(false); trigger.focus(); }
      });
    });
    // A click on the row text reaches the radio with detail 0, so close from the row too.
    item.querySelectorAll('.campus__option').forEach(function (row) {
      row.addEventListener('click', function (e) {
        if (e.target.classList.contains('campus__radio') || e.detail === 0) return;
        setTimeout(function () { setOpen(false); trigger.focus(); }, 0);
      });
    });

    remember.addEventListener('change', save);

    document.addEventListener('click', function (e) {
      if (!item.contains(e.target)) setOpen(false);
    });
    item.addEventListener('focusout', function (e) {
      if (e.relatedTarget && !item.contains(e.relatedTarget)) setOpen(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape' || panel.hidden) return;
      e.stopImmediatePropagation();
      setOpen(false);
      trigger.focus();
    });
  }

  function init() {
    var header = document.getElementById('site-header');
    if (!header || header.dataset.ready) return;
    header.dataset.ready = '1';

    var toggle = header.querySelector('.site-nav__toggle');
    var list = header.querySelector('.site-nav__list');
    var dropdownItems = Array.prototype.slice.call(header.querySelectorAll('.has-dropdown'));
    var searchBtn = header.querySelector('.site-nav__search-btn');
    var searchPanel = header.querySelector('#site-search');
    var searchForm = searchPanel ? searchPanel.querySelector('.site-search__form') : null;
    var searchInput = searchPanel ? searchPanel.querySelector('#site-search-input') : null;
    var suggestionsList = searchPanel ? searchPanel.querySelector('#site-search-suggestions') : null;
    var backdrop = searchPanel ? searchPanel.querySelector('[data-search-close]') : null;
    var searchAction = searchForm ? (searchForm.getAttribute('action') || 'client-ui/search/search.html') : 'client-ui/search/search.html';
    var apiBase = (window.CMS && CMS.config && CMS.config.apiBase)
      ? CMS.config.apiBase
      : (['', 'localhost', '127.0.0.1'].indexOf(window.location.hostname) === -1
        ? window.location.origin + '/api'
        : (window.location.protocol === 'https:' ? 'https:' : 'http:') + '//' + (window.location.hostname || '127.0.0.1') + ':8001/api');
    var timer = null;

    // Active page: <body data-nav="contact">
    var current = document.body.getAttribute('data-nav');
    if (current) {
      var active = header.querySelector('[data-nav-id="' + current + '"]');
      if (active) { active.classList.add('is-active'); active.setAttribute('aria-current', 'page'); }
    }

    // Active dropdown item: the dropdown must agree with the navbar (same page = same highlight).
    // Which link is "current", in this order:
    //   1. <body data-nav-item="colleges">  (detail pages, where several links share one folder)
    //   2. the dropdown link that points at this very page
    //   3. the only dropdown link in this page's folder (e.g. news-details.php -> News)
    // Show the current page's name on the navbar button instead of the section name
    // (on Announcements the button says "Announcements", not "News"). Set to false to keep section names.
    var SHOW_CURRENT_ITEM_IN_NAVBAR = true;
    var activeDropdownItem = null;
    (function markActiveDropdownItem() {
      function pathOf(a) { return a.pathname.replace(/\/index\.(html|php)$/i, '/').replace(/\/+$/, ''); }
      function dirOf(p) { return p.slice(0, p.lastIndexOf('/')); }
      var topButton = current ? header.querySelector('[data-nav-id="' + current + '"]') : null;
      var topGroup = topButton ? topButton.closest('.has-dropdown') : null;
      // Stay inside the group the navbar says is active; with no group (page has no data-nav) look at all of them.
      var pool = Array.prototype.slice.call((topGroup || header).querySelectorAll('.dropdown a'));
      var here = window.location.pathname.replace(/\/index\.(html|php)$/i, '/').replace(/\/+$/, '');
      var wanted = document.body.getAttribute('data-nav-item');
      var match = null;
      if (wanted) match = pool.filter(function (a) { return a.getAttribute('data-nav-item') === wanted; })[0] || null;
      if (!match) match = pool.filter(function (a) { return pathOf(a) === here; })[0] || null;
      if (!match) {
        var sameFolder = pool.filter(function (a) { return dirOf(pathOf(a)) === dirOf(here); });
        if (sameFolder.length === 1) match = sameFolder[0];
      }
      if (!match) return;
      match.classList.add('is-active');
      match.setAttribute('aria-current', 'page');
      activeDropdownItem = match.closest('.has-dropdown');
      // Navbar and dropdown must name the same option, so also light up the parent navbar button.
      var parentButton = activeDropdownItem && activeDropdownItem.querySelector('button.site-nav__link');
      if (parentButton && !parentButton.classList.contains('is-active')) {
        parentButton.classList.add('is-active');
        parentButton.setAttribute('aria-current', 'page');
      }
      var labelEl = parentButton && parentButton.querySelector('.site-nav__label');
      var itemName = match.textContent.trim();
      if (SHOW_CURRENT_ITEM_IN_NAVBAR && labelEl && labelEl.textContent.trim() !== itemName) {
        var sectionName = labelEl.textContent.trim();
        labelEl.textContent = itemName;
        parentButton.setAttribute('title', sectionName);                       // hover still tells the section
        parentButton.setAttribute('aria-label', itemName + ', ' + sectionName + ' menu');
      }
    })();

    function closeDropdowns(except) {
      dropdownItems.forEach(function (li) {
        if (li === except) return;
        li.classList.remove('is-open');
        li.querySelector('button').setAttribute('aria-expanded', 'false');
      });
    }

    dropdownItems.forEach(function (li) {
      var btn = li.querySelector('button');
      btn.addEventListener('click', function () {
        var open = !li.classList.contains('is-open');
        closeDropdowns(li);
        li.classList.toggle('is-open', open);
        btn.setAttribute('aria-expanded', String(open));
      });
    });

    toggle.addEventListener('click', function () {
      var open = !list.classList.contains('is-open');
      list.classList.toggle('is-open', open);
      toggle.setAttribute('aria-expanded', String(open));
      if (!open) closeDropdowns();
      // Phone menu: open the section you are in, so the highlighted page is visible right away.
      if (open && activeDropdownItem && window.matchMedia('(max-width: 900px)').matches) {
        closeDropdowns(activeDropdownItem);
        activeDropdownItem.classList.add('is-open');
        activeDropdownItem.querySelector('button').setAttribute('aria-expanded', 'true');
      }
    });

    function renderSuggestions(items) {
      if (!suggestionsList) return;
      while (suggestionsList.firstChild) suggestionsList.removeChild(suggestionsList.firstChild);
      items.slice(0, 5).forEach(function (label) {
        var li = document.createElement('li');
        var a = document.createElement('a');
        a.className = 'site-search__suggestion';
        a.href = searchAction + '?q=' + encodeURIComponent(label);
        a.appendChild(createSearchSvg());
        var span = document.createElement('span');
        span.textContent = label;
        a.appendChild(span);
        li.appendChild(a);
        suggestionsList.appendChild(li);
      });
    }

    function updateSuggestions(raw) {
      var q = String(raw || '').trim();
      var lower = q.toLowerCase();
      var localMatches = DEFAULT_SUGGESTIONS.filter(function (s) {
        return !lower || s.toLowerCase().indexOf(lower) !== -1;
      });
      renderSuggestions(localMatches.length ? localMatches.slice(0, 3) : (q ? [q] : DEFAULT_SUGGESTIONS.slice(0, 3)));

      if (q.length < 2) return;
      clearTimeout(timer);
      timer = setTimeout(function () {
        fetch(apiBase + '/public/search?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (data) {
            if (!data || !searchInput || searchInput.value.trim() !== q) return;
            var seen = {};
            var live = [];
            function add(val) {
              var text = String(val || '').trim();
              if (!text) return;
              var key = text.toLowerCase();
              if (!seen[key]) { seen[key] = true; live.push(text); }
            }
            (data.news || []).forEach(function (item) { add(item.title); });
            (data.announcements || []).forEach(function (item) { add(item.title); });
            (data.events || []).forEach(function (item) { add(item.title); });
            (data.faculty || []).forEach(function (item) { add(item.name); });
            (data.documents || []).forEach(function (item) { add(item.title || item.fileName); });
            localMatches.forEach(add);
            if (live.length) renderSuggestions(live.slice(0, 4));
          })
          .catch(function () {});
      }, 180);
    }

    function setSearch(open, focus) {
      if (!searchPanel) return;
      searchPanel.hidden = !open;
      searchBtn.setAttribute('aria-expanded', String(open));
      if (open) {
        closeDropdowns();
        updateSuggestions(searchInput ? searchInput.value : '');
        if (focus && searchInput) searchInput.focus();
      }
    }

    initCampus(header, function () { closeDropdowns(); setSearch(false); });

    searchBtn.addEventListener('click', function () { setSearch(searchPanel.hidden, true); });
    if (backdrop) backdrop.addEventListener('click', function () { setSearch(false); });
    if (searchInput) {
      searchInput.addEventListener('input', function () { updateSuggestions(searchInput.value); });
    }

    // Let other pages (e.g. the 404 button) open the same search panel.
    document.addEventListener('psu:open-search', function () { setSearch(true, true); });

    document.addEventListener('click', function (e) {
      if (!header.contains(e.target)) {
        closeDropdowns();
        if (searchPanel && !searchPanel.hidden) setSearch(false);
      }
    });
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      var openItem = dropdownItems.filter(function (li) { return li.classList.contains('is-open'); })[0];
      if (openItem) { closeDropdowns(); openItem.querySelector('button').focus(); }
      else if (searchPanel && !searchPanel.hidden) { setSearch(false); searchBtn.focus(); }
      else if (list.classList.contains('is-open')) { list.classList.remove('is-open'); toggle.setAttribute('aria-expanded', 'false'); toggle.focus(); }
    });
  }

  window.PSUHeader = { init: init };
})();


/* Apply saved PSU CMS theme (preset, colors, font) across all public client-ui pages */
(function () {
  'use strict';

  var FONTS = {
    inter: '"Atkinson Hyperlegible Next", "Inter", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif',
    system: 'system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif',
    serif: 'Georgia, "Times New Roman", serif'
  };

  function isHex(v) { return /^#[0-9a-f]{6}$/i.test(String(v || '')); }

  function darkenHex(hex, factor) {
    var r = Math.max(0, Math.round(parseInt(hex.slice(1, 3), 16) * factor));
    var g = Math.max(0, Math.round(parseInt(hex.slice(3, 5), 16) * factor));
    var b = Math.max(0, Math.round(parseInt(hex.slice(5, 7), 16) * factor));
    return '#' + [r, g, b].map(function (c) { return c.toString(16).padStart(2, '0'); }).join('');
  }

  function tintHex(hex) {
    var r = Math.round(parseInt(hex.slice(1, 3), 16) * 0.12 + 255 * 0.88);
    var g = Math.round(parseInt(hex.slice(3, 5), 16) * 0.12 + 255 * 0.88);
    var b = Math.round(parseInt(hex.slice(5, 7), 16) * 0.12 + 255 * 0.88);
    return '#' + [r, g, b].map(function (c) { return c.toString(16).padStart(2, '0'); }).join('');
  }

  function applyPublicTheme(t) {
    if (!t || typeof t !== 'object') return;
    var root = document.documentElement;
    if (t.theme && ['classic', 'light', 'dark'].indexOf(t.theme) !== -1) {
      root.setAttribute('data-theme', t.theme);
    }
    if (isHex(t.primary)) {
      root.style.setProperty('--primary', t.primary);
      root.style.setProperty('--primary-dark', darkenHex(t.primary, 0.52));
      if (t.theme !== 'dark') root.style.setProperty('--primary-tint', tintHex(t.primary));
    }
    if (isHex(t.secondary)) {
      root.style.setProperty('--accent', t.secondary);
    }
    if (t.font && FONTS[t.font]) {
      root.style.setProperty('--font', FONTS[t.font]);
    }
  }

  // 1. Check URL preview params first (from Admin "Preview Website" button)
  var params = new URLSearchParams(window.location.search);
  if (params.has('theme_preset') || params.has('theme_primary') || params.has('theme_secondary') || params.has('theme_font')) {
    applyPublicTheme({
      theme: params.get('theme_preset') || 'classic',
      primary: params.get('theme_primary') || '',
      secondary: params.get('theme_secondary') || '',
      font: params.get('theme_font') || 'inter'
    });
    return;
  }

  function applyPublicLayout(l) {
    if (!l || typeof l !== 'object') return;
    var root = document.documentElement;
    if (l.header) root.setAttribute('data-header-layout', l.header);
    if (l.footer) root.setAttribute('data-footer-layout', l.footer);
    if (l.menu) root.setAttribute('data-menu-layout', l.menu);
    window.PSULayout = l;
    try { document.dispatchEvent(new CustomEvent('psu:layout-ready', { detail: l })); } catch (e) {}
  }

  // 2. Apply cached localStorage theme & layout immediately to prevent flicker
  try {
    var raw = window.localStorage.getItem('psucms.theme');
    var parsed = raw ? JSON.parse(raw) : null;
    if (Array.isArray(parsed) && parsed[0]) applyPublicTheme(parsed[0]);
  } catch (e) {}
  try {
    var rawLayout = window.localStorage.getItem('psucms.layout');
    var parsedLayout = rawLayout ? JSON.parse(rawLayout) : null;
    if (parsedLayout) applyPublicLayout(parsedLayout);
  } catch (e) {}

  // 3. Sync live theme & layout from Laravel /api/public/options
  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase)
    ? CMS.config.apiBase
    : (['', 'localhost', '127.0.0.1'].indexOf(window.location.hostname) === -1
        ? window.location.origin + '/api'
        : (window.location.protocol === 'https:' ? 'https:' : 'http:') + '//' + (window.location.hostname || '127.0.0.1') + ':8001/api');

  fetch(apiBase + '/public/options', { headers: { Accept: 'application/json' } })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (data) {
      if (!data) return;
      if (data.theme) {
        var t = data.theme;
        if (t.theme || t.primary || t.secondary || t.font) {
          applyPublicTheme(t);
          try { window.localStorage.setItem('psucms.theme', JSON.stringify([Object.assign({ id: 'theme' }, t)])); } catch (e) {}
        }
      }
      if (data.layout) {
        applyPublicLayout(data.layout);
        try { window.localStorage.setItem('psucms.layout', JSON.stringify(data.layout)); } catch (e) {}
      }
    })
    .catch(function () {});
})();
