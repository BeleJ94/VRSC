'use strict';
const test = require('node:test');
const assert = require('node:assert');
const Exporter = require('../../public/assets/js/pm-export.js');

const SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>';

test('ajoute le bandeau VRSC en tête sans modifier le document d’origine', () => {
  const doc = { pageOrientation: 'landscape', pageMargins: [24, 28, 24, 34], content: [{ text: 'Liste' }] };
  const out = Exporter.brandDocument(doc, SVG);
  assert.strictEqual(doc.content.length, 1);
  assert.strictEqual(out.content.length, 2);
  assert.strictEqual(out.content[0].stack[0].columns[0].svg, SVG);
  assert.strictEqual(out.content[0].stack[1].canvas[0].x2, 794);
});

test('ne double pas le logo et respecte noBrand ou l’absence de logo', () => {
  const branded = { content: [{ columns: [{ svg: SVG }] }] };
  assert.strictEqual(Exporter.brandDocument(branded, SVG), branded);
  const opt = { noBrand: true, content: [] };
  assert.strictEqual(Exporter.brandDocument(opt, SVG), opt);
  const plain = { content: [] };
  assert.strictEqual(Exporter.brandDocument(plain, null), plain);
});

test('Excel : logo posé à droite du bandeau, version blanche sur fond foncé', () => {
  const placed = [];
  const sheet = (fill) => ({
    model: { merges: ['A1:D1'] }, columnCount: 6,
    rows: { 1: { height: 24 } },
    getRow(n) { return this.rows[n]; },
    getCell() { return { fill }; },
    getColumn() { return { width: 20 }; },
    addImage(id, pos) { placed.push({ id, pos }); }
  });
  const images = [];
  const wb = {
    worksheets: [sheet(null), sheet({ fgColor: { argb: 'FF1F4E79' } })],
    addImage(img) { images.push(img); return images.length - 1; }
  };
  Exporter.brandWorkbook(wb, { color: 'C', white: 'W', ratio: 3.2 });
  assert.deepStrictEqual(images.map((i) => i.base64), ['C', 'W']);
  assert.strictEqual(wb.worksheets[0].rows[1].height, 30);
  assert.ok(placed[0].pos.tl.col > 2 && placed[0].pos.tl.col < 4, 'ancré dans la dernière colonne du bandeau (D)');
  assert.strictEqual(placed[1].id, 1);
  const none = { worksheets: [] };
  assert.strictEqual(Exporter.brandWorkbook(none, null), none);
});

