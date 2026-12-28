/* Home page: open the Contact Us pop-up from the banner button.
   Validation and submission stay in contact.js, loaded on first open.
   Without JavaScript or <dialog> support the link still goes to the Contact page. */
(function () {
  'use strict';

  var trigger = document.querySelector('.home-hero .contact-button');
  var dialog = document.getElementById('contact-dialog');
  if (!trigger || !dialog || typeof dialog.showModal !== 'function') return;

  var pageTitle = document.title;
  var loaded = false;

  trigger.setAttribute('aria-haspopup', 'dialog');

  trigger.addEventListener('click', function (e) {
    if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return; // allow "open in new tab"
    e.preventDefault();
    if (!loaded) {
      var script = document.createElement('script');
      script.src = '../js/contact.js';
      script.onerror = function () { window.location.href = trigger.href; };
      document.body.appendChild(script);
      loaded = true;
    }
    dialog.showModal();
  });

  // Block a native page-reload submit if contact.js has not finished loading.
  dialog.addEventListener('submit', function (e) { e.preventDefault(); });

  Array.prototype.forEach.call(dialog.querySelectorAll('[data-contact-close]'), function (button) {
    button.addEventListener('click', function () { dialog.close(); });
  });

  // After a sent message, show an empty form the next time.
  dialog.addEventListener('close', function () {
    var success = document.getElementById('contact-success');
    if (success.hidden) return; // keep what the visitor has typed
    document.getElementById('contact-form').reset();
    success.hidden = true;
    document.getElementById('contact-form-section').hidden = false;
    document.title = pageTitle;
  });
})();
