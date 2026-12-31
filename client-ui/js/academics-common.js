/* ==========================================================================
   academics-common.js — shared DOM, safety, formatting, and list helpers
   for the Academics pages (client-ui/academics/*.html).
   window.PSUAcademicsUI:
     el()              build DOM safely (text always via textContent, never innerHTML)
     icon()            inline SVG icon
     safeUrl()         allow only http(s) and safe relative URLs
     safeEmail()       validate email strings before creating mailto: links
     resolveAssetUrl() resolve absolute API URLs or client-ui/ relative asset paths safely
     plainParagraphs() strip HTML safely via DOMParser and split into paragraph strings
     breadcrumb()      Home / ... / current
     collegeLogo()     emblem image (with initials fallback on error) or initials badge
     personAvatar()    profile image (with initials fallback on error) or initials circle
     initials()        "Dr. Mari I. Mar" -> "MM"
     plural()          "1 program" / "4 programs"
     formatDate()      "2026-10-06" -> "Oct 6, 2026"
     setEmptyState()   update empty/error/loading box title, text, and button visibility
     listController()  search + filters + pagination wired together, state kept in the URL
   Depends on nothing but the browser. No inline scripts/styles (site CSP).
   ========================================================================== */
(function (global) {
  'use strict';

  var SVG_NS = 'http://www.w3.org/2000/svg';
  var ICONS = {
    'arrow-right': 'M5 12h14M13 6l6 6-6 6',
    'chevron-down': 'M6 9l6 6 6-6',
    'chevron-left': 'M15 6l-6 6 6 6',
    'chevron-right': 'M9 6l6 6-6 6',
    'search': 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM21 21l-4.3-4.3'
  };

  /* el('div', {class:'x', href:'..'}, ['text', childNode]) */
  function el(tag, attrs, kids) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === 'text') node.textContent = String(v);
      else if (k === 'href' || k === 'src') {
        var safe = (k === 'href' && String(v).indexOf('mailto:') === 0)
          ? (safeEmail(String(v).slice(7)) ? 'mailto:' + safeEmail(String(v).slice(7)) : '')
          : safeUrl(v);
        if (safe) node.setAttribute(k, safe);
      } else {
        node.setAttribute(k, v === true ? '' : String(v));
      }
    });
    (kids || []).forEach(function (kid) {
      if (kid === null || kid === undefined || kid === false) return;
      node.appendChild(typeof kid === 'string' ? document.createTextNode(kid) : kid);
    });
    return node;
  }

  function icon(name, cls) {
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('class', 'ac-icon' + (cls ? ' ' + cls : ''));
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    var path = document.createElementNS(SVG_NS, 'path');
    path.setAttribute('d', ICONS[name] || '');
    svg.appendChild(path);
    return svg;
  }

  function clear(node) {
    if (!node) return;
    while (node.firstChild) node.removeChild(node.firstChild);
  }

  function plural(n, one, many) {
    var num = Number(n) || 0;
    return num + ' ' + (num === 1 ? one : (many || one + 's'));
  }

  function param(name) {
    return new URLSearchParams(window.location.search).get(name) || '';
  }

  function safeUrl(raw) {
    var s = String(raw || '').trim();
    if (!s) return '';
    if (s.indexOf('//') === 0) return '';
    if (/^[a-z][a-z0-9+.-]*:/i.test(s) && !/^https?:/i.test(s)) return '';
    try {
      var u = new URL(s, window.location.href);
      if (u.protocol !== 'http:' && u.protocol !== 'https:') return '';
      return u.href;
    } catch (e) {
      return '';
    }
  }

  function safeEmail(raw) {
    var s = String(raw || '').trim();
    if (!s || /\s/.test(s) || s.indexOf('@') <= 0 || s.indexOf('@') === s.length - 1) return '';
    if (/^[a-z][a-z0-9+.-]*:/i.test(s)) return '';
    if (/[\u0000-\u001F\u007F<>"]/.test(s)) return '';
    return s;
  }

  function resolveAssetUrl(raw) {
    var s = String(raw || '').trim();
    if (!s) return '';
    if (/^https?:\/\//i.test(s) || (s.charAt(0) === '/' && s.charAt(1) !== '/')) {
      return safeUrl(s);
    }
    if (s.indexOf('./') === 0 || s.indexOf('../') === 0) {
      return safeUrl(s);
    }
    if (s.indexOf('..') !== -1 || s.indexOf('//') === 0 || /^[a-z][a-z0-9+.-]*:/i.test(s)) {
      return '';
    }
    return safeUrl('../' + s);
  }

  function plainParagraphs(raw) {
    if (raw === null || raw === undefined) return [];
    if (Array.isArray(raw)) {
      var out = [];
      raw.forEach(function (item) {
        plainParagraphs(item).forEach(function (p) { out.push(p); });
      });
      return out;
    }
    var str = String(raw).trim();
    if (!str) return [];
    var text = str;
    if (/<[a-z][\s\S]*>/i.test(str) && typeof DOMParser !== 'undefined') {
      var doc = new DOMParser().parseFromString(str, 'text/html');
      Array.prototype.forEach.call(
        doc.querySelectorAll('script, style, noscript, iframe, object, embed, svg, math'),
        function (bad) { if (bad.parentNode) bad.parentNode.removeChild(bad); }
      );
      var blocks = doc.body.querySelectorAll('p, li, h1, h2, h3, h4, h5, h6, blockquote');
      if (blocks.length) {
        var collected = [];
        Array.prototype.forEach.call(blocks, function (b) {
          var t = String(b.textContent || '').replace(/\s+/g, ' ').trim();
          if (t) collected.push(t);
        });
        if (collected.length) return collected;
      }
      Array.prototype.forEach.call(doc.querySelectorAll('br'), function (br) {
        br.parentNode.replaceChild(doc.createTextNode('\n'), br);
      });
      text = String(doc.body.textContent || '');
    }
    return text.split(/\r?\n+/).map(function (line) {
      return line.replace(/\s+/g, ' ').trim();
    }).filter(Boolean);
  }

  function initials(fullName) {
    var skip = /^(dr|prof|engr|mr|ms|mrs|atty|arch|hon)\.?$/i;
    var words = String(fullName || '').split(/\s+/).filter(function (w) { return w && !skip.test(w); });
    if (!words.length) return '?';
    if (/^[A-Z]{2}$/.test(words[0])) return words[0];
    var first = words[0].charAt(0), last = words.length > 1 ? words[words.length - 1].charAt(0) : '';
    return (first + last).toUpperCase();
  }

  function collegeBadgeText(college) {
    var code = String((college && (college.abbreviation || college.code)) || '').trim();
    if (code) return code.slice(0, 6).toUpperCase();
    var skip = /^(of|and|the|for|in|college|department)$/i;
    var words = String((college && college.name) || '').split(/\s+/).filter(function (w) {
      return w && !skip.test(w);
    });
    if (!words.length) return 'PSU';
    if (words.length === 1) return words[0].slice(0, 3).toUpperCase();
    return words.slice(0, 3).map(function (w) { return w.charAt(0); }).join('').toUpperCase();
  }

  function formatDate(iso) {
    var raw = String(iso || '').trim();
    if (!raw) return '';
    var normalized = /^\d{4}-\d{2}-\d{2}$/.test(raw) ? raw + 'T00:00:00Z' : raw.replace(' ', 'T');
    var d = new Date(normalized);
    if (isNaN(d.getTime())) return raw;
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
  }

  /* items: [{label, href?}] — the last item is the current page and is not a link */
  function breadcrumb(items) {
    var ol = el('ol', {}, items.map(function (it, i) {
      var last = i === items.length - 1;
      return el('li', { 'aria-current': last ? 'page' : null }, [
        it.href && !last ? el('a', { href: it.href, text: it.label }) : it.label
      ]);
    }));
    return el('nav', { class: 'breadcrumb', 'aria-label': 'Breadcrumb' }, [ol]);
  }

  /* Official emblem when college.logo is a safe URL, otherwise an initials badge. Falls back on error. */
  function collegeLogo(college, size) {
    var cls = 'ac-logo' + (size ? ' ac-logo--' + size : '');
    var badgeText = collegeBadgeText(college);
    var src = resolveAssetUrl(college && college.logo);
    if (!src) {
      return el('span', { class: cls + ' ac-logo--badge', 'aria-hidden': 'true', text: badgeText });
    }
    var img = el('img', {
      class: cls,
      src: src,
      alt: '',
      width: size === 'lg' ? 96 : 56,
      height: size === 'lg' ? 96 : 56,
      loading: 'lazy'
    });
    img.addEventListener('error', function () {
      if (img.parentNode) {
        img.parentNode.replaceChild(
          el('span', { class: cls + ' ac-logo--badge', 'aria-hidden': 'true', text: badgeText }),
          img
        );
      }
    });
    return img;
  }

  function personAvatar(person, size) {
    var cls = 'ac-avatar' + (size ? ' ac-avatar--' + size : '');
    var name = (person && (person.fullName || person.name)) || '';
    var src = resolveAssetUrl(person && (person.profileImage || person.photoUrl));
    if (!src) {
      return el('div', { class: cls, 'aria-hidden': 'true', text: initials(name) });
    }
    var img = el('img', {
      class: cls + ' ac-avatar__img',
      src: src,
      alt: '',
      width: size === 'lg' ? 96 : 80,
      height: size === 'lg' ? 96 : 80,
      loading: 'lazy'
    });
    img.addEventListener('error', function () {
      if (img.parentNode) {
        img.parentNode.replaceChild(
          el('div', { class: cls, 'aria-hidden': 'true', text: initials(name) }),
          img
        );
      }
    });
    return img;
  }

  function debounce(fn, ms) {
    var t;
    return function () {
      var a = arguments, ctx = this;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(ctx, a); }, ms);
    };
  }

  function setEmptyState(emptyEl, titleText, bodyText, showReset) {
    if (!emptyEl) return;
    var titleEl = emptyEl.querySelector('.ac-empty__title');
    var textEl = emptyEl.querySelector('.ac-empty__text');
    var btn = emptyEl.querySelector('button');
    if (titleEl) titleEl.textContent = titleText;
    if (textEl) textEl.textContent = bodyText;
    if (btn) btn.hidden = !showReset;
    emptyEl.hidden = false;
  }

  /* ---------------------------------------------------------------- Pager */
  function pageWindow(page, pages) {
    if (pages <= 7) {
      var all = [];
      for (var i = 1; i <= pages; i++) all.push(i);
      return all;
    }
    var set = { 1: 1, 2: 1 };
    set[pages] = 1;
    set[pages - 1] = 1;
    set[page] = 1;
    set[page - 1] = 1;
    set[page + 1] = 1;
    var nums = Object.keys(set).map(Number).filter(function (n) { return n >= 1 && n <= pages; }).sort(function (a, b) { return a - b; });
    var out = [];
    nums.forEach(function (n, i) {
      if (i && n - nums[i - 1] > 1) out.push('…');
      out.push(n);
    });
    return out;
  }

  function renderPager(container, page, pages, onPage) {
    clear(container);
    if (pages <= 1) { container.hidden = true; return; }
    container.hidden = false;
    function btn(label, aria, target, current, disabled, content) {
      var b = el('button', {
        type: 'button',
        class: 'ac-pager__btn' + (current ? ' is-current' : ''),
        'aria-label': aria,
        'aria-current': current ? 'page' : null,
        disabled: disabled
      }, [content || label]);
      b.addEventListener('click', function () { if (!disabled && !current) onPage(target); });
      return el('li', {}, [b]);
    }
    var list = el('ul', { class: 'ac-pager__list' });
    list.appendChild(btn('', 'Previous page', page - 1, false, page === 1, icon('chevron-left')));
    pageWindow(page, pages).forEach(function (n) {
      if (n === '…') list.appendChild(el('li', { class: 'ac-pager__gap', 'aria-hidden': 'true' }, ['…']));
      else list.appendChild(btn(String(n), 'Page ' + n, n, n === page, false));
    });
    list.appendChild(btn('', 'Next page', page + 1, false, page === pages, icon('chevron-right')));
    container.appendChild(list);
  }

  /* ---------------------------------------------------- Search/filter fields */
  function textField(input) {
    return {
      get: function () { return input ? input.value.trim() : ''; },
      set: function (v) { if (input) input.value = v; },
      bind: function (cb) { if (input) input.addEventListener('input', debounce(cb, 150)); }
    };
  }

  function selectField(select) {
    return {
      get: function () { return select ? select.value : ''; },
      set: function (v) {
        if (!select) return;
        select.value = v;
        if (select.value !== v) select.value = '';
      },
      bind: function (cb) { if (select) select.addEventListener('change', cb); }
    };
  }

  /* options: [{value,label}] — first option should be the "All ..." choice with value '' */
  function fillSelect(select, options) {
    if (!select) return;
    clear(select);
    options.forEach(function (o) {
      select.appendChild(el('option', { value: o.value, text: o.label }));
    });
  }

  /* ---------------------------------------------------------- List controller */
  function listController(cfg) {
    var keys = Object.keys(cfg.fields), page = 1;

    function readUrl() {
      var p = new URLSearchParams(window.location.search);
      keys.forEach(function (k) { cfg.fields[k].set(p.get(k) || ''); });
      page = Math.max(1, parseInt(p.get('page'), 10) || 1);
    }

    function state() {
      var s = {};
      keys.forEach(function (k) { s[k] = cfg.fields[k].get(); });
      return s;
    }

    function hasActiveFilter(s) {
      return keys.some(function (k) { return !!s[k]; });
    }

    function writeUrl(s) {
      var p = new URLSearchParams();
      keys.forEach(function (k) { if (s[k]) p.set(k, s[k]); });
      if (page > 1) p.set('page', String(page));
      var qs = p.toString();
      window.history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : ''));
    }

    function render() {
      var s = state();
      var allItems = cfg.items();
      var matches = allItems.filter(function (r) { return cfg.match(r, s); });
      var pages = Math.max(1, Math.ceil(matches.length / cfg.pageSize));
      page = Math.min(page, pages);
      writeUrl(s);
      var start = (page - 1) * cfg.pageSize;
      var slice = matches.slice(start, start + cfg.pageSize);
      if (!matches.length) {
        cfg.listEl.hidden = true;
        cfg.pager.hidden = true;
        if (cfg.onEmpty) {
          cfg.onEmpty({ total: allItems.length, filtered: hasActiveFilter(s), state: s });
        } else {
          cfg.empty.hidden = false;
        }
        if (cfg.status) cfg.status.textContent = allItems.length ? 'No matching results found.' : 'No records available.';
        return;
      }
      cfg.listEl.hidden = false;
      cfg.empty.hidden = true;
      cfg.render(slice);
      if (cfg.status) {
        cfg.status.textContent = 'Showing ' + (start + 1) + '–' + (start + slice.length) + ' of ' + matches.length;
      }
      renderPager(cfg.pager, page, pages, function (n) {
        page = n;
        render();
        var top = cfg.listEl.getBoundingClientRect().top;
        if (top < 0) cfg.listEl.scrollIntoView({ block: 'start' });
      });
    }

    function reset() {
      keys.forEach(function (k) { cfg.fields[k].set(''); });
      page = 1;
      render();
    }

    keys.forEach(function (k) { cfg.fields[k].bind(function () { page = 1; render(); }); });
    readUrl();
    render();
    return { render: render, reset: reset };
  }

  global.PSUAcademicsUI = {
    el: el,
    icon: icon,
    clear: clear,
    plural: plural,
    param: param,
    safeUrl: safeUrl,
    safeEmail: safeEmail,
    resolveAssetUrl: resolveAssetUrl,
    plainParagraphs: plainParagraphs,
    initials: initials,
    collegeBadgeText: collegeBadgeText,
    formatDate: formatDate,
    breadcrumb: breadcrumb,
    collegeLogo: collegeLogo,
    personAvatar: personAvatar,
    setEmptyState: setEmptyState,
    textField: textField,
    selectField: selectField,
    fillSelect: fillSelect,
    listController: listController
  };
})(window);
