'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const Core = require('../../public/assets/js/pm-core.js');
const Tables = require('../../public/assets/js/pm-tables.js');
const Exporter = require('../../public/assets/js/pm-export.js');
const { loadCatalogue } = require('./helpers.js');

const t = Core.createTranslator(loadCatalogue('fr'));
const columns = Tables.definitions(t, 'fr').equipment.columns;
const rows = [
  { code: 'CH-01', name: 'Chariot', status: 'available', site: 'Lyon', category: 'Frontal', hour_meter: 1520, open_work_orders: 0 },
  { code: 'TR-02', name: 'Transpalette', status: 'breakdown', site: 'Lille', category: null, hour_meter: null, open_work_orders: 2 }
];

test('tableData produit en-têtes et lignes texte', () => {
  const data = Exporter.tableData(columns, rows);
  assert.deepEqual(data.headers, ['Code', 'Nom', 'Catégorie', 'Site', 'Statut', 'Compteur horaire', 'OT ouverts']);
  assert.deepEqual(data.body[0], ['CH-01', 'Chariot', 'Frontal', 'Lyon', 'Disponible', '1 520', '0']);
  assert.deepEqual(data.body[1], ['TR-02', 'Transpalette', '', 'Lille', 'En panne', '', '2']);
});

test('document PDF de liste : paysage, en-tête répété, pagination', () => {
  const data = Exporter.tableData(columns, rows);
  const doc = Exporter.listDocDefinition('Engins', data, { subtitle: '2 lignes' });
  assert.equal(doc.pageOrientation, 'landscape');
  const table = doc.content[2].table;
  assert.equal(table.headerRows, 1);
  assert.equal(table.body.length, 3);
  assert.equal(table.body[0][0].text, 'Code');
  assert.equal(table.widths.length, 7);
  assert.equal(doc.footer(2, 5).text, '2 / 5');
  assert.equal(doc.styles.th.fillColor, '#1F4E79');
});

test('bon de travail PDF : OT préventif ouvert avec plan et seuils d’échéance', () => {
  const wo = {
    reference: 'OT-2026-00300', title: 'Vidange 250 h', equipment_code: 'KOL-ADT-01', type: 'preventive', status: 'open',
    plan_title: 'Vidange 250 h', plan_due_date: '2026-12-01', plan_due_hours: 8750, plan_due_km: null
  };
  const flat = JSON.stringify(Exporter.workOrderDocDefinition(wo, [], t, 'fr').content);
  assert.match(flat, /Plan préventif/);
  assert.match(flat, /Échéance du plan/);
  assert.match(flat, /8\D750 h/);
  const done = JSON.stringify(Exporter.workOrderDocDefinition({ ...wo, status: 'done' }, [], t, 'fr').content);
  assert.doesNotMatch(done, /Échéance du plan/, 'OT clôturé : le plan a déjà avancé au cycle suivant');
});

test('bon de travail PDF : informations et total des pièces', () => {
  const wo = {
    reference: 'OT-2026-00042', title: 'Fuite hydraulique', equipment_code: 'CH-01', equipment_name: 'Chariot', site: 'Lyon',
    type: 'corrective', priority: 'high', status: 'done', reporter: 'Sofia', reported_at: '2026-09-20 08:00:00',
    assignee: 'Sofia', due_date: '2026-09-21', completed_at: '2026-09-21 10:30:00', labor_minutes: 90,
    description: 'Fuite au vérin', resolution: 'Joint remplacé'
  };
  const parts = [
    { reference: 'JNT-1', name: 'Joint', quantity: '2.00', unit: 'u', unit_cost: '12.50' },
    { reference: 'HUI-1', name: 'Huile', quantity: '1.5', unit: 'L', unit_cost: '6.20' }
  ];
  const doc = Exporter.workOrderDocDefinition(wo, parts, t, 'fr');
  const flat = JSON.stringify(doc.content);
  assert.match(flat, /Ordre de travail OT-2026-00042/);
  assert.match(flat, /Correctif/);
  assert.match(flat, /Terminé/);
  assert.match(flat, /90 min/);
  assert.match(flat, /Joint remplacé/);
  assert.match(flat, /34,30 \$/, 'Total = 2 × 12,50 + 1,5 × 6,20');

  const withTech = JSON.stringify(Exporter.workOrderDocDefinition(wo, parts, t, 'fr', [{ name: 'Karim', job: 'mechanic', minutes: 45 }]).content);
  assert.match(withTech, /INTERVENANTS/);
  assert.match(withTech, /Mécanicien/);
  assert.match(withTech, /45 min/);

  const empty = Exporter.workOrderDocDefinition({ ...wo, labor_minutes: null, resolution: null }, [], t, 'fr');
  assert.match(JSON.stringify(empty.content), /"—"/);
});

