(function () {
  var ui = CMS.ui, api = CMS.api;
  var sections = {
    banner: 'Banner',
    featured_news: 'Featured News',
    announcements: 'Announcements',
    events: 'Events',
    about: 'About PSU'
  };
  var defaults = {
    header: 'logo-center',
    footer: 'three-columns',
    menu: 'primary',
    order: Object.keys(sections)
  };
  var headerOptions = [
    { value: 'logo-left', label: 'Logo left, menu right' },
    { value: 'logo-center', label: 'Logo centered, menu below' }
  ];
  var footerOptions = [
    { value: 'three-columns', label: 'Three columns' },
    { value: 'two-columns', label: 'Two columns' },
    { value: 'simple', label: 'Single column' }
  ];
  var menuOptions = [
    { value: 'primary', label: 'Primary Menu' },
    { value: 'compact', label: 'Compact Menu (without Academics)' }
  ];

  function init() {
    var list = document.getElementById('sectionList');
    var preview = document.getElementById('layoutPreview');
    var header = document.getElementById('f_header');
    var footer = document.getElementById('f_footer');
    var menu = document.getElementById('f_menu');
    var form = document.getElementById('layoutForm');
    var saveButton = document.getElementById('layoutSave');
    var draggedItem = null;
    var draggedPreview = null;
    var dragBlocked = false;

    ui.setOptions(header, headerOptions);
    ui.setOptions(footer, footerOptions);
    ui.setOptions(menu, menuOptions);
    saveButton.disabled = true;

    function currentOrder() {
      return [].map.call(list.querySelectorAll('.res-section-item'), function (item) {
        return item.getAttribute('data-key');
      });
    }

    function renderSections(order) {
      ui.clear(list);
      order.forEach(function (key, index) {
        var label = sections[key];
        var item = ui.el('li', { class: 'res-section-item', 'data-key': key, draggable: 'true' }, [
          ui.el('i', { class: 'bi bi-list res-section-handle', 'aria-hidden': 'true', title: 'Drag to reorder' }),
          ui.el('span', { class: 'res-section-label', text: label }),
          ui.el('span', { class: 'res-section-moves' }, [
            ui.el('button', { type: 'button', class: 'res-move', 'data-move': 'up', 'aria-label': 'Move ' + label + ' up' }, [ui.icon('arrow-up')]),
            ui.el('button', { type: 'button', class: 'res-move', 'data-move': 'down', 'aria-label': 'Move ' + label + ' down' }, [ui.icon('arrow-down')])
          ])
        ]);
        if (index === 0) item.querySelector('[data-move="up"]').disabled = true;
        if (index === order.length - 1) item.querySelector('[data-move="down"]').disabled = true;
        list.appendChild(item);
      });
    }

    function syncMoves() {
      var items = [].slice.call(list.querySelectorAll('.res-section-item'));
      items.forEach(function (item, index) {
        item.querySelector('[data-move="up"]').disabled = index === 0;
        item.querySelector('[data-move="down"]').disabled = index === items.length - 1;
      });
    }

    function wireElement(tag, className, children) {
      return ui.el(tag, { class: className, 'aria-hidden': 'true' }, children || []);
    }

    function editFlag() {
      return ui.el('span', { class: 'res-pv-edit-icon', 'aria-hidden': 'true' }, [ui.icon('pencil')]);
    }

    function sectionWire(key) {
      var wire = wireElement('span', 'res-pv-sk res-pv-sk--' + key);
      if (key === 'banner') {
        wire.appendChild(wireElement('span', 'res-pv-sk-img'));
        wire.appendChild(wireElement('span', 'res-pv-sk-copy', [
          wireElement('span', 'res-pv-sk-line res-pv-sk-line--lg'),
          wireElement('span', 'res-pv-sk-line'),
          wireElement('span', 'res-pv-sk-button')
        ]));
      } else if (key === 'announcements') {
        [0, 1, 2].forEach(function () {
          wire.appendChild(wireElement('span', 'res-pv-sk-row', [
            wireElement('span', 'res-pv-sk-dot'),
            wireElement('span', 'res-pv-sk-line')
          ]));
        });
      } else if (key === 'featured_news') {
        [0, 1, 2].forEach(function () {
          wire.appendChild(wireElement('span', 'res-pv-sk-card', [
            wireElement('span', 'res-pv-sk-card-img'),
            wireElement('span', 'res-pv-sk-line')
          ]));
        });
      } else if (key === 'events') {
        [0, 1].forEach(function () {
          wire.appendChild(wireElement('span', 'res-pv-sk-row', [
            wireElement('span', 'res-pv-sk-date'),
            wireElement('span', 'res-pv-sk-line')
          ]));
        });
      } else if (key === 'about') {
        wire.appendChild(wireElement('span', 'res-pv-sk-img res-pv-sk-img--square'));
        wire.appendChild(wireElement('span', 'res-pv-sk-copy', [
          wireElement('span', 'res-pv-sk-line'),
          wireElement('span', 'res-pv-sk-line'),
          wireElement('span', 'res-pv-sk-line res-pv-sk-line--sm')
        ]));
      } else {
        wire.appendChild(wireElement('span', 'res-pv-sk-line'));
      }
      return wire;
    }

    function footerWire(columns) {
      var wire = wireElement('span', 'res-pv-sk res-pv-sk--footer');
      for (var i = 0; i < columns; i += 1) {
        wire.appendChild(wireElement('span', 'res-pv-sk-footer-col', [
          wireElement('span', 'res-pv-sk-line'),
          wireElement('span', 'res-pv-sk-line'),
          wireElement('span', 'res-pv-sk-line')
        ]));
      }
      return wire;
    }

    function renderPreview() {
      var headerValue = header.value || defaults.header;
      var footerValue = footer.value || defaults.footer;
      var menuValue = menu.value || defaults.menu;
      var headerLabel = headerValue === 'logo-center' ? 'PSU logo · Centered header' : 'PSU logo · Left header';
      var menuLabel = menuValue === 'compact' ? 'Compact navigation' : 'Primary navigation';
      var footerLabel = footerOptions.filter(function (option) { return option.value === footerValue; })[0].label + ' footer';
      var footerColumns = footerValue === 'three-columns' ? 3 : footerValue === 'two-columns' ? 2 : 1;
      preview.setAttribute('data-header', headerValue);
      preview.setAttribute('data-footer', footerValue);
      preview.setAttribute('data-menu', menuValue);
      ui.clear(preview);

      preview.appendChild(ui.el('button', {
        type: 'button',
        class: 'res-pv-block res-pv-header res-pv-editable',
        'data-control': 'f_header',
        title: 'Click to edit header layout',
        'aria-label': 'Header: ' + headerLabel + '. Click to edit.'
      }, [
        wireElement('span', 'res-pv-sk-logo'),
        ui.el('span', { class: 'res-pv-label', text: headerLabel }),
        editFlag()
      ]));

      preview.appendChild(ui.el('button', {
        type: 'button',
        class: 'res-pv-block res-pv-nav res-pv-editable',
        'data-control': 'f_menu',
        title: 'Click to edit navigation menu',
        'aria-label': 'Navigation: ' + menuLabel + '. Click to edit.'
      }, [
        ui.el('span', { class: 'res-pv-label', text: menuLabel }),
        wireElement('span', 'res-pv-sk res-pv-sk--nav', (menuValue === 'compact' ? [0, 1, 2] : [0, 1, 2, 3, 4]).map(function () {
          return wireElement('span', 'res-pv-sk-nav-bar');
        })),
        editFlag()
      ]));

      var sectionContainer = ui.el('div', { class: 'res-pv-sections' });
      currentOrder().forEach(function (key) {
        sectionContainer.appendChild(ui.el('div', {
          class: 'res-pv-block res-pv-section',
          'data-key': key,
          draggable: 'true',
          tabindex: '0',
          role: 'button',
          title: 'Drag to reorder. Use the up and down arrow keys to move.',
          'aria-label': sections[key] + ' section. Drag or use arrow keys to reorder.'
        }, [
          ui.el('span', { class: 'res-pv-grip', 'aria-hidden': 'true' }, [ui.icon('grip-vertical')]),
          ui.el('span', { class: 'res-pv-label', text: sections[key] }),
          sectionWire(key)
        ]));
      });
      preview.appendChild(sectionContainer);

      preview.appendChild(ui.el('button', {
        type: 'button',
        class: 'res-pv-block res-pv-footer res-pv-editable',
        'data-control': 'f_footer',
        title: 'Click to edit footer layout',
        'aria-label': 'Footer: ' + footerLabel + '. Click to edit.'
      }, [
        ui.el('span', { class: 'res-pv-label', text: footerLabel }),
        footerWire(footerColumns),
        editFlag()
      ]));
    }

    function normalizeOrder(value) {
      var order = [];
      if (Array.isArray(value)) {
        value.forEach(function (key) {
          if (Object.prototype.hasOwnProperty.call(sections, key) && order.indexOf(key) === -1) order.push(key);
        });
      }
      Object.keys(sections).forEach(function (key) {
        if (order.indexOf(key) === -1) order.push(key);
      });
      return order;
    }

    function applySettings(settings) {
      settings = settings || {};
      header.value = headerOptions.some(function (option) { return option.value === settings.header_layout; })
        ? settings.header_layout : defaults.header;
      footer.value = footerOptions.some(function (option) { return option.value === settings.footer_layout; })
        ? settings.footer_layout : defaults.footer;
      menu.value = menuOptions.some(function (option) { return option.value === settings.menu_layout; })
        ? settings.menu_layout : defaults.menu;
      ui.syncSelect(header);
      ui.syncSelect(footer);
      ui.syncSelect(menu);
      renderSections(normalizeOrder(settings.homepage_section_order));
      renderPreview();
    }

    function finishDrag() {
      if (!draggedItem) return;
      var moved = draggedItem;
      draggedItem.classList.remove('is-dragging');
      list.classList.remove('is-dragging');
      draggedItem = null;
      syncMoves();
      renderPreview();
      moved.classList.add('is-moved');
      window.setTimeout(function () { moved.classList.remove('is-moved'); }, 450);
    }

    list.addEventListener('mousedown', function (event) {
      dragBlocked = !!event.target.closest('button, a, input, select, textarea');
    });

    list.addEventListener('dragstart', function (event) {
      var item = event.target.closest('.res-section-item');
      if (!item || dragBlocked) {
        event.preventDefault();
        return;
      }
      draggedItem = item;
      item.classList.add('is-dragging');
      list.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        try { event.dataTransfer.setData('text/plain', item.getAttribute('data-key')); } catch (error) { /* older browsers */ }
        if (event.dataTransfer.setDragImage) event.dataTransfer.setDragImage(item, 24, 24);
      }
    });

    list.addEventListener('dragover', function (event) {
      if (!draggedItem) return;
      event.preventDefault();
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
      var target = event.target.closest ? event.target.closest('.res-section-item') : null;
      if (!target || target === draggedItem) return;
      var rect = target.getBoundingClientRect();
      var before = event.clientY < rect.top + rect.height / 2;
      var reference = before ? target : target.nextElementSibling;
      if (reference === draggedItem || reference === draggedItem.nextElementSibling) return;
      list.insertBefore(draggedItem, reference);
      syncMoves();
      renderPreview();
    });

    list.addEventListener('drop', function (event) {
      if (!draggedItem) return;
      event.preventDefault();
      finishDrag();
    });

    list.addEventListener('dragend', function () {
      finishDrag();
    });

    function syncListFromPreview() {
      [].forEach.call(preview.querySelectorAll('.res-pv-section'), function (block) {
        var key = block.getAttribute('data-key');
        var item = list.querySelector('.res-section-item[data-key="' + key + '"]');
        if (item) list.appendChild(item);
      });
      syncMoves();
    }

    function finishPreviewDrag() {
      if (!draggedPreview) return;
      draggedPreview.classList.remove('is-dragging');
      preview.classList.remove('is-dragging');
      draggedPreview = null;
      renderPreview();
      syncMoves();
    }

    preview.addEventListener('dragstart', function (event) {
      var block = event.target.closest ? event.target.closest('.res-pv-section') : null;
      if (!block) return;
      if (event.target.closest && event.target.closest('button')) {
        event.preventDefault();
        return;
      }
      draggedPreview = block;
      block.classList.add('is-dragging');
      preview.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        try { event.dataTransfer.setData('text/plain', block.getAttribute('data-key')); } catch (error) { /* older browsers */ }
        if (event.dataTransfer.setDragImage) event.dataTransfer.setDragImage(block, 24, 16);
      }
    });

    preview.addEventListener('dragover', function (event) {
      if (!draggedPreview) return;
      event.preventDefault();
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
      var target = event.target.closest ? event.target.closest('.res-pv-section') : null;
      if (!target || target === draggedPreview) return;
      var rect = target.getBoundingClientRect();
      var before = event.clientY < rect.top + rect.height / 2;
      var reference = before ? target : target.nextElementSibling;
      if (reference === draggedPreview) return;
      target.parentNode.insertBefore(draggedPreview, reference);
      syncListFromPreview();
    });

    preview.addEventListener('drop', function (event) {
      if (!draggedPreview) return;
      event.preventDefault();
      finishPreviewDrag();
    });

    preview.addEventListener('dragend', function () {
      finishPreviewDrag();
    });

    function focusControl(controlId) {
      var select = document.getElementById(controlId);
      if (!select) return;
      var field = select.closest('.cms-field') || select;
      var enhanced = select.closest('.cms-select');
      var target = enhanced ? enhanced.querySelector('.cms-select-btn') : select;
      field.scrollIntoView({ behavior: 'smooth', block: 'center' });
      if (target && target.focus) target.focus({ preventScroll: true });
      if (target && target.classList && target.classList.contains('cms-select-btn') && target.getAttribute('aria-expanded') !== 'true') {
        target.click();
      }
    }

    function highlightListSection(key) {
      var item = list.querySelector('.res-section-item[data-key="' + key + '"]');
      if (!item) return;
      item.classList.add('is-moved');
      item.scrollIntoView({ block: 'nearest' });
      window.setTimeout(function () { item.classList.remove('is-moved'); }, 450);
    }

    function movePreviewSection(section, direction) {
      var container = section.parentNode;
      var moved = false;
      if (direction === 'up' && section.previousElementSibling) {
        container.insertBefore(section, section.previousElementSibling);
        moved = true;
      } else if (direction === 'down' && section.nextElementSibling) {
        container.insertBefore(section.nextElementSibling, section);
        moved = true;
      } else if (direction === 'home' && container.firstElementChild !== section) {
        container.insertBefore(section, container.firstElementChild);
        moved = true;
      } else if (direction === 'end' && container.lastElementChild !== section) {
        container.appendChild(section);
        moved = true;
      }
      if (!moved) return false;
      syncListFromPreview();
      highlightListSection(section.getAttribute('data-key'));
      return true;
    }

    preview.addEventListener('click', function (event) {
      var editable = event.target.closest ? event.target.closest('.res-pv-editable') : null;
      if (editable) {
        focusControl(editable.getAttribute('data-control'));
        return;
      }
      var section = event.target.closest ? event.target.closest('.res-pv-section') : null;
      if (!section) return;
      [].forEach.call(preview.querySelectorAll('.res-pv-section.is-selected'), function (block) {
        if (block !== section) block.classList.remove('is-selected');
      });
      section.classList.add('is-selected');
      highlightListSection(section.getAttribute('data-key'));
    });

    preview.addEventListener('keydown', function (event) {
      var section = event.target.closest ? event.target.closest('.res-pv-section') : null;
      if (!section) return;
      var direction = event.key === 'ArrowUp' ? 'up'
        : event.key === 'ArrowDown' ? 'down'
        : event.key === 'Home' ? 'home'
        : event.key === 'End' ? 'end' : null;
      if (!direction) return;
      event.preventDefault();
      movePreviewSection(section, direction);
    });

    list.addEventListener('click', function (event) {
      var button = event.target.closest('[data-move]');
      if (!button || button.disabled) {
        var row = event.target.closest ? event.target.closest('.res-section-item') : null;
        if (row) {
          var key = row.getAttribute('data-key');
          [].forEach.call(preview.querySelectorAll('.res-pv-section'), function (block) {
            block.classList.toggle('is-selected', block.getAttribute('data-key') === key);
          });
        }
        return;
      }
      var item = button.closest('.res-section-item');
      var direction = button.getAttribute('data-move');
      if (direction === 'up' && item.previousElementSibling) list.insertBefore(item, item.previousElementSibling);
      if (direction === 'down' && item.nextElementSibling) list.insertBefore(item.nextElementSibling, item);
      syncMoves();
      renderPreview();
      item.classList.add('is-moved');
      window.setTimeout(function () { item.classList.remove('is-moved'); }, 450);
      var focusTarget = item.querySelector('[data-move="' + direction + '"]');
      if (focusTarget.disabled) focusTarget = item.querySelector('.res-move:not(:disabled)');
      if (focusTarget) focusTarget.focus();
    });

    [header, footer, menu].forEach(function (select) {
      select.addEventListener('change', renderPreview);
    });

    api.get('/site-settings').then(function (result) {
      if (!result || !result.data || typeof result.data !== 'object') {
        throw new Error('The server returned invalid site settings.');
      }
      applySettings(result.data);
      saveButton.disabled = false;
    }).catch(function (error) {
      ui.toast('Could not load website layout: ' + error.message, 'error');
    });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      saveButton.disabled = true;
      api.put('/site-settings', {
        settings: {
          header_layout: header.value,
          footer_layout: footer.value,
          menu_layout: menu.value,
          homepage_section_order: currentOrder()
        }
      }).then(function (result) {
        applySettings(result.data);
        ui.toast('Website layout saved.', 'success');
      }).catch(function (error) {
        ui.toast('Could not save website layout: ' + error.message, 'error');
      }).then(function () {
        saveButton.disabled = false;
      });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    if (document.getElementById('layoutForm')) init();
  });
})();