test('fiche engin PDF : en-tête, indicateurs, sections et coûts selon les droits', () => {
  const block = (headers, rows) => ({ headers, rows });
  const p = {
    title: 'FICHE ENGIN', code: 'KOL-ADT-02', name: 'Tombereau', subtitle: 'Volvo', generated: 'Généré', confidential: 'Interne', filename: 'f', currency: '$',
    labels: { identity: 'Caractéristiques', kpis: 'KPI', cost_kinds: 'Coûts par nature', months: 'Mensuel', work_orders: 'OT', preventive: 'Préventif', documents: 'Documents', history: 'Historique', none: 'Aucun', total: 'Total' },
    identity: [['Code', 'KOL-ADT-02']],
    kpis: [{ label: 'Statut', value: 'Disponible', hint: '' }, { label: 'Coût', value: '10 $', hint: '' }],
    show_costs: true,
    cost_kinds: { headers: ['Nature', 'Montant', 'Part'], rows: [['Carburant', 80, 80], ['Pièces', 20, 20]], total: 100 },
    months: block(['Mois', 'Montant', 'L'], [['2026-10', 40, 10], ['2026-11', 60, 12]]),
    work_orders: block(['Réf', 'Intitulé', 'Type', 'Statut', 'Signalé', 'Clôturé', 'Coût'], [['OT-1', 'Fuite', 'Correctif', 'Ouvert', '2026-11-01', '', 12.5]]),
    preventive: block(['Intitulé', 'Périodicité', 'Prochaine', 'Actif'], []),
    documents: block(['Doc', 'Réf', 'Échéance', 'Statut'], [['Assurance', 'POL', '28/10/2026', 'Expiré', 'bad']]),
    history: block(['Date', 'De', 'Vers', 'Motif', 'Par'], [])
  };
  const doc = Exporter.equipmentReportDocDefinition(p, '<svg/>', 'fr');
  const flat = JSON.stringify(doc.content);
  assert.strictEqual(doc.content[0].columns[0].svg, '<svg/>');
  assert.match(flat, /KOL-ADT-02 — Tombereau/);
  assert.match(flat, /COÛTS PAR NATURE/);
  assert.match(flat, /OT-1/);
  assert.match(flat, /#B42318/, 'Document expiré en rouge');
  assert.strictEqual(doc.footer(1, 2).columns[1].text, '1 / 2');
  const noCost = JSON.stringify(Exporter.equipmentReportDocDefinition({ ...p, show_costs: false }, null, 'fr').content);
  assert.doesNotMatch(noCost, /COÛTS PAR NATURE/);
  assert.match(noCost, /PRÉVENTIF/);
});

test('Fiche générique (article) : PDF et classeur à partir de la même description', () => {
  const p = {
    title: 'Fiche article', code: 'FLT-AIR', name: 'Filtre à air', subtitle: 'Filtre · 62,00 $ / u', currency: '$', generated: 'Généré le 22/12/2026', confidential: 'Document interne', filename: 'fiche-article-FLT-AIR-20261222',
    labels: { summary: 'Synthèse', kpis: 'Chiffres clés', identity: 'Article', none: 'Aucun élément', total: 'Total' },
    kpis: [{ label: 'Stock total', value: '60 u', hint: '4 magasin(s)' }],
    identity: [['Référence', 'FLT-AIR'], ['Unité', 'u'], ['Type', 'Filtre']],
    sections: [
      { title: 'Stock par site', headers: ['Site', 'Quantité', 'Valeur'], formats: [null, 'qty', 'money'], rows: [['Kolwezi', 7, 435.6], ['Likasi', 13, null]], widths: [30, 12, 16], totals: [1, 2] },
      { title: 'Mouvements', headers: ['Date', 'Type', 'Quantité'], formats: ['datetime', null, 'delta'], rows: [['2026-11-11 10:00:00', 'Sortie', -2], ['2026-06-22 11:21:00', 'Réception', 16]], landscape: true },
      { title: 'Compatibilité', headers: ['Marque', 'Modèle'], formats: [null, null], rows: [] },
      { title: 'Par mois', headers: ['Famille', '10/2026', '11/2026', 'Var.', 'Part'], formats: [null, 'money', 'money', 'trend', 'pct'], rows: [['Pièce', 100, 173, 0.73, 0.6], ['Pneu', 200, 100, -0.5, 0.4], ['Filtre', 0, 5, null, 0]], footer: ['Total', 300, 278, -0.0733, null] }
    ]
  };
  const wide = Exporter.sheetDocDefinition({ ...p, landscape: true }, null, 'fr');
  assert.strictEqual(wide.pageOrientation, 'landscape');
  const trend = wide.content[wide.content.length - 1].stack[1].table.body;
  assert.deepStrictEqual([trend[1][3].columns[1].text, trend[1][3].columns[1].color, trend[2][3].columns[1].color, trend[3][3].text], ['73 %', '#B42318', '#1E7A4C', '—'], 'hausse rouge, baisse verte, sans base : tiret');
  assert.strictEqual(trend[1][4].text, '60 %');
  assert.deepStrictEqual([trend.length, trend[4][0].text, trend[4][1].bold, trend[4][4].text], [5, 'Total', true, ''], 'ligne de total fournie');
  const doc = Exporter.sheetDocDefinition(p, '<svg/>', 'fr');
  assert.strictEqual(doc.pageOrientation, 'portrait');
  const flat = JSON.stringify(doc.content);
  assert.strictEqual(doc.content[0].columns[0].svg, '<svg/>');
  assert.match(flat, /FLT-AIR — Filtre à air/);
  assert.match(flat, /STOCK PAR SITE/);
  assert.match(flat, /−2/, 'sortie signée');
  assert.match(flat, /\+16/, 'entrée signée');
  assert.match(flat, /#B42318/, 'sortie en rouge');
  assert.match(flat, /Aucun élément/, 'section vide signalée');
  assert.strictEqual(doc.footer(2, 3).columns[1].text, '2 / 3');

  const ExcelJS = require('../../public/assets/vendor/exceljs.min.js');
  const wb = Exporter.buildSheetWorkbook(ExcelJS, p);
  assert.deepStrictEqual(wb.worksheets.map((w) => w.name), ['Synthèse', 'Stock par site', 'Mouvements', 'Compatibilité', 'Par mois']);
  const monthly = wb.getWorksheet('Par mois');
  assert.deepStrictEqual([monthly.getCell('D5').value, monthly.getCell('D5').numFmt, monthly.getCell('E5').numFmt, monthly.getCell('D7').value], [0.73, '[Red]"▲" 0%;[Color10]"▼" 0%;"=" 0%', '0%', null], 'variation : nombre au format pourcentage coloré');
  assert.deepStrictEqual([monthly.getCell('A8').value, monthly.getCell('B8').value.formula, monthly.getCell('D8').value, monthly.getCell('B8').font.bold], ['Total', 'SUM(B5:B7)', -0.0733, true]);
  const summary = wb.getWorksheet('Synthèse');
  assert.strictEqual(summary.getCell('A5').value, '60 u', 'carte de chiffre clé');
  assert.strictEqual(summary.getCell('B9').value, 'FLT-AIR');
  assert.strictEqual(summary.getCell('A14').value.hyperlink, "#'Stock par site'!A1", 'sommaire cliquable');
  assert.strictEqual(summary.getCell('B15').value, 2);
  const stock = wb.getWorksheet('Stock par site');
  assert.strictEqual(stock.getCell('B5').value, 7);
  assert.strictEqual(stock.getCell('C5').numFmt, '#,##0.00 "$"');
  assert.strictEqual(stock.getCell('C6').value, null, 'valeur absente : cellule vide');
  assert.strictEqual(stock.getCell('B7').value.formula, 'SUM(B5:B6)');
  assert.strictEqual(stock.getCell('A7').value, 'Total');
  const moves = wb.getWorksheet('Mouvements');
  assert.ok(moves.getCell('A5').value instanceof Date, 'date native');
  assert.strictEqual(moves.getCell('C5').value, -2);
  assert.strictEqual(moves.pageSetup.orientation, 'landscape');
  assert.strictEqual(wb.getWorksheet('Compatibilité').getCell('A5').value, 'Aucun élément');
});
