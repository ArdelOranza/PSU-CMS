/* ==========================================================================
   theme-page.js — Theme Settings page. Persists theme settings to the plain-PHP API
   (/api/site-settings) and localStorage, applies them immediately in admin-ui,
   and supports opening a live preview of the public client-ui website.
   ========================================================================== */
(function () {
  var ui = CMS.ui, settings = CMS.settings, theme = CMS.theme;
  var cards = [].slice.call(document.querySelectorAll('[data-theme-value]'));
  var primary = document.getElementById('themePrimary');
  var secondary = document.getElementById('themeSecondary');
  var font = document.getElementById('themeFont');
  var form = document.getElementById('themeForm');
  var previewBtn = document.getElementById('themePreview');
  var selected = 'classic';
  var savedState = theme.normalize(settings.get('theme'));

  ui.setOptions(font, Object.keys(theme.FONTS).map(function (k) { return { value: k, label: theme.FONTS[k].label }; }), 'inter');

  function paintCards(activeValue) {
    cards.forEach(function (c) {
      var v = c.getAttribute('data-theme-value');
      c.setAttribute('aria-checked', v === selected ? 'true' : 'false');
      c.querySelector('.theme-active').hidden = v !== activeValue;
    });
  }

  function renderForm(rec) {
    var t = theme.normalize(rec);
    savedState = t;
    selected = t.theme;
    primary.value = t.primary;
    secondary.value = t.secondary;
    ui.setOptions(font, Object.keys(theme.FONTS).map(function (k) { return { value: k, label: theme.FONTS[k].label }; }), t.font);
    ui.clearErrors(form);
    paintCards(t.theme);
  }

  function load() {
    renderForm(settings.get('theme'));
    if (!window.CMS || !CMS.api) return;
    CMS.api.get('/site-settings')
      .then(function (res) {
        var data = res && res.data ? res.data : {};
        if (!data.theme_preset && !data.theme_primary && !data.theme_secondary && !data.theme_font) return;
        var remote = theme.normalize({
          theme: data.theme_preset,
          primary: data.theme_primary,
          secondary: data.theme_secondary,
          font: data.theme_font
        });
        settings.save('theme', remote);
        theme.apply(remote);
        renderForm(remote);
      })
      .catch(function () {});
  }

  function draft() {
    ui.clearErrors(form);
    var ok = true;
    [primary, secondary].forEach(function (input) {
      input.value = input.value.trim();
      if (input.value && input.value.charAt(0) !== '#') input.value = '#' + input.value;
      if (!theme.isHex(input.value)) {
        ui.setError(input, 'Use a 6-digit hex color, like #1E4FA3.');
        ok = false;
      }
    });
    return ok ? { theme: selected, primary: primary.value.toUpperCase(), secondary: secondary.value.toUpperCase(), font: font.value } : null;
  }

  cards.forEach(function (c) {
    c.addEventListener('click', function () {
      selected = c.getAttribute('data-theme-value');
      paintCards(savedState.theme);
    });
  });

  [primary, secondary].forEach(function (i) {
    i.addEventListener('input', function () {
      if (i.closest('.cms-field').classList.contains('has-error')) draft();
    });
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var d = draft();
    if (!d) { ui.toast('Please fix the highlighted colors.', 'error'); return; }

    var submitBtn = form.querySelector('button[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;

    var persist = (window.CMS && CMS.api)
      ? CMS.api.put('/site-settings', {
          settings: {
            theme_preset: d.theme,
            theme_primary: d.primary,
            theme_secondary: d.secondary,
            theme_font: d.font
          }
        })
      : Promise.resolve();

    persist
      .then(function () {
        settings.save('theme', d);
        savedState = theme.apply(d);
        paintCards(savedState.theme);
        ui.toast('Theme saved and applied to both Admin and public site.', 'success');
      })
      .catch(function (err) {
        ui.toast(err && err.message ? err.message : 'Could not save theme settings to the server.', 'error');
      })
      .finally(function () {
        if (submitBtn) submitBtn.disabled = false;
      });
  });

  previewBtn.addEventListener('click', function () {
    var d = draft();
    if (!d) { ui.toast('Please fix the highlighted colors.', 'error'); return; }
    theme.apply(d);
    var qs = new URLSearchParams({
      theme_preset: d.theme,
      theme_primary: d.primary,
      theme_secondary: d.secondary,
      theme_font: d.font
    });
    window.open('../../client-ui/home/home-screen.html?' + qs.toString(), '_blank', 'noopener');
    ui.toast('Opened live website preview in a new tab.', 'info');
  });

  load();
})();
