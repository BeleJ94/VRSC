/*
 * Définitions des colonnes des tableaux DataTables (server-side).
 * Chaque colonne : data (nom côté serveur, sert au tri), title, html(row) pour l'affichage,
 * text(row) pour les exports Excel/PDF. Module pur, testable sous Node.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory(require('./pm-core.js'));
  } else {
    root.PMTables = factory(root.PMCore);
  }
})(typeof self !== 'undefined' ? self : this, function (Core) {
  'use strict';

  var esc = Core.escapeHtml;

  function definitions(t, locale) {
    var date = function (v) { return Core.formatDate(v, locale, false); };
    var dateTime = function (v) { return Core.formatDate(v, locale, true); };
    var num = function (v, d) { return Core.formatNumber(v, locale, d); };
    var label = function (group) {
      return function (row, key) { return row[key] ? t(group + '.' + row[key]) : ''; };
    };

    var defs = {
      equipment: {
        order: [[0, 'asc']],
        columns: [
          { data: 'code', title: t('fields.code'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.code) + '</strong>'; } },
          { data: 'name', title: t('fields.name'), html: function (r) {
            var sub = [r.brand, r.model].filter(Boolean).join(' ');
            return '<span class="nowrap">' + esc(r.name) + (sub ? ' <span class="muted small">' + esc(sub) + '</span>' : '')
              + (Number(r.incomplete) ? ' <span class="tr-late small" title="' + esc(t('js.equipment.incomplete')) + '">●</span>' : '') + '</span>';
          }, text: function (r) { return r.name; } },
          { data: 'category', title: t('fields.category_id') },
          { data: 'site', title: t('fields.site_id'), html: function (r) {
            return '<span class="nowrap">' + esc(r.site) + (r.project_code ? ' <span class="muted small">' + esc(r.project_code) + '</span>' : '') + '</span>';
          }, text: function (r) { return [r.site, r.project_code].filter(Boolean).join(' – '); } },
          { data: 'status', title: t('fields.status'),
            html: function (r) { return Core.badge('status', r.status, t); },
            text: function (r) { return label('status')(r, 'status'); } },
          { data: 'hour_meter', title: t('fields.hour_meter'), className: 'dt-right',
            text: function (r) { return r.hour_meter === null ? '' : num(r.hour_meter, 0); } },
          { data: 'open_work_orders', title: t('js.open_wo'), orderable: false, className: 'dt-right' }
        ]
      },

      // Documents de bord : une ligne par engin × type de document (libellés traduits fournis par le serveur)
      documents: {
        order: [[5, 'asc']],
        columns: [
          { data: 'code', title: t('fields.equipment_id'), html: function (r) {
            var sub = [r.equipment_name, r.plate_number].filter(Boolean).join(' · ');
            return '<strong>' + esc(r.code) + '</strong>' + (sub ? '<br><span class="muted">' + esc(sub) + '</span>' : '');
          }, text: function (r) { return r.code + ' – ' + r.equipment_name; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'type', title: t('fields.document_type_id'), text: function (r) { return r.type_label; } },
          { data: 'issuer', title: t('fields.issuer'), html: function (r) {
            return esc(r.issuer || '') + (r.reference ? '<br><span class="muted mono">' + esc(r.reference) + '</span>' : '');
          }, text: function (r) { return [r.issuer, r.reference].filter(Boolean).join(' – '); } },
          { data: 'expires_at', title: t('fields.expires_at'), text: function (r) { return date(r.expires_at); } },
          { data: 'state', title: t('fields.status'), html: function (r) {
            var cls = { expired: 'breakdown', soon: 'waiting_part', valid: 'available', renewing: 'pending_release' }[r.state] || 'neutral';
            var who = r.state === 'renewing' && r.responsible ? r.responsible : (r.state === 'not_applicable' ? r.exemption_reason : '');
            return '<span class="badge badge--' + cls + '">' + esc(r.state_label) + '</span>' + (who ? '<br><span class="muted">' + esc(who) + '</span>' : '');
          }, text: function (r) { return r.state_label; } },
          { data: 'file_url', title: t('fields.document_file'), orderable: false, className: 'dt-right nowrap', html: function (r) {
            var out = '';
            if (r.file_url) {
              out += '<a class="icon-btn" href="' + esc(r.file_url) + '" target="_blank" rel="noopener" title="' + esc(t('js.open_file')) + '"><i data-lucide="paperclip"></i></a>';
            }
            if (r.renew_url) {
              out += ' <a class="btn btn--sm" href="' + esc(r.renew_url) + '"><i data-lucide="' + (r.id ? 'refresh-cw' : 'plus') + '"></i>'
                + esc(t(r.id ? 'js.renew' : 'js.add')) + '</a>';
            }
            return out;
          }, text: function (r) { return r.file_url ? '✓' : ''; } }
        ]
      },

      work_orders: {
        order: [[0, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), html: function (r) { return '<strong class="nowrap">' + esc(r.reference) + '</strong>'; } },
          { data: 'title', title: t('fields.title'), html: function (r) {
            return esc(r.title) + (Number(r.immobilizing) ? ' <span class="badge badge--breakdown">' + esc(t('js.immobilizing')) + '</span>' : '');
          }, text: function (r) { return r.title; } },
          { data: 'equipment', title: t('fields.equipment_id'), html: function (r) {
            return '<span class="nowrap">' + esc(r.equipment_code) + '</span><br><span class="muted">' + esc(r.equipment_name) + '</span>';
          }, text: function (r) { return r.equipment_code + ' – ' + r.equipment_name; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'type', title: t('fields.type'), text: function (r) { return label('wo_type')(r, 'type'); } },
          { data: 'priority', title: t('fields.priority'),
            html: function (r) { return Core.badge('priority', r.priority, t); },
            text: function (r) { return label('priority')(r, 'priority'); } },
          { data: 'status', title: t('fields.status'),
            html: function (r) { return Core.badge('wo_status', r.status, t); },
            text: function (r) { return label('wo_status')(r, 'status'); } },
          { data: 'assignee', title: t('fields.assigned_to'), text: function (r) { return r.assignee || ''; } },
          { data: 'reported_at', title: t('fields.reported_at'), text: function (r) { return date(r.reported_at); } },
          { data: 'due_date', title: t('fields.due_date'),
            html: function (r) { return '<span class="' + (Number(r.overdue) ? 'overdue' : '') + '">' + esc(date(r.due_date)) + '</span>'; },
            text: function (r) { return date(r.due_date); } }
        ]
      },

      preventive: {
        order: [[3, 'asc']],
        columns: [
          { data: 'title', title: t('fields.title'), html: function (r) {
            return esc(r.title) + (Number(r.is_active) ? '' : ' <span class="badge badge--neutral">' + esc(t('js.inactive')) + '</span>');
          }, text: function (r) { return r.title; } },
          { data: 'equipment', title: t('fields.equipment_id'), text: function (r) { return r.equipment_code + ' – ' + r.equipment_name; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'next_due_date', title: t('js.next_due'), html: function (r) {
            var overdue = r.next_due_date && r.next_due_date < new Date().toISOString().slice(0, 10);
            return '<span class="' + (overdue ? 'overdue' : '') + '">' + esc(date(r.next_due_date)) + '</span>';
          }, text: function (r) { return date(r.next_due_date); } },
          { data: 'next_due_hours', title: t('js.next_due_hours'), className: 'dt-right', text: function (r) {
            var parts = [];
            if (r.next_due_hours !== null) parts.push(num(r.next_due_hours, 0) + ' h (' + num(r.hour_meter, 0) + ')');
            if (r.next_due_km !== null) parts.push(num(r.next_due_km, 0) + ' km (' + num(r.odometer_km, 0) + ')');
            return parts.join(' / ');
          } },
          { data: 'interval', title: t('js.interval'), orderable: false, text: function (r) {
            var parts = [];
            if (r.interval_days) parts.push(t('js.every_days', { n: r.interval_days }));
            if (r.interval_hours) parts.push(t('js.every_hours', { n: r.interval_hours }));
            if (r.interval_km) parts.push(t('js.every_km', { n: r.interval_km }));
            return parts.join(' / ');
          } },
          { data: 'last_done_at', title: t('fields.last_done_at'), text: function (r) { return date(r.last_done_at); } },
          { data: 'open_work_order_id', title: t('js.open_wo'), orderable: false, html: function (r) {
            return r.open_work_order_id ? '<span class="badge badge--maintenance">' + esc(t('js.planned')) + '</span>' : '';
          }, text: function (r) { return r.open_work_order_id ? t('js.planned') : ''; } }
        ]
      },

      parts: {
        order: [[0, 'asc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; } },
          { data: 'name', title: t('fields.name'), html: function (r) {
            return esc(r.name) + (Number(r.is_wear_part) ? ' <span class="chip chip--warn">' + esc(t('js.wear')) + '</span>' : '')
              + (r.manufacturer ? '<br><span class="muted">' + esc(r.manufacturer) + '</span>' : '');
          }, text: function (r) { return r.name; } },
          { data: 'part_type', title: t('fields.part_type'), text: function (r) { return r.part_type ? t('part_type.' + r.part_type) : ''; } },
          { data: 'brands', title: t('js.compatible_brands'), orderable: false, text: function (r) { return r.brands || ''; } },
          { data: 'quantity', title: t('fields.quantity'), className: 'dt-right', html: function (r) {
            var low = Number(r.sites_below_min) > 0;
            return '<span class="' + (low ? 'overdue' : '') + '">' + esc(num(r.quantity)) + ' ' + esc(r.unit) + '</span>'
              + (low ? ' <span class="badge badge--waiting_part">' + esc(t('js.below_min')) + '</span>' : '');
          }, text: function (r) { return num(r.quantity) + ' ' + r.unit; } },
          { data: 'min_quantity', title: t('fields.min_quantity'), orderable: false, className: 'dt-right', text: function (r) { return num(r.min_quantity); } },
          { data: 'unit_cost', title: t('fields.unit_cost'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.unit_cost, locale); } }
        ]
      },

      sites: {
        order: [[1, 'asc']],
        columns: [
          { data: 'code', title: t('fields.code'), html: function (r) { return '<strong>' + esc(r.code) + '</strong>'; } },
          { data: 'name', title: t('fields.name') },
          { data: 'city', title: t('fields.city') },
          { data: 'equipment_count', title: t('js.equipment_count'), orderable: false, className: 'dt-right' },
          { data: 'is_active', title: t('fields.is_active'), text: function (r) { return Number(r.is_active) ? t('js.yes') : t('js.no'); } }
        ]
      },

      procurement: {
        order: [[7, 'asc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; } },
          { data: 'name', title: t('fields.name'), html: function (r) {
            return esc(r.name) + (r.manufacturer ? '<br><span class="muted">' + esc(r.manufacturer) + '</span>' : '');
          }, text: function (r) { return r.name; } },
          { data: 'part_type', title: t('fields.part_type'), text: function (r) { return r.part_type ? t('part_type.' + r.part_type) : ''; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'quantity', title: t('fields.quantity'), className: 'dt-right', html: function (r) {
            return esc(num(r.quantity)) + ' ' + esc(r.unit) + '<br><span class="muted">' + esc(t('js.min_short')) + ' ' + esc(num(r.min_quantity)) + '</span>';
          }, text: function (r) { return num(r.quantity) + ' ' + r.unit; } },
          { data: 'monthly', title: t('js.monthly_use'), className: 'dt-right', text: function (r) { return Number(r.monthly) ? num(r.monthly) + ' ' + r.unit : '—'; } },
          { data: 'coverage_days', title: t('js.coverage'), className: 'dt-right', text: function (r) {
            return r.coverage_days === null || r.coverage_days === undefined ? '—' : t('js.days', { n: r.coverage_days });
          } },
          { data: 'level', title: t('js.level'), html: function (r) {
            var cls = { out: 'breakdown', low: 'waiting_part', watch: 'maintenance', ok: 'available' }[r.level] || 'neutral';
            return '<span class="badge badge--' + cls + '">' + esc(t('level.' + r.level)) + '</span>';
          }, text: function (r) { return t('level.' + r.level); } },
          { data: 'suggested', title: t('js.to_order'), className: 'dt-right', html: function (r) {
            return Number(r.suggested) ? '<strong>' + esc(num(r.suggested)) + ' ' + esc(r.unit) + '</strong>' : '<span class="muted">—</span>';
          }, text: function (r) { return Number(r.suggested) ? num(r.suggested) + ' ' + r.unit : ''; } },
          { data: 'order_value', title: t('js.order_value'), className: 'dt-right', text: function (r) { return Number(r.order_value) ? Core.formatMoney(r.order_value, locale) : ''; } }
        ]
      },

      personnel: {
        order: [[0, 'asc']],
        columns: [
          { data: 'name', title: t('fields.name'), html: function (r) {
            return '<strong>' + esc(r.last_name) + '</strong> ' + esc(r.first_name)
              + (Number(r.is_active) ? '' : ' <span class="badge badge--neutral">' + esc(t('js.inactive')) + '</span>');
          }, text: function (r) { return r.last_name + ' ' + r.first_name; } },
          { data: 'employee_no', title: t('fields.employee_no'), text: function (r) { return r.employee_no || ''; } },
          { data: 'job', title: t('fields.job'), text: function (r) { return r.job ? t('job.' + r.job) : ''; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'team', title: t('fields.team_id'), html: function (r) {
            return r.team ? esc(r.team) + ' <span class="muted">· ' + esc(t('shift.' + r.shift)) + '</span>' : '<span class="muted">—</span>';
          }, text: function (r) { return r.team ? r.team + ' (' + t('shift.' + r.shift) + ')' : ''; } },
          { data: 'phone', title: t('fields.phone'), orderable: false, html: function (r) {
            return r.phone ? '<a href="tel:' + esc(String(r.phone).replace(/[^\d+]/g, '')) + '" class="nowrap">' + esc(r.phone) + '</a>' : '';
          }, text: function (r) { return r.phone || ''; } },
          { data: 'equipment', title: t('js.assigned_equipment'), orderable: false, text: function (r) { return r.equipment || ''; } }
        ]
      },

      users: {
        order: [[0, 'asc']],
        columns: [
          { data: 'name', title: t('fields.name') },
          { data: 'email', title: t('fields.email') },
          { data: 'role', title: t('fields.role'), text: function (r) { return t('role.' + r.role); } },
          { data: 'sites', title: t('fields.site_ids'), orderable: false, text: function (r) { return Number(r.all_sites) || r.role === 'admin' ? t('js.all_sites') : (r.sites || ''); } },
          { data: 'is_active', title: t('fields.is_active'), text: function (r) { return Number(r.is_active) ? t('js.yes') : t('js.no'); } },
          { data: 'last_login_at', title: t('js.last_login'), text: function (r) { return dateTime(r.last_login_at); } }
        ]
      },

      // Répertoire général des index (administrateur) : un clic sur la ligne ouvre la modification
      readings: {
        order: [[1, 'desc']],
        columns: [
          // Sélection pour la suppression en lot (gérée par readings.js), absente des exports
          { data: 'id', title: '<input type="checkbox" data-select-page aria-label="' + esc(t('js.readings.select_page')) + '">',
            orderable: false, export: false, className: 'select-cell', html: function (r) {
              return '<input type="checkbox" data-select-row value="' + esc(r.id) + '" aria-label="' + esc(t('js.readings.select_row', { code: r.code })) + '">';
            }, text: function () { return ''; } },
          { data: 'recorded_at', title: t('js.date'), className: 'nowrap', text: function (r) { return dateTime(r.recorded_at); } },
          { data: 'code', title: t('fields.equipment_id'), html: function (r) {
            return '<strong>' + esc(r.code) + '</strong><br><span class="muted">' + esc(r.equipment_name) + '</span>';
          }, text: function (r) { return r.code + ' – ' + r.equipment_name; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'hour_meter', title: t('fields.hour_meter'), className: 'dt-right',
            text: function (r) { return r.hour_meter === null ? '' : num(r.hour_meter, 0); } },
          { data: 'odometer_km', title: t('fields.odometer_km'), className: 'dt-right',
            text: function (r) { return r.odometer_km === null ? '' : num(r.odometer_km, 0); } },
          { data: 'fuel_level', title: t('fields.fuel_level'), className: 'dt-right', text: function (r) {
            if (r.fuel_level === null) return '';
            return r.fuel_liters !== null ? num(r.fuel_liters, 1) + ' L (' + r.fuel_level + ' %)' : r.fuel_level + ' %';
          } },
          { data: 'recorded_by_name', title: t('js.user'), text: function (r) { return r.recorded_by_name || ''; } },
          { data: 'note', title: t('fields.note'), orderable: false, text: function (r) { return r.note || ''; } }
        ]
      },

      activity: {
        order: [[0, 'desc']],
        columns: [
          { data: 'created_at', title: t('js.date'), className: 'nowrap', text: function (r) { return dateTime(r.created_at); } },
          { data: 'user_name', title: t('js.user'), html: function (r) {
            return '<strong>' + esc(actorName(r, t)) + '</strong>';
          }, text: function (r) { return actorName(r, t); } },
          { data: 'site', title: t('fields.site_id'), orderable: false },
          { data: 'entity_type', title: t('fields.entity_type'), text: function (r) { return t('entity.' + r.entity_type) + (r.entity_id ? ' #' + r.entity_id : ''); } },
          { data: 'action', title: t('js.action'), html: function (r) {
            return '<span class="badge badge--plain log-action log-action--' + actionTone(r.action) + '">' + esc(t('action.' + r.action)) + '</span>';
          }, text: function (r) { return t('action.' + r.action); } },
          { data: 'summary', title: t('js.summary'), orderable: false, html: function (r) {
            return esc(r.summary) + diffHtml(activityDiff(r, t));
          }, text: function (r) { return (r.summary || '') + diffText(activityDiff(r, t)); } }
        ]
      },

      // Fiche de magasin / état consolidé : une ligne par article (et par site hors consolidé), sur la période choisie
      stock_statement: {
        order: [[0, 'asc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), width: '30%', html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong><br><span class="muted">' + esc(r.name) + '</span>';
          }, text: function (r) { return r.reference + ' – ' + r.name; } },
          { data: 'site', title: t('fields.site_id'), width: '18%', text: function (r) {
            return Number(r.site_id) ? r.site : t('js.stock.sites', { n: r.site });
          } },
          { data: 'qty_open', title: t('js.stock.open'), className: 'dt-right', width: '9%', text: function (r) { return num(r.qty_open); } },
          // À l'écran, les mouvements non nuls tiennent dans une colonne ; les exports gardent une colonne par nature.
          { data: 'moves', title: t('js.stock.moves'), orderable: false, export: false, html: function (r) {
            var signed = function (v) { return (Number(v) > 0 ? '+' : '−') + num(Math.abs(Number(v))); };
            var parts = [['receipts', t('js.stock.receipts')], ['returns', t('js.stock.returns')], ['issues', t('js.stock.issues')], ['transfers', t('js.stock.transfers')], ['adjustments', t('js.stock.adjustments')]].filter(function (k) { return Number(r[k[0]]); }).map(function (k) {
              var v = k[0] === 'issues' ? -Math.abs(Number(r.issues)) : Number(r[k[0]]);
              return '<span class="stk-mv' + (v > 0 ? ' stk-mv--in' : ' stk-mv--out') + '"><b>' + esc(signed(v)) + '</b> ' + esc(k[1]) + '</span>';
            });
            if (Number(r.in_transit)) parts.push('<span class="stk-mv"><b>' + esc(num(r.in_transit)) + '</b> ' + esc(t('js.stock.transit_n')) + '</span>');
            return parts.join('');
          }, text: function () { return ''; } },
          { data: 'receipts', title: t('js.stock.receipts'), className: 'dt-right', screen: false, text: function (r) { return Number(r.receipts) ? num(r.receipts) : ''; } },
          { data: 'returns', title: t('js.stock.returns'), className: 'dt-right', screen: false, text: function (r) { return Number(r.returns) ? num(r.returns) : ''; } },
          { data: 'issues', title: t('js.stock.issues'), className: 'dt-right', screen: false, text: function (r) { return Number(r.issues) ? num(r.issues) : ''; } },
          { data: 'transfers', title: t('js.stock.transfers'), className: 'dt-right', screen: false, text: function (r) { return Number(r.transfers) ? num(r.transfers) : ''; } },
          { data: 'adjustments', title: t('js.stock.adjustments'), className: 'dt-right', screen: false, text: function (r) { return Number(r.adjustments) ? num(r.adjustments) : ''; } },
          { data: 'qty_close', title: t('js.stock.close'), className: 'dt-right', width: '13%', html: function (r) {
            var low = Number(r.min_quantity) > 0 && Number(r.qty_close) < Number(r.min_quantity);
            var out = Number(r.qty_close) <= 0;
            var limits = [Number(r.min_quantity) ? t('js.min_short') + ' ' + num(r.min_quantity) : '', Number(r.max_quantity) ? t('js.max_short') + ' ' + num(r.max_quantity) : ''].filter(Boolean).join(' · ');
            var over = Number(r.surplus_qty) > 0;
            var tone = out || low ? 'bad' : over ? 'warn' : 'good';
            // Jauge : stock par rapport au seuil (trait) ; le seuil n'est écrit que lorsqu'il explique une alerte.
            var min = Number(r.min_quantity);
            var scale = Math.max(Number(r.qty_close), Number(r.max_quantity) || min * 2, 1);
            var gauge = min > 0 ? '<span class="stk-gauge stk-gauge--' + tone + '"><span style="width:' + Math.max(0, Math.min(100, Math.round(Number(r.qty_close) / scale * 100))) + '%"></span>'
              + '<i style="left:' + Math.min(100, Math.round(min / scale * 100)) + '%"></i></span>' : '';
            var note = out ? t('js.stock.out') : low ? limits : over ? t('js.stock.surplus') + ' +' + num(r.surplus_qty) : '';
            return '<span class="stk-level" title="' + esc(limits) + '"><span><strong>' + esc(num(r.qty_close)) + '</strong> ' + esc(r.unit) + '</span>' + gauge
              + (note ? '<small class="stk-level__note stk-level__note--' + tone + '">' + esc(note) + '</small>' : '') + '</span>';
          }, text: function (r) { return num(r.qty_close); } },
          { data: 'in_transit', title: t('js.stock.in_transit'), className: 'dt-right', screen: false, text: function (r) { return Number(r.in_transit) ? num(r.in_transit) : ''; } },
          { data: 'value_close', title: t('js.stock.value'), className: 'dt-right', width: '10%', html: function (r) {
            if (r.value_close === null || r.value_close === undefined) {
              return Number(r.qty_close) > 0 ? '<span class="badge badge--waiting_part">' + esc(t('js.stock.value_missing')) + '</span>' : '';
            }
            return esc(Core.formatMoney(r.value_close, locale));
          }, text: function (r) {
            if (r.value_close === null || r.value_close === undefined) return Number(r.qty_close) > 0 ? t('js.stock.value_missing') : '';
            return Core.formatMoney(r.value_close, locale);
          } }
        ]
      },

      // Journal des mouvements d'un magasin
      stock_journal: {
        order: [[0, 'desc']],
        columns: [
          { data: 'moved_on', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.moved_on); } },
          { data: 'document_ref', title: t('js.stock.document'), html: function (r) {
            return r.document_ref ? '<span class="mono">' + esc(r.document_ref) + '</span>' : (r.work_order ? '<span class="mono">' + esc(r.work_order) + '</span>' : '');
          }, text: function (r) { return r.document_ref || r.work_order || ''; } },
          { data: 'part', title: t('fields.reference'), html: function (r) {
            return '<strong>' + esc(r.part) + '</strong> <span class="muted">' + esc(r.part_name) + '</span>';
          }, text: function (r) { return r.part + ' – ' + r.part_name; } },
          { data: 'site', title: t('fields.site_id'), orderable: false, className: 'nowrap' },
          { data: 'type', title: t('fields.type'), className: 'nowrap', text: function (r) { return t('movement.' + r.type); } },
          { data: 'delta', title: t('fields.quantity'), html: function (r) {
            var n = Number(r.delta);
            return '<strong class="stk-qty stk-qty--' + (n < 0 ? 'out' : 'in') + '">' + (n > 0 ? '+' : (n < 0 ? '−' : '')) + esc(num(Math.abs(n))) + '</strong> <span class="muted small">' + esc(r.unit) + ' → ' + esc(num(r.stock_after)) + '</span>';
          }, text: function (r) { return num(r.delta); }, className: 'dt-right nowrap' },
          { data: 'value', title: t('js.stock.value'), className: 'dt-right nowrap', text: function (r) {
            return r.value === null || r.value === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.value, locale);
          } },
          { data: 'beneficiary', title: t('js.stock.beneficiary'), orderable: false, text: function (r) { return r.beneficiary || ''; } },
          { data: 'user', title: t('js.user'), orderable: false, className: 'nowrap', text: function (r) { return r.user || ''; } },
          { data: 'comment', title: t('fields.comment'), orderable: false, screen: false, text: function (r) { return r.comment || ''; } }
        ]
      },

      // États de besoins : liste et rapport mensuel n° 1 (ensemble des EDB émis)
      purchase_requests: {
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('js.edb.number'), html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; } },
          { data: 'requested_at', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.requested_at); } },
          { data: 'requester', title: t('js.edb.requester'), html: function (r) {
            return esc(r.requester || '') + (r.department ? '<br><span class="muted">' + esc(r.department) + '</span>' : '');
          }, text: function (r) { return [r.requester, r.department].filter(Boolean).join(' – '); } },
          { data: 'site', title: t('fields.site_id'), html: function (r) {
            return esc(r.site) + (r.project ? '<br><span class="muted">' + esc(r.project) + '</span>' : '');
          }, text: function (r) { return [r.site, r.project].filter(Boolean).join(' – '); } },
          { data: 'subject', title: t('js.edb.need'), html: function (r) {
            return esc(r.subject) + '<br><span class="muted">' + esc(t('edb_category.' + r.category)) + '</span>';
          }, text: function (r) { return r.subject; } },
          { data: 'estimated_amount', title: t('js.edb.estimate'), className: 'dt-right', text: function (r) {
            return r.estimated_amount === null || r.estimated_amount === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.estimated_amount, locale);
          } },
          { data: 'urgency', title: t('js.edb.urgency'), html: function (r) {
            var cls = { critical: 'critical', urgent: 'high' }[r.urgency] || 'neutral';
            return '<span class="badge badge--' + cls + '">' + esc(t('urgency.' + r.urgency)) + '</span>';
          }, text: function (r) { return t('urgency.' + r.urgency); } },
          { data: 'display_status', title: t('fields.status'), html: function (r) { return edbStatus(r, t); },
            text: function (r) { return t('edb_status.' + r.display_status); } }
        ]
      },

      // Rapports mensuels n° 2 (approuvés intégralement exécutés) et n° 3 (approuvés non intégralement exécutés)
      purchase_execution: {
        order: [[1, 'asc']],
        columns: [
          { data: 'reference', title: t('js.edb.number'), html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong><br><span class="muted">' + esc(r.subject) + '</span>';
          }, text: function (r) { return r.reference + ' – ' + r.subject; } },
          { data: 'approved_at', title: t('js.edb.approved_at'), className: 'nowrap', text: function (r) { return date(r.approved_at); } },
          { data: 'executed_at', title: t('js.edb.executed_at'), className: 'nowrap', text: function (r) {
            return r.executed_at ? date(r.executed_at) + (r.delay_days !== null && r.delay_days !== undefined ? ' (' + t('js.days', { n: r.delay_days }) + ')' : '') : '';
          } },
          { data: 'estimated_amount', title: t('js.edb.approved_amount'), className: 'dt-right', text: function (r) {
            return r.estimated_amount === null || r.estimated_amount === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.estimated_amount, locale);
          } },
          { data: 'engaged_amount', title: t('js.edb.engaged'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.engaged_amount, locale); } },
          { data: 'received_value', title: t('js.edb.received_value'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.received_value, locale); } },
          { data: 'paid_amount', title: t('js.edb.paid_amount'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.paid_amount, locale); } },
          { data: 'remaining_amount', title: t('js.edb.remaining_amount'), className: 'dt-right', text: function (r) {
            return r.remaining_amount === null || r.remaining_amount === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.remaining_amount, locale);
          } },
          { data: 'qty_remaining', title: t('js.edb.qty_remaining'), className: 'dt-right', html: function (r) {
            return '<strong>' + esc(num(r.qty_remaining)) + '</strong><br><span class="muted">' + esc(num(r.qty_satisfied)) + ' / ' + esc(num(r.qty_requested)) + '</span>';
          }, text: function (r) { return num(r.qty_remaining); } },
          { data: 'stage', title: t('js.edb.stage'), html: function (r) {
            return edbStatus(r, t) + (r.stage ? '<br><span class="muted">' + esc(t('edb_stage.' + r.stage)) + '</span>' : '');
          }, text: function (r) { return t('edb_status.' + r.display_status) + (r.stage ? ' – ' + t('edb_stage.' + r.stage) : ''); } },
          { data: 'age_days', title: t('js.edb.age'), className: 'dt-right', text: function (r) {
            return r.age_days === null || r.age_days === undefined ? '' : t('js.days', { n: r.age_days });
          } },
          { data: 'requester', title: t('js.edb.responsible'), html: function (r) {
            return esc(r.requester || '') + '<br><span class="muted">' + esc(r.site) + '</span>';
          }, text: function (r) { return [r.requester, r.site].filter(Boolean).join(' – '); } },
          { data: 'proofs', title: t('js.edb.proofs'), orderable: false, html: function (r) {
            return '<span class="mono small">' + esc([r.orders, r.proofs].filter(Boolean).join(' · ')) + '</span>';
          }, text: function (r) { return [r.orders, r.proofs].filter(Boolean).join(' · '); } }
        ]
      },

      // Dépenses d'une période par site, projet, centre de coûts ou catégorie
      finance_summary: {
        order: [[4, 'desc']],
        columns: [
          { data: 'label', title: t('js.finance.label'), html: function (r) { return '<strong>' + esc(financeLabel(r, t)) + '</strong>'; },
            text: function (r) { return financeLabel(r, t); } },
          { data: 'requested', title: t('js.finance.requested'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.requested, locale); } },
          { data: 'approved', title: t('js.finance.approved'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.approved, locale); } },
          { data: 'engaged', title: t('js.finance.engaged'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.engaged, locale); } },
          { data: 'paid', title: t('js.finance.paid'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.paid, locale); } },
          { data: 'remaining', title: t('js.finance.remaining'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.remaining, locale); } },
          { data: 'advances', title: t('js.finance.advances'), className: 'dt-right', text: function (r) { return Number(r.advances) ? Core.formatMoney(r.advances, locale) : ''; } }
        ]
      },

      // TVA : journal des achats (une ligne par pièce) et consolidation
      vat_journal: {
        order: [[1, 'asc']],
        columns: [
          { data: 'invoice_number', title: t('js.vat.document'), html: function (r) {
            return '<strong>' + esc(r.invoice_number) + '</strong>' + (r.doc_type === 'invoice' ? '' : '<br><span class="muted">' + esc(t('invoice_type.' + r.doc_type)) + '</span>');
          }, text: function (r) { return r.invoice_number + (r.doc_type === 'invoice' ? '' : ' (' + t('invoice_type.' + r.doc_type) + ')'); } },
          { data: 'invoice_date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.invoice_date); } },
          { data: 'supplier', title: t('fields.supplier_id'), html: function (r) { return esc(r.supplier) + '<br><span class="muted">' + esc(r.supplier_tax_id || t('js.vat.no_tax_id')) + '</span>'; },
            text: function (r) { return r.supplier + ' – ' + (r.supplier_tax_id || t('js.vat.no_tax_id')); } },
          { data: 'site', title: t('fields.site_id'), html: function (r) { return esc(r.site) + (r.project !== '—' ? '<br><span class="muted">' + esc(r.project) + '</span>' : ''); }, text: function (r) { return r.site + (r.project !== '—' ? ' – ' + r.project : ''); } },
          { data: 'order_reference', title: t('js.vat.order'), html: function (r) { return esc(r.order_reference) + '<br><span class="muted">' + esc(r.request_reference) + '</span>'; }, text: function (r) { return r.order_reference + ' / ' + r.request_reference; } },
          { data: 'taxable', title: t('js.vat.taxable'), className: 'dt-right', text: function (r) { return Number(r.taxable) ? Core.formatMoney(r.taxable, locale) : ''; } },
          { data: 'exempt', title: t('js.vat.exempt'), className: 'dt-right', text: function (r) { return Number(r.exempt) ? Core.formatMoney(r.exempt, locale) : ''; } },
          { data: 'out_of_scope', title: t('js.vat.out_of_scope'), className: 'dt-right', text: function (r) { return Number(r.out_of_scope) ? Core.formatMoney(r.out_of_scope, locale) : ''; } },
          { data: 'unspecified', title: t('js.vat.unspecified'), className: 'dt-right', text: function (r) { return Number(r.unspecified) ? Core.formatMoney(r.unspecified, locale) : ''; } },
          { data: 'deductible', title: t('js.vat.deductible'), className: 'dt-right', text: function (r) { return Number(r.deductible) ? Core.formatMoney(r.deductible, locale) : ''; } },
          { data: 'non_deductible', title: t('js.vat.non_deductible'), className: 'dt-right', text: function (r) { return Number(r.non_deductible) ? Core.formatMoney(r.non_deductible, locale) : ''; } },
          { data: 'total', title: t('js.vat.total'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.total, locale); } }
        ]
      },
      vat_summary: {
        order: [[8, 'desc']],
        columns: [
          { data: 'label', title: t('js.vat.label'), html: function (r) { return '<strong>' + esc(r.label) + '</strong>' + (r.detail ? '<br><span class="muted">' + esc(r.detail) + '</span>' : ''); },
            text: function (r) { return r.label + (r.detail ? ' – ' + r.detail : ''); } },
          { data: 'documents', title: t('js.vat.documents'), className: 'dt-right' },
          { data: 'taxable', title: t('js.vat.taxable'), className: 'dt-right', text: function (r) { return Number(r.taxable) ? Core.formatMoney(r.taxable, locale) : ''; } },
          { data: 'exempt', title: t('js.vat.exempt'), className: 'dt-right', text: function (r) { return Number(r.exempt) ? Core.formatMoney(r.exempt, locale) : ''; } },
          { data: 'out_of_scope', title: t('js.vat.out_of_scope'), className: 'dt-right', text: function (r) { return Number(r.out_of_scope) ? Core.formatMoney(r.out_of_scope, locale) : ''; } },
          { data: 'unspecified', title: t('js.vat.unspecified'), className: 'dt-right', text: function (r) { return Number(r.unspecified) ? Core.formatMoney(r.unspecified, locale) : ''; } },
          { data: 'deductible', title: t('js.vat.deductible'), className: 'dt-right', text: function (r) { return Number(r.deductible) ? Core.formatMoney(r.deductible, locale) : ''; } },
          { data: 'non_deductible', title: t('js.vat.non_deductible'), className: 'dt-right', text: function (r) { return Number(r.non_deductible) ? Core.formatMoney(r.non_deductible, locale) : ''; } },
          { data: 'total', title: t('js.vat.total'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.total, locale); } }
        ]
      },

      // Fenêtres de détail des tableaux de bord (lien de ligne fourni par le serveur : {!link})
      drill_payments: {
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('js.drill.reference'), html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; } },
          { data: 'date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.date); } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'party', title: t('js.drill.beneficiary'), html: function (r) {
            return esc(r.party) + '<br><span class="muted">' + esc(t('payment_kind.' + r.kind)) + '</span>';
          }, text: function (r) { return r.party + ' – ' + t('payment_kind.' + r.kind); } },
          { data: 'category', title: t('js.drill.category'), text: function (r) { return r.category ? t('finance_category.' + r.category) : ''; } },
          { data: 'status', title: t('fields.status'), html: function (r) {
            var cls = { paid: 'available', approved: 'waiting_part', pending: 'maintenance', rejected: 'breakdown' }[r.status] || 'neutral';
            return '<span class="badge badge--' + cls + '">' + esc(t('payment_status.' + r.status)) + '</span>';
          }, text: function (r) { return t('payment_status.' + r.status); } },
          { data: 'amount', title: t('js.drill.amount'), className: 'dt-right', html: function (r) { return '<strong>' + esc(Core.formatMoney(r.amount, locale)) + '</strong>'; },
            text: function (r) { return Core.formatMoney(r.amount, locale); } }
        ]
      },

      drill_invoices: {
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('js.drill.invoice'), html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; } },
          { data: 'date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.date); } },
          { data: 'due_date', title: t('js.drill.due'), className: 'nowrap', html: function (r) {
            var late = r.due_date && Number(r.unpaid) > 0.005 && r.due_date < new Date().toISOString().slice(0, 10);
            return late ? '<span class="badge badge--breakdown">' + esc(date(r.due_date)) + '</span>' : esc(date(r.due_date));
          }, text: function (r) { return date(r.due_date); } },
          { data: 'party', title: t('js.drill.supplier') },
          { data: 'site', title: t('fields.site_id') },
          { data: 'amount', title: t('js.drill.amount'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.amount, locale); } },
          { data: 'paid', title: t('js.drill.paid'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.paid, locale); } },
          { data: 'unpaid', title: t('js.drill.unpaid'), className: 'dt-right', html: function (r) {
            return Number(r.unpaid) > 0.005 ? '<strong>' + esc(Core.formatMoney(r.unpaid, locale)) + '</strong>' : '<span class="muted">' + esc(Core.formatMoney(0, locale)) + '</span>';
          }, text: function (r) { return Core.formatMoney(r.unpaid, locale); } }
        ]
      },

      drill_commitments: {
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('js.drill.reference'), html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; } },
          { data: 'date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.date); } },
          { data: 'kind', title: t('js.drill.kind'), text: function (r) { return r.kind === 'order' ? t('js.drill.order') : t('payment_kind.' + r.kind); } },
          { data: 'party', title: t('js.drill.party') },
          { data: 'site', title: t('fields.site_id') },
          { data: 'category', title: t('js.drill.category'), text: function (r) { return r.category ? t('finance_category.' + r.category) : ''; } },
          { data: 'status', title: t('fields.status'), text: function (r) { return r.kind === 'order' ? t('order_status.' + r.status) : t('payment_status.' + r.status); } },
          { data: 'amount', title: t('js.drill.amount'), className: 'dt-right', html: function (r) { return '<strong>' + esc(Core.formatMoney(r.amount, locale)) + '</strong>'; },
            text: function (r) { return Core.formatMoney(r.amount, locale); } }
        ]
      },

      drill_orders: {
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('js.drill.order'), html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong><br><span class="muted">' + esc(r.label) + '</span>';
          }, text: function (r) { return r.reference + ' – ' + r.label; } },
          { data: 'date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.date); } },
          { data: 'due_date', title: t('js.drill.expected'), className: 'nowrap', html: function (r) {
            var late = r.due_date && (r.status === 'issued' || r.status === 'partially_received') && r.due_date < new Date().toISOString().slice(0, 10);
            return late ? '<span class="badge badge--breakdown">' + esc(date(r.due_date)) + '</span>' : esc(date(r.due_date));
          }, text: function (r) { return date(r.due_date); } },
          { data: 'party', title: t('js.drill.supplier') },
          { data: 'site', title: t('fields.site_id') },
          { data: 'status', title: t('fields.status'), html: function (r) {
            var cls = { received: 'available', partially_received: 'waiting_part', issued: 'maintenance', cancelled: 'neutral' }[r.status] || 'neutral';
            return '<span class="badge badge--' + cls + '">' + esc(t('order_status.' + r.status)) + '</span>';
          }, text: function (r) { return t('order_status.' + r.status); } },
          { data: 'amount', title: t('js.drill.amount'), className: 'dt-right', html: function (r) { return '<strong>' + esc(Core.formatMoney(r.amount, locale)) + '</strong>'; },
            text: function (r) { return Core.formatMoney(r.amount, locale); } }
        ]
      },

      drill_cost_lines: {
        order: [[0, 'desc']],
        columns: [
          { data: 'date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.date); } },
          { data: 'equipment', title: t('fields.equipment_id'), html: function (r) {
            return '<strong>' + esc(r.equipment) + '</strong><br><span class="muted">' + esc(r.site) + '</span>';
          }, text: function (r) { return r.equipment + ' – ' + r.site; } },
          { data: 'category', title: t('js.drill.kind'), text: function (r) { return t('cost_kind.' + r.category); } },
          { data: 'label', title: t('js.drill.label'), html: function (r) {
            return esc(r.label) + '<br><span class="muted">' + esc(t('cost_source.' + r.kind)) + (r.reference ? ' · ' + esc(r.reference) : '') + '</span>';
          }, text: function (r) { return r.label + ' – ' + t('cost_source.' + r.kind) + (r.reference ? ' ' + r.reference : ''); } },
          { data: 'quantity', title: t('fields.quantity'), className: 'dt-right', text: function (r) { return num(r.quantity, 2) + ' ' + (r.unit || ''); } },
          { data: 'amount', title: t('js.drill.amount'), className: 'dt-right', html: function (r) {
            return r.amount === null || r.amount === undefined ? missing(t) : '<strong>' + esc(Core.formatMoney(r.amount, locale)) + '</strong>';
          }, text: function (r) { return r.amount === null || r.amount === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.amount, locale); } }
        ]
      },

      drill_stock_values: {
        order: [[5, 'desc']],
        columns: [
          { data: 'reference', title: t('js.drill.item'), html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong><br><span class="muted">' + esc(r.label) + '</span>';
          }, text: function (r) { return r.reference + ' – ' + r.label; } },
          { data: 'site', title: t('fields.site_id') },
          { data: 'category', title: t('js.drill.category'), text: function (r) { return t('part_type.' + r.category); } },
          { data: 'quantity', title: t('fields.quantity'), className: 'dt-right', text: function (r) { return num(r.quantity, 2) + ' ' + (r.unit || ''); } },
          { data: 'avg_cost', title: t('js.drill.avg_cost'), className: 'dt-right', html: function (r) {
            return r.avg_cost === null || r.avg_cost === undefined ? missing(t) : esc(Core.formatMoney(r.avg_cost, locale));
          }, text: function (r) { return r.avg_cost === null || r.avg_cost === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.avg_cost, locale); } },
          { data: 'value', title: t('js.drill.value'), className: 'dt-right', html: function (r) { return '<strong>' + esc(Core.formatMoney(r.value, locale)) + '</strong>'; },
            text: function (r) { return Core.formatMoney(r.value, locale); } }
        ]
      },

      // Rapport mensuel des coûts par équipement, du plus coûteux au moins coûteux
      equipment_costs: {
        order: [[9, 'desc']],
        columns: [
          { data: 'code', title: t('fields.equipment_id'), html: function (r) {
            return '<strong>' + esc(r.code) + '</strong><br><span class="muted">' + esc(r.name) + '</span>';
          }, text: function (r) { return r.code + ' – ' + r.name; } },
          { data: 'site', title: t('fields.site_id'), html: function (r) {
            var sub = [r.category, r.project_code].filter(Boolean).join(' · ');
            return esc(r.site) + (sub ? '<br><span class="muted">' + esc(sub) + '</span>' : '');
          }, text: function (r) { return [r.site, r.category, r.project_code].filter(Boolean).join(' – '); } },
          { data: 'usage_value', title: t('js.costs.usage'), className: 'dt-right', html: function (r) {
            if (r.usage_value === null || r.usage_value === undefined) return missing(t);
            return esc(num(r.usage_value)) + ' ' + esc(costUnit(r));
          }, text: function (r) { return r.usage_value === null || r.usage_value === undefined ? t('js.stock.value_missing') : num(r.usage_value) + ' ' + costUnit(r); } },
          { data: 'fuel', title: t('js.costs.fuel'), className: 'dt-right', text: function (r) { return money(r.fuel, locale); } },
          { data: 'parts', title: t('js.costs.parts'), className: 'dt-right', text: function (r) { return money(Number(r.parts) + Number(r.tyres_filters) + Number(r.lubricants), locale); } },
          { data: 'labor', title: t('js.costs.labor'), className: 'dt-right', text: function (r) { return money(r.labor, locale); } },
          { data: 'external', title: t('js.costs.external'), className: 'dt-right', text: function (r) { return money(r.external, locale); } },
          { data: 'other', title: t('js.costs.other'), className: 'dt-right', text: function (r) { return money(r.other, locale); } },
          { data: 'unit_cost', title: t('js.costs.unit_cost'), className: 'dt-right', text: function (r) {
            return r.unit_cost === null || r.unit_cost === undefined ? '' : Core.formatMoney(r.unit_cost, locale) + ' / ' + costUnit(r);
          } },
          { data: 'total', title: t('js.costs.total'), className: 'dt-right', html: function (r) {
            var split = Number(r.preventive) || Number(r.corrective) ? '<br><span class="muted small" title="' + esc(t('js.costs.split')) + '">P ' + esc(Core.formatMoney(r.preventive, locale)) + ' · C ' + esc(Core.formatMoney(r.corrective, locale)) + '</span>' : '';
            return '<strong>' + esc(Core.formatMoney(r.total, locale)) + '</strong>' + split + (Number(r.missing_count) ? '<br>' + missing(t) : '');
          }, text: function (r) { return Core.formatMoney(r.total, locale) + (Number(r.missing_count) ? ' (' + t('js.costs.incomplete') + ')' : ''); } },
          { data: 'prev_total', title: t('js.costs.previous'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.prev_total, locale); } },
          { data: 'ytd_total', title: t('js.costs.ytd'), className: 'dt-right', text: function (r) { return Core.formatMoney(r.ytd_total, locale); } },
          { data: 'fuel_ratio', title: t('js.costs.fuel_ratio'), className: 'dt-right', html: function (r) {
            var out = r.fuel_ratio === null || r.fuel_ratio === undefined ? '' : esc(num(r.fuel_ratio, 2)) + ' ' + esc(r.meter_basis === 'km' ? 'L/100 km' : 'L/h');
            if (r.fuel_alert) out += '<br><span class="badge badge--breakdown">' + esc(t('js.costs.atypical')) + '</span>';
            if (Number(r.meter_alert)) out += '<br><span class="badge badge--breakdown">' + esc(t('js.costs.meter')) + '</span>';
            return out;
          }, text: function (r) {
            return (r.fuel_ratio === null || r.fuel_ratio === undefined ? '' : num(r.fuel_ratio, 2) + ' ' + (r.meter_basis === 'km' ? 'L/100 km' : 'L/h'))
              + (r.fuel_alert ? ' – ' + t('js.costs.atypical') : '') + (Number(r.meter_alert) ? ' – ' + t('js.costs.meter') : '');
          } }
        ]
      },

      // Ravitaillements en carburant
      fuel_refills: {
        order: [[0, 'desc']],
        columns: [
          { data: 'refill_date', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.refill_date); } },
          { data: 'reference', title: t('js.stock.document'), html: function (r) {
            return '<span class="mono">' + esc(r.reference) + '</span>' + (r.voucher_ref ? '<br><span class="muted">' + esc(r.voucher_ref) + '</span>' : '');
          }, text: function (r) { return [r.reference, r.voucher_ref].filter(Boolean).join(' – '); } },
          { data: 'equipment', title: t('fields.equipment_id'), html: function (r) {
            return '<strong>' + esc(r.equipment) + '</strong><br><span class="muted">' + esc(r.equipment_name) + ' · ' + esc(r.site) + '</span>';
          }, text: function (r) { return r.equipment + ' – ' + r.equipment_name; } },
          { data: 'litres', title: t('js.fuel.litres'), className: 'dt-right', text: function (r) { return num(r.litres, 1); } },
          { data: 'amount', title: t('js.fuel.cost'), className: 'dt-right', html: function (r) {
            return r.amount === null || r.amount === undefined ? missing(t) : esc(Core.formatMoney(r.amount, locale));
          }, text: function (r) { return r.amount === null || r.amount === undefined ? t('js.stock.value_missing') : Core.formatMoney(r.amount, locale); } },
          { data: 'meters', title: t('js.fuel.meter'), orderable: false, html: function (r) {
            var parts = [];
            if (r.hour_meter !== null && r.hour_meter !== undefined) parts.push(num(r.hour_meter) + ' h');
            if (r.odometer_km !== null && r.odometer_km !== undefined) parts.push(num(r.odometer_km) + ' km');
            return esc(parts.join(' · ')) + (r.meter_alert ? '<br><span class="badge badge--breakdown">' + esc(r.meter_alert) + '</span>' : '');
          }, text: function (r) {
            return [r.hour_meter !== null && r.hour_meter !== undefined ? num(r.hour_meter) + ' h' : '', r.odometer_km !== null && r.odometer_km !== undefined ? num(r.odometer_km) + ' km' : '']
              .filter(Boolean).join(' · ');
          } },
          { data: 'source', title: t('js.fuel.origin'), orderable: false, text: function (r) { return r.source === 'stock' ? t('js.fuel.tank') : (r.station || t('js.fuel.station')); } },
          { data: 'user', title: t('js.user'), orderable: false, text: function (r) { return r.user || ''; } }
        ]
      }
    };

    // Types Excel : les exports écrivent de vrais nombres / dates (tri, filtres, sommes) avec un format adapté.
    var days = String(t('js.days', { n: '' })).trim();
    var XL = {
      equipment: { hour_meter: { type: 'int', unit: 'h' }, open_work_orders: { type: 'int' } },
      documents: { expires_at: { type: 'date' } },
      work_orders: { reported_at: { type: 'date' }, due_date: { type: 'date' } },
      preventive: { next_due_date: { type: 'date' }, last_done_at: { type: 'date' } },
      parts: { quantity: { type: 'qty' }, min_quantity: { type: 'qty' }, unit_cost: { type: 'money' } },
      sites: { equipment_count: { type: 'int' } },
      procurement: { quantity: { type: 'qty' }, monthly: { type: 'qty', blankZero: true }, coverage_days: { type: 'int', unit: days },
        suggested: { type: 'qty', blankZero: true }, order_value: { type: 'money', blankZero: true } },
      users: { last_login_at: { type: 'datetime' } },
      readings: { recorded_at: { type: 'datetime' }, hour_meter: { type: 'int', unit: 'h' }, odometer_km: { type: 'int', unit: 'km' } },
      activity: { created_at: { type: 'datetime' } },
      stock_statement: { qty_open: { type: 'qty' }, receipts: { type: 'qty', blankZero: true }, returns: { type: 'qty', blankZero: true },
        issues: { type: 'qty', blankZero: true }, transfers: { type: 'qty', blankZero: true }, adjustments: { type: 'qty', blankZero: true },
        qty_close: { type: 'qty' }, in_transit: { type: 'qty', blankZero: true } },
      stock_journal: { moved_on: { type: 'date' }, delta: { type: 'qty' } },
      purchase_requests: { requested_at: { type: 'date' } },
      drill_payments: { date: { type: 'date' }, amount: { type: 'money', total: true } },
      drill_invoices: { date: { type: 'date' }, due_date: { type: 'date' }, amount: { type: 'money', total: true }, paid: { type: 'money', total: true }, unpaid: { type: 'money', total: true } },
      vat_journal: { invoice_date: { type: 'date' }, taxable: { type: 'money', total: true }, exempt: { type: 'money', total: true }, out_of_scope: { type: 'money', total: true }, unspecified: { type: 'money', total: true },
        deductible: { type: 'money', total: true }, non_deductible: { type: 'money', total: true }, total: { type: 'money', total: true } },
      vat_summary: { documents: { type: 'int' }, taxable: { type: 'money', total: true }, exempt: { type: 'money', total: true }, out_of_scope: { type: 'money', total: true }, unspecified: { type: 'money', total: true },
        deductible: { type: 'money', total: true }, non_deductible: { type: 'money', total: true }, total: { type: 'money', total: true } },
      drill_commitments: { date: { type: 'date' }, amount: { type: 'money', total: true } },
      drill_orders: { date: { type: 'date' }, due_date: { type: 'date' }, amount: { type: 'money', total: true } },
      drill_cost_lines: { date: { type: 'date' }, quantity: { type: 'qty' }, amount: { type: 'money', total: true } },
      drill_stock_values: { quantity: { type: 'qty' }, avg_cost: { type: 'money' }, value: { type: 'money', total: true } },
      purchase_execution: { approved_at: { type: 'date' }, qty_remaining: { type: 'qty' }, age_days: { type: 'int', unit: days } }
    };
    Object.keys(XL).forEach(function (name) {
      defs[name].columns.forEach(function (col) {
        if (XL[name][col.data]) col.xl = XL[name][col.data];
      });
    });
    return defs;
  }

  /** Pastille « manquante » : une donnée absente est signalée, jamais affichée comme zéro. */
  function missing(t) {
    return '<span class="badge badge--waiting_part">' + Core.escapeHtml(t('js.stock.value_missing')) + '</span>';
  }

  function money(value, locale) {
    return Number(value) ? Core.formatMoney(value, locale) : '';
  }

  /** Unité d'usage d'un engin selon son compteur de suivi. */
  function costUnit(r) {
    return r.meter_basis === 'km' ? 'km' : 'h';
  }

  /** Libellé d'une ligne de l'état des dépenses : une catégorie est traduite, les autres dimensions sont des noms. */
  function financeLabel(r, t) {
    var key = 'finance_category.' + r.label;
    var label = t(key);
    return label === key ? r.label : label;
  }

  /** Pastille de statut d'un EDB (le sous-statut « exécution partielle » a sa propre couleur). */
  function edbStatus(r, t) {
    var cls = { returned: 'high', pending: 'waiting_part', approved: 'maintenance', partial: 'high', executed: 'available', cancelled: 'neutral' }[r.display_status] || 'neutral';
    return '<span class="badge badge--' + cls + '">' + Core.escapeHtml(t('edb_status.' + r.display_status)) + '</span>';
  }

  /** Date / date-heure SQL → Date UTC (Excel l'affiche telle quelle, sans décalage de fuseau). */
  function sqlDate(v) {
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(v || ''));
    return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0))) : null;
  }

  function unitFormat(base, unit) {
    return unit ? base + '" ' + String(unit).replace(/"/g, '') + '"' : base;
  }

  /**
   * Valeur native d'une cellule pour Excel : { v: nombre | Date | null, fmt: code de format } ;
   * null si la colonne est textuelle (l'export utilise alors le texte affiché).
   */
  function cellValue(column, row, locale) {
    var xl = column.xl;
    if (!xl) return null;
    var raw = row[column.data];
    if (xl.type === 'date' || xl.type === 'datetime') {
      var d = sqlDate(raw);
      var dfmt = locale === 'en' ? 'yyyy-mm-dd' : 'dd/mm/yyyy';
      return { v: d, fmt: xl.type === 'datetime' ? dfmt + ' hh:mm' : dfmt };
    }
    if (raw === null || raw === undefined || raw === '' || !isFinite(Number(raw))) return { v: null, fmt: null };
    var n = Number(raw);
    if (xl.blankZero && n === 0) return { v: null, fmt: null };
    switch (xl.type) {
      case 'money': return { v: n, fmt: '#,##0.00" ' + Core.currency().replace(/"/g, '') + '"' };
      case 'qty': return { v: n, fmt: unitFormat(Math.round(n) === n ? '#,##0' : '#,##0.00', row.unit) };
      case 'dec': return { v: n, fmt: unitFormat('#,##0.0', xl.unit) };
      default: return { v: n, fmt: unitFormat('#,##0', xl.unit) };
    }
  }

  function parseJson(value) {
    if (!value) return null;
    try { return JSON.parse(value); } catch (e) { return null; }
  }

  function scalar(v) {
    if (v === null || v === undefined || v === '') return '∅';
    return typeof v === 'object' ? JSON.stringify(v) : String(v);
  }

  /** Liste « champ : avant → après » à partir des JSON du journal. */
  function diffEntries(beforeJson, afterJson) {
    var before = parseJson(beforeJson);
    var after = parseJson(afterJson);
    if (!after || !before) return [];
    return Object.keys(after).map(function (key) {
      return { key: key, before: scalar(before[key]), after: scalar(after[key]) };
    });
  }

  /** Auteur d'une entrée : compte, tâche planifiée (« system ») ou identifiant saisi sans session. */
  function actorName(row, t) {
    if (!row.user_name) return t('js.log_anonymous');
    return row.user_name === 'system' && !row.user_id ? t('js.log_system') : String(row.user_name);
  }

  /** Famille d'une action, pour la couleur de sa pastille. */
  function actionTone(action) {
    if (action === 'create' || action === 'photo_add' || action === 'stock_in' || action === 'assign') return 'add';
    if (action === 'archive' || action === 'photo_delete' || action === 'technician_remove' || action === 'unassign') return 'remove';
    if (action === 'login_failed') return 'alert';
    if (action === 'login' || action === 'logout') return 'session';
    return 'change';
  }

  // Champs dont la valeur est un code traduit : champ => groupe du catalogue (selon le type d'élément si besoin).
  var VALUE_GROUPS = {
    priority: 'priority', role: 'role', job: 'job', shift: 'shift', failure_cause: 'cause', part_type: 'part_type',
    status: { work_order: 'wo_status', equipment: 'status' },
    type: { work_order: 'wo_type' }
  };

  function fieldLabel(key, t) {
    var label = t('fields.' + key);
    return label === 'fields.' + key ? key : label;
  }

  function valueLabel(key, value, entityType, t) {
    var group = VALUE_GROUPS[key];
    if (group && typeof group === 'object') group = group[entityType];
    if (!group || value === null || value === undefined || value === '' || typeof value === 'object') return scalar(value);
    var label = t(group + '.' + value);
    return label === group + '.' + value ? scalar(value) : label;
  }

  /**
   * Détail lisible d'une entrée du journal : libellés de champs et valeurs traduits.
   * Modification → { label, before, after } ; création / événement (un seul côté) → { label, value }.
   */
  function activityDiff(row, t) {
    var before = parseJson(row.before_data);
    var after = parseJson(row.after_data);
    var type = row.entity_type;
    if (before && after) {
      return Object.keys(after).map(function (key) {
        return { label: fieldLabel(key, t), before: valueLabel(key, before[key], type, t), after: valueLabel(key, after[key], type, t) };
      });
    }
    var only = after || before;
    if (!only || typeof only !== 'object') return [];
    return Object.keys(only).filter(function (key) {
      return only[key] !== null && only[key] !== '';
    }).map(function (key) {
      return { label: fieldLabel(key, t), value: valueLabel(key, only[key], type, t) };
    });
  }

  function changes(entries) {
    return entries.filter(function (e) { return e.before !== undefined; });
  }

  function diffHtml(entries) {
    entries = changes(entries);
    if (!entries.length) return '';
    return '<div class="diff">' + entries.map(function (e) {
      return '<div>' + esc(e.label) + ' : <del>' + esc(e.before) + '</del> → <ins>' + esc(e.after) + '</ins></div>';
    }).join('') + '</div>';
  }

  function diffText(entries) {
    entries = changes(entries);
    return entries.length ? ' [' + entries.map(function (e) { return e.label + ': ' + e.before + ' → ' + e.after; }).join('; ') + ']' : '';
  }

  /** Valeur texte d'une cellule (exports), à partir de la définition de colonne. */
  function cellText(column, row) {
    if (typeof column.text === 'function') return column.text(row);
    var v = row[column.data];
    return v === null || v === undefined ? '' : String(v);
  }

  /** Valeur HTML d'une cellule (affichage), toujours échappée. */
  function cellHtml(column, row) {
    if (typeof column.html === 'function') return column.html(row);
    return esc(cellText(column, row));
  }

  return {
    cellValue: cellValue,
    definitions: definitions,
    diffEntries: diffEntries,
    activityDiff: activityDiff,
    actorName: actorName,
    actionTone: actionTone,
    cellText: cellText,
    cellHtml: cellHtml
  };
});