test('classeur Excel : en-tête stylé, filtre automatique, largeurs bornées', () => {
  // Double minimal d'ExcelJS : on vérifie ce que le module configure.
  class Sheet {
    constructor() { this.rows = []; this.columnsList = []; }
    addRow(values) {
      const row = { values, font: null, fill: null, alignment: null, cells: {}, getCell(n) { return (this.cells[n] = this.cells[n] || {}); } };
      this.rows.push(row);
      values.forEach((_, i) => { this.columnsList[i] = this.columnsList[i] || { width: undefined }; });
      return row;
    }
    getRow(n) { return this.rows[n - 1]; }
    get columns() { return this.columnsList; }
  }
  class Workbook {
    constructor() { this.sheets = []; }
    addWorksheet(name, opts) { const s = new Sheet(); s.name = name; s.opts = opts; this.sheets.push(s); return s; }
  }
  const data = Exporter.tableData(columns, rows);
  data.body[0][1] = 'x'.repeat(200);
  const wb = Exporter.buildWorkbook({ Workbook }, 'Ordres de travail et engins du parc', data);
  const sheet = wb.sheets[0];

  assert.equal(sheet.name.length <= 31, true, 'Nom de feuille ≤ 31 caractères (limite Excel)');
  assert.equal(sheet.rows.length, 6);
  assert.equal(sheet.rows[0].values[0], 'Ordres de travail et engins du parc');
  assert.equal(sheet.rows[3].font.bold, true);
  assert.equal(sheet.rows[3].fill.fgColor.argb, 'FF1F4E79');
  assert.deepEqual(sheet.autoFilter, { from: { row: 4, column: 1 }, to: { row: 4, column: 7 } });
  assert.equal(sheet.opts.views[0].ySplit, 4);
  assert.equal(sheet.columns[1].width, 60);
  assert.ok(sheet.columns[0].width >= 10);
});

test('planning : matrice engins × jours, totaux et libellés courts', () => {
  const payload = {
    days: [{ key: '2026-09-21', label: 'Lun 21/09' }, { key: '2026-09-22', label: 'Mar 22/09' }],
    labels: { short: { preventive: 'PRÉV', preventive_planned: 'PRÉV-OT', work_order: 'OT', contract: 'FIN PO' } },
    events: [
      { date: '2026-09-21', kind: 'preventive', site: 'KAMAO', code: 'KAM-2', equipment_name: 'Benne', title: 'Service', overdue: true },
      { date: '2026-09-22', kind: 'work_order', site: 'KAMAO', code: 'KAM-1', equipment_name: 'Pelle', title: 'Vérin', overdue: false },
      { date: '2026-09-22', kind: 'contract', site: 'CHEMAF', code: 'CHE-1', equipment_name: 'ADT', title: 'PO-1', overdue: false },
      { date: '2026-10-01', kind: 'contract', site: 'CHEMAF', code: 'CHE-9', equipment_name: 'Hors période', title: 'x', overdue: false }
    ]
  };
  const m = Exporter.planningMatrix(payload);
  assert.deepEqual(m.groups.map((g) => g.site), ['CHEMAF', 'KAMAO']);
  assert.deepEqual(m.groups[1].rows.map((r) => r.code), ['KAM-1', 'KAM-2']);
  assert.equal(m.groups[1].rows[1].cells[0][0].text, 'PRÉV !', 'Retard signalé');
  assert.deepEqual(m.dayTotals, [1, 2]);
  assert.equal(m.total, 3, 'Événement hors période ignoré');
  const doc = Exporter.planningDocDefinition({ ...payload, labels: { ...payload.labels, title: 'Planning', equipment: 'Engin', total: 'Total', legend: 'Légende', kinds: {}, overdue: 'En retard', scope: 'Tous', generated: 'édité' } }, m);
  assert.equal(doc.pageSize, 'A4');
  assert.equal(doc.content[2].table.body[0].length, 4, 'Engin + 2 jours + total');
});

