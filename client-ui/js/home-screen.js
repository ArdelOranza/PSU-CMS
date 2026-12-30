(function () {
  'use strict';

  var apiBase = (window.CMS && CMS.config && CMS.config.apiBase) ? CMS.config.apiBase : 'http://127.0.0.1:8001/api';
  var MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
  var DAYS = ['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'];

  var state = {
    campus: '',
    campusLabel: 'All Campuses',
    news: [],
    events: [],
    announcements: [],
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

  function svgIcon(paths, cls) {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    if (cls) svg.setAttribute('class', cls);
    paths.forEach(function (spec) {
      var child = document.createElementNS(ns, spec.tag || 'path');
      Object.keys(spec).forEach(function (k) {
        if (k !== 'tag') child.setAttribute(k, spec[k]);
      });
      svg.appendChild(child);
    });
    return svg;
  }

  function arrowSvg(cls) {
    return svgIcon([{ d: 'M5 12h14m-7-7 7 7-7 7' }], cls);
  }

  function formatDate(iso) {
    if (!iso) return '';
    var d = new Date(String(iso).length === 10 ? iso + 'T00:00:00' : String(iso).replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function formatTime(hhmm) {
    if (!hhmm) return '';
    var parts = String(hhmm).split(':');
    var h = parseInt(parts[0], 10);
    var m = parts[1] || '00';
    if (isNaN(h)) return '';
    var suffix = h >= 12 ? 'PM' : 'AM';
    var h12 = h % 12 || 12;
    return h12 + ':' + m + ' ' + suffix;
  }

  function stripHtml(html) {
    return String(html || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  }

  function excerpt(text, max) {
    var s = stripHtml(text);
    return s.length > max ? s.slice(0, max).replace(/\s+\S*$/, '') + '\u2026' : s;
  }

  function campusMatches(itemCampus) {
    if (!state.campus) return true;
    if (!itemCampus || itemCampus === 'All Campuses') return true;
    return String(itemCampus).toLowerCase() === state.campus.toLowerCase();
  }

  function eventStatus(ev) {
    var today = new Date().toISOString().slice(0, 10);
    var start = ev.startDate || '';
    var end = ev.endDate || start;
    if (end && end < today) return 'completed';
    if (start && start <= today && (!end || end >= today)) return 'ongoing';
    return 'upcoming';
  }

  function renderNews() {
    var box = document.getElementById('home-featured-news');
    if (!box) return;
    while (box.firstChild) box.removeChild(box.firstChild);

    var items = state.news.filter(function (n) { return campusMatches(n.campus); }).slice(0, 4);
    if (!items.length) {
      box.appendChild(el('div', { class: 'home-empty-card' }, [
        el('p', { text: 'No published news stories yet. Stories added in the admin panel will appear here.' })
      ]));
      return;
    }

    var lead = items[0];
    var leadHref = '../news/news-details.php?id=' + encodeURIComponent(lead.id);
    var leadMeta = ['Posted ' + window.CMS.ui.formatWithAgo(lead.publishedAt), lead.campus || 'All Campuses'].filter(Boolean).join(' \u00B7 ');
    var mainCard = el('a', { class: 'featured-main-card', href: leadHref }, [
      lead.image ? el('img', { class: 'featured-main-photo', src: lead.image, alt: lead.title || '' }) : null,
      el('div', { class: 'featured-main-overlay' }, [
        el('div', { class: 'featured-main-meta' }, [
          lead.category ? el('span', { class: 'featured-category featured-category-awards', text: lead.category }) : null,
          leadMeta ? el('span', { class: 'featured-main-date', text: leadMeta }) : null
        ]),
        el('h3', { text: lead.title || 'Untitled Story' }),
        el('p', { text: excerpt(lead.shortDescription || lead.content, 140) })
      ])
    ]);
    box.appendChild(mainCard);

    var listWrap = el('div', { class: 'featured-news-list' });
    items.slice(1).forEach(function (n) {
      var href = '../news/news-details.php?id=' + encodeURIComponent(n.id);
      var meta = ['Posted ' + window.CMS.ui.formatWithAgo(n.publishedAt), n.campus || 'All Campuses'].filter(Boolean).join(' \u00B7 ');
      listWrap.appendChild(el('a', { class: 'featured-list-card', href: href }, [
        n.image ? el('img', { class: 'featured-list-photo', src: n.image, alt: '' }) : el('div', { class: 'featured-list-photo featured-list-photo--empty', 'aria-hidden': 'true' }),
        el('div', { class: 'featured-list-copy' }, [
          n.category ? el('span', { class: 'featured-category featured-category-news', text: n.category }) : null,
          el('h3', { text: n.title || 'Untitled Story' }),
          meta ? el('p', { text: meta }) : null
        ])
      ]));
    });
    if (listWrap.children.length) box.appendChild(listWrap);
  }

  function renderEvents() {
    var box = document.getElementById('home-event-list');
    if (!box) return;
    while (box.firstChild) box.removeChild(box.firstChild);

    var items = state.events.filter(function (e) { return campusMatches(e.campus); }).slice(0, 3);
    if (!items.length) {
      box.appendChild(el('div', { class: 'home-empty-card' }, [
        el('p', { text: 'No published events yet. Events added in the admin panel will appear here.' })
      ]));
      return;
    }

    var variants = ['', ' event-card-blue', ' event-card-navy'];
    items.forEach(function (ev, idx) {
      var href = '../events/event-details.php?id=' + encodeURIComponent(ev.id);
      var d = ev.startDate ? new Date(ev.startDate + 'T00:00:00') : null;
      var mon = d && !isNaN(d.getTime()) ? MONTHS[d.getMonth()] : 'TBD';
      var dayNum = d && !isNaN(d.getTime()) ? String(d.getDate()) : '--';
      var wk = d && !isNaN(d.getTime()) ? DAYS[d.getDay()] : '';
      var st = eventStatus(ev);
      var stLabel = st.charAt(0).toUpperCase() + st.slice(1);
      var timeStr = formatTime(ev.startTime);

      var card = el('article', { class: 'event-card' + variants[idx % variants.length] }, [
        el('div', { class: 'event-date' }, [
          el('span', { text: mon }),
          el('strong', { text: dayNum }),
          el('span', { text: wk })
        ]),
        el('div', { class: 'event-details' }, [
          el('div', { class: 'event-tags' }, [
            el('span', { text: ev.categoryName || 'Event' }),
            el('span', { class: 'event-status' + (st === 'ongoing' ? ' event-status-ongoing' : ''), text: stLabel })
          ]),
          el('h3', { text: ev.title || 'Untitled Event' }),
          el('div', { class: 'event-meta' }, [
            timeStr ? el('span', {}, [
              svgIcon([{ tag: 'circle', cx: '12', cy: '12', r: '9' }, { d: 'M12 7v5l3 2' }]),
              document.createTextNode(' ' + timeStr)
            ]) : null,
            (ev.campus || ev.venue) ? el('span', {}, [
              svgIcon([{ d: 'M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z' }, { tag: 'circle', cx: '12', cy: '10', r: '2.5' }]),
              document.createTextNode(' ' + (ev.campus || ev.venue))
            ]) : null
          ])
        ]),
        el('a', { class: 'event-link', href: href, 'aria-label': 'View ' + (ev.title || 'event') }, [arrowSvg()])
      ]);
      card.addEventListener('click', function (e) {
        if (!e.target.closest('a')) window.location.href = href;
      });
      box.appendChild(card);
    });
  }

  function renderAnnouncements() {
    var box = document.getElementById('home-announcement-list');
    if (!box) return;
    while (box.firstChild) box.removeChild(box.firstChild);

    var items = state.announcements.filter(function (a) { return campusMatches(a.campus); }).slice(0, 4);
    if (!items.length) {
      box.appendChild(el('div', { class: 'home-empty-card' }, [
        el('p', { text: 'No published announcements yet. Announcements added in the admin panel will appear here.' })
      ]));
      return;
    }

    items.forEach(function (a) {
      var href = '../announcements/announcement-details.php?id=' + encodeURIComponent(a.id);
      var isUrgent = String(a.priority || '').toLowerCase() === 'urgent';
      var metaText = ['Posted ' + window.CMS.ui.formatWithAgo(a.publishedAt), a.campus || 'All Campuses'].filter(Boolean).join(' \u00B7 ');
      var card = el('a', { class: 'announcement-card' + (isUrgent ? ' announcement-urgent' : ''), href: href }, [
        el('div', { class: 'announcement-meta' }, [
          el('span', { class: isUrgent ? 'announcement-priority' : 'announcement-normal', text: isUrgent ? 'Urgent' : 'Normal' }),
          el('span', { text: metaText }),
          arrowSvg('announcement-arrow')
        ]),
        el('h3', { text: a.title || 'Untitled Announcement' }),
        el('div', { class: 'announcement-info' }, [
          a.expiresAt ? el('span', {}, [
            svgIcon([{ d: 'M7 3v3m10-3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13H4V6a1 1 0 0 1 1-1Z' }]),
            document.createTextNode('Valid until ' + formatDate(a.expiresAt))
          ]) : null,
          a.attachment ? el('span', {}, [
            svgIcon([{ d: 'M8 12.5 14.5 6a3 3 0 0 1 4.2 4.2l-8.5 8.5a5 5 0 0 1-7.1-7.1L11 3.7' }]),
            document.createTextNode('1 attachment')
          ]) : null
        ])
      ]);
      box.appendChild(card);
    });
  }

  function renderAll() {
    renderNews();
    renderEvents();
    renderAnnouncements();
    var loc = document.getElementById('home-announcement-location');
    if (loc && loc.lastChild && loc.lastChild.nodeType === 3) {
      loc.lastChild.textContent = ' Showing announcements for ' + state.campusLabel;
    }
  }

  function buildCampusFilter(campusList) {
    var container = document.querySelector('#campus-filter-controls');
    if (!container) return;
    while (container.firstChild) container.removeChild(container.firstChild);

    var options = [['', 'All Campuses']].concat(campusList.map(function (c) {
      return [c.name, c.name];
    }));

    var control = el('div', { class: 'campus-filter-control', 'data-filter-id': 'campus' });
    var trigger = el('button', {
      class: 'campus-filter-trigger',
      id: 'campus-filter-campus-trigger',
      type: 'button',
      'aria-haspopup': 'listbox',
      'aria-expanded': 'false',
      'aria-controls': 'campus-filter-campus-options'
    }, [
      el('span', { class: 'campus-filter-trigger-value', text: 'All Campuses' }),
      svgIcon([{ d: 'm6 9 6 6 6-6' }])
    ]);

    var menu = el('div', {
      class: 'campus-filter-menu',
      id: 'campus-filter-campus-options',
      role: 'listbox',
      'aria-label': 'Campus options',
      hidden: 'hidden'
    });

    options.forEach(function (pair) {
      var opt = el('div', {
        class: 'campus-filter-option',
        'data-value': pair[0],
        role: 'option',
        tabindex: '-1',
        'aria-selected': String(pair[0] === state.campus)
      }, [
        el('span', { class: 'campus-filter-option-label', text: pair[1] }),
        svgIcon([{ d: 'm5 12 4 4L19 6' }], 'campus-filter-option-check')
      ]);
      menu.appendChild(opt);
    });

    control.appendChild(trigger);
    control.appendChild(menu);
    container.appendChild(control);

    function closeMenu() {
      trigger.setAttribute('aria-expanded', 'false');
      menu.hidden = true;
    }

    trigger.addEventListener('click', function () {
      var expanded = trigger.getAttribute('aria-expanded') === 'true';
      if (expanded) closeMenu();
      else {
        trigger.setAttribute('aria-expanded', 'true');
        menu.hidden = false;
      }
    });

    menu.addEventListener('click', function (e) {
      var opt = e.target.closest('.campus-filter-option');
      if (!opt) return;
      state.campus = opt.dataset.value || '';
      state.campusLabel = opt.querySelector('.campus-filter-option-label').textContent;
      trigger.querySelector('.campus-filter-trigger-value').textContent = state.campusLabel;
      menu.querySelectorAll('.campus-filter-option').forEach(function (o) {
        o.setAttribute('aria-selected', String(o === opt));
      });
      closeMenu();
      renderAll();
    });

    document.addEventListener('click', function (e) {
      if (!control.contains(e.target)) closeMenu();
    });
  }

  function safeBannerUrl(url) {
    var value = String(url || '').trim();
    return /^(https?:\/\/|mailto:|\/|#)/i.test(value) ? value : '#';
  }

  function renderHeroBanners(banners) {
    var hero = document.querySelector('.home-hero');
    if (!hero || !Array.isArray(banners) || !banners.length) return false;
    var content = hero.querySelector('.hero-content');
    if (!content) return false;
    var pagination = content.querySelector('.hero-pagination');

    Array.prototype.slice.call(content.querySelectorAll('.hero-slide')).forEach(function (slide) {
      slide.remove();
    });

    banners.forEach(function (banner, index) {
      var title = String(banner.title || '').trim() || 'Pangasinan State University';
      var subtitle = String(banner.subtitle || '').replace(/\s+/g, ' ').trim();
      var label = String(banner.button_label || '').trim();
      var url = String(banner.button_url || '').trim();
      var slide = el('article', { class: 'hero-slide' });
      slide.hidden = index !== 0;
      if (banner.image_url) slide.setAttribute('data-bg', banner.image_url);

      slide.appendChild(el('p', { class: 'hero-eyebrow', text: 'Pangasinan State University' }));
      var heading = index === 0 ? 'h1' : 'h2';
      slide.appendChild(el(heading, index === 0 ? { id: 'hero-title', text: title } : { text: title }));
      if (subtitle) slide.appendChild(el('p', { class: 'hero-description', text: subtitle }));
      if (label) {
        var linkAttrs = {
          class: 'hero-button hero-button-primary',
          href: safeBannerUrl(url || '../news/news.php'),
          text: label
        };
        if (/^https?:\/\//i.test(String(linkAttrs.href))) {
          linkAttrs.target = '_blank';
          linkAttrs.rel = 'noopener';
        }
        slide.appendChild(el('div', { class: 'hero-actions' }, [el('a', linkAttrs)]));
      }
      content.insertBefore(slide, pagination || null);
    });

    if (!pagination) {
      pagination = el('div', {
        class: 'hero-pagination',
        role: 'group',
        'aria-label': 'Choose a hero slide'
      });
      content.appendChild(pagination);
    }
    while (pagination.firstChild) pagination.removeChild(pagination.firstChild);
    banners.forEach(function (banner, index) {
      pagination.appendChild(el('button', {
        type: 'button',
        class: index === 0 ? 'pagination-current' : 'pagination-dot',
        'aria-label': 'Go to slide ' + (index + 1),
        'aria-current': index === 0 ? 'true' : null
      }));
    });

    hero.classList.add('hero-has-banner');
    return true;
  }

  function initHero() {
    var hero = document.querySelector('.home-hero');
    if (!hero) return;
    var slides = Array.prototype.slice.call(hero.querySelectorAll('.hero-slide'));
    if (!slides.length) return;
    var pagination = Array.prototype.slice.call(hero.querySelectorAll('.hero-pagination button'));
    var currentSlide = 0;
    var autoplayDelay = 7000;
    var autoplayTimer = null;
    var autoplayPaused = false;
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function setBackground(slide) {
      var bg = slide ? slide.getAttribute('data-bg') : '';
      if (bg) {
        hero.style.backgroundSize = 'cover';
        hero.style.backgroundPosition = 'center';
        hero.style.backgroundImage = 'url("' + String(bg).replace(/["\\\r\n]/g, encodeURIComponent) + '")';
      } else {
        hero.style.backgroundImage = '';
      }
    }

    function showSlide(index, direction) {
      currentSlide = (index + slides.length) % slides.length;
      slides.forEach(function (slide, slideIndex) {
        slide.classList.remove('is-entering-next', 'is-entering-previous');
        slide.hidden = slideIndex !== currentSlide;
      });
      var activeSlide = slides[currentSlide];
      setBackground(activeSlide);
      void activeSlide.offsetWidth;
      activeSlide.classList.add(direction === 'previous' ? 'is-entering-previous' : 'is-entering-next');
      pagination.forEach(function (button, slideIndex) {
        button.classList.toggle('pagination-current', slideIndex === currentSlide);
        button.classList.toggle('pagination-dot', slideIndex !== currentSlide);
        if (slideIndex === currentSlide) button.setAttribute('aria-current', 'true');
        else button.removeAttribute('aria-current');
      });
    }

    function stopAutoplay() {
      if (autoplayTimer) {
        window.clearInterval(autoplayTimer);
        autoplayTimer = null;
      }
    }

    function startAutoplay() {
      stopAutoplay();
      if (reduceMotion || slides.length < 2) return;
      autoplayTimer = window.setInterval(function () {
        if (autoplayPaused || document.hidden) return;
        showSlide(currentSlide + 1, 'next');
      }, autoplayDelay);
    }

    function restartAutoplay() {
      stopAutoplay();
      startAutoplay();
    }

    var prevBtn = hero.querySelector('.hero-previous');
    var nextBtn = hero.querySelector('.hero-next');
    if (slides.length < 2) {
      if (prevBtn) prevBtn.hidden = true;
      if (nextBtn) nextBtn.hidden = true;
      var paginationWrap = hero.querySelector('.hero-pagination');
      if (paginationWrap) paginationWrap.hidden = true;
    }
    if (prevBtn) prevBtn.addEventListener('click', function () { showSlide(currentSlide - 1, 'previous'); restartAutoplay(); });
    if (nextBtn) nextBtn.addEventListener('click', function () { showSlide(currentSlide + 1, 'next'); restartAutoplay(); });
    pagination.forEach(function (button, index) {
      button.addEventListener('click', function () {
        showSlide(index, index >= currentSlide ? 'next' : 'previous');
        restartAutoplay();
      });
    });

    hero.addEventListener('mouseenter', function () { autoplayPaused = true; });
    hero.addEventListener('mouseleave', function () { autoplayPaused = false; });
    hero.addEventListener('focusin', function () { autoplayPaused = true; });
    hero.addEventListener('focusout', function () { autoplayPaused = false; });

    setBackground(slides[0]);
    startAutoplay();
  }

  function applySectionOrder(order) {
    if (!Array.isArray(order) || !order.length) return;
    var main = document.getElementById('main');
    if (!main) return;
    var hero = main.querySelector('.home-hero');
    var quickLinks = main.querySelector('.quick-links');
    var featured = main.querySelector('.featured-news');
    var glance = main.querySelector('.at-a-glance');
    var evAnn = main.querySelector('.events-announcements');
    var academics = main.querySelector('.academics-section');
    var docLib = main.querySelector('.document-library');

    var insertedEvAnn = false;
    var nodes = [];
    order.forEach(function (key) {
      if (key === 'banner') {
        if (hero) nodes.push(hero);
        if (quickLinks) nodes.push(quickLinks);
      } else if (key === 'featured_news') {
        if (featured) nodes.push(featured);
      } else if (key === 'events' || key === 'announcements') {
        if (evAnn && !insertedEvAnn) {
          insertedEvAnn = true;
          nodes.push(evAnn);
          var evIdx = order.indexOf('events');
          var annIdx = order.indexOf('announcements');
          var evSec = evAnn.querySelector('.upcoming-events');
          var annSec = evAnn.querySelector('.announcements');
          if (evSec && annSec) {
            if (annIdx !== -1 && evIdx !== -1 && annIdx < evIdx) {
              evAnn.insertBefore(annSec, evSec);
            } else {
              evAnn.insertBefore(evSec, annSec);
            }
          }
        }
      } else if (key === 'about') {
        if (glance) nodes.push(glance);
        if (academics) nodes.push(academics);
      }
    });
    if (docLib) nodes.push(docLib);
    nodes.forEach(function (n) { main.appendChild(n); });
  }

  function fetchJson(path) {
    return fetch(apiBase + path, { headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; });
  }

  document.addEventListener('DOMContentLoaded', function () {
    buildCampusFilter([]);

    Promise.all([
      fetchJson('/public/options'),
      fetchJson('/public/news'),
      fetchJson('/public/events'),
      fetchJson('/public/announcements'),
      fetchJson('/homepage/public')
    ]).then(function (res) {
      var opts = res[0] || {};
      state.campuses = Array.isArray(opts.campuses) ? opts.campuses : [];
      state.news = Array.isArray(res[1]) ? res[1] : [];
      state.events = Array.isArray(res[2]) ? res[2] : [];
      state.announcements = Array.isArray(res[3]) ? res[3] : [];
      var homepage = res[4] && res[4].data ? res[4].data : null;
      if (homepage && Array.isArray(homepage.banners)) {
        renderHeroBanners(homepage.banners.filter(function (b) { return b.is_active !== false; }));
      }

      if (opts.layout && Array.isArray(opts.layout.order)) applySectionOrder(opts.layout.order);
      buildCampusFilter(state.campuses);
      renderAll();
      initHero();
    });
  });
})();
