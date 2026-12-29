/* Shows cards in batches of 16 (4x4) as the user scrolls.
   Use: add data-lazy-grid to the element that directly contains the cards. */
(function () {
  'use strict';

  var BATCH = 16; // 4 columns x 4 rows

  function setup(grid) {
    var visible = BATCH;

    // Invisible marker placed after the grid. Reaching it loads the next batch.
    var marker = document.createElement('div');
    marker.className = 'lazy-marker';
    marker.setAttribute('aria-hidden', 'true');
    grid.after(marker);
    grid.classList.add('lazy-grid');

    function update() {
      var cards = Array.from(grid.children);
      cards.forEach(function (card, i) {
        card.classList.toggle('lazy-hidden', i >= visible);
        card.classList.toggle('lazy-show', i < visible);
      });
      // Observe again so it still fires if the marker is already on screen.
      scrollWatcher.unobserve(marker);
      if (cards.length > visible) scrollWatcher.observe(marker);
    }

    var scrollWatcher = new IntersectionObserver(function (entries) {
      if (entries.some(function (e) { return e.isIntersecting; })) {
        visible += BATCH;
        update();
      }
    });

    // When a search or filter redraws the cards, start again from the first 16.
    new MutationObserver(function () {
      visible = BATCH;
      update();
    }).observe(grid, { childList: true });

    update();
  }

  function init() {
    document.querySelectorAll('[data-lazy-grid]').forEach(setup);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
