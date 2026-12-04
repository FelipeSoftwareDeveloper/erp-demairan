// ERP · small progressive enhancements. Every screen works without JavaScript.
(function () {
  'use strict';

  var doc = document;

  // Theme toggle (light / dark), remembered per browser.
  doc.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var root = doc.documentElement;
      var current = root.getAttribute('data-theme') ||
        (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
      var next = current === 'dark' ? 'light' : 'dark';
      root.setAttribute('data-theme', next);
      try { localStorage.setItem('erp-theme', next); } catch (e) { /* ignore */ }
    });
  });

  // Mobile navigation drawer.
  doc.querySelectorAll('[data-nav-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var open = doc.body.classList.toggle('nav-open');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  });
  var scrim = doc.querySelector('.scrim');
  if (scrim) {
    scrim.addEventListener('click', function () { doc.body.classList.remove('nav-open'); });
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
