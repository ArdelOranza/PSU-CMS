/* news-reveal.js — fade News cards in as they scroll into view (client-ui/news/news.php).
   news.js rebuilds #newsGrid on every search, filter and page change, so this script watches the
   grid and animates whatever cards appear. Cards in the same row enter the viewport together,
   so they reveal together: row by row. */
(function () {
  'use strict';

  var canObserve = 'IntersectionObserver' in window;
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // No support or reduced motion: leave the cards fully visible.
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

  function prepareAll(grid) {
    Array.prototype.forEach.call(grid.querySelectorAll('.news-card'), function (card) {
      if (card.classList.contains('news-reveal')) return;
      card.classList.add('news-reveal');
      io.observe(card);
    });
  }

  function init() {
    var grid = document.getElementById('newsGrid');
    if (!grid) return;
    prepareAll(grid);
    new MutationObserver(function () { prepareAll(grid); }).observe(grid, { childList: true });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