test('PDF : les espaces fines (séparateur de milliers) sont remplacées par des insécables prises en charge par Roboto', () => {
  const doc = {
    content: [{ text: Core.formatMoney(120665.36, 'fr') }, { table: { body: [[Core.formatNumber(1234567, 'fr', 0)]] } }],
    footer: () => ({ text: Core.formatNumber(2500, 'fr', 0) })
  };
  const safe = Exporter.pdfSafe(doc);
  const json = JSON.stringify(safe);
  assert.ok(!/ /.test(json), 'aucune espace fine restante');
  assert.equal(safe.content[0].text, '120 665,36 $');
  assert.equal(safe.footer().text, '2 500');
  assert.ok(/ /.test(Core.formatNumber(1234, 'fr', 0)), 'affichage écran inchangé');
});

test('Excel : colonnes numériques et dates exportées en valeurs natives formatées', () => {
  const Tables = require('../../public/assets/js/pm-tables.js');
  const defs = Tables.definitions((k) => k, 'fr');
  Core.setCurrency('$');
  const data = Exporter.tableData(defs.procurement.columns,
    [{ reference: 'X', name: 'Huile', part_type: 'lubricant', site: 'KAMAO', unit: 'L', quantity: '1250.50', min_quantity: '600', monthly: '0', coverage_days: 12, level: 'low', suggested: '0', order_value: '2880.5' }], 'fr');
  const byTitle = Object.fromEntries(defs.procurement.columns.map((c, i) => [c.data, data.cells[0][i]]));
  assert.deepEqual(byTitle.quantity, { v: 1250.5, fmt: '#,##0.00" L"' });
  assert.deepEqual(byTitle.order_value, { v: 2880.5, fmt: '#,##0.00" $"' });
  assert.deepEqual(byTitle.monthly, { v: null, fmt: null }, 'zéro masqué comme à l\'écran');
  assert.equal(byTitle.reference, null, 'colonne texte inchangée');
  const wo = Exporter.tableData(defs.work_orders.columns, [{ reported_at: '2026-09-24 08:30:00', due_date: null }], 'fr');
  const reported = wo.cells[0][defs.work_orders.columns.findIndex((c) => c.data === 'reported_at')];
  assert.equal(reported.v.toISOString(), '2026-09-24T08:30:00.000Z');
  assert.equal(reported.fmt, 'dd/mm/yyyy');
});

