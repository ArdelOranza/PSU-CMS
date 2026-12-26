/* ac-reveal.js — fade cards in as they scroll into view (Colleges + Departments directories).
   The cards are rendered by colleges.js / departments.js (and re-rendered on search, filter and
   paging), so this script watches each grid and animates whatever cards appear in it.
   Cards in the same row enter the viewport together, so they reveal together: row by row. */
(function () {
  'use strict';

  var GRID_IDS = ['collegeGrid', 'departmentGrid'];
  var CARD = '.ac-card';

  var canObserve = 'IntersectionObserver' in window;
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // Nothing to animate (or no support): leave the cards as they are, fully visible.
  if (!canObserve || reduceMotion) return;

  var io = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      entry.target.classList.add('is-visible');
      io.unobserve(entry.target);
    });
  }, {
    threshold: 0.12,                 // a bit of the card must be on screen
    rootMargin: '0px 0px -40px 0px'  // reveal just before the card reaches the very bottom edge
  });

  function prepare(card) {
    if (card.classList.contains('ac-reveal')) return;
    card.classList.add('ac-reveal');
    io.observe(card);
  }

  function prepareAll(grid) {
    Array.prototype.forEach.call(grid.querySelectorAll(CARD), prepare);
  }

  function watch(grid) {
    prepareAll(grid);
    // The page scripts rebuild the grid on every search / filter / page change.
    new MutationObserver(function () { prepareAll(grid); })
      .observe(grid, { childList: true });
  }

  function init() {
    GRID_IDS.forEach(function (id) {
      var grid = document.getElementById(id);
      if (grid) watch(grid);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
