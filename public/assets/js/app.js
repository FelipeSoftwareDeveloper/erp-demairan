// ERP · small progressive enhancements. Every screen works without JavaScript.
(function () {
  'use strict';

  var doc = document;

  // Theme toggle (light / dark), remembered per browser. aria-pressed is true while the dark theme is on.
  var darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
  function currentTheme() {
    return doc.documentElement.getAttribute('data-theme') || (darkQuery.matches ? 'dark' : 'light');
  }
  function syncThemeButtons() {
    var dark = currentTheme() === 'dark';
    doc.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
    });
  }
  doc.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var next = currentTheme() === 'dark' ? 'light' : 'dark';
      doc.documentElement.setAttribute('data-theme', next);
      try { localStorage.setItem('erp-theme', next); } catch (e) { /* ignore */ }
      syncThemeButtons();
    });
  });
  if (darkQuery.addEventListener) { darkQuery.addEventListener('change', syncThemeButtons); }
  syncThemeButtons();

  // Mobile navigation drawer: closes with Esc, the scrim or a link; focus moves in and back; the rest of the page is inert while open.
  var sidebar = doc.getElementById('sidebar');
  var mainArea = doc.querySelector('.main');
  var mobileNav = window.matchMedia('(max-width: 960px)');
  var navToggles = doc.querySelectorAll('[data-nav-toggle]');
  var lastToggle = null;
  function setNav(open, returnFocus) {
    doc.body.classList.toggle('nav-open', open);
    navToggles.forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    if (!sidebar) { return; }
    // Off-canvas sidebar must not be reachable by keyboard while it is closed.
    sidebar.inert = mobileNav.matches && !open;
    if (mainArea) { mainArea.inert = mobileNav.matches && open; }
    if (open) {
      var first = sidebar.querySelector('a, button');
      if (first) { first.focus(); }
    } else if (returnFocus && lastToggle) {
      lastToggle.focus();
    }
  }
  navToggles.forEach(function (btn) {
    btn.addEventListener('click', function () {
      lastToggle = btn;
      setNav(!doc.body.classList.contains('nav-open'), true);
    });
  });
  var scrim = doc.querySelector('.scrim');
  if (scrim) { scrim.addEventListener('click', function () { setNav(false, true); }); }
  doc.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && doc.body.classList.contains('nav-open')) { setNav(false, true); }
  });
  if (sidebar) {
    sidebar.addEventListener('click', function (event) {
      if (event.target.closest('a') && doc.body.classList.contains('nav-open')) { setNav(false, false); }
    });
    var onViewport = function () { setNav(doc.body.classList.contains('nav-open') && mobileNav.matches, false); };
    if (mobileNav.addEventListener) { mobileNav.addEventListener('change', onViewport); }
    onViewport();
  }

  // Tables: header cells scope their column; stacked tables (small screens) take each cell's label from its header.
  doc.querySelectorAll('table').forEach(function (table) {
    var headRow = table.tHead && table.tHead.rows[0];
    if (!headRow) { return; }
    var labels = [];
    Array.prototype.forEach.call(headRow.cells, function (th) {
      if (th.tagName === 'TH' && !th.hasAttribute('scope')) { th.setAttribute('scope', 'col'); }
      labels.push(th.textContent.trim());
    });
    if (!table.classList.contains('table-stack')) { return; }
    Array.prototype.forEach.call(table.tBodies, function (body) {
      Array.prototype.forEach.call(body.rows, function (row) {
        Array.prototype.forEach.call(row.cells, function (cell, i) {
          if (labels[i] && !cell.hasAttribute('data-label') && cell.colSpan === 1) { cell.setAttribute('data-label', labels[i]); }
        });
      });
    });
  });

  // Command bar (Ctrl K): filters the menu links the user can already see. No server search.
  var cmd = doc.getElementById('cmd');
  if (cmd && typeof cmd.showModal === 'function') {
    var cmdInput = doc.getElementById('cmd-input');
    var cmdEmpty = doc.getElementById('cmd-empty');
    var cmdItems = Array.prototype.slice.call(cmd.querySelectorAll('[data-cmd-item]'));
    var cmdActive = -1;
    var cmdOpener = null;
    var fold = function (s) { return s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); };
    var visibleItems = function () { return cmdItems.filter(function (li) { return !li.hidden; }); };
    var setActive = function (index) {
      var list = visibleItems();
      cmdItems.forEach(function (li) {
        var a = li.firstElementChild;
        a.setAttribute('aria-selected', 'false');
        a.classList.remove('is-active');
      });
      cmdActive = list.length ? Math.max(0, Math.min(list.length - 1, index)) : -1;
      if (cmdActive < 0) { cmdInput.removeAttribute('aria-activedescendant'); return; }
      var a = list[cmdActive].firstElementChild;
      a.setAttribute('aria-selected', 'true');
      a.classList.add('is-active');
      cmdInput.setAttribute('aria-activedescendant', a.id);
      a.scrollIntoView({ block: 'nearest' });
    };
    var filterItems = function () {
      var q = fold(cmdInput.value.trim());
      cmdItems.forEach(function (li) { li.hidden = q !== '' && fold(li.getAttribute('data-text')).indexOf(q) === -1; });
      cmdEmpty.hidden = visibleItems().length > 0;
      setActive(0);
    };
    var openCmd = function (opener) {
      if (cmd.open) { return; }
      cmdOpener = opener || doc.activeElement;
      doc.body.classList.remove('nav-open');
      cmdInput.value = '';
      filterItems();
      cmd.showModal();
      cmdInput.focus();
    };
    doc.querySelectorAll('[data-cmd-open]').forEach(function (btn) {
      btn.addEventListener('click', function () { openCmd(btn); });
    });
    doc.addEventListener('keydown', function (event) {
      if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        if (cmd.open) { cmd.close(); } else { openCmd(null); }
      }
    });
    cmdInput.addEventListener('input', filterItems);
    cmdInput.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowDown') { event.preventDefault(); setActive(cmdActive + 1); }
      else if (event.key === 'ArrowUp') { event.preventDefault(); setActive(cmdActive - 1); }
      else if (event.key === 'Home') { event.preventDefault(); setActive(0); }
      else if (event.key === 'End') { event.preventDefault(); setActive(visibleItems().length - 1); }
      else if (event.key === 'Enter') {
        var list = visibleItems();
        if (list[cmdActive]) { event.preventDefault(); window.location.href = list[cmdActive].firstElementChild.href; }
      }
    });
    cmd.addEventListener('mousemove', function (event) {
      var li = event.target.closest('[data-cmd-item]');
      if (li) { setActive(visibleItems().indexOf(li)); }
    });
    // Click on the backdrop closes it; Esc is handled by <dialog>.
    cmd.addEventListener('click', function (event) { if (event.target === cmd) { cmd.close(); } });
    cmd.addEventListener('close', function () {
      if (cmdOpener && doc.contains(cmdOpener) && cmdOpener.offsetParent !== null) { cmdOpener.focus(); }
      cmdOpener = null;
    });
  } else {
    // Without <dialog> support the trigger has nothing to open.
    doc.querySelectorAll('[data-cmd-open]').forEach(function (btn) { btn.hidden = true; });
  }

  // Confirmation for destructive or irreversible actions.
  doc.addEventListener('submit', function (event) {
    var form = event.target;
    var message = form.getAttribute('data-confirm');
    if (message && !window.confirm(message)) {
      event.preventDefault();
    }
  });

  // Dismissible alerts.
  doc.querySelectorAll('[data-dismiss]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var el = btn.closest('.alert');
      if (el) { el.remove(); }
    });
  });

  // Print buttons (hidden until the script runs).
  doc.querySelectorAll('[data-print]').forEach(function (btn) {
    btn.hidden = false;
    btn.addEventListener('click', function () { window.print(); });
  });

  // Auto-submit filters when a select changes.
  doc.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });

  // Show/hide fields depending on another field: data-show-if="type:lead,client".
  function applyShowIf(form) {
    form.querySelectorAll('[data-show-if]').forEach(function (wrap) {
      var parts = wrap.getAttribute('data-show-if').split(':');
      var source = form.querySelector('[name="' + parts[0] + '"]');
      if (!source) { return; }
      var value = source.type === 'checkbox' ? (source.checked ? '1' : '0') : source.value;
      var visible = parts[1].split(',').indexOf(value) !== -1;
      wrap.hidden = !visible;
    });
  }
  doc.querySelectorAll('form').forEach(function (form) {
    if (!form.querySelector('[data-show-if]')) { return; }
    applyShowIf(form);
    form.addEventListener('change', function () { applyShowIf(form); });
  });

  // All-day toggle on the event form.
  var allDay = doc.querySelector('[data-all-day]');
  if (allDay) {
    var sync = function () {
      doc.querySelectorAll('[data-when="time"]').forEach(function (el) { el.hidden = allDay.checked; });
      doc.querySelectorAll('[data-when="day"]').forEach(function (el) { el.hidden = !allDay.checked; });
    };
    allDay.addEventListener('change', sync);
    sync();
  }

  // ---------- Line-item editors (proposals and expense reports) ----------

  function parseNumber(value) {
    if (typeof value !== 'string') { return 0; }
    value = value.replace(/[R$\s]/g, '');
    if (value.indexOf(',') !== -1) { value = value.replace(/\./g, '').replace(',', '.'); }
    var n = parseFloat(value);
    return isNaN(n) ? 0 : n;
  }

  function money(n) {
    return 'R$ ' + n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  doc.querySelectorAll('[data-items]').forEach(function (editor) {
    var body = editor.querySelector('tbody');
    var template = editor.querySelector('template');
    var form = editor.closest('form');
    var discount = form ? form.querySelector('[name="discount"]') : null;

    function renumber() {
      Array.prototype.forEach.call(body.rows, function (row, index) {
        row.querySelectorAll('[data-name]').forEach(function (el) {
          el.name = el.getAttribute('data-name').replace('__i__', index);
        });
      });
    }

    function recalc() {
      var subtotal = 0;
      Array.prototype.forEach.call(body.rows, function (row) {
        var qtyEl = row.querySelector('[data-qty]');
        var qty = qtyEl ? parseNumber(qtyEl.value || '1') : 1;
        var price = parseNumber((row.querySelector('input[data-price]') || {}).value || '0');
        var total = qty * price;
        subtotal += total;
        var out = row.querySelector('[data-line-total]');
        if (out) { out.textContent = money(total); }
      });
      var disc = discount ? parseNumber(discount.value || '0') : 0;
      var s = editor.parentNode.querySelector('[data-subtotal]');
      var t = editor.parentNode.querySelector('[data-total]');
      if (s) { s.textContent = money(subtotal); }
      if (t) { t.textContent = money(subtotal - disc); }
    }

    editor.addEventListener('input', recalc);
    if (discount) { discount.addEventListener('input', recalc); }

    // Picking a catalog product fills description and price.
    editor.addEventListener('change', function (event) {
      var select = event.target;
      if (!select.matches('[data-product]')) { return; }
      var option = select.options[select.selectedIndex];
      var row = select.closest('tr');
      if (option && option.value) {
        var desc = row.querySelector('[data-desc]');
        var price = row.querySelector('input[data-price]');
        if (desc && !desc.value) { desc.value = option.getAttribute('data-label'); }
        if (price) { price.value = option.getAttribute('data-unit-price'); }
        var kind = row.querySelector('[data-kind]');
        var map = { saas_plan: 'subscription', software: 'license', module: 'license', service: 'implementation' };
        if (kind && map[option.getAttribute('data-type')]) { kind.value = map[option.getAttribute('data-type')]; }
      }
      recalc();
    });

    editor.addEventListener('click', function (event) {
      var remove = event.target.closest('[data-remove]');
      if (remove) {
        if (body.rows.length > 1) {
          remove.closest('tr').remove();
        } else {
          remove.closest('tr').querySelectorAll('input').forEach(function (i) { if (i.type !== 'file') { i.value = ''; } });
        }
        renumber();
        recalc();
      }
    });

    var add = editor.parentNode.querySelector('[data-add-row]');
    if (add && template) {
      add.addEventListener('click', function () {
        body.appendChild(template.content.cloneNode(true));
        renumber();
        recalc();
        var last = body.rows[body.rows.length - 1];
        var first = last.querySelector('input, select');
        if (first) { first.focus(); }
      });
    }

    renumber();
    recalc();
  });
})();