test('export exécutif : bandeau, cartes de synthèse, ligne de total, dates à gauche', () => {
  const defs = Tables.definitions(t, 'fr');
  const rows = [
    { reference: 'DD-1', date: '2026-11-17 10:00:00', site: 'Kolwezi', party: 'Katanga Diesel', kind: 'invoice', category: 'fuel', status: 'paid', amount: '1200.50' },
    { reference: 'DD-2', date: '2026-11-18 09:00:00', site: 'Likasi', party: 'Hôtel', kind: 'expense', category: 'other', status: 'paid', amount: '99.50' }
  ];
  const data = Exporter.tableData(defs.drill_payments.columns, rows, 'fr');
  assert.equal(data.totals[6], 1300);
  assert.match(data.totalsText[6], /1\s300,00/);
  const doc = Exporter.executiveDocDefinition('Dépenses payées', data, { executive: true, logo: '<svg/>', filters: 'Kolwezi', author: 'Édité par X', count: 2 });
  assert.equal(doc.pageOrientation, 'landscape');
  assert.equal(doc.content[0].columns[0].svg, '<svg/>', 'Logo VRSC en tête');
  const flat = JSON.stringify(doc.content);
  assert.match(flat, /Kolwezi/);
  assert.match(flat, /Édité par X/);
  const table = doc.content[3].table;
  assert.equal(table.body.length, 4, 'En-tête + 2 lignes + total');
  assert.equal(table.body[3][0].text, 'Total');
  assert.match(table.body[3][6].text, /1\s300,00/);
  assert.equal(table.body[1][1].alignment, 'left', 'Date alignée à gauche');
  assert.equal(table.body[1][6].alignment, 'right', 'Montant aligné à droite');
  assert.match(doc.footer(1, 3).stack[1].columns[0].text, /Document interne/);
  assert.equal(doc.footer(2, 3).stack[1].columns[2].text, 'Page 2 / 3');
  assert.equal(doc.header(1), null, 'Première page : bandeau complet, pas de rappel');
  assert.match(JSON.stringify(doc.header(2)), /Dépenses payées.*Kolwezi/, 'Pages suivantes : titre et filtres rappelés');

  // Filtres détaillés : chacun affiché avec son libellé ; sans filtre, c'est dit explicitement.
  const filtered = Exporter.executiveDocDefinition('Dépenses payées', data, { filterList: [{ label: 'Site', value: 'Kolwezi' }, { label: 'Recherche', value: 'gasoil' }],
    dateText: '20/12/2026 02:10', authorName: 'P. Mukendi' });
  const box = JSON.stringify(filtered.content[2]);
  assert.match(box, /FILTRES APPLIQUÉS/);
  assert.match(box, /Site : .*Kolwezi.*Recherche : .*gasoil/);
  assert.match(box, /Édité le 20\/12\/2026 02:10 · P\. Mukendi/);
  assert.match(JSON.stringify(Exporter.executiveDocDefinition('X', data, {}).content[2]), /Aucun filtre/);
  assert.equal(filtered.info.subject, 'Site : Kolwezi · Recherche : gasoil');
  assert.equal(Exporter.pdfSafe({ svg: 'a b' }).svg, 'a b', 'Logo SVG non retouché');
});

test('classeur exécutif : titre, contexte, en-tête figé en ligne 4, total en formule', () => {
  class Sheet {
    constructor() { this.rows = []; this.columnsList = []; this.merged = []; }
    addRow(values) {
      const row = { values, cells: {}, getCell(n) { return (this.cells[n] = this.cells[n] || {}); } };
      this.rows.push(row);
      (values || []).forEach((_, i) => { this.columnsList[i] = this.columnsList[i] || { width: undefined }; });
      return row;
    }
    getRow(n) { return this.rows[n - 1]; }
    mergeCells(...a) { this.merged.push(a); }
    get columns() { return this.columnsList; }
  }
  class Workbook { constructor() { this.sheets = []; } addWorksheet(name, opts) { const s = new Sheet(); s.opts = opts; this.sheets.push(s); return s; } }
  const defs = Tables.definitions(t, 'fr');
  const rows = [{ reference: 'DD-1', date: '2026-11-17', site: 'K', party: 'P', kind: 'expense', category: 'fuel', status: 'paid', amount: '10' },
    { reference: 'DD-2', date: '2026-11-18', site: 'K', party: 'P', kind: 'expense', category: 'fuel', status: 'paid', amount: '5' }];
  const data = Exporter.tableData(defs.drill_payments.columns, rows, 'fr');
  const sheet = Exporter.buildExecutiveWorkbook({ Workbook }, 'Dépenses payées', data, { filters: 'Kolwezi', subtitle: '2 lignes', totalLabel: 'Total' }).sheets[0];
  assert.match(sheet.rows[0].values[0], /^VRSC — Dépenses payées/);
  assert.match(sheet.rows[1].values[0], /Kolwezi · 2 lignes/);
  assert.equal(sheet.opts.views[0].ySplit, 4);
  assert.deepEqual(sheet.autoFilter.from, { row: 4, column: 1 });
  const total = sheet.rows[sheet.rows.length - 1].values;
  assert.equal(total[0], 'Total');
  assert.deepEqual(total[6], { formula: 'SUBTOTAL(9,G5:G6)', result: 15 });
});

