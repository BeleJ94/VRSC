/*
 * ETHAN VRSC — comportements d'interface (jQuery, DataTables, SweetAlert2, Lucide).
 * Aucun script inline : configuration et traductions sont lues depuis des blocs JSON.
 */
(function ($, Core, Tables, Exporter) {
  'use strict';

  function readJson(id) {
    var el = document.getElementById(id);
    if (!el) return {};
    try { return JSON.parse(el.textContent); } catch (e) { return {}; }
  }

  var config = readJson('pm-config');
  var t = Core.createTranslator(readJson('pm-i18n'));
  var locale = config.locale || 'fr';
  Core.setCurrency(config.currency);
  var csrf = $('meta[name="csrf-token"]').attr('content');

  window.PM = { t: t, locale: locale, config: config };

  // Tous les appels AJAX portent le jeton CSRF et s'identifient comme AJAX (réponses JSON).
  $.ajaxSetup({ headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest' } });

  function icons() {
    if (window.lucide) window.lucide.createIcons();
  }

  // ---------------------------------------------------------------- Exports : indicateur de génération et aperçu PDF
  var busyEl = null;
  var busyTimer = null;

  /** Voile « Préparation du document… » affiché pendant le chargement des données et la mise en page. */
  function exportBusy(kind) {
    var esc = Core.escapeHtml;
    if (!busyEl) {
      busyEl = document.createElement('div');
      busyEl.className = 'export-busy';
      busyEl.setAttribute('role', 'status');
      busyEl.setAttribute('aria-live', 'polite');
      document.body.appendChild(busyEl);
    }
    busyEl.innerHTML = '<div class="export-busy__card"><div class="export-busy__ring" aria-hidden="true"></div>'
      + '<div class="export-busy__text"><strong>' + esc(t(kind === 'excel' ? 'js.export_busy.excel' : 'js.export_busy.pdf')) + '</strong>'
      + '<span>' + esc(t('js.export_busy.hint')) + '</span></div>'
      + '<div class="export-busy__bar" aria-hidden="true"><i></i></div></div>';
    busyEl.hidden = false;
    clearTimeout(busyTimer);
    // Garde-fou : jamais de voile bloqué si une génération échoue sans erreur.
    busyTimer = setTimeout(exportDone, 90000);
  }

  function exportDone() {
    clearTimeout(busyTimer);
    if (busyEl) busyEl.hidden = true;
  }

  /** Aperçu d'un PDF dans une fenêtre : téléchargement ou impression ensuite, rien n'est enregistré avant. */
  function previewPdf(blobPromise, filename, title) {
    return Promise.resolve(blobPromise).then(function (blob) {
      exportDone();
      var url = URL.createObjectURL(blob);
      var esc = Core.escapeHtml;
      return Swal.fire({
        title: title || filename,
        html: '<iframe class="pdf-preview" src="' + esc(url) + '#view=FitH" title="' + esc(filename) + '"></iframe>'
          + '<p class="pdf-preview__file"><i data-lucide="file-text"></i>' + esc(filename) + ' · ' + esc(Core.formatNumber(Math.max(1, Math.round(blob.size / 1024)), locale)) + ' Ko</p>',
        width: 'min(1100px, 96vw)',
        customClass: { popup: 'pdf-preview-popup', actions: 'confirm-actions', confirmButton: 'btn btn--primary', denyButton: 'btn', cancelButton: 'btn btn--ghost' },
        buttonsStyling: false,
        showDenyButton: true,
        showCancelButton: true,
        showCloseButton: true,
        confirmButtonText: '<i data-lucide="download"></i>' + esc(t('js.wo_preview.download')),
        denyButtonText: '<i data-lucide="printer"></i>' + esc(t('js.wo_preview.print')),
        cancelButtonText: esc(t('js.wo_preview.close')),
        reverseButtons: true,
        didOpen: icons,
        // Impression sans fermer l'aperçu.
        preDeny: function () {
          var frame = Swal.getHtmlContainer().querySelector('iframe');
          try { frame.contentWindow.focus(); frame.contentWindow.print(); } catch (e) { window.open(url, '_blank'); }
          return false;
        },
        willClose: function () { setTimeout(function () { URL.revokeObjectURL(url); }, 1000); }
      }).then(function (res) {
        if (!res.isConfirmed) return;
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
      });
    });
  }
  Exporter.setPdfPresenter(previewPdf);
  Exporter.setSavedListener(exportDone);

  /** Filtres renseignés d'un ou plusieurs formulaires : [{label, value}] (valeur affichée, pas le code). */
  function collectFilters($forms) {
    var list = [];
    $forms.find('select, input, textarea').each(function () {
      if (this.type === 'hidden' || this.type === 'submit' || this.type === 'button' || this.disabled || !this.name || this.name === '_csrf') return;
      if ((this.type === 'checkbox' || this.type === 'radio') && !this.checked) return;
      if (!this.value) return;
      var value = this.tagName === 'SELECT' ? clean(this.options[this.selectedIndex].textContent) : (this.type === 'checkbox' ? t('js.yes') : this.value);
      if (this.type === 'date') value = Core.formatDate(this.value, locale);
      var label = fieldLabel(this);
      if (label && value) list.push({ label: label, value: value });
    });
    return list;
  }

  /** Contexte commun des exports de listes : libellés des feuilles, auteur, date, mention de confidentialité. */
  function exportMeta() {
    var now = new Date();
    return {
      locale: locale,
      // ExcelJS écrit les dates en UTC : on décale pour afficher l'heure locale dans le classeur.
      date: new Date(now.getTime() - now.getTimezoneOffset() * 60000),
      author: config.user ? t('js.drill.by', { name: config.user }) : '',
      authorName: config.user || '',
      dateText: Core.formatDate(new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10), locale)
        + ' ' + ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2),
      countLabel: t('js.drill.rows'), totalLabel: t('js.drill.total'), confidential: t('js.drill.confidential'),
      labels: {
        summary: t('js.xl.summary'), details: t('js.xl.details'), context: t('js.xl.context'), generated: t('js.xl.generated'),
        author: t('js.xl.author'), filters: t('js.xl.filters'), source: t('js.xl.source'), keyFigures: t('js.xl.key_figures'),
        rows: t('js.drill.rows'), breakdown: t('js.xl.breakdown'), count: t('js.xl.count'), share: t('js.xl.share'),
        total: t('js.drill.total'), seeDetails: t('js.xl.see_details'), filtersApplied: t('js.pdf.filters_applied'), noFilter: t('js.pdf.no_filter'),
        edition: t('js.pdf.edition'), page: t('js.pdf.page'), endOfDocument: t('js.pdf.end'), rowsLower: t('js.pdf.rows'), filterPrefix: t('js.pdf.filter'), kicker: t('js.pdf.kicker')
      }
    };
  }

  function alertError(message) {
    exportDone();
    return Swal.fire({ icon: 'error', title: t('js.error'), text: message || t('js.error_generic'), confirmButtonColor: '#1F4E79' });
  }

  function ajaxError(xhr) {
    var json = xhr && xhr.responseJSON;
    if (json && json.errors) {
      alertError(Object.keys(json.errors).map(function (k) { return json.errors[k]; }).join('\n'));
    } else {
      alertError(json && json.error);
    }
  }

  var loadedScripts = {};
  function loadScript(src) {
    if (!loadedScripts[src]) {
      loadedScripts[src] = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = src;
        s.onload = resolve;
        s.onerror = function () { reject(new Error('load ' + src)); };
        document.head.appendChild(s);
      });
    }
    return loadedScripts[src];
  }

  function loadPdfMake() {
    exportBusy('pdf');
    return loadScript(config.assets.pdfmake).then(function () { return loadScript(config.assets.vfs); })
      // Logo VRSC chargé avec pdfmake : il figure en tête de tous les PDF générés.
      .then(function () { return Promise.resolve(loadLogo()).then(function (svg) { if (svg) Exporter.setLogo(svg); }); })
      .then(function () { return window.pdfMake; });
  }

  // ---------------------------------------------------------------- Navigation horizontale : sections à menu déroulant
  // Ouverture au clic (fiable au toucher), une seule section ouverte, fermeture au clic extérieur et par Échap ;
  // flèches gauche / droite entre sections, flèche bas vers le premier lien.
  function closeNavPanels(except) {
    $('[data-nav-trigger]').not(except || []).attr('aria-expanded', 'false').next('.appnav__panel').prop('hidden', true);
  }
  $(document).on('click', '[data-nav-trigger]', function (e) {
    e.stopPropagation();
    var open = this.getAttribute('aria-expanded') !== 'true';
    closeNavPanels(this);
    this.setAttribute('aria-expanded', open ? 'true' : 'false');
    $(this).next('.appnav__panel').prop('hidden', !open);
  });
  $(document).on('click', function (e) {
    if (!$(e.target).closest('.appnav__panel').length) closeNavPanels();
  });
  $(document).on('keydown', '[data-nav-trigger]', function (e) {
    var triggers = $('[data-nav-trigger]').toArray();
    var i = triggers.indexOf(this);
    if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
      e.preventDefault();
      var next = triggers[(i + (e.key === 'ArrowRight' ? 1 : -1) + triggers.length) % triggers.length];
      next.focus();
      if (this.getAttribute('aria-expanded') === 'true') $(next).trigger('click');
    } else if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (this.getAttribute('aria-expanded') !== 'true') $(this).trigger('click');
      $(this).next('.appnav__panel').find('a').first().trigger('focus');
    }
  });
  $(document).on('keydown', '.appnav__panel', function (e) {
    var links = $(this).find('a').toArray();
    var i = links.indexOf(document.activeElement);
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      links[(i + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length].focus();
    } else if (e.key === 'Escape') {
      var trigger = $(this).prev('[data-nav-trigger]')[0];
      closeNavPanels();
      if (trigger) trigger.focus();
    }
  });
  $(document).on('keydown', function (e) { if (e.key === 'Escape') closeNavPanels(); });

  // ---------------------------------------------------------------- Navigation (mobile : ouverture du panneau des sections)
  $(document).on('click', '[data-toggle-sidebar]', function () {
    var open = $('#appnav').toggleClass('is-open').hasClass('is-open');
    $(this).attr('aria-expanded', open ? 'true' : 'false');
  });
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape') $('#appnav').removeClass('is-open');
  });

  // Ancien menu latéral réductible : réglage mémorisé effacé (la navigation est désormais horizontale).
  try { localStorage.removeItem('pm.sidebarMini'); } catch (e) { /* stockage indisponible */ }

  // Technicien sur téléphone : l'accueil ouvre directement le mode terrain (une fois par session)
  (function () {
    var target = document.body.dataset.fieldHome;
    if (!target || window.innerWidth > 700) return;
    try {
      if (sessionStorage.getItem('pm.fieldRedirect')) return;
      sessionStorage.setItem('pm.fieldRedirect', '1');
    } catch (e) { return; }
    window.location.replace(target);
  })();

  // ---------------------------------------------------------------- Confirmation de toute soumission
  /*
   * Avant d'envoyer une saisie : fenêtre sobre avec le titre de l'action et le résumé des champs renseignés
   * (libellé → valeur affichée, pas la valeur technique). « Modifier » revient au formulaire sans rien perdre.
   * Exclus : navigation (connexion, déconnexion, langue, site de travail), formulaires de recherche (GET),
   * et formulaires marqués data-no-confirm. Les actions de suppression / archivage ont un bouton rouge.
   */
  var NO_CONFIRM = /\/(login|logout|locale|context\/site)$/;
  var DANGER = /\/(delete|archive|end)$/;
  var MAX_ROWS = 12;

  function clean(text) { return String(text || '').replace(/\s+/g, ' ').trim(); }

  /** Libellé lisible d'un champ : son <label> (premier texte), sinon aria-label, placeholder ou titre de colonne. */
  function fieldLabel(el) {
    if (el.type === 'radio') {
      // Groupe de choix : libellé du champ (.label) ou du groupe (aria-label).
      var field = el.closest('.field');
      var group = el.closest('[role=radiogroup], [aria-label]');
      return clean((field && field.querySelector('.label') || {}).textContent)
        || clean(group ? group.getAttribute('aria-label') : '') || el.name;
    }
    var label = el.labels && el.labels[0];
    if (label) {
      if (el.type === 'checkbox') return clean(label.textContent) || el.name;
      // Libellé composé (texte + champ + aide) : on garde le premier texte, sans l'aide ni l'aperçu.
      var part = label.querySelector('span, .label');
      var text = clean(part && !part.contains(el) ? part.textContent : label.childNodes[0] && label.childNodes[0].textContent);
      if (text) return text;
    }
    return clean(el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.title || el.name);
  }

  /** Valeur affichée : texte de l'option, « Oui » pour une case cochée, noms des fichiers… */
  function fieldValue(el) {
    if (el.tagName === 'SELECT') {
      return Array.prototype.filter.call(el.options, function (o) { return o.selected && o.value !== ''; }).map(function (o) { return clean(o.textContent); }).join(', ');
    }
    if (el.type === 'checkbox') return el.checked ? t('js.yes') : '';
    if (el.type === 'radio') return el.checked ? clean((el.closest('label') || {}).textContent || el.value) : '';
    if (el.type === 'file') return Array.prototype.map.call(el.files || [], function (f) { return f.name; }).join(', ');
    if (el.type === 'password') return el.value ? '••••••' : '';
    if (el.type === 'date' && el.value) return Core.formatDate(el.value, locale);
    var v = clean(el.value);
    return v.length > 140 ? v.slice(0, 137) + '…' : v;
  }

  function summaryRows(form) {
    var rows = [];
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name || el.disabled || el.name === '_csrf' || /^(hidden|submit|button|reset)$/.test(el.type) || el.tagName === 'BUTTON' || el.tagName === 'FIELDSET') return;
      if (el.closest('[hidden]') && !el.closest('[data-confirm-parked]')) return; // section masquée (ex. contrat d'un engin en propre)
      var value = fieldValue(el);
      if (value === '') return;
      rows.push([fieldLabel(el), value]);
    });
    return rows;
  }

  function actionTitle(form, submitter) {
    var choice = submitter && clean(submitter.textContent || submitter.value || submitter.title || submitter.getAttribute('aria-label'));
    // Titre déclaré + bouton choisi parmi plusieurs (ex. opération d'OT : « Vidange — Anomalie »).
    if (form.dataset.confirmTitle && choice && form.querySelectorAll('button[type=submit]').length > 1) return form.dataset.confirmTitle + ' — ' + choice;
    var text = form.dataset.confirmTitle || choice;
    var page = clean($('.page-header h1').first().text());
    return text && page ? text + ' · ' + page : (text || page || t('js.confirm_title'));
  }

  /*
   * Nature de l'action, qui fixe le libellé, la couleur et l'icône du bouton de confirmation :
   * create (nouvel élément), save (modification), activate / deactivate (interrupteurs), danger (suppression…).
   * Déclarable sur le formulaire (data-confirm-kind), sinon déduite de l'adresse et des champs envoyés.
   */
  var KINDS = {
    create: { label: 'js.confirm_create', icon: 'plus', btn: 'btn--primary', back: 'js.confirm_back' },
    save: { label: 'js.confirm_save', icon: 'check', btn: 'btn--primary', back: 'js.confirm_back' },
    apply: { label: 'js.confirm_apply', icon: 'check', btn: 'btn--primary', back: 'js.confirm_cancel' },
    activate: { label: 'js.confirm_activate', icon: 'toggle-right', btn: 'btn--success', back: 'js.confirm_cancel' },
    deactivate: { label: 'js.confirm_deactivate', icon: 'toggle-left', btn: 'btn--warning', back: 'js.confirm_cancel' },
    danger: { label: 'js.confirm_danger', icon: 'trash-2', btn: 'btn--danger', back: 'js.confirm_cancel' }
  };
  function actionKind(form) {
    if (form.dataset.confirmKind && KINDS[form.dataset.confirmKind]) return form.dataset.confirmKind;
    var action = (form.getAttribute('action') || '').split('?')[0];
    if (DANGER.test(action)) return 'danger';
    // Interrupteur (seul champ : is_active) : activation ou désactivation.
    var active = form.querySelector('input[type=hidden][name=is_active]');
    var visible = Array.prototype.some.call(form.elements, function (el) { return el.name && el.name !== '_csrf' && el.type !== 'hidden' && !/^(submit|button)$/.test(el.type); });
    if (active && !visible) return active.value === '1' ? 'activate' : 'deactivate';
    return /\/\d+(\/[a-z-]+)?$/.test(action) ? 'save' : 'create';
  }

  /**
   * Fenêtre de confirmation : résout true (confirmé) ou false (retour au formulaire).
   * options : { title, message, kind, danger, rows, confirmLabel }
   */
  function confirmSubmit(form, options) {
    options = options || {};
    var rows = options.rows || summaryRows(form);
    var kind = options.kind || (options.danger ? 'danger' : (options.danger === false && actionKind(form) === 'danger' ? 'save' : actionKind(form)));
    var k = KINDS[kind];
    var list = rows.slice(0, MAX_ROWS).map(function (r) {
      return '<div><dt>' + Core.escapeHtml(r[0]) + '</dt><dd>' + Core.escapeHtml(r[1]) + '</dd></div>';
    }).join('');
    var more = rows.length > MAX_ROWS ? '<p class="confirm-more">' + Core.escapeHtml(t('js.confirm_more', { n: rows.length - MAX_ROWS })) + '</p>' : '';
    var message = options.message || form.dataset.confirm || '';
    var label = options.confirmLabel || form.dataset.confirmOk || t(k.label);
    return Swal.fire({
      title: options.title || actionTitle(form, options.submitter),
      html: (message ? '<p class="confirm-lead">' + Core.escapeHtml(message) + '</p>' : '')
        + (list ? '<dl class="confirm-summary">' + list + '</dl>' + more : (message ? '' : '<p class="confirm-lead">' + Core.escapeHtml(t(document.querySelector('[data-ajax-page]') ? 'js.confirm_action' : 'js.confirm_no_fields')) + '</p>')),
      customClass: {
        popup: 'confirm-popup confirm-popup--' + kind,
        actions: 'confirm-actions',
        confirmButton: 'btn ' + k.btn,
        cancelButton: 'btn btn--ghost confirm-back'
      },
      buttonsStyling: false,
      showCancelButton: true,
      confirmButtonText: '<i data-lucide="' + k.icon + '"></i>' + Core.escapeHtml(label),
      cancelButtonText: '<i data-lucide="arrow-left"></i>' + Core.escapeHtml(t(k.back)),
      reverseButtons: true,
      // Action irréversible : le focus est sur « Annuler », Entrée ne supprime pas par mégarde.
      focusConfirm: kind !== 'danger',
      focusCancel: kind === 'danger',
      returnFocus: false,
      didOpen: icons
    }).then(function (res) { return !!res.isConfirmed; });
  }
  window.PM.confirmSubmit = confirmSubmit;
  window.PM.summaryRows = summaryRows;

  /**
   * Page en mode AJAX ([data-ajax-page], ex. fiche OT) : envoi du formulaire en arrière-plan, puis seul le contenu
   * (#main) est remplacé par la page renvoyée ; le message (succès ou erreur) s'affiche en notification SweetAlert.
   * Si le serveur renvoie vers une autre page (ex. OT supprimé), la navigation se fait normalement.
   */
  function ajaxPageSubmit(form, submitter) {
    var data = new FormData(form);
    if (submitter && submitter.name) data.append(submitter.name, submitter.value);
    Swal.fire({ title: t('js.saving'), allowOutsideClick: false, showConfirmButton: false, customClass: { popup: 'confirm-popup confirm-popup--busy' }, didOpen: function () { Swal.showLoading(); } });
    var scroll = window.scrollY;
    return fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (res) { return res.text().then(function (html) { return { res: res, html: html }; }); })
      .then(function (r) {
        var doc = new DOMParser().parseFromString(r.html, 'text/html');
        var main = doc.getElementById('main');
        var target = new URL(r.res.url, window.location.href);
        if (!r.res.ok || !main) {
          var reason = doc.querySelector('h1, .alert--error');
          throw new Error(reason ? clean(reason.textContent) : t('js.error'));
        }
        if (!main.querySelector('[data-ajax-page]') || target.pathname !== window.location.pathname) {
          window.location.href = r.res.url;
          return;
        }
        var flash = { success: main.querySelector('[data-flash="success"]'), error: main.querySelector('[data-flash="error"]') };
        var errors = [];
        if (flash.error) flash.error.querySelectorAll('li').forEach(function (el) { errors.push(clean(el.textContent)); });
        if (flash.success) flash.success.remove();
        if (flash.error) flash.error.remove();
        document.getElementById('main').innerHTML = main.innerHTML;
        if (doc.title) document.title = doc.title;
        window.scrollTo(0, scroll);
        icons();
        $(document).trigger('pm:content', [document.getElementById('main')]);
        if (flash.error) {
          var detail = errors.filter(function (e, i) { return e && errors.indexOf(e) === i; });
          var single = detail.length === 1 ? detail.pop() : null;
          Swal.fire({
            icon: 'error', title: single || clean((flash.error.querySelector('[data-flash-message]') || flash.error).textContent),
            html: detail.length ? '<ul class="swal-errors">' + detail.map(function (e) { return '<li>' + Core.escapeHtml(e) + '</li>'; }).join('') + '</ul>' : '',
            customClass: { popup: 'confirm-popup', confirmButton: 'btn btn--primary' }, buttonsStyling: false, confirmButtonText: t('js.ok')
          });
        } else {
          Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: flash.success ? clean(flash.success.textContent) : t('js.saved'), showConfirmButton: false, timer: 2600, timerProgressBar: true });
        }
      })
      .catch(function (e) {
        Swal.fire({ icon: 'error', title: t('js.error'), text: e && e.message && e.message !== t('js.error') ? e.message : '', customClass: { popup: 'confirm-popup', confirmButton: 'btn btn--primary' }, buttonsStyling: false, confirmButtonText: t('js.ok') });
      });
  }

  /**
   * Historique des modifications : filtre par type (statuts, carburant, coûts…), N entrées puis « Afficher plus »,
   * en-têtes de jour masqués quand toutes leurs entrées le sont. Sans JavaScript, tout reste visible.
   */
  function initActivity(root) {
    $(root || document).find('[data-activity]').each(function () {
      var box = this;
      var limit = parseInt(box.getAttribute('data-activity-limit'), 10) || 8;
      var filter = 'all';
      var expanded = false;
      var more = box.querySelector('[data-act-more]');
      function apply() {
        var shown = 0;
        var matching = 0;
        box.querySelectorAll('[data-act-item]').forEach(function (li) {
          var match = filter === 'all' || li.getAttribute('data-cat') === filter;
          if (match) matching++;
          var visible = match && (expanded || shown < limit);
          if (visible) shown++;
          li.hidden = !visible;
        });
        box.querySelectorAll('[data-act-day]').forEach(function (day) {
          var next = day.nextElementSibling;
          var any = false;
          while (next && !next.hasAttribute('data-act-day')) { if (!next.hidden) any = true; next = next.nextElementSibling; }
          day.hidden = !any;
        });
        if (more) more.hidden = expanded || matching <= limit;
      }
      $(box).off('.act')
        .on('click.act', '[data-act-filter]', function () {
          filter = this.getAttribute('data-act-filter');
          expanded = false;
          $(box).find('[data-act-filter]').removeClass('is-active').attr('aria-pressed', 'false');
          $(this).addClass('is-active').attr('aria-pressed', 'true');
          apply();
        })
        .on('click.act', '[data-act-more]', function () { expanded = true; apply(); });
      apply();
    });
  }
  initActivity(document);
  $(document).on('pm:content', function (e, root) { initActivity(root); });

  /** Envoi après confirmation, en conservant le bouton utilisé (ex. transition d'OT choisie). */
  function submitConfirmed(form, submitter) {
    if (document.querySelector('[data-ajax-page]') && (form.getAttribute('method') || '').toLowerCase() === 'post') {
      return ajaxPageSubmit(form, submitter);
    }    if (submitter && submitter.name) {
      $('<input type="hidden">').attr('name', submitter.name).val(submitter.value).appendTo(form);
    }
    form.dataset.confirmed = '1';
    $(form).trigger('pm:confirmed');
    form.submit();
  }

  $(document).on('submit', 'form', function (e) {
    var form = this;
    var method = (form.getAttribute('method') || 'get').toLowerCase();
    if (form.dataset.confirmed === '1' || method !== 'post' || form.hasAttribute('data-no-confirm')
      || NO_CONFIRM.test((form.getAttribute('action') || '').split('?')[0])) return;
    if ($(form).is('[data-entry-form], [data-backfill-form]')) return; // saisie de l'encodeur : confirmée par entry.js avant l'envoi AJAX
    e.preventDefault();
    var submitter = e.originalEvent && e.originalEvent.submitter;
    confirmSubmit(form, { submitter: submitter }).then(function (ok) {
      if (ok) submitConfirmed(form, submitter);
      else $(form).trigger('pm:cancelled');
    });
  });

  // Dialogues de saisie : le contenu vient d'un <template> contenant un formulaire.
  // Le formulaire est mis de côté pendant la confirmation ; « Modifier » le rouvre avec les valeurs saisies.
  var parking = $('<div data-confirm-parked hidden></div>').appendTo(document.body)[0];
  function openFormDialog(content) {
    Swal.fire({
      html: content,
      showCancelButton: true,
      confirmButtonText: t('js.save'),
      cancelButtonText: t('js.cancel'),
      confirmButtonColor: '#1F4E79',
      reverseButtons: true,
      focusConfirm: false,
      didOpen: function (popup) {
        icons();
        var first = popup.querySelector('input:not([type=hidden]), select, textarea');
        if (first) first.focus();
      },
      preConfirm: function () {
        var form = Swal.getHtmlContainer().querySelector('form');
        if (!form.reportValidity()) return false;
        var rows = summaryRows(form);
        var title = clean((Swal.getHtmlContainer().querySelector('.dialog-title, h2, h3') || {}).textContent);
        parking.appendChild(form);
        return { form: form, rows: rows, title: title };
      }
    }).then(function (res) {
      if (!res.isConfirmed || !res.value) return;
      var form = res.value.form;
      confirmSubmit(form, { rows: res.value.rows, title: res.value.title || undefined }).then(function (ok) {
        if (ok) { submitConfirmed(form); return; }
        openFormDialog(form);
      });
    });
  }
  $(document).on('click', '[data-open]', function () {
    var tpl = document.querySelector(this.dataset.open);
    if (tpl) openFormDialog(tpl.innerHTML);
  });

  // ---------------------------------------------------------------- DataTables
  function dtLanguage() {
    return {
      processing: t('js.dt.processing'),
      search: t('js.dt.search'),
      lengthMenu: t('js.dt.length'),
      info: t('js.dt.info'),
      infoEmpty: t('js.dt.info_empty'),
      infoFiltered: t('js.dt.info_filtered'),
      zeroRecords: t('js.dt.zero'),
      emptyTable: t('js.dt.empty'),
      loadingRecords: t('js.dt.loading'),
      paginate: { first: '«', last: '»', next: '›', previous: '‹' }
    };
  }

  function filtersFor(name) {
    var form = document.querySelector('form[data-filters-for="' + name + '"]');
    if (!form) return {};
    var entries = [];
    new FormData(form).forEach(function (value, key) { entries.push([key, value]); });
    return Core.filtersFromEntries(entries);
  }

  var tables = {};
  var definitions = Tables.definitions(t, locale);

  // Présentation commune : tableaux compacts, 15 lignes par défaut, recherche + longueur en tête.
  var DT_PAGE = 15;
  var DT_LENGTHS = [15, 25, 50, 100];
  var DT_LAYOUT = { topStart: 'search', topEnd: 'pageLength', bottomStart: 'info', bottomEnd: 'paging' };

  function dtSearchPlaceholder(api) {
    $(api.table().container()).find('.dt-search input').attr('placeholder', t('js.dt.search_placeholder'));
  }

  $('table[data-table]').each(function () {
    var $table = $(this);
    var name = $table.data('table');
    var def = definitions[name];
    if (!def) return;
    var rowLink = $table.data('row-link');
    // Colonnes absentes de l'écran mais gardées dans les exports : screen: false dans la définition, ou data-hide-cols sur le tableau.
    var hiddenCols = String($table.data('hide-cols') || '').split(',');

    // data-search-input : la recherche est un champ de la barre de filtres ; le tableau n'a plus de rangée d'outils en tête.
    var searchInput = $table.data('search-input') ? document.querySelector($table.data('search-input')) : null;

    $table.addClass('compact');
    tables[name] = $table.DataTable({
      serverSide: true,
      processing: true,
      searchDelay: 350,
      pageLength: DT_PAGE,
      lengthMenu: DT_LENGTHS,
      layout: searchInput ? { topStart: null, topEnd: null, bottomStart: 'info', bottomEnd: ['pageLength', 'paging'] } : DT_LAYOUT,
      autoWidth: false,
      order: def.order,
      language: dtLanguage(),
      ajax: {
        url: $table.data('source'),
        data: function (params) { return $.extend(params, filtersFor(name)); },
        error: ajaxError
      },
      columns: def.columns.map(function (col) {
        return {
          data: col.data,
          name: col.data,
          title: col.title,
          orderable: col.orderable !== false,
          width: col.width || null,
          visible: col.screen !== false && hiddenCols.indexOf(col.data) < 0,
          className: col.className || '',
          defaultContent: '',
          render: function (data, type, row) {
            return type === 'display' ? Tables.cellHtml(col, row) : Tables.cellText(col, row);
          }
        };
      }),
      createdRow: function (row, data) {
        if (rowLink) {
          $(row).addClass('row-link').attr('data-href', Core.fillUrl(rowLink, data)).attr('tabindex', '0');
        }
      },
      drawCallback: function () { icons(); },
      initComplete: function () { dtSearchPlaceholder(this.api()); }
    });
  });

  // Champ de recherche placé dans la barre de filtres d'un tableau [data-search-input].
  $('table[data-table][data-search-input]').each(function () {
    var table = tables[$(this).data('table')];
    var input = document.querySelector($(this).data('search-input'));
    if (!table || !input) return;
    var timer = null;
    $(input).on('input', function () {
      clearTimeout(timer);
      timer = setTimeout(function () { table.search(input.value).draw(); }, 350);
    }).on('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    $(input).closest('form').on('click', '[data-filters-reset]', function () { input.value = ''; table.search(''); });
  });

  // Tableaux statiques longs (fiches, alertes, rapports) : pagination / tri / recherche côté client.
  // Rejoué sur le contenu remplacé sans rechargement (pm:content), sinon la liste reviendrait entière.
  function pageStaticTables(root) { $(root).find('table.table').each(function () {
    var $table = $(this);
    var rows = $table.children('tbody').children('tr').length;
    if (!$table.children('thead').length || rows <= DT_PAGE || $table.is('[data-no-dt]') || $.fn.dataTable.isDataTable(this)) return;
    var numeric = [];
    var unsortable = [];
    $table.find('thead th').each(function (i) {
      if ($(this).hasClass('num')) numeric.push(i);
      if (!$.trim($(this).text())) unsortable.push(i);
    });
    $table.addClass('compact').DataTable({
      pageLength: DT_PAGE,
      lengthMenu: DT_LENGTHS,
      layout: DT_LAYOUT,
      autoWidth: false,
      order: [],
      language: dtLanguage(),
      columnDefs: [
        { targets: numeric, className: 'dt-right' },
        { targets: unsortable, orderable: false, searchable: false }
      ],
      initComplete: function () { dtSearchPlaceholder(this.api()); }
    });
  }); }
  pageStaticTables(document);
  $(document).on('pm:content', function (e, root) { if (root) pageStaticTables(root); });

  // Filtre par statut sans rechargement : pastilles [data-value] au-dessus d'un tableau dont les lignes portent data-status.
  $('[data-status-filter]').each(function () {
    var $box = $(this);
    var table = document.querySelector($box.attr('data-status-filter'));
    if (!table) return;
    var current = $box.attr('data-current') || '';
    var paged = $.fn.dataTable.isDataTable(table);
    if (paged) {
      $.fn.dataTable.ext.search.push(function (settings, data, index) {
        if (settings.nTable !== table || !current) return true;
        return settings.aoData[index].nTr.getAttribute('data-status') === current;
      });
      $(table).DataTable().rows().nodes().to$().removeAttr('hidden');
    }
    function apply() {
      if (paged) $(table).DataTable().draw();
      else $(table).children('tbody').children('tr').each(function () { this.hidden = !!current && this.getAttribute('data-status') !== current; });
      $box.find('[data-value]').each(function () { this.setAttribute('aria-pressed', this.getAttribute('data-value') === current ? 'true' : 'false'); });
    }
    $box.on('click', '[data-value]', function (e) {
      e.preventDefault();
      current = this.getAttribute('data-value');
      apply();
      if (window.history && history.replaceState) history.replaceState(null, '', this.getAttribute('href'));
    });
    apply();
  });

  // Listes en onglets dans une carte [data-panes] : pastilles [data-value], blocs [data-pane], sans rechargement.
  function showPane(box, name) {
    if (!box.querySelector('[data-pane="' + name + '"]')) return false;
    box.querySelectorAll('[data-pane]').forEach(function (el) { el.hidden = el.getAttribute('data-pane') !== name; });
    box.querySelectorAll('[data-value]').forEach(function (el) { el.setAttribute('aria-pressed', el.getAttribute('data-value') === name ? 'true' : 'false'); });
    $(box).find('[data-pane="' + name + '"] table').each(function () { if ($.fn.dataTable.isDataTable(this)) $(this).DataTable().columns.adjust(); });
    return true;
  }
  function paneFromHash() { $('[data-panes]').each(function () { if (window.location.hash) showPane(this, window.location.hash.slice(1)); }); }
  paneFromHash();
  $(window).on('hashchange', paneFromHash);
  $(document).on('click', '[data-panes] nav [data-value]', function (e) {
    e.preventDefault();
    var name = this.getAttribute('data-value');
    if (showPane($(this).closest('[data-panes]')[0], name) && window.history && history.replaceState) history.replaceState(null, '', '#' + name);
  });

  // Barres de filtres : compteur de filtres actifs + réinitialisation.
  function refreshFilterState($form) {
    var n = 0;
    $form.find('[data-filter]').each(function () {
      if (this.type === 'hidden' || this.hasAttribute('data-filter-quiet')) return;
      if (this.type === 'checkbox' ? this.checked : this.value !== '') n++;
    });
    $form.find('[data-filters-count]').text(n ? t('js.dt.active_filters', { n: n }) : '').prop('hidden', !n);
    $form.find('[data-filters-reset]').prop('hidden', !n);
  }

  $('form.filters').each(function () {
    var $form = $(this);
    if (!$form.find('[data-filter]').length) return;
    $form.addClass('filters--compact').append(
      '<div class="filters__tools">'
      + '<span class="filters__count" data-filters-count hidden></span>'
      + '<button type="button" class="btn btn--sm btn--ghost" data-filters-reset hidden><i data-lucide="rotate-ccw"></i>' + Core.escapeHtml(t('js.dt.reset')) + '</button>'
      + '</div>'
    );
    refreshFilterState($form);
  });
  icons();

  $(document).on('change', 'form.filters [data-filter]', function () { refreshFilterState($(this).closest('form')); });

  $(document).on('click', '[data-filters-reset]', function () {
    var $form = $(this).closest('form');
    $form.find('[data-filter]').each(function () {
      if (this.type === 'checkbox') this.checked = false;
      else if (this.type !== 'hidden' && !this.hasAttribute('data-filter-quiet')) this.value = '';
    });
    refreshFilterState($form);
    var name = $form.data('filters-for');
    if (name && tables[name]) tables[name].ajax.reload();
    else $form.trigger('submit');
  });

  $(document).on('click keydown', 'tr.row-link', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter') return;
    if ($(e.target).closest('a, button, input, select').length) return;
    window.location.href = this.dataset.href;
  });

  // Filtres : rechargement de la table ou soumission (formulaires GET classiques).
  $(document).on('change', '[data-filter]', function () {
    var form = $(this).closest('form');
    var name = form.data('filters-for');
    if (name && tables[name]) {
      tables[name].ajax.reload();
    } else if (form.length) {
      form.trigger('submit');
    }
  });

  // ---------------------------------------------------------------- Exports
  $(document).on('click', '[data-export]', function () {
    var name = this.dataset.exportTable;
    if (!tables[name] || !definitions[name]) return;
    var $table = $('table[data-table="' + name + '"]');
    // Filtres du formulaire et recherche du tableau : rappelés en tête du document.
    var filterList = collectFilters($('form[data-filters-for="' + name + '"]'));
    var search = tables[name].search();
    if (search) filterList.push({ label: t('js.pdf.search'), value: search });
    var context = { filterList: filterList, filters: filterList.map(function (x) { return x.label + ' : ' + x.value; }).join(' · ') };
    // État chiffré : la ligne de total suffit, pas de cartes de synthèse.
    if ($table.is('[data-export-statement]')) context.cards = false;
    exportTable(tables[name], definitions[name], $table.data('source'), this.dataset.exportTitle, this.dataset.export, this, context);
  });

  // Tableau déjà dans la page (état de TVA, anomalies) : données {title, subtitle, headers, types, rows} en JSON.
  $(document).on('click', '[data-static-export]', function () {
    var button = this;
    var src = staticReports[button.getAttribute('data-export-source')] || readJson(button.getAttribute('data-export-source'));
    var isMoney = function (c) { return src.types[c] === 'money'; };
    var isNum = function (c, v) { return src.types[c] === 'num' && v !== null && v !== '' && isFinite(Number(v)); };
    var data = {
      headers: src.headers,
      body: src.rows.map(function (r) { return r.map(function (v, c) { return v === null ? '' : isMoney(c) ? Core.formatMoney(v, locale) : isNum(c, v) ? Core.formatNumber(Number(v), locale) : String(v); }); }),
      cells: src.rows.map(function (r) { return r.map(function (v, c) {
        if (isMoney(c)) return Tables.cellValue({ data: 'v', xl: { type: 'money' } }, { v: v }, locale);
        if (src.types[c] === 'num') return isNum(c, v) ? { v: Number(v), fmt: Math.round(Number(v)) === Number(v) ? '#,##0' : '#,##0.0#' } : { v: null, fmt: null };
        return null;
      }); }),
      numeric: src.types.map(function (x) { return x === 'money' || x === 'num'; }), types: src.types.map(function (x) { return x === 'money' ? x : (x === 'num' ? 'dec' : null); }),
      totals: src.headers.map(function () { return null; }), totalsText: src.headers.map(function () { return null; })
    };
    var staticFilters = collectFilters($('main form.filters, .page-header form.filters'));
    var meta = $.extend(exportMeta(), { executive: true, cards: false, subtitle: src.subtitle, filterList: staticFilters,
      filters: staticFilters.map(function (x) { return x.label + ' : ' + x.value; }).join(' · '), count: src.rows.length });
    button.disabled = true;
    var kind = button.getAttribute('data-static-export');
    exportBusy(kind);
    var job = Promise.resolve(declareExport(src.title, kind)).then(function () { return kind === 'excel'
      ? loadExcelJs().then(function (ExcelJS) { return Exporter.exportExcel(ExcelJS, src.title, data, meta); })
      : Promise.resolve(loadLogo()).then(function (svg) { meta.logo = svg; return loadPdfMake(); }).then(function (pdfMake) { Exporter.exportPdf(pdfMake, src.title, data, meta); }); });
    Promise.resolve(job).catch(function () { alertError(); }).then(function () { button.disabled = false; });
  });

  /** Export Excel / PDF de toutes les lignes correspondant aux filtres et au tri courants d'une DataTable. */
  var logoSvg = null;
  function loadLogo() {
    if (logoSvg !== null || !config.assets.logo) return $.Deferred().resolve(logoSvg).promise();
    return $.get(config.assets.logo, null, null, 'text').then(function (svg) { logoSvg = svg; return svg; }, function () { return null; });
  }

  /** SVG → PNG (base64) à la hauteur donnée ; null si le navigateur ne peut pas le dessiner. */
  function svgToPng(svg, height) {
    return new Promise(function (resolve) {
      if (!svg) return resolve(null);
      var img = new Image();
      var url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' }));
      img.onload = function () {
        var ratio = img.naturalWidth && img.naturalHeight ? img.naturalWidth / img.naturalHeight : 3.2;
        var canvas = document.createElement('canvas');
        canvas.height = height;
        canvas.width = Math.round(height * ratio);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        resolve({ data: canvas.toDataURL('image/png'), ratio: ratio });
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(null); };
      img.src = url;
    });
  }

  var excelLogoReady = null;
  /** Charge ExcelJS et le logo VRSC (couleur et blanc) en PNG : il figure en tête de tous les classeurs. */
  function loadExcelJs() {
    exportBusy('excel');
    if (!excelLogoReady) {
      var whiteUrl = config.assets.logo ? config.assets.logo.replace('logo-vrsc.svg', 'logo-vrsc-white.svg') : null;
      var white = whiteUrl ? $.get(whiteUrl, null, null, 'text').then(null, function () { return $.Deferred().resolve(null).promise(); }) : null;
      excelLogoReady = Promise.all([Promise.resolve(loadLogo()), Promise.resolve(white)])
        .then(function (svgs) { return Promise.all([svgToPng(svgs[0], 120), svgToPng(svgs[1], 120)]); })
        .then(function (pngs) {
          if (pngs[0]) Exporter.setExcelLogo({ color: pngs[0].data, white: pngs[1] ? pngs[1].data : null, ratio: pngs[0].ratio });
        }, function () {});
    }
    return loadScript(config.assets.exceljs).then(function () { return excelLogoReady; }).then(function () { return window.ExcelJS; });
  }

  /** Export produit à partir de données déjà dans la page : droit vérifié et trace écrite par le serveur avant de générer. */
  function declareExport(title, kind) {
    return $.post(config.base + '/exports', { title: title, format: kind });
  }
  window.PM.declareExport = declareExport;
  window.PM.exportDone = exportDone;

  function exportTable(table, def, source, title, kind, button, context) {
    var params = $.extend(table.ajax.params(), { start: 0, length: -1, draw: 0, format: kind, export_title: title });
    button.disabled = true;
    exportBusy(kind);

    $.getJSON(source, params)
      .then(function (json) {
        // Colonnes d'interface (cases de sélection…) exclues des exports.
        var data = Exporter.tableData(def.columns.filter(function (c) { return c.export !== false; }), json.data || [], locale);
        var meta = $.extend(exportMeta(), { subtitle: t('js.export_meta', { count: json.recordsFiltered, date: Core.formatDate(exportMeta().date.toISOString().slice(0, 10), locale) }), count: json.recordsFiltered });
        if (json.recordsFiltered > json.data.length) {
          meta.subtitle += ' — ' + t('js.export_truncated', { count: json.data.length });
        }
        if (context) $.extend(meta, context);
        if (kind === 'excel') {
          return loadExcelJs().then(function (ExcelJS) { return Exporter.exportExcel(ExcelJS, title, data, meta); });
        }
        return loadPdfMake().then(function (pdfMake) { return Exporter.exportPdf(pdfMake, title, data, meta); });
      })
      .fail(ajaxError)
      .catch(function () { alertError(); })
      .always(function () { button.disabled = false; });
  }

  // ---------------------------------------------------------------- Fenêtre de détail (KPI, graphiques, notifications)
  // Spécification : { table, source, title, params, page, row, chips: [{label, params}] }
  var drillState = null;
  var staticReports = {};

  function closeDrill() {
    if (!drillState) return;
    drillState.table.destroy();
    drillState.$root.remove();
    $('body').removeClass('has-drill');
    if (drillState.opener) drillState.opener.focus();
    drillState = null;
  }

  function openDrill(spec, opener) {
    var def = definitions[spec.table];
    if (!def) return;
    closeDrill();
    var esc = Core.escapeHtml;
    var chips = (spec.chips || []).map(function (c, i) {
      return '<button type="button" class="chip-btn" data-drill-chip="' + i + '" aria-pressed="' + (i === 0 ? 'true' : 'false') + '">' + esc(c.label) + '</button>';
    }).join('');
    var sites = (config.sites || []);
    var siteSelect = !spec.params.site_id && sites.length > 1
      ? '<select class="input input--sm" data-drill-site aria-label="' + esc(t('js.site')) + '"><option value="">' + esc(t('js.all_sites_label')) + '</option>'
        + sites.map(function (s) { return '<option value="' + s.id + '">' + esc(s.name) + '</option>'; }).join('') + '</select>'
      : '';
    var html = '<div class="drill" role="dialog" aria-modal="true" aria-labelledby="drill-title">'
      + '<div class="drill__backdrop" data-drill-close></div>'
      + '<div class="drill__panel" tabindex="-1">'
      + '<header class="drill__head">'
      + '<div class="drill__title"><h2 id="drill-title">' + esc(spec.title) + '</h2><span class="drill__count" data-drill-count>…</span></div>'
      + '<div class="drill__actions">'
      + '<button type="button" class="btn btn--sm" data-drill-export="excel"><i data-lucide="file-spreadsheet"></i>Excel</button>'
      + '<button type="button" class="btn btn--sm" data-drill-export="pdf"><i data-lucide="file-text"></i>PDF</button>'
      + (spec.page ? '<a class="btn btn--sm btn--ghost" href="' + esc(spec.page) + '" title="' + esc(t('js.open_list')) + '"><i data-lucide="external-link"></i><span class="drill__hide-sm">' + esc(t('js.open_list')) + '</span></a>' : '')
      + '<button type="button" class="icon-btn icon-btn--lg" data-drill-close aria-label="' + esc(t('js.close')) + '"><i data-lucide="x"></i></button>'
      + '</div></header>'
      + ((chips || siteSelect) ? '<div class="drill__filters"><div class="chips">' + chips + '</div>' + siteSelect + '</div>' : '')
      + '<div class="drill__body"><table class="display compact drill__table" style="width:100%"></table></div>'
      + '</div></div>';
    var $root = $(html).appendTo('body');
    $('body').addClass('has-drill');
    icons();

    var state = { $root: $root, spec: spec, def: def, chip: (spec.chips && spec.chips[0]) ? spec.chips[0].params : {}, site: '', opener: opener || null };
    state.table = $root.find('table').DataTable({
      serverSide: true,
      processing: true,
      searchDelay: 300,
      pageLength: DT_PAGE,
      lengthMenu: DT_LENGTHS,
      order: def.order,
      language: dtLanguage(),
      layout: DT_LAYOUT,
      ajax: {
        url: spec.source,
        data: function (p) {
          var extra = $.extend({}, spec.params, state.chip);
          if (state.site) extra.site_id = state.site;
          return $.extend(p, extra);
        },
        error: ajaxError
      },
      columns: def.columns.map(function (col) {
        return {
          data: col.data, name: col.data, title: col.title, orderable: col.orderable !== false, visible: col.screen !== false,
          className: col.className || '', defaultContent: '',
          render: function (data, type, row) { return type === 'display' ? Tables.cellHtml(col, row) : Tables.cellText(col, row); }
        };
      }),
      createdRow: function (row, data) {
        if (spec.row) $(row).addClass('row-link').attr('data-href', Core.fillUrl(spec.row, data)).attr('tabindex', '0');
      },
      drawCallback: function () {
        var info = this.api().page.info();
        $root.find('[data-drill-count]').text(t('js.rows_count', { n: Core.formatNumber(info.recordsDisplay, locale, 0) }));
      },
      initComplete: function () { $root.find('.dt-search input').attr('placeholder', t('js.search_in')).trigger('focus'); }
    });
    drillState = state;

    $root.on('click', '[data-drill-close]', closeDrill);
    $root.on('click', '[data-drill-chip]', function () {
      var chip = spec.chips[Number(this.dataset.drillChip)];
      state.chip = chip ? chip.params : {};
      $root.find('[data-drill-chip]').attr('aria-pressed', 'false');
      $(this).attr('aria-pressed', 'true');
      state.table.ajax.reload();
    });
    $root.on('change', '[data-drill-site]', function () { state.site = this.value; state.table.ajax.reload(); });
    $root.on('click', '[data-drill-export]', function () {
      var suffix = $root.find('[data-drill-chip][aria-pressed="true"]').text();
      var title = spec.title + (suffix && suffix !== t('js.all') ? ' — ' + suffix : '');
      var site = state.site ? $root.find('[data-drill-site] option:selected').text() : '';
      exportTable(state.table, def, spec.source, title, this.dataset.drillExport, this, {
        executive: true,
        filters: [suffix && suffix !== t('js.all') ? suffix : '', site].filter(Boolean).join(' · '),
        author: config.user ? t('js.drill.by', { name: config.user }) : ''
      });
    });
  }

  window.PM.drill = openDrill;
  window.PM.loadPdfMake = loadPdfMake;
  window.PM.loadLogo = loadLogo;

  // ---------------------------------------------------------------- Détail à partir de lignes déjà connues (KPI d'une page, notifications)
  // Rapport : { id, title, subtitle, icon, headers, types, rows, links: [url par ligne], page }
  function reportText(rep, c, v) {
    if (v === null || v === undefined || v === '') return '—';
    if (rep.types[c] === 'money') return Core.formatMoney(v, locale);
    if (rep.types[c] === 'num' && isFinite(Number(v))) return Core.formatNumber(Number(v), locale);
    return String(v);
  }

  /** Une seule ligne : fiche courte avec « Voir plus ». Plusieurs : tableau compact, recherche, export Excel et PDF. */
  function openReport(rep, opener) {
    if (!rep || !rep.rows || !rep.rows.length) return;
    var esc = Core.escapeHtml;
    var links = rep.links || [];
    if (rep.rows.length === 1) {
      openPeek({ title: reportText(rep, 0, rep.rows[0][0]), subtitle: rep.title, icon: rep.icon,
        fields: rep.headers.slice(1).map(function (h, i) { return [h, reportText(rep, i + 1, rep.rows[0][i + 1])]; }),
        url: links[0] || rep.page, urlLabel: links[0] ? rep.linkLabel : null }, opener);
      return;
    }
    closeDrill();
    staticReports[rep.id] = rep;
    var numeric = rep.types.map(function (x) { return x === 'num' || x === 'money'; });
    var $root = $('<div class="drill" role="dialog" aria-modal="true" aria-labelledby="drill-title">'
      + '<div class="drill__backdrop" data-drill-close></div>'
      + '<div class="drill__panel" tabindex="-1">'
      + '<header class="drill__head">'
      + '<div class="drill__title"><h2 id="drill-title">' + esc(rep.title) + '</h2><span class="drill__count">' + esc(t('js.rows_count', { n: Core.formatNumber(rep.rows.length, locale, 0) })) + '</span></div>'
      + '<div class="drill__actions">'
      + '<button type="button" class="btn btn--sm" data-static-export="excel" data-export-source="' + esc(rep.id) + '"><i data-lucide="file-spreadsheet"></i>Excel</button>'
      + '<button type="button" class="btn btn--sm" data-static-export="pdf" data-export-source="' + esc(rep.id) + '"><i data-lucide="file-text"></i>PDF</button>'
      + (rep.page ? '<a class="btn btn--sm btn--ghost" href="' + esc(rep.page) + '" title="' + esc(t('js.open_list')) + '"><i data-lucide="external-link"></i><span class="drill__hide-sm">' + esc(t('js.open_list')) + '</span></a>' : '')
      + '<button type="button" class="icon-btn icon-btn--lg" data-drill-close aria-label="' + esc(t('js.close')) + '"><i data-lucide="x"></i></button>'
      + '</div></header>'
      + '<div class="drill__body"><table class="display compact drill__table" style="width:100%"></table></div>'
      + '</div></div>').appendTo('body');
    $('body').addClass('has-drill');
    icons();
    var table = $root.find('table').DataTable({
      data: rep.rows,
      pageLength: DT_PAGE,
      lengthMenu: DT_LENGTHS,
      order: [],
      language: dtLanguage(),
      layout: DT_LAYOUT,
      columns: rep.headers.map(function (h, c) {
        return { title: h, className: numeric[c] ? 'dt-right' : '', defaultContent: '',
          render: function (v, type) {
            if (type === 'display') return esc(reportText(rep, c, v));
            if (type === 'sort' || type === 'type') return numeric[c] ? (v === null || v === '' ? -Infinity : Number(v)) : (v === null ? '' : v);
            return reportText(rep, c, v);
          } };
      }),
      createdRow: function (row, data, index) {
        if (links[index]) $(row).addClass('row-link').attr('data-href', links[index]).attr('tabindex', '0');
      },
      initComplete: function () { $root.find('.dt-search input').attr('placeholder', t('js.search_in')).trigger('focus'); }
    });
    drillState = { $root: $root, table: table, opener: opener || null };
    $root.on('click', '[data-drill-close]', closeDrill);
  }
  window.PM.report = openReport;
  $(document).on('click keydown', '[data-report]', function (e) {
    if (e.type === 'keydown' && (e.target !== this || (e.key !== 'Enter' && e.key !== ' '))) return;
    e.preventDefault();
    var id = this.getAttribute('data-report');
    openReport($.extend({ id: id }, readJson(id)), this);
  });

  /** Chiffre nul ou vide (« 0 », « 0,00 $ », « — ») : rien à détailler, le clic n'ouvre pas de fenêtre. */
  function emptyTile(el) {
    if (!$(el).is('.kpi, .edb-stat')) return false;
    return /^(—|–|0+([.,]0+)?)?(\s*[$€%])?$/.test($.trim($(el).find('.kpi__value, strong').first().contents().first().text()));
  }

  // Chiffre dont le détail est un tableau déjà dans la page : [data-report-table="#id"], lignes retenues par
  // [data-report-rows="cle=valeur|valeur"] (attribut data-cle des lignes). Les colonnes sans titre (actions) sont ignorées.
  function domReport(el, selector) {
    var table = document.querySelector(selector || el.getAttribute('data-report-table'));
    if (!table) return null;
    var $rows = $.fn.dataTable.isDataTable(table) ? $(table).DataTable().rows().nodes().to$() : $(table).children('tbody').children('tr');
    var rule = (el.getAttribute('data-report-rows') || '').split('=');
    if (rule[0]) {
      var wanted = (rule[1] || '').split('|');
      $rows = $rows.filter(function () { return wanted.indexOf(this.getAttribute('data-' + rule[0]) || '') >= 0; });
    }
    var keep = [];
    var headers = [];
    $(table).children('thead').find('th').each(function (i) {
      var text = $.trim($(this).text());
      if (text) { keep.push(i); headers.push(text); }
    });
    var rows = [];
    var links = [];
    $rows.each(function () {
      var cells = $(this).children('td');
      if (cells.length < keep[keep.length - 1] + 1) return;
      rows.push(keep.map(function (i) {
        cells.eq(i).find('input').each(function () { this.setAttribute('value', this.value); });
        var cell = cells.eq(i).clone();
        cell.find('input').each(function () { $(this).replaceWith(document.createTextNode(this.getAttribute('value') || '')); });
        cell.find('br').replaceWith(' · ');
        cell.find('.sr-only, template, script, form').remove();
        return $.trim(cell.text().replace(/\s+/g, ' ')).replace(/^· | ·$/g, '');
      }));
      var a = $(this).find('a[href]').get(0);
      links.push(this.getAttribute('data-href') || (a ? a.getAttribute('href') : null));
    });
    return { id: 'dom-' + (table.id || 'table'), title: el.getAttribute('data-report-title') || $.trim($(el).find('.kpi__label, span').first().text()),
      subtitle: '', icon: el.getAttribute('data-report-icon') || 'list', headers: headers, types: headers.map(function () { return 'text'; }),
      rows: rows, links: links, page: el.tagName === 'A' ? el.getAttribute('href') : null };
  }
  $(document).on('click keydown', '[data-report-table]', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
    var rep = domReport(this);
    if (!rep || !rep.rows.length) return;
    e.preventDefault();
    openReport(rep, this);
  });

  // Bande de chiffres d'une fiche [data-kpis-report="#id"] : chaque chiffre sans action propre ouvre les lignes de la fiche.
  var KPI_OWN = '[data-report-table], [data-table-detail], [data-drill], [data-report], [data-peek], [data-set-filter], [href]';
  $('[data-kpis-report]').children('.kpi, .edb-stat').not(KPI_OWN).attr({ role: 'button', tabindex: '0' }).addClass('is-openable');
  $(document).on('click keydown', '[data-kpis-report] > .is-openable', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
    if ($(e.target).closest('a, button, input').length) return;
    var rep = domReport(this, this.parentNode.getAttribute('data-kpis-report'));
    if (!rep || !rep.rows.length) return;
    e.preventDefault();
    openReport(rep, this);
  });

  // Chiffre qui résume le tableau de la page [data-table-detail] : ce tableau, avec ses filtres en cours, en fenêtre.
  $(document).on('click keydown', '[data-table-detail]', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
    var table = document.querySelector('.card table[data-table]');
    var name = table && table.getAttribute('data-table');
    if (!name || !definitions[name] || emptyTile(this)) return;
    e.preventDefault();
    var params = $.extend({}, filtersFor(name));
    openDetail({ table: name, source: table.getAttribute('data-source'), title: $.trim($(this).find('.kpi__label, span').first().text()), params: params,
      page: null, row: table.getAttribute('data-row-link') || null, chips: [] }, this);
  });

  // Ligne d'un tableau de la page [data-report-row="id"][data-index] : fiche courte de cette ligne.
  $(document).on('click keydown', '[data-report-row]', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter') return;
    if ($(e.target).closest('a, button, input, select').length) return;
    var rep = readJson(this.getAttribute('data-report-row'));
    var i = Number(this.getAttribute('data-index'));
    if (!rep.rows || !rep.rows[i]) return;
    var keep = rep.headers.map(function (h, c) { return c === 0 || (rep.rows[i][c] !== '' && rep.rows[i][c] !== null); });
    var pick = function (list) { return list.filter(function (x, c) { return keep[c]; }); };
    openReport({ title: rep.title, icon: rep.icon, headers: pick(rep.headers), types: pick(rep.types), rows: [pick(rep.rows[i])],
      links: [(rep.links || [])[i] || null], linkLabel: rep.linkLabel }, this);
  });

  /** Liste servie par le serveur : s'il n'y a qu'un élément, sa fiche courte ; sinon le tableau. */
  function openDetail(spec, opener) {
    var def = definitions[spec.table];
    if (!def || (spec.chips && spec.chips.length)) return openDrill(spec, opener);
    $.getJSON(spec.source, $.extend({ draw: 1, start: 0, length: 1 }, spec.params)).then(function (res) {
      var row = res && Number(res.recordsFiltered) === 1 && res.data ? res.data[0] : null;
      if (!row) return openDrill(spec, opener);
      var cols = def.columns.filter(function (col) { return Tables.cellText(col, row) !== ''; });
      openPeek({ title: cols.length ? Tables.cellText(cols[0], row) : spec.title, subtitle: spec.title,
        fields: cols.slice(1).map(function (col) { return [col.title, Tables.cellText(col, row)]; }),
        url: spec.row ? Core.fillUrl(spec.row, row) : spec.page }, opener);
    }, function () { openDrill(spec, opener); });
  }

  // ---------------------------------------------------------------- Fiche compacte d'un élément unique  // Spécification : { title, subtitle, icon, fields: [[libellé, valeur, ton]], url, urlLabel, drill, drillLabel }
  function openPeek(spec, opener) {
    var esc = Core.escapeHtml;
    var rows = (spec.fields || []).map(function (f) {
      return '<div class="peek__row"><dt>' + esc(f[0]) + '</dt><dd' + (f[2] ? ' class="peek__val--' + esc(f[2]) + '"' : '') + '>' + esc(f[1]) + '</dd></div>';
    }).join('');
    var actions = (spec.drill ? '<button type="button" class="btn btn--sm" data-peek-drill><i data-lucide="table-2"></i>' + esc(spec.drillLabel || t('js.drill.detail')) + '</button>' : '')
      + (spec.url ? '<a class="btn btn--sm btn--primary" href="' + esc(spec.url) + '"><i data-lucide="arrow-up-right"></i>' + esc(spec.urlLabel || t('js.drill.more')) + '</a>' : '');
    var drillAfter = false;
    Swal.fire({
      html: '<div class="peek">'
        + '<div class="peek__head"><span class="peek__icon"><i data-lucide="' + esc(spec.icon || 'info') + '"></i></span>'
        + '<div><h3>' + esc(spec.title) + '</h3>' + (spec.subtitle ? '<span class="peek__sub">' + esc(spec.subtitle) + '</span>' : '') + '</div></div>'
        + '<dl class="peek__grid">' + rows + '</dl>'
        + (actions ? '<div class="peek__actions">' + actions + '</div>' : '') + '</div>',
      showConfirmButton: false,
      showCloseButton: true,
      width: 460,
      padding: '18px',
      customClass: { popup: 'peek-popup' },
      didOpen: function (popup) {
        icons();
        $(popup).on('click', '[data-peek-drill]', function () { drillAfter = true; Swal.close(); });
      },
      // Le tableau s'ouvre une fois la fiche fermée (sinon Échap serait ignoré pendant l'animation).
      didClose: function () {
        if (drillAfter) openDrill(spec.drill, opener);
        else if (opener && opener.focus) opener.focus();
      }
    });
  }
  window.PM.peek = openPeek;
  $(document).on('click', '[data-peek]', function (e) {
    if ($(e.target).closest('a[href]:not([data-peek]), [data-drill]').length) return;
    e.preventDefault();
    var spec;
    try { spec = JSON.parse(this.dataset.peek); } catch (err) { return; }
    openPeek(spec, this);
  });
  // Éléments cliquables non natifs (cartes, lignes, points) : activation au clavier.
  $(document).on('keydown', '[role="button"][data-drill], [role="button"][data-peek], [role="button"][data-report]', function (e) {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); $(this).trigger('click'); }
  });
  $(document).on('click', '[data-drill]', function (e) {
    e.preventDefault();
    e.stopPropagation();
    var spec;
    if ($(this).is('div.kpi') && emptyTile(this)) return;
    try { spec = JSON.parse(this.dataset.drill); } catch (err) { return; }
    // data-drill-live : le détail suit les filtres en cours du tableau nommé (magasin choisi sans rechargement…).
    if (this.dataset.drillLive) spec.params = $.extend({}, spec.params, filtersFor(this.dataset.drillLive));
    openDetail(spec, this);
  });
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape' && drillState && !Swal.isVisible()) closeDrill();
  });

  // ---------------------------------------------------------------- Planning : détail d'un événement et export matriciel
  var planning = readJson('planning-data');
  if (planning.events) {
    $(document).on('click', '[data-event]', function () {
      var ev = planning.events[Number(this.dataset.event)];
      if (!ev) return;
      var esc = Core.escapeHtml;
      var rows = ev.fields.map(function (f) {
        return '<div class="ev-modal__row"><dt>' + esc(f[0]) + '</dt><dd>' + esc(f[1]) + '</dd></div>';
      }).join('');
      var flags = (ev.overdue ? '<span class="badge badge--breakdown">' + esc(planning.labels.overdue) + '</span>' : '')
        + (ev.priority === 'critical' ? '<span class="badge badge--critical">' + esc(t('priority.critical')) + '</span>' : '');
      Swal.fire({
        html: '<div class="ev-modal ev-modal--' + esc(ev.kind) + '">'
          + '<div class="ev-modal__head"><span class="ev-modal__icon"><i data-lucide="' + esc(ev.icon) + '"></i></span>'
          + '<div><span class="ev-modal__kind">' + esc(ev.kindLabel) + '</span><h3>' + esc(ev.title) + '</h3>'
          + (flags ? '<div class="ev-modal__flags">' + flags + '</div>' : '') + '</div></div>'
          + '<dl class="ev-modal__grid">' + rows + '</dl></div>',
        showConfirmButton: !!ev.edit,
        confirmButtonText: '<i data-lucide="pencil"></i> ' + esc(ev.editLabel),
        showDenyButton: !!ev.view,
        denyButtonText: '<i data-lucide="external-link"></i> ' + esc(planning.labels.open),
        showCancelButton: true,
        cancelButtonText: esc(planning.labels.close),
        showCloseButton: true,
        width: 560,
        padding: 0,
        reverseButtons: true,
        focusConfirm: false,
        customClass: { popup: 'ev-popup', actions: 'ev-popup__actions', confirmButton: 'btn btn--primary', denyButton: 'btn', cancelButton: 'btn btn--ghost' },
        buttonsStyling: false,
        didOpen: icons
      }).then(function (res) {
        if (res.isConfirmed && ev.edit) window.location.href = ev.edit;
        else if (res.isDenied && ev.view) window.location.href = ev.view;
      });
    });

    $(document).on('click', '[data-planning-export]', function () {
      var button = this;
      button.disabled = true;
      var kind = this.dataset.planningExport;
      var job = Promise.resolve(declareExport(document.title, kind)).then(function () { return kind === 'excel'
        ? loadExcelJs().then(function (ExcelJS) { return Exporter.exportPlanningExcel(ExcelJS, planning); })
        : loadPdfMake().then(function (pdfMake) { Exporter.exportPlanningPdf(pdfMake, planning); }); });
      Promise.resolve(job).catch(function () { alertError(); }).then(function () { button.disabled = false; });
    });
  }

  // ---------------------------------------------------------------- Rapport de direction : export exécutif (graphiques inclus)
  var report = readJson('report-export');
  if (report.labels) {
    $(document).on('click', '[data-report-export]', function () {
      var button = this;
      var images = {};
      [['causes', 'chart-causes'], ['availability', 'chart-availability']].forEach(function (pair) {
        var canvas = document.getElementById(pair[1]);
        if (canvas && canvas.width) {
          // Fond blanc sous le graphique (canvas transparent)
          var copy = document.createElement('canvas');
          copy.width = canvas.width;
          copy.height = canvas.height;
          var ctx = copy.getContext('2d');
          ctx.fillStyle = '#FFFFFF';
          ctx.fillRect(0, 0, copy.width, copy.height);
          ctx.drawImage(canvas, 0, 0);
          images[pair[0]] = copy.toDataURL('image/png');
        }
      });
      button.disabled = true;
      var kind = button.dataset.reportExport;
      var job = Promise.resolve(declareExport(document.title, kind)).then(function () { return kind === 'excel'
        ? loadExcelJs().then(function (ExcelJS) { return Exporter.exportReportExcel(ExcelJS, report, images, locale); })
        : loadPdfMake().then(function (pdfMake) { Exporter.exportReportPdf(pdfMake, report, images, locale); }); });
      Promise.resolve(job).catch(function () { alertError(); }).then(function () { button.disabled = false; });
    });
  }

  // ---------------------------------------------------------------- Notifications (cloche) et pastilles du menu
  /*
   * - Couleur selon la gravité : rouge = bloquant (bad), orange = à prévoir (warn), gris = information (info).
   * - « Nouveau » : compteur en hausse depuis la dernière consultation (mémorisé par utilisateur, dans ce navigateur).
   * - Actualisation chaque minute (en pause onglet masqué) ; toast discret quand un point bloquant augmente.
   * - Panneau groupé : À traiter maintenant / À prévoir / Information.
   */
  $('[data-notifications]').each(function () {
    var $root = $(this);
    var $panel = $root.find('[data-notif-panel]');
    var $list = $root.find('[data-notif-list]');
    var $badge = $root.find('[data-notif-badge]');
    var RANK = { bad: 3, warn: 2, info: 1 };
    var GROUPS = [['bad', 'js.notif_group_bad'], ['warn', 'js.notif_group_warn'], ['info', 'js.notif_group_info']];
    var storeKey = 'pm.notif.seen.' + ($root.data('user') || '0');
    var items = [];
    var previous = null; // compteurs de l'actualisation précédente (toasts)

    function readSeen() { try { return JSON.parse(localStorage.getItem(storeKey) || '{}'); } catch (e) { return {}; } }
    function writeSeen(map) { try { localStorage.setItem(storeKey, JSON.stringify(map)); } catch (e) { /* stockage indisponible */ } }
    function isNew(it, seen) { return (seen[it.key] || 0) < it.count; }

    function navBadges(counts, levels) {
      $('[data-nav-badge]').each(function () {
        var keys = this.dataset.navBadge.split(' ');
        var total = keys.reduce(function (sum, key) { return sum + (counts[key] || 0); }, 0);
        var level = keys.reduce(function (best, key) { return counts[key] && RANK[levels[key]] > RANK[best] ? levels[key] : best; }, 'info');
        this.hidden = total === 0;
        this.textContent = total > 99 ? '99+' : String(total);
        this.className = 'nav__badge nav__badge--' + level;
        this.title = { bad: t('js.notif_level_bad'), warn: t('js.notif_level_warn'), info: t('js.notif_level_info') }[level];
      });
    }

    function render(json) {
      items = json.items || [];
      var seen = readSeen();
      var counts = {};
      var levels = {};
      items.forEach(function (it) { counts[it.key] = it.count; levels[it.key] = it.level; });
      navBadges(counts, levels);

      // Cloche : nombre de nouveautés ; sinon un point de la gravité la plus haute s'il reste des points ouverts.
      var fresh = items.filter(function (it) { return isNew(it, seen); });
      var top = items.reduce(function (best, it) { return RANK[it.level] > RANK[best] ? it.level : best; }, 'info');
      $badge.prop('hidden', !items.length)
        .text(fresh.length ? (fresh.length > 9 ? '9+' : fresh.length) : '')
        .attr('class', 'notif__badge notif__badge--' + top + (fresh.length ? '' : ' notif__badge--dot'));
      $root.toggleClass('has-items', items.length > 0);
      $root.find('[data-notif-scope]').text(' · ' + $root.data('scope'));

      if (!items.length) {
        $list.html('<p class="notif__empty"><i data-lucide="check-circle-2"></i>' + Core.escapeHtml(t('js.notif_none')) + '</p>');
      } else {
        $list.html(GROUPS.map(function (g) {
          var group = items.map(function (it, i) { return [it, i]; }).filter(function (p) { return p[0].level === g[0]; });
          if (!group.length) return '';
          return '<section class="notif__group notif__group--' + g[0] + '"><h3>' + Core.escapeHtml(t(g[1])) + '<span>' + group.length + '</span></h3><ul>'
            + group.map(function (p) {
              var it = p[0];
              return '<li><button type="button" class="notif__item notif__item--' + it.level + (isNew(it, seen) ? ' is-new' : '') + '" data-notif-item="' + p[1] + '">'
                + '<span class="notif__icon"><i data-lucide="' + Core.escapeHtml(it.icon) + '"></i></span>'
                + '<span class="notif__label">' + Core.escapeHtml(it.label) + (isNew(it, seen) ? '<em>' + Core.escapeHtml(t('js.notif_new')) + '</em>' : '') + '</span>'
                + '<i data-lucide="chevron-right" class="notif__chev"></i></button></li>';
            }).join('') + '</ul></section>';
        }).join(''));
      }
      icons();

      // Toast : point bloquant apparu ou en hausse depuis la dernière actualisation (pas au chargement de la page).
      if (previous) {
        var rising = items.filter(function (it) { return it.level === 'bad' && it.count > (previous[it.key] || 0); });
        // Une seule fenêtre SweetAlert à la fois : jamais de toast par-dessus une saisie ou une confirmation en cours.
        if (rising.length && Swal.isVisible()) return;
        if (rising.length) {
          toast.fire({
            icon: 'warning',
            title: rising[0].label + (rising.length > 1 ? ' (+' + (rising.length - 1) + ')' : ''),
            text: t('js.notif_toast_hint'),
            timer: 7000,
            didOpen: function (el) {
              el.style.cursor = 'pointer';
              el.addEventListener('click', function () { Swal.close(); openPanel(); });
            }
          });
        }
      }
      previous = counts;
    }

    function load() { return $.getJSON($root.data('url')).then(render); }
    function markSeen() {
      var map = {};
      items.forEach(function (it) { map[it.key] = it.count; });
      writeSeen(map);
      render({ items: items });
    }
    function openPanel() {
      $panel.prop('hidden', false);
      $root.find('[data-notif-toggle]').attr('aria-expanded', 'true');
    }

    setTimeout(load, 400);
    setInterval(function () { if (!document.hidden) load(); }, 60000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) load(); });

    $root.on('click', '[data-notif-toggle]', function (e) {
      e.stopPropagation();
      var open = $panel.prop('hidden');
      $panel.prop('hidden', !open);
      $(this).attr('aria-expanded', open ? 'true' : 'false');
      if (open) load();
      // Fermeture du panneau : ce qui a été vu n'est plus « nouveau ».
      else markSeen();
    });
    $root.on('click', '[data-notif-seen]', function (e) { e.stopPropagation(); markSeen(); });
    $root.on('click', '[data-notif-item]', function () {
      var it = items[Number(this.dataset.notifItem)];
      var seen = readSeen();
      seen[it.key] = it.count;
      writeSeen(seen);
      $panel.prop('hidden', true);
      render({ items: items });
      if (it.drill) openDetail(it.drill, $root.find('[data-notif-toggle]')[0]);
      else if (it.report) openReport(it.report, $root.find('[data-notif-toggle]')[0]);
      else if (it.link) window.location.href = it.link;
    });
    $(document).on('click', function (e) {
      if (!$panel.prop('hidden') && !$(e.target).closest('[data-notifications]').length) {
        $panel.prop('hidden', true);
        markSeen();
      }
    });
    $(document).on('keydown', function (e) {
      if (e.key === 'Escape' && !$panel.prop('hidden')) { $panel.prop('hidden', true); markSeen(); }
    });
  });

  /**
   * Demande de transfert d'engin : recherche instantanée (code, nom, catégorie, site, sans accents), fiche de l'engin
   * choisi (site actuel, statut), site de destination qui exclut le site actuel et rappel du trajet « origine → destination ».
   */
  $('[data-fleet-equipment]').each(function () {
    var $box = $(this);
    var list = readJson('fleet-equipment') || [];
    var $value = $box.find('[data-fe-value]');
    var $search = $box.find('[data-fe-search]');
    var $input = $search.find('input');
    var $results = $box.find('[data-fe-results]');
    var $selected = $box.find('[data-fe-selected]');
    var $dest = $('[data-fe-destination]');
    var $route = $('[data-fe-route]');
    var norm = function (s) { return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); };
    list.forEach(function (it) { it.hay = norm([it.code, it.name, it.category, it.site].join(' ')); });
    var byId = {};
    list.forEach(function (it) { byId[it.id] = it; });
    var shown = [];
    var active = -1;

    function badge(it) { return '<span class="badge badge--' + Core.escapeHtml(it.status) + '">' + Core.escapeHtml(it.status_label) + '</span>'; }
    function syncDestination() {
      var it = byId[$value.val()];
      $dest.find('option').each(function () { this.disabled = !!it && this.value !== '' && Number(this.value) === it.site_id; });
      if (it && Number($dest.val()) === it.site_id) $dest.val('');
      var to = $dest.find('option:selected');
      if (it && $dest.val()) {
        $route.find('[data-fe-from]').text(it.site);
        $route.find('[data-fe-to]').text(clean(to.text()));
        $route.prop('hidden', false);
      } else {
        $route.prop('hidden', true);
      }
    }
    function select(it) {
      $value.val(it.id);
      $box.find('[data-fe-card]').html('<strong>' + Core.escapeHtml(it.code) + '</strong> · ' + Core.escapeHtml(it.name)
        + '<div class="muted small">' + Core.escapeHtml(t('js.fleet.current_site', { site: it.site })) + ' · ' + badge(it) + '</div>');
      $selected.prop('hidden', false);
      $search.prop('hidden', true);
      $results.empty();
      syncDestination();
      $dest.trigger('focus');
    }
    function render() {
      var q = norm($input.val().trim());
      if (!q) { $results.empty(); shown = []; return; }
      var words = q.split(/\s+/);
      shown = list.filter(function (it) { return words.every(function (w) { return it.hay.indexOf(w) !== -1; }); }).slice(0, 25);
      active = shown.length ? 0 : -1;
      $results.html(shown.length ? shown.map(function (it, i) {
        return '<li><button type="button" data-fe-pick="' + i + '"' + (i === active ? ' class="is-active"' : '') + '><span><strong>' + Core.escapeHtml(it.code) + '</strong> · ' + Core.escapeHtml(it.name)
          + '<span class="muted small fleet-eq__meta">' + Core.escapeHtml([it.category, it.site].filter(Boolean).join(' · ')) + '</span></span>' + badge(it) + '</button></li>';
      }).join('') : '<li class="fleet-eq__none">' + Core.escapeHtml(t('js.fleet.no_match')) + '</li>');
    }

    $input.on('input', render).on('keydown', function (e) {
      if (!shown.length) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        active = (active + (e.key === 'ArrowDown' ? 1 : shown.length - 1)) % shown.length;
        $results.find('button').removeClass('is-active').eq(active).addClass('is-active')[0].scrollIntoView({ block: 'nearest' });
      } else if (e.key === 'Enter') {
        e.preventDefault();
        select(shown[Math.max(0, active)]);
      }
    });
    $results.on('click', '[data-fe-pick]', function () { select(shown[Number(this.getAttribute('data-fe-pick'))]); });
    $box.on('click', '[data-fe-clear]', function () {
      $value.val('');
      $selected.prop('hidden', true);
      $search.prop('hidden', false);
      $input.val('').trigger('focus');
      $results.empty();
      syncDestination();
    });
    $dest.on('change', syncDestination);
    syncDestination();
  });

  // Fiche exécutive de l'engin : données chargées à la demande, puis PDF (pdfmake) ou classeur Excel multi-feuilles.
  $(document).on('click', '[data-eq-report]', function () {
    var button = this;
    var kind = button.getAttribute('data-eq-report');
    button.disabled = true;
    exportBusy(kind);
    declareExport($('.eq-hero h1').text().trim() || document.title, kind).then(function () { return $.getJSON(button.getAttribute('data-url')); })
      .then(function (payload) {
        if (kind === 'excel') {
          return loadExcelJs().then(function (ExcelJS) { return Exporter.exportEquipmentReportExcel(ExcelJS, payload); });
        }
        return Promise.resolve(loadLogo()).then(function (logo) {
          return loadPdfMake().then(function (pdfMake) { Exporter.exportEquipmentReportPdf(pdfMake, payload, logo, locale); });
        });
      })
      .then(null, function () { alertError(); })
      .always(function () { button.disabled = false; });
  });

  // Fiche (article…) décrite dans la page : PDF présenté en aperçu (téléchargement ou impression ensuite), ou classeur Excel.
  $(document).on('click', '[data-sheet-export]', function () {
    var button = this;
    var kind = button.getAttribute('data-sheet-export');
    var payload = readJson(button.getAttribute('data-sheet-source'));
    if (!payload.code) return alertError();
    button.disabled = true;
    exportBusy(kind);
    declareExport(payload.title + ' ' + payload.code, kind)
      .then(function () {
        if (kind === 'excel') return loadExcelJs().then(function (ExcelJS) { return Exporter.exportSheetExcel(ExcelJS, payload); });
        return Promise.resolve(loadLogo()).then(function (logo) {
          return loadPdfMake().then(function (pdfMake) { return Exporter.exportSheetPdf(pdfMake, payload, logo, locale); });
        });
      })
      .then(null, function () { alertError(); })
      .always(function () { button.disabled = false; });
  });

  // Inventaire : l'écart (compté − théorique) s'affiche pendant la saisie ; le serveur refait le calcul à l'enregistrement.
  $(document).on('input', '[data-inv-count]', function () {
    var cell = $(this).closest('tr').find('[data-inv-gap]').get(0);
    if (!cell) return;
    var gap = this.value === '' ? null : Math.round((Number(this.value) - Number(this.getAttribute('data-inv-count'))) * 100) / 100;
    cell.className = 'num nowrap' + (gap ? ' tr-late' : (gap === 0 ? ' tr-ok' : ''));
    cell.textContent = gap === null || isNaN(gap) ? '—' : (gap === 0 ? '0' : (gap > 0 ? '+' : '−') + Core.formatNumber(Math.abs(gap), locale, Math.abs(gap) % 1 ? 2 : 0));
  });

  // Bon de travail PDF
  $(document).on('click', '[data-wo-pdf]', function () {
    var payload = readJson('wo-data');
    loadPdfMake().then(function (pdfMake) {
      Exporter.downloadPdf(pdfMake, Exporter.workOrderDocDefinition(payload.wo, payload.parts, t, locale, payload.technicians),
        Core.exportFileName(payload.wo.reference, 'pdf'));
    }).catch(function () { alertError(); });
  });

  // Document métier en PDF (ordre de transfert et sa check-list) : contenu de la page, mise en page PMDoc.
  $(document).on('click', '[data-doc-pdf]', function () {
    var payload = readJson('doc-data');
    if (!window.PMDoc || !payload.reference) return alertError();
    loadPdfMake().then(function (pdfMake) {
      Exporter.downloadPdf(pdfMake, window.PMDoc.definition(payload), Core.exportFileName(payload.reference, 'pdf'));
    }).catch(function () { alertError(); });
  });

  // Fiche d'un état de besoins : aperçu PDF en fenêtre (téléchargement ou impression ensuite).
  $(document).on('click', '[data-edb-preview]', function () {
    var payload = readJson('edb-data');
    if (!payload.reference) return alertError();
    var title = payload.reference + ' — ' + payload.subject;
    exportBusy('pdf');
    loadPdfMake().then(function (pdfMake) {
      return previewPdf(Exporter.pdfBlob(pdfMake, Exporter.edbDocDefinition(payload, exportMeta())), Core.exportFileName(payload.reference, 'pdf'), title);
    }).catch(function () { alertError(); });
  });

  // Aperçu du bon de travail : même fenêtre d'aperçu que les autres PDF.
  $(document).on('click', '[data-wo-preview]', function () {
    var payload = readJson('wo-data');
    loadPdfMake().then(function (pdfMake) {
      return previewPdf(Exporter.pdfBlob(pdfMake, Exporter.workOrderDocDefinition(payload.wo, payload.parts, t, locale, payload.technicians)),
        Core.exportFileName(payload.wo.reference, 'pdf'), t('js.wo_preview.title', { reference: payload.wo.reference }));
    }).catch(function () { alertError(); });
  });
  // ---------------------------------------------------------------- Sélecteur d'engin
  $('[data-equipment-picker]').each(function () {
    var $picker = $(this);
    var $value = $picker.find('[data-picker-value]');
    var $search = $picker.find('[data-picker-search]');
    var $selected = $picker.find('[data-picker-selected]');
    var $results = $picker.find('[data-picker-results]');
    var $input = $search.find('input[type=search]');
    var timer = null;
    var request = null;

    function select(item) {
      $value.val(item.id);
      $picker.find('[data-picker-label]').html('<strong>' + Core.escapeHtml(item.code) + '</strong> · ' + Core.escapeHtml(item.name));
      $selected.prop('hidden', false);
      $search.prop('hidden', true);
      $results.empty();
      if ($picker.data('with-assignees')) loadAssignees(item.id);
      $picker.trigger('pm:equipment-selected', [item]);
    }

    function loadAssignees(equipmentId) {
      var $select = $('[data-assignee-select]');
      if (!$select.length) return;
      $.getJSON($picker.data('assignees-url'), { equipment_id: equipmentId }).then(function (json) {
        var current = $select.val();
        $select.find('option:not(:first)').remove();
        json.results.forEach(function (u) {
          $select.append($('<option>').val(u.id).text(u.name));
        });
        $select.val(current);
      });
    }

    $picker.on('click', '[data-picker-clear]', function () {
      $value.val('');
      $selected.prop('hidden', true);
      $search.prop('hidden', false);
      $input.val('').trigger('focus');
    });

    $input.on('input', function () {
      clearTimeout(timer);
      var q = $input.val().trim();
      if (q.length < 1) { $results.empty(); return; }
      timer = setTimeout(function () {
        // On garde la requête jqXHR elle-même (abort), pas la promesse renvoyée par .then() qui n'en a pas :
        // sinon la deuxième frappe levait une erreur et la recherche restait figée.
        if (request) request.abort();
        request = $.getJSON($picker.data('search-url'), { q: q });
        request.done(function (json) {
          $results.empty();
          if (!json.results.length) {
            $results.append($('<li>').append($('<button type="button" disabled>').text(t('js.no_result'))));
            return;
          }
          json.results.forEach(function (item) {
            var $btn = $('<button type="button">')
              .append($('<span>').append($('<strong>').text(item.code)).append(document.createTextNode(' · ' + item.name + ' — ' + item.site)))
              .append(Core.badge('status', item.status, t))
              .on('click', function () { select(item); });
            $results.append($('<li>').append($btn));
          });
        });
      }, 250);
    });
  });

  // ---------------------------------------------------------------- Notifications discrètes
  var toast = Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 2600, timerProgressBar: true });

  // ---------------------------------------------------------------- Référentiel marque → modèle
  function filterModels($brand, $model) {
    var brandId = $brand.val();
    $model.find('option[data-brand]').each(function () {
      var match = !brandId || this.dataset.brand === brandId;
      this.hidden = !match;
      this.disabled = !match;
    });
    var selected = $model.find('option:selected')[0];
    if (selected && selected.disabled) $model.val('');
  }
  $('[data-model-select]').each(function () {
    var $model = $(this);
    var $form = $model.closest('form');
    var $brand = $form.find('[data-brand-select]');
    var $category = $($model.data('category-target'));
    filterModels($brand, $model);
    $brand.on('change', function () { filterModels($brand, $model); });
    $model.on('change', function () {
      var opt = this.options[this.selectedIndex];
      if (!opt || !opt.dataset.brand) return;
      if ($brand.val() !== opt.dataset.brand) { $brand.val(opt.dataset.brand); filterModels($brand, $model); }
      if (opt.dataset.category && !$category.val()) {
        $category.val(opt.dataset.category);
        $category.addClass('is-flash');
        setTimeout(function () { $category.removeClass('is-flash'); }, 900);
      }
    });
  });

  // Ajout rapide d'un modèle sans quitter le formulaire
  $(document).on('click', '[data-quick-model]', function () { quickModel($(this), {}); });

  /** Nouveau modèle : saisie, confirmation avec résumé, puis création ; « Modifier » rouvre la saisie. */
  function quickModel($btn, values) {
    var $form = $btn.closest('form');
    var $brand = $form.find('[data-brand-select]');
    var $model = $form.find('[data-model-select]');
    var $category = $($model.data('category-target'));
    if (!$brand.val()) {
      toast.fire({ icon: 'info', title: t('js.choose_brand_first') });
      $brand.trigger('focus');
      return;
    }
    var categories = $category.find('option').map(function () {
      return '<option value="' + Core.escapeHtml(this.value) + '">' + Core.escapeHtml(this.textContent) + '</option>';
    }).get().join('');
    var brandName = $brand.find('option:selected').text();
    Swal.fire({
      title: t('js.new_model_for', { brand: brandName }),
      html: '<div class="grid" style="text-align:left">'
        + '<div class="field"><label for="qm-name">' + Core.escapeHtml(t('js.model_name')) + '</label><input id="qm-name" class="input" maxlength="80" required></div>'
        + '<div class="field"><label for="qm-cat">' + Core.escapeHtml(t('js.category')) + '</label><select id="qm-cat" class="input">' + categories + '</select></div>'
        + '</div>',
      showCancelButton: true,
      confirmButtonText: t('js.save'),
      cancelButtonText: t('js.cancel'),
      confirmButtonColor: '#1F4E79',
      reverseButtons: true,
      focusConfirm: false,
      didOpen: function (popup) {
        popup.querySelector('#qm-cat').value = values.category !== undefined ? values.category : ($category.val() || '');
        popup.querySelector('#qm-name').value = values.name || '';
        popup.querySelector('#qm-name').focus();
        if (values.error) Swal.showValidationMessage(values.error);
      },
      preConfirm: function () {
        var name = document.getElementById('qm-name').value.trim();
        if (!name) { Swal.showValidationMessage(t('js.model_name')); return false; }
        var cat = document.getElementById('qm-cat');
        return { name: name, category: cat.value, categoryLabel: cat.value ? cat.options[cat.selectedIndex].textContent : '' };
      }
    }).then(function (res) {
      if (!res.isConfirmed || !res.value) return;
      var v = res.value;
      var rows = [[t('js.brand'), brandName], [t('js.model_name'), v.name]];
      if (v.categoryLabel) rows.push([t('js.category'), v.categoryLabel]);
      confirmSubmit($form[0], { title: t('js.new_model_for', { brand: brandName }), rows: rows, kind: 'create' }).then(function (ok) {
        if (!ok) { quickModel($btn, v); return; }
        $.post($btn.data('url'), { brand_id: $brand.val(), name: v.name, category_id: v.category }).then(function (json) {
          var m = json.model;
          $('<option>').val(m.id).text(m.name).attr({ 'data-brand': m.brand_id, 'data-category': m.category_id || '' }).appendTo($model);
          $model.val(String(m.id)).trigger('change');
          toast.fire({ icon: 'success', title: t('js.model_added', { name: m.name }) });
        }, function (xhr) {
          var json = xhr && xhr.responseJSON;
          quickModel($btn, $.extend({}, v, { error: json && json.errors ? Object.values(json.errors).join(' ') : ((json && json.error) || t('js.error_generic')) }));
        });
      });
    });
  }

  // ---------------------------------------------------------------- Fenêtre site : filtre du parc en direct
  $('[data-fleet]').each(function () {
    var $root = $(this);
    var status = '';
    var query = '';
    function apply() {
      var shown = 0;
      $root.find('[data-fleet-group]').each(function () {
        var n = 0;
        $(this).find('[data-fleet-item]').each(function () {
          var ok = (!status || this.dataset.status === status) && (!query || this.dataset.search.indexOf(query) !== -1);
          this.hidden = !ok;
          if (ok) n++;
        });
        this.hidden = n === 0;
        $(this).find('[data-fleet-group-count]').text(n);
        shown += n;
      });
      $root.find('[data-fleet-empty]').prop('hidden', shown !== 0);
    }
    $root.on('click', '[data-fleet-status]', function () {
      status = this.dataset.fleetStatus;
      $root.find('[data-fleet-status]').attr('aria-pressed', 'false');
      $(this).attr('aria-pressed', 'true');
      apply();
    });
    $root.on('input', '[data-fleet-search]', function () {
      query = this.value.trim().toLowerCase();
      apply();
    });
  });

  // ---------------------------------------------------------------- Recherche instantanée dans un tableau simple
  $(document).on('input', '[data-table-search]', function () {
    var q = this.value.trim().toLowerCase();
    $(this.dataset.tableSearch).find('tbody tr').each(function () {
      this.hidden = q !== '' && this.textContent.toLowerCase().indexOf(q) === -1;
    });
  });
  // Clic sur une marque : filtre les modèles de cette marque (second clic : tout afficher)
  // Filtre par marque du référentiel (compatible avec la pagination DataTables du tableau des modèles).
  var modelBrand = null;
  $.fn.dataTable.ext.search.push(function (settings, data, index) {
    if (modelBrand === null || settings.nTable.id !== 'models-table') return true;
    var row = settings.aoData[index];
    return !row || !row.nTr || row.nTr.dataset.brand === modelBrand;
  });

  $(document).on('click', '[data-filter-brand]', function () {
    var id = this.dataset.filterBrand;
    var active = $(this).attr('aria-pressed') === 'true';
    $('[data-filter-brand]').attr('aria-pressed', 'false');
    if (!active) $(this).attr('aria-pressed', 'true');
    var $models = $('#models-table');
    if ($models.length && $.fn.dataTable.isDataTable($models[0])) {
      modelBrand = active ? null : id;
      $models.DataTable().draw();
    } else {
      $models.find('tbody tr').each(function () { this.hidden = !active && this.dataset.brand !== id; });
    }
  });

  // ---------------------------------------------------------------- Listes dépendantes du site (équipe, chef d'équipe…)
  function filterBySite($form) {
    var siteId = $form.find('[data-site-select]').val();
    $form.find('select[data-site-filtered]').each(function () {
      var $select = $(this);
      $select.find('option[data-site]').each(function () {
        var ok = !siteId || this.dataset.site === siteId;
        this.hidden = !ok;
        this.disabled = !ok;
      });
      var selected = $select.find('option:selected')[0];
      if (selected && selected.disabled) $select.val('');
    });
  }
  $('[data-site-select]').each(function () {
    var $form = $(this).closest('form');
    filterBySite($form);
    $(this).on('change', function () { filterBySite($form); });
  });

  // ---------------------------------------------------------------- Compatibilité pièce ↔ modèles
  $('[data-compat]').each(function () {
    var $root = $(this);
    var $form = $root.closest('form');
    function sync() {
      $root.find('[data-compat-brand]').each(function () {
        var $boxes = $(this).find('[data-compat-item] input');
        var checked = $boxes.filter(':checked').length;
        var all = $(this).find('[data-compat-all]')[0];
        all.checked = checked > 0 && checked === $boxes.length;
        all.indeterminate = checked > 0 && checked < $boxes.length;
        $(this).toggleClass('has-selection', checked > 0);
      });
      $form.find('[data-compat-count]').text($root.find('[data-compat-item] input:checked').length);
    }
    $root.on('change', '[data-compat-item] input', sync);
    $root.on('change', '[data-compat-all]', function () {
      $(this).closest('[data-compat-brand]').find('[data-compat-item]:not([hidden]) input').prop('checked', this.checked);
      sync();
    });
    $root.on('input', '[data-compat-search]', function () {
      var q = this.value.trim().toLowerCase();
      $root.find('[data-compat-brand]').each(function () {
        var n = 0;
        $(this).find('[data-compat-item]').each(function () {
          var ok = !q || this.dataset.search.indexOf(q) !== -1;
          this.hidden = !ok;
          if (ok) n++;
        });
        this.hidden = n === 0;
      });
    });
    sync();
  });

  // ---------------------------------------------------------------- Indicateurs cliquables → filtre du tableau
  $(document).on('click', '[data-set-filter]', function () {
    // Le chiffre ouvre son détail en fenêtre : la liste de la page, avec ses filtres en cours et celui du chiffre.
    var table = document.querySelector('.card table[data-table]');
    var name = table && table.getAttribute('data-table');
    if (name && definitions[name]) {
      if (emptyTile(this)) return;
      var params = $.extend({}, filtersFor(name));
      params[this.dataset.setFilter] = this.dataset.value;
      openDetail({ table: name, source: table.getAttribute('data-source'), title: $.trim($(this).find('.kpi__label, span').first().text()), params: params,
        page: window.location.pathname + '?' + $.param(params), row: table.getAttribute('data-row-link') || null, chips: [] }, this);
      return;
    }
    $('form.filters [name="' + this.dataset.setFilter + '"]').val(this.dataset.value).trigger('change');
  });

  // ---------------------------------------------------------------- État des stocks : bande de chiffres tenue à jour sans rechargement
  $('[data-stock-summary]').each(function () {
    var box = this;
    var $form = $('form[data-filters-for="stock_statement"]');
    var pending = null;
    function pressed() {
      var level = $form.find('[name="level"]').val();
      box.querySelectorAll('[data-set-filter]').forEach(function (el) { el.setAttribute('aria-pressed', el.dataset.value === level ? 'true' : 'false'); });
    }
    function query() {
      var out = {};
      $form.find('[data-filter]').each(function () { if (this.value !== '') out[this.name] = this.value; });
      return out;
    }
    function refresh() {
      var params = query();
      if (window.history && history.replaceState) history.replaceState(null, '', window.location.pathname + ($.param(params) ? '?' + $.param(params) : ''));
      if (pending) pending.abort();
      box.classList.add('is-loading');
      pending = $.getJSON(box.getAttribute('data-stock-summary'), { period: params.period, site_id: params.site_id }).done(function (res) {
        (res.tiles || []).forEach(function (tile) {
          var el = box.querySelector('[data-stock-tile="' + tile.key + '"]');
          if (!el) return;
          el.className = 'edb-stat' + (tile.tone ? ' edb-stat--' + tile.tone : '');
          el.disabled = tile.tone === 'off';
          el.querySelector('strong').textContent = tile.value;
          var hint = el.querySelector('em');
          hint.textContent = tile.hint;
          hint.hidden = !tile.hint;
        });
        $('[data-stock-closed]').prop('hidden', !res.closed);
        var transit = document.getElementById('stk-transit');
        if (transit && res.transit) transit.textContent = JSON.stringify(res.transit);
        // Le titre des exports suit la période affichée.
        $('[data-export-table="stock_statement"]').each(function () {
          this.dataset.exportTitle = this.dataset.exportTitle.replace(/\d{4}-\d{2}$/, res.period);
        });
      }).always(function () { box.classList.remove('is-loading'); });
    }
    $form.on('change', '[data-filter]', function () {
      pressed();
      if (this.name === 'level') { var p = query(); if (window.history && history.replaceState) history.replaceState(null, '', window.location.pathname + ($.param(p) ? '?' + $.param(p) : '')); return; }
      if (this.name === 'period' && !this.value) return;
      refresh();
    });
    $form.on('click', '[data-filters-reset]', function () { setTimeout(function () { pressed(); refresh(); }, 0); });
  });

  // ---------------------------------------------------------------- Journal des mouvements : chiffres recalculés quand les filtres changent
  $('[data-journal-summary], [data-live-summary]').each(function () {
    var box = this;
    var $form = $('form[data-filters-for="' + (box.getAttribute('data-summary-for') || 'stock_journal') + '"]');
    var pending = null;
    function refresh() {
      var params = {};
      $form.find('[data-filter]').each(function () { if (this.value !== '') params[this.name] = this.value; });
      if (window.history && history.replaceState) history.replaceState(null, '', window.location.pathname + ($.param(params) ? '?' + $.param(params) : ''));
      box.querySelectorAll('[data-set-filter]').forEach(function (el) { el.setAttribute('aria-pressed', el.dataset.value !== '' && el.dataset.value === (params[el.dataset.setFilter] || '') ? 'true' : 'false'); });
      if (pending) pending.abort();
      box.classList.add('is-loading');
      pending = $.getJSON(box.getAttribute('data-journal-summary') || box.getAttribute('data-live-summary'), params).done(function (res) {
        (res.tiles || []).forEach(function (tile) {
          var el = box.querySelector('[data-journal-tile="' + tile.key + '"], [data-tile="' + tile.key + '"]');
          if (!el) return;
          el.className = 'edb-stat' + (tile.tone ? ' edb-stat--' + tile.tone : '');
          el.disabled = tile.tone === 'off';
          el.querySelector('strong').textContent = tile.value;
          var hint = el.querySelector('em');
          hint.textContent = tile.hint;
          hint.hidden = !tile.hint;
        });
      }).always(function () { box.classList.remove('is-loading'); });
    }
    $form.on('change', '[data-filter]', refresh);
    $form.on('click', '[data-filters-reset]', function () { setTimeout(refresh, 0); });
  });

  // ---------------------------------------------------------------- Impression et envoi automatique des sélecteurs
  $(document).on('click', '[data-print]', function () {
    // Les blocs repliés (preuves, circuit d'approbation) s'impriment dépliés.
    $('details.fold').attr('open', true);
    window.print();
  });

  // Recharge la page avec les filtres du formulaire (synthèses calculées côté serveur, ex. rapports EDB).
  $(document).on('click', '[data-apply-filters]', function (e) {
    e.preventDefault();
    var form = $(this).closest('form')[0];
    var params = new URLSearchParams();
    new FormData(form).forEach(function (value, key) { if (value !== '') params.set(key, value); });
    window.location.href = this.href.split('?')[0] + '?' + params.toString();
  });
  $(document).on('change', 'select[data-autosubmit]', function () { this.form.submit(); });

  // ---------------------------------------------------------------- Zones de texte extensibles (Ctrl+Entrée pour envoyer)
  $(document).on('input', 'textarea[data-autogrow]', function () {
    this.style.height = 'auto';
    this.style.height = Math.min(this.scrollHeight + 2, 320) + 'px';
  });
  $(document).on('keydown', 'textarea[data-autogrow]', function (e) {
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && this.value.trim()) {
      e.preventDefault();
      $(this).closest('form').trigger('submit');
    }
  });

  // ---------------------------------------------------------------- Menus « … »
  $(document).on('click', '[data-menu-toggle]', function (e) {
    e.stopPropagation();
    var $list = $(this).siblings('.menu__list');
    var open = $list.prop('hidden');
    $('.menu__list').prop('hidden', true);
    $('[data-menu-toggle]').attr('aria-expanded', 'false');
    $list.prop('hidden', !open);
    $(this).attr('aria-expanded', open ? 'true' : 'false');
  });
  $(document).on('click', function () { $('.menu__list').prop('hidden', true); $('[data-menu-toggle]').attr('aria-expanded', 'false'); });
  $(document).on('keydown', function (e) { if (e.key === 'Escape') $('.menu__list').prop('hidden', true); });

  // ---------------------------------------------------------------- Curseurs : valeur affichée, champ envoyé seulement si touché
  $(document).on('input', '[data-range]', function () {
    if (this.dataset.name && !this.name) this.name = this.dataset.name;
    $('[data-range-output="#' + this.id + '"]').text(this.value + ' %');
  });

  // ---------------------------------------------------------------- Contrat : champs visibles hors « propriété »
  $(document).on('change', '[data-toggle-contract]', function () {
    $(this).closest('form').find('[data-contract-fields]').prop('hidden', this.value === 'owned');
  });

  // ---------------------------------------------------------------- Visionneuse photo
  $(document).on('click', '[data-lightbox]', function () {
    Swal.fire({
      imageUrl: this.dataset.lightbox,
      imageAlt: this.dataset.caption || '',
      text: this.dataset.caption || '',
      showConfirmButton: false,
      showCloseButton: true,
      width: 'min(1100px, 96vw)',
      padding: '0.75rem',
      customClass: { popup: 'lightbox' }
    });
  });

  // ---------------------------------------------------------------- Photos : compression dans le navigateur puis envoi
  function compressImage(file, maxSide, quality) {
    return new Promise(function (resolve) {
      if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { resolve(file); return; }
      var img = new Image();
      var url = URL.createObjectURL(file);
      img.onload = function () {
        var scale = Math.min(1, maxSide / Math.max(img.width, img.height));
        if (scale === 1 && file.size < 1.5 * 1024 * 1024) { URL.revokeObjectURL(url); resolve(file); return; }
        var canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        canvas.toBlob(function (blob) {
          resolve(blob ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file);
        }, 'image/jpeg', quality);
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }
  function uploadPhotos(url, files, primary) {
    files = Array.prototype.filter.call(files, function (f) { return /^image\//.test(f.type); });
    if (!files.length) return;
    // Confirmation : photos qui vont être ajoutées (nom, poids).
    var rows = files.map(function (f, i) { return [t('js.photo_n', { n: i + 1 }), f.name + ' · ' + Core.formatNumber(f.size / 1048576, locale, 1) + ' Mo']; });
    confirmSubmit(document.createElement('form'), { title: t('js.photos_confirm', { n: files.length }), rows: rows, kind: 'create', confirmLabel: t('js.photos_send') }).then(function (ok) {
      if (ok) sendPhotos(url, files, primary);
    });
  }
  function sendPhotos(url, files, primary) {
    Swal.fire({ title: t('js.uploading', { n: files.length }), allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
    files.reduce(function (chain, file) {
      return chain.then(function () {
        return compressImage(file, 1600, 0.82).then(function (blob) {
          var data = new FormData();
          data.append('photo', blob, blob.name || file.name);
          data.append('_csrf', csrf);
          if (primary) data.append('primary', '1');
          return $.ajax({ url: url, method: 'POST', data: data, processData: false, contentType: false });
        });
      });
    }, Promise.resolve()).then(function () {
      window.location.reload();
    }).catch(function (xhr) { Swal.close(); ajaxError(xhr); });
  }
  $(document).on('change', '[data-photo-upload] input[type=file]', function () {
    var $source = $(this).closest('[data-photo-upload]');
    uploadPhotos($source.data('url'), this.files, !!$source.data('primary'));
    this.value = '';
  });
  $('[data-photo-drop]').each(function () {
    var $zone = $(this);
    var url = $('[data-photo-upload]').data('url');
    if (!url) return;
    $zone.on('dragover', function (e) { e.preventDefault(); $zone.addClass('is-dragover'); })
      .on('dragleave drop', function () { $zone.removeClass('is-dragover'); })
      .on('drop', function (e) { e.preventDefault(); uploadPhotos(url, e.originalEvent.dataTransfer.files); });
  });

  // Afficher / masquer un mot de passe
  $(document).on('click', '[data-toggle-password]', function () {
    var $btn = $(this);
    var input = document.getElementById($btn.data('toggle-password'));
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    $btn.attr({ 'aria-pressed': String(show), 'aria-label': $btn.data(show ? 'label-hide' : 'label-show') });
    $btn.html('<i data-lucide="' + (show ? 'eye-off' : 'eye') + '"></i>');
    icons();
    input.focus();
  });

  icons();
})(window.jQuery, window.PMCore, window.PMTables, window.PMExport);
