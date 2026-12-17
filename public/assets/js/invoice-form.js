/*
 * Saisie d'une facture fournisseur : lignes ajoutées ou retirées, HT / TVA / TTC en direct, contrôle du total imprimé,
 * taux de change proposé selon la devise. Indicatif : le serveur refait le calcul et fait foi.
 */
(function ($, Core) {
  'use strict';

  var form = document.querySelector('[data-invoice-form]');
  if (!form) return;
  var t = window.PM.t;
  var locale = window.PM.locale;
  var boot = JSON.parse(document.getElementById('invoice-data').textContent);
  var body = form.querySelector('[data-lines]');
  var template = form.querySelector('[data-line-template]');
  var currency = form.querySelector('[name="currency_code"]');
  var exchange = form.querySelector('[name="exchange_rate"]');
  var stated = form.querySelector('[name="amount"]');
  var next = body.children.length;
  var rates = {};
  boot.rates.forEach(function (r) { rates[r.id] = r; });

  function cents(v) { return Math.round(Number((v * 100).toFixed(4))); }
  function value(el) { var n = parseFloat(String(el.value).replace(',', '.')); return isFinite(n) ? n : 0; }
  function show(c) { return Core.formatNumber(c / 100, locale, 2) + ' ' + currency.value; }
  function text(selector, content) { form.querySelector(selector).textContent = content; }

  function refresh() {
    var net = 0;
    var vat = 0;
    var taxableLines = 0;
    var count = 0;
    body.querySelectorAll('[data-line]').forEach(function (tr) {
      var rate = rates[tr.querySelector('[data-rate]').value] || { regime: 'exempt', rate: 0 };
      var n = cents(value(tr.querySelector('[data-qty]')) * value(tr.querySelector('[data-price]')));
      var v = rate.regime === 'taxable' ? cents(n / 100 * rate.rate / 100) : 0;
      var box = tr.querySelector('[data-deductible]');
      box.disabled = rate.regime !== 'taxable' || rate.rate === 0; // sans TVA, rien à déduire
      tr.querySelector('[data-line-net]').textContent = n ? Core.formatNumber(n / 100, locale, 2) : '—';
      tr.querySelector('[data-line-vat]').textContent = v ? Core.formatNumber(v / 100, locale, 2) : '—';
      if (n) count++;
      if (v) taxableLines++;
      net += n;
      vat += v;
    });
    text('[data-total-net]', show(net));
    text('[data-total-vat]', show(vat));
    text('[data-total-all]', show(net + vat));

    var foreign = currency.value !== boot.base;
    var rate = value(exchange);
    if (exchange.type !== 'hidden') exchange.closest('.field').hidden = !foreign;
    form.querySelector('[data-base-label]').hidden = !foreign;
    form.querySelector('[data-total-base]').hidden = !foreign;
    text('[data-total-base]', rate > 0 ? Core.formatNumber((net + vat) / 100 / rate, locale, 2) + ' ' + boot.base : '—');

    var check = form.querySelector('[data-check]');
    var gap = cents(value(stated)) - (net + vat);
    check.hidden = stated.value === '' || net === 0;
    // Même tolérance que le serveur : un centime d'arrondi par ligne, s'il y a de la TVA.
    var ok = gap === 0 || (taxableLines > 0 && Math.abs(gap) <= count);
    check.className = 'invoice-check invoice-check--' + (ok ? 'ok' : 'bad');
    check.textContent = ok ? t('js.invoice.match') : t('js.invoice.gap', { gap: show(gap) });
  }

  form.querySelector('[data-add-line]').addEventListener('click', function () {
    body.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__i__/g, String(next++)));
    if (window.lucide) window.lucide.createIcons();
    refresh();
    body.lastElementChild.querySelector('input').focus();
  });

  body.addEventListener('click', function (e) {
    var button = e.target.closest('[data-remove-line]');
    if (!button) return;
    if (body.children.length > 1) button.closest('tr').remove();
    else button.closest('tr').querySelectorAll('input:not([type=checkbox])').forEach(function (i) { i.value = ''; });
    refresh();
  });

  form.addEventListener('input', refresh);
  form.addEventListener('change', function (e) {
    if (e.target === currency) exchange.value = boot.exchange[currency.value] || '';
    // La commande fixe le fournisseur et les lignes proposées : on recharge la saisie avec elle.
    if (e.target.hasAttribute('data-order-select') && e.target.value) {
      window.location.href = e.target.getAttribute('data-order-select') + '?order_id=' + encodeURIComponent(e.target.value);
      return;
    }
    refresh();
  });
  refresh();
})(window.jQuery, window.PMCore);