test('lien de ligne fourni par le serveur : {!clé} conservé tel quel, jamais une autre origine', () => {
  assert.equal(Core.fillUrl('{!link}', { link: '/ETHAN%20VRSC/purchases/12' }), '/ETHAN%20VRSC/purchases/12');
  assert.equal(Core.fillUrl('{!link}', { link: '//evil.example/x' }), '#');
  assert.equal(Core.fillUrl('{!link}', { link: 'javascript:alert(1)' }), '#');
  assert.equal(Core.fillUrl('/x/{id}', { id: 'a/b' }), '/x/a%2Fb');
});

test('rapport de direction : une page A4 paysage, indicateurs, tableaux plafonnés, logo et pied de page', () => {
  const kpi = (label, tone, delta) => ({ label, value: '1 000,00 $', delta, tone, hint: 'h', series: [1, 3, 2, 5, 4, 6] });
  const rows = (n, cols) => Array.from({ length: n }, (_, i) => Array.from({ length: cols }, (_, c) => (c === 0 ? 'L' + i : String(c))));
  const payload = {
    title: 'Rapport de direction', subtitle: 'Année · Tous les sites', generated: 'Généré par X', confidential: 'Document interne',
    kpis: [kpi('A', 'good', '+5,0 %'), kpi('B', 'bad', '-3,0 %'), kpi('C', 'neutral', null), kpi('D', 'flat', null), kpi('E', 'flat', null), kpi('F', 'good', '+1,0 %'), kpi('G', 'flat', null)],
    sites: { title: 'Sites', headers: ['Site', 'Dispo', 'Coût', 'Payé', 'Stock', 'EDB'], rows: rows(12, 6).map((r) => r.concat(['good'])) },
    top: { title: 'Top', headers: ['#', 'Engin', 'Site', 'Coût'], rows: rows(9, 4), note: 'n' },
    trend: { title: 'Évolution', headers: ['Mois', 'E', 'P', 'C'], rows: rows(6, 4) },
    alerts: { title: 'Alertes', empty: 'Aucune', rows: Array.from({ length: 10 }, (_, i) => ['Alerte ' + i, 'warn']) },
    closing: { title: 'Clôtures', done: 3, expected: 8, text: '3 sur 8' }
  };
  const doc = Exporter.execReportDocDefinition(payload, '<svg/>');
  assert.equal(doc.pageOrientation, 'landscape');
  assert.equal(doc.pageSize, 'A4');
  assert.equal(doc.content[0].columns[0].svg, '<svg/>');
  assert.equal(doc.content[2].columns.length, 6, '6 indicateurs au plus');
  const left = doc.content[3].columns[0].stack;
  assert.equal(left[1].table.body.length, 9, 'En-tête + 8 sites au plus');
  assert.equal(left[4].table.body.length, 6, 'En-tête + 5 engins au plus');
  assert.equal(left[6].stack[1].table.body.length, 7, 'En-tête + 6 mois');
  assert.equal(doc.content[3].columns[1].stack[1].stack.length, 7, '7 alertes au plus');
  assert.match(doc.footer(1, 1).columns[0].text, /Document interne · Généré par X/);
  assert.equal(doc.footer(1, 1).columns[1].text, '1 / 1');
  const flat = JSON.stringify(doc.content);
  assert.match(flat, /\+5,0 %/);
  assert.match(flat, /"color":"#B42318"/, 'Variation défavorable en rouge');
  assert.match(flat, /polyline/, 'Mini-courbes');
  // Sans logo : repli texte, aucun nœud SVG.
  assert.equal(Exporter.execReportDocDefinition(payload, null).content[0].columns[0].text, 'VRSC');
});

test('classeur d’export : feuille Résumé (contexte, chiffres clés, répartitions) puis feuille Détails typée', async () => {
  const ExcelJS = require('../../public/assets/vendor/exceljs.min.js');
  Core.setCurrency('$');
  const defs = Tables.definitions(t, 'fr');
  const rows = [];
  for (let i = 1; i <= 8; i++) {
    rows.push({ reference: 'DD-' + i, date: '2026-11-1' + i + ' 10:00:00', site: i % 2 ? 'Kolwezi' : 'Likasi', party: 'Fournisseur ' + i, kind: 'expense', category: 'fuel',
      status: i < 7 ? 'paid' : 'approved', amount: String(100 * i) });
  }
  const data = Exporter.tableData(defs.drill_payments.columns, rows, 'fr');
  const meta = { filters: 'Kolwezi', subtitle: '8 lignes', authorName: 'P. Mukendi', date: new Date(Date.UTC(2026, 11, 20, 9, 30)),
    labels: { summary: 'Résumé', details: 'Détails', total: 'Total', breakdown: 'Répartition par' } };
  const wb = Exporter.buildDetailedWorkbook(ExcelJS, 'Dépenses payées', data, meta);
  assert.deepEqual(wb.worksheets.map((s) => s.name), ['Résumé', 'Détails']);

  const flat = [];
  wb.worksheets[0].eachRow((r) => flat.push(r.values.slice(1)));
  const find = (label) => flat.find((r) => r[0] === label);
  assert.equal(find('Lignes')[1], 8);
  assert.equal(find('Filtres')[1], 'Kolwezi');
  assert.equal(find('Auteur') === undefined && find('Par')[1], 'P. Mukendi');
  const amount = data.headers[6];
  assert.equal(find(amount)[1], 3600, 'Total du montant en chiffre clé');
  assert.ok(find('Répartition par site'), 'Répartition par colonne peu variée');
  assert.deepEqual(find('Kolwezi').slice(0, 4), ['Kolwezi', 4, 0.5, 1600]);
  assert.deepEqual(find('Likasi').slice(0, 4), ['Likasi', 4, 0.5, 2000]);
  assert.equal(flat.some((r) => String(r[0]).startsWith('Répartition par référence')), false, 'Pas de répartition sur une colonne à valeurs uniques');
  assert.match(flat[flat.length - 1][0].hyperlink, /Détails/);

  const detail = wb.worksheets[1];
  assert.equal(detail.getRow(4).getCell(1).value, data.headers[0]);
  assert.equal(detail.views[0].ySplit, 4);
  assert.deepEqual(detail.autoFilter.from, { row: 4, column: 1 });
  assert.equal(detail.getRow(5).getCell(7).value, 100);
  assert.match(detail.getRow(5).getCell(7).numFmt, /#,##0\.00/);
  assert.ok(detail.getRow(5).getCell(2).value instanceof Date, 'Date native');
  assert.deepEqual(detail.getRow(13).getCell(7).value, { formula: 'SUBTOTAL(9,G5:G12)', result: 3600 });
  assert.equal(detail.pageSetup.printTitlesRow, '4:4');
  const buffer = await wb.xlsx.writeBuffer();
  assert.ok(buffer.byteLength > 5000, 'Classeur écrit sans erreur');
});

test('colonnes sans type : montants, pourcentages et dates reconnus dans le texte, jamais les codes', () => {
  Core.setCurrency('$');
  assert.deepEqual(Exporter.inferCell('59 400,00 $', 'fr'), { type: 'money', v: 59400, fmt: '#,##0.00" $"' });
  assert.deepEqual(Exporter.inferCell('1,250.50 $', 'en'), { type: 'money', v: 1250.5, fmt: '#,##0.00" $"' });
  assert.deepEqual(Exporter.inferCell('46,7 %', 'fr'), { type: 'pct', v: 0.467, fmt: '0.0%' });
  assert.equal(Exporter.inferCell('17/11/2026', 'fr').v.toISOString(), '2026-11-17T00:00:00.000Z');
  assert.equal(Exporter.inferCell('31/02/2026', 'fr'), null, 'Date impossible');
  for (const text of ['EDB-2026-00126', '2026', '00126', 'Kolwezi', '12 $ env.']) assert.equal(Exporter.inferCell(text, 'fr'), null, text);

  const cols = [{ data: 'ref', title: 'N°' }, { data: 'amount', title: 'Estimation' }, { data: 'unit', title: 'Coût unitaire' }, { data: 'mixed', title: 'Divers' }];
  const cell = (c, row) => row[c.data];
  const original = Tables.cellText;
  Tables.cellText = cell;
  try {
    const data = Exporter.tableData(cols, [{ ref: 'A', amount: '100,00 $', unit: '10,00 $', mixed: '5,00 $' }, { ref: 'B', amount: '', unit: '2,50 $', mixed: 'n/a' }], 'fr');
    assert.deepEqual(data.types, [null, 'money', 'money', null]);
    assert.deepEqual(data.totals, [null, 100, null, null], 'Un coût unitaire ne se totalise pas ; une colonne mixte reste du texte');
    assert.deepEqual(data.cells[1][1], { v: null, fmt: null });
    assert.equal(data.cells[0][3], null);
  } finally { Tables.cellText = original; }
});

test('PDF : présenté en aperçu quand l’application fournit une fenêtre, téléchargé sinon', async () => {
  const calls = [];
  const pdfMake = { createPdf: (doc) => ({ download: (name) => calls.push(['download', name]), getBlob: (cb) => cb({ size: 10, doc }) }) };
  const data = Exporter.tableData(columns, rows);
  Exporter.exportPdf(pdfMake, 'Engins', data, {});
  assert.equal(calls[0][0], 'download');
  let shown = null;
  Exporter.setPdfPresenter((blob, filename, title) => blob.then((b) => { shown = { size: b.size, filename, title }; }));
  try {
    await Exporter.exportPdf(pdfMake, 'Engins', data, {});
    assert.equal(calls.length, 1, 'Plus de téléchargement direct');
    assert.equal(shown.title, 'Engins');
    assert.match(shown.filename, /^ethan-vrsc-engins-\d{8}\.pdf$/);
  } finally { Exporter.setPdfPresenter(null); }
});

test('edbDocDefinition : fiche EDB en A4 portrait, sections vides omises, tons et pied de page', () => {
  const payload = {
    reference: 'EDB-2026-00057', subject: 'Consommables atelier', kicker: 'État de besoins', status: 'Approuvé — exécution partielle', tone: 'warn',
    urgency: 'Urgente', meta: 'Chantier Kolwezi',
    steps: [{ label: 'Demande', sub: '02/06/2026', state: 'done' }, { label: 'Approbation', sub: '', state: 'done' },
      { label: 'Approvisionnement', sub: '4 / 18', state: 'current' }, { label: 'Exécuté', sub: '', state: 'todo' }],
    stats: [{ label: 'Estimation', value: '55,40 $' }, { label: 'Engagé', value: '—', off: true }],
    progress: { label: 'Quantité satisfaite', percent: 22 },
    details: [['Motif', 'Nettoyage'], ['Service', ''], ['Catégorie', 'Consommables']],
    sections: [
      { title: 'Lignes du besoin', right: [1], headers: ['Besoin', 'Reste'], rows: [['CHIF – Chiffons', { text: '14', tone: 'bad' }], ['GRAISSE', '']] },
      { title: 'Devis comparés', headers: ['Fournisseur'], rows: [] }
    ]
  };
  const doc = Exporter.edbDocDefinition(payload, { logo: null, dateText: '20/12/2026 10:00', authorName: 'Patrick', labels: { page: 'Page', endOfDocument: 'Fin du document' } });
  assert.equal(doc.pageOrientation, undefined);
  assert.equal(doc.info.title, 'EDB-2026-00057 — Consommables atelier');
  const flat = JSON.stringify(doc.content);
  assert.match(flat, /Lignes du besoin  \(2\)/);
  assert.doesNotMatch(flat, /Devis comparés/, 'section sans ligne : non imprimée');
  assert.doesNotMatch(flat, /Service/, 'détail vide : non imprimé');
  assert.match(flat, /"text":"14"[^}]*"color":"#B42318"/);
  assert.match(flat, /"text":"—"[^}]*"color":"#B6BDC7"/);
  assert.match(flat, /22 %/);
  assert.match(flat, /Urgente/);
  assert.equal(doc.header(1), null);
  assert.match(JSON.stringify(doc.header(2)), /EDB-2026-00057/);
  assert.match(JSON.stringify(doc.footer(1, 2)), /Page 1 \/ 2/);
  assert.match(JSON.stringify(doc.footer(1, 2)), /Patrick/);
});
