/*
 * Exports Excel (ExcelJS) et PDF (pdfmake). Les constructions de documents sont pures
 * (testées sous Node) ; seules exportExcel/exportPdf touchent au navigateur.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory(require('./pm-core.js'), require('./pm-tables.js'));
  } else {
    root.PMExport = factory(root.PMCore, root.PMTables);
  }
})(typeof self !== 'undefined' ? self : this, function (Core, Tables) {
  'use strict';

  var ACCENT = '#1F4E79';

  /**
   * { headers, body, cells } à partir des colonnes et des lignes JSON.
   * body : textes affichés (PDF) ; cells : valeurs natives pour Excel ({v, fmt} ou null = texte).
   */
  /**
   * Valeur native lue dans un texte déjà formaté (colonnes sans type déclaré) : montant dans la devise,
   * pourcentage ou date. null si le texte n'en est pas un — il reste alors du texte.
   */
  function inferCell(text, locale) {
    var s = String(text === null || text === undefined ? '' : text).replace(/[   ]/g, ' ').trim();
    if (s === '') return null;
    var number = function (raw) {
      var n = locale === 'en' ? raw.replace(/[ ,]/g, '') : raw.replace(/ /g, '').replace(',', '.');
      return /^-?\d+(\.\d+)?$/.test(n) ? Number(n) : NaN;
    };
    var currency = Core.currency();
    if (currency && s.length > currency.length && s.slice(-currency.length) === currency) {
      var amount = number(s.slice(0, -currency.length).trim());
      return isFinite(amount) ? { type: 'money', v: amount, fmt: '#,##0.00" ' + currency.replace(/"/g, '') + '"' } : null;
    }
    if (s.slice(-1) === '%') {
      var pct = number(s.slice(0, -1).trim());
      return isFinite(pct) ? { type: 'pct', v: pct / 100, fmt: Math.round(pct) === pct ? '0%' : '0.0%' } : null;
    }
    var d = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(s) || null;
    var iso = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s);
    if (d || iso) {
      var parts = d ? [Number(d[3]), Number(d[2]), Number(d[1])] : [Number(iso[1]), Number(iso[2]), Number(iso[3])];
      var date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
      return date.getUTCMonth() === parts[1] - 1 ? { type: 'date', v: date, fmt: locale === 'en' ? 'yyyy-mm-dd' : 'dd/mm/yyyy' } : null;
    }
    return null;
  }

  /**
   * Complète les colonnes sans type : si toutes leurs valeurs renseignées sont des montants, des pourcentages ou des dates,
   * la colonne devient native (cellules Excel typées, alignement à droite dans le PDF). Les montants sont totalisés.
   */
  function inferColumns(data, locale) {
    data.headers.forEach(function (_, c) {
      if (data.types[c] || !data.body.length) return;
      var kind = null;
      var cells = [];
      for (var i = 0; i < data.body.length; i++) {
        var text = data.body[i][c];
        if (text === '' || text === null || text === undefined) { cells.push({ v: null, fmt: null }); continue; }
        var cell = inferCell(text, locale);
        if (!cell || (kind && cell.type !== kind)) return;
        kind = cell.type;
        cells.push({ v: cell.v, fmt: cell.fmt });
      }
      if (!kind) return;
      data.types[c] = kind;
      data.numeric[c] = kind !== 'date';
      cells.forEach(function (cell, i) { data.cells[i][c] = cell; });
      // Un montant se totalise, sauf un prix ou un coût unitaire, un taux ou une moyenne.
      if (kind === 'money' && !/unit|prix|price|taux|rate|moyen|average|avg/i.test(String(data.headers[c]))) {
        var sum = cells.reduce(function (s, cell) { return s + (cell.v || 0); }, 0);
        data.totals[c] = Math.round(sum * 100) / 100;
        data.totalsText[c] = Core.formatMoney(sum, locale);
      }
    });
    return data;
  }

  function tableData(columns, rows, locale) {
    return inferColumns(rawTableData(columns, rows, locale), locale || 'fr');
  }

  function rawTableData(columns, rows, locale) {
    return {
      headers: columns.map(function (c) { return c.title; }),
      body: rows.map(function (row) {
        return columns.map(function (c) { return Tables.cellText(c, row); });
      }),
      cells: rows.map(function (row) {
        return columns.map(function (c) { return Tables.cellValue(c, row, locale); });
      }),
      numeric: columns.map(function (c) { return !!c.xl; }),
      types: columns.map(function (c) { return c.xl ? c.xl.type : null; }),
      totals: columns.map(function (c) {
        if (!c.xl || !c.xl.total) return null;
        return rows.reduce(function (sum, row) { var n = Number(row[c.data]); return sum + (isFinite(n) ? n : 0); }, 0);
      }),
      totalsText: columns.map(function (c) {
        if (!c.xl || !c.xl.total) return null;
        var sum = rows.reduce(function (s, row) { var n = Number(row[c.data]); return s + (isFinite(n) ? n : 0); }, 0);
        return Core.formatMoney(sum, locale);
      })
    };
  }

  /** Classeur ExcelJS : en-tête à la couleur d'accent, filtre auto, volets figés, largeurs ajustées. */
  function buildWorkbook(ExcelJS, title, data, meta) {
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    wb.created = meta && meta.date ? meta.date : new Date();
    var cols = Math.max(1, data.headers.length);
    var sheet = wb.addWorksheet(String(title).slice(0, 31) || 'Export', {
      views: [{ state: 'frozen', ySplit: 4 }],
      pageSetup: { orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9 }
    });
    // Bandeau : titre (logo VRSC à droite, voir brandWorkbook), date et nombre de lignes.
    sheet.addRow([String(title)]);
    sheet.getRow(1).font = { bold: true, size: 15, color: { argb: 'FF0D5487' } };
    sheet.getRow(1).height = 30;
    var created = wb.created instanceof Date ? wb.created : new Date();
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    sheet.addRow(['ETHAN VRSC · ' + pad(created.getDate()) + '/' + pad(created.getMonth() + 1) + '/' + created.getFullYear() + ' · ' + data.body.length]);
    sheet.getRow(2).font = { size: 9, color: { argb: 'FF5B6573' } };
    sheet.addRow([]);
    if (sheet.mergeCells && cols > 1) {
      sheet.mergeCells(1, 1, 1, cols);
      sheet.mergeCells(2, 1, 2, cols);
    }
    sheet.addRow(data.headers);
    data.body.forEach(function (r, i) {
      var row = sheet.addRow(r.map(function (text, c) {
        var native = data.cells && data.cells[i][c];
        return native ? native.v : text;
      }));
      (data.cells ? data.cells[i] : []).forEach(function (native, c) {
        if (!native) return;
        var cell = row.getCell(c + 1);
        if (native.fmt) cell.numFmt = native.fmt;
        cell.alignment = { horizontal: 'right' };
      });
    });
    var header = sheet.getRow(4);
    header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF1F4E79' } };
    header.alignment = { vertical: 'middle' };
    sheet.autoFilter = { from: { row: 4, column: 1 }, to: { row: 4, column: cols } };
    sheet.columns.forEach(function (col, i) {
      var max = String(data.headers[i] || '').length;
      data.body.forEach(function (r) { max = Math.max(max, String(r[i] || '').length); });
      col.width = Math.min(60, Math.max(10, max + 2));
    });
    return wb;
  }

  function pdfStyles() {
    return {
      title: { fontSize: 15, bold: true, color: ACCENT, margin: [0, 0, 0, 4] },
      meta: { fontSize: 8, color: '#5B6573', margin: [0, 0, 0, 10] },
      th: { bold: true, color: '#FFFFFF', fillColor: ACCENT, fontSize: 8 },
      h2: { fontSize: 11, bold: true, color: ACCENT, margin: [0, 12, 0, 6] },
      label: { color: '#5B6573' }
    };
  }

  /** Document pdfmake : tableau paysage avec en-tête répété et pagination. */
  function listDocDefinition(title, data, meta) {
    var widths = data.headers.map(function () { return '*'; });
    return {
      pageOrientation: 'landscape',
      pageSize: 'A4',
      pageMargins: [28, 32, 28, 36],
      defaultStyle: { fontSize: 8 },
      styles: pdfStyles(),
      footer: function (current, count) {
        return { text: current + ' / ' + count, alignment: 'right', fontSize: 7, color: '#5B6573', margin: [0, 8, 28, 0] };
      },
      content: [
        { text: title, style: 'title' },
        { text: (meta && meta.subtitle) || '', style: 'meta' },
        {
          table: {
            headerRows: 1,
            widths: widths,
            body: [data.headers.map(function (h) { return { text: h, style: 'th' }; })].concat(data.body)
          },
          layout: {
            hLineColor: function () { return '#DDE1E6'; },
            vLineWidth: function () { return 0; },
            fillColor: function (rowIndex) { return rowIndex > 0 && rowIndex % 2 === 0 ? '#F5F6F8' : null; }
          }
        }
      ]
    };
  }

  /**
   * Classeur « exécutif » (fenêtres de détail des tableaux de bord) : titre, contexte (filtres, nombre de lignes,
   * date, auteur), en-tête figé avec filtre, valeurs natives, ligne de totaux en formules.
   */
  function buildExecutiveWorkbook(ExcelJS, title, data, meta) {
    meta = meta || {};
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    wb.created = meta.date || new Date();
    var cols = Math.max(1, data.headers.length);
    var sheet = wb.addWorksheet(String(title).slice(0, 31) || 'Export', {
      views: [{ state: 'frozen', ySplit: 4 }],
      pageSetup: { orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9 }
    });
    sheet.addRow(['VRSC — ' + title]);
    sheet.getRow(1).font = { bold: true, size: 15, color: { argb: 'FF0D5487' } };
    sheet.getRow(1).height = 30;
    sheet.addRow([[meta.filters, meta.subtitle, meta.author].filter(Boolean).join(' · ')]);
    sheet.getRow(2).font = { size: 9, color: { argb: 'FF5B6573' } };
    sheet.addRow([]);
    if (sheet.mergeCells) {
      sheet.mergeCells(1, 1, 1, cols);
      sheet.mergeCells(2, 1, 2, cols);
    }
    var header = sheet.addRow(data.headers);
    header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF0D5487' } };
    header.alignment = { vertical: 'middle', wrapText: true };
    header.height = 22;
    data.body.forEach(function (r, i) {
      var row = sheet.addRow(r.map(function (text, c) {
        var native = data.cells && data.cells[i][c];
        return native ? native.v : text;
      }));
      (data.cells ? data.cells[i] : []).forEach(function (native, c) {
        if (!native) return;
        var cell = row.getCell(c + 1);
        if (native.fmt) cell.numFmt = native.fmt;
        cell.alignment = { horizontal: 'right' };
      });
      if (i % 2 === 1) row.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F7FA' } };
    });
    var first = 5;
    var last = 4 + data.body.length;
    if ((data.totals || []).some(function (v) { return v !== null; }) && data.body.length) {
      var values = data.headers.map(function (_, c) {
        if (c === 0) return meta.totalLabel || 'Total';
        if (data.totals[c] === null) return '';
        var letter = columnLetter(c + 1);
        return { formula: 'SUBTOTAL(9,' + letter + first + ':' + letter + last + ')', result: data.totals[c] };
      });
      var totals = sheet.addRow(values);
      totals.font = { bold: true };
      totals.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEF4' } };
      data.totals.forEach(function (v, c) {
        if (v === null) return;
        var cell = totals.getCell(c + 1);
        var fmt = data.cells && data.cells[0] && data.cells[0][c] ? data.cells[0][c].fmt : null;
        if (fmt) cell.numFmt = fmt;
        cell.alignment = { horizontal: 'right' };
      });
    }
    sheet.autoFilter = { from: { row: 4, column: 1 }, to: { row: 4, column: cols } };
    sheet.columns.forEach(function (col, i) {
      var max = String(data.headers[i] || '').length;
      data.body.forEach(function (r) { max = Math.max(max, String(r[i] || '').length); });
      col.width = Math.min(48, Math.max(10, max + 2));
    });
    return wb;
  }

  // --- Classeur à deux feuilles : « Résumé » (contexte, totaux, répartitions) puis « Détails » -------------

  var XL = { navy: 'FF0D5487', grey: 'FF5B6573', line: 'FFDDE1E6', zebra: 'FFF5F7FA', band: 'FFE8EEF4', orange: 'FFF5A369', white: 'FFFFFFFF' };
  function xlFill(argb) { return { type: 'pattern', pattern: 'solid', fgColor: { argb: argb } }; }
  function isNumericType(type) { return !!type && type !== 'date' && type !== 'datetime'; }

  /** Format Excel d'une colonne : celui de sa première valeur renseignée. */
  function columnFormat(data, c) {
    for (var i = 0; i < (data.cells || []).length; i++) {
      var cell = data.cells[i][c];
      if (cell && cell.fmt && cell.v !== null) return cell.fmt;
    }
    return null;
  }

  /**
   * Synthèse d'un tableau : colonnes sommées (celles qui portent un total) et répartitions par colonne de texte
   * peu variée (statut, site, catégorie…) — nombre de lignes, part et sommes par valeur. Trois répartitions au plus.
   */
  function summarize(data, meta) {
    var rows = data.body.length;
    var types = data.types || [];
    var sumCols = [];
    (data.totals || []).forEach(function (v, c) { if (v !== null && sumCols.length < 4) sumCols.push(c); });
    var dims = [];
    if (rows >= 4 && !(meta && meta.breakdown === false)) {
      data.headers.forEach(function (header, c) {
        if (types[c] || !header) return;
        var groups = {};
        var order = [];
        data.body.forEach(function (r, i) {
          var label = String(r[c] === null || r[c] === undefined ? '' : r[c]).trim() || '—';
          if (!groups[label]) { groups[label] = { label: label, count: 0, sums: sumCols.map(function () { return 0; }) }; order.push(label); }
          groups[label].count++;
          sumCols.forEach(function (sc, k) {
            var cell = data.cells && data.cells[i][sc];
            if (cell && typeof cell.v === 'number' && isFinite(cell.v)) groups[label].sums[k] += cell.v;
          });
        });
        if (order.length < 2 || order.length > 15 || order.length > rows / 2) return;
        order.forEach(function (k) { groups[k].sums = groups[k].sums.map(function (v) { return Math.round(v * 100) / 100; }); });
        var list = order.map(function (k) { return groups[k]; }).sort(function (a, b) { return (b.sums[0] || 0) - (a.sums[0] || 0) || b.count - a.count; });
        dims.push({ col: c, header: header, groups: list });
      });
      // Trois au plus : les colonnes les moins variées (statut, urgence, site), présentées dans l'ordre du tableau.
      dims = dims.slice().sort(function (a, b) { return a.groups.length - b.groups.length || a.col - b.col; }).slice(0, 3)
        .sort(function (a, b) { return a.col - b.col; });
    }
    return { rows: rows, sumCols: sumCols, dims: dims };
  }

  /** Feuille « Détails » : bandeau, en-tête figé et filtrable, valeurs natives formatées, zébrures, total en formule, mise en page d'impression. */
  function fillDetailSheet(sheet, title, data, meta) {
    var L = meta.labels || {};
    var cols = Math.max(1, data.headers.length);
    var types = data.types || [];
    sheet.addRow([title]);
    sheet.getRow(1).font = { bold: true, size: 14, color: { argb: XL.navy } };
    sheet.getRow(1).height = 30;
    sheet.getRow(1).alignment = { vertical: 'middle' };
    sheet.addRow([[meta.filters, meta.subtitle, meta.author].filter(Boolean).join(' · ')]);
    sheet.getRow(2).font = { size: 9, color: { argb: XL.grey } };
    sheet.addRow([]);
    if (cols > 1) { sheet.mergeCells(1, 1, 1, cols); sheet.mergeCells(2, 1, 2, cols); }
    var header = sheet.addRow(data.headers);
    header.height = 24;
    for (var h = 1; h <= cols; h++) {
      var hc = header.getCell(h);
      hc.font = { bold: true, size: 9, color: { argb: XL.white } };
      hc.fill = xlFill(XL.navy);
      hc.alignment = { vertical: 'middle', wrapText: true, horizontal: isNumericType(types[h - 1]) ? 'right' : 'left' };
      hc.border = { bottom: { style: 'medium', color: { argb: XL.orange } } };
    }
    data.body.forEach(function (r, i) {
      var row = sheet.addRow(r.map(function (text, c) {
        var native = data.cells && data.cells[i][c];
        return native ? native.v : text;
      }));
      for (var c = 1; c <= cols; c++) {
        var cell = row.getCell(c);
        var native = data.cells && data.cells[i][c - 1];
        cell.font = { size: 9 };
        cell.border = { bottom: { style: 'hair', color: { argb: XL.line } } };
        if (native) {
          if (native.fmt) cell.numFmt = native.fmt;
          cell.alignment = { vertical: 'top', horizontal: isNumericType(types[c - 1]) ? 'right' : 'center' };
        } else {
          cell.alignment = { vertical: 'top', wrapText: String(r[c - 1] || '').length > 48 };
        }
        if (i % 2 === 1) cell.fill = xlFill(XL.zebra);
      }
    });
    var first = 5;
    var last = 4 + data.body.length;
    if ((data.totals || []).some(function (v) { return v !== null; }) && data.body.length) {
      var totals = sheet.addRow(data.headers.map(function (_, c) {
        if (data.totals[c] !== null) {
          var letter = columnLetter(c + 1);
          return { formula: 'SUBTOTAL(9,' + letter + first + ':' + letter + last + ')', result: data.totals[c] };
        }
        return c === 0 ? (L.total || meta.totalLabel || 'Total') : '';
      }));
      for (var t = 1; t <= cols; t++) {
        var tc = totals.getCell(t);
        tc.font = { bold: true, size: 9, color: { argb: XL.navy } };
        tc.fill = xlFill(XL.band);
        tc.border = { top: { style: 'thin', color: { argb: XL.navy } } };
        if (data.totals[t - 1] !== null) {
          var fmt = columnFormat(data, t - 1);
          if (fmt) tc.numFmt = fmt;
          tc.alignment = { horizontal: 'right' };
        }
      }
    }
    sheet.autoFilter = { from: { row: 4, column: 1 }, to: { row: 4, column: cols } };
    data.headers.forEach(function (headerText, i) {
      var max = Math.min(String(headerText || '').length, 22);
      data.body.forEach(function (r) { max = Math.max(max, String(r[i] === null || r[i] === undefined ? '' : r[i]).length); });
      var floor = types[i] === 'money' ? 14 : (types[i] === 'date' ? 12 : (types[i] === 'datetime' ? 17 : 9));
      sheet.getColumn(i + 1).width = Math.min(50, Math.max(floor, max + 3));
    });
    sheet.pageSetup.printTitlesRow = '4:4';
    sheet.headerFooter.oddFooter = '&L&8ETHAN VRSC · VRSC SARL — ' + (meta.confidential || 'Document interne') + '&R&8&P / &N';
  }

  /** Feuille « Résumé » : titre, contexte de l'export, totaux, répartitions par valeur, lien vers le détail. */
  function fillSummarySheet(sheet, title, data, meta, summary, detailName) {
    var L = meta.labels || {};
    var widths = [38, 14, 12].concat(summary.sumCols.map(function () { return 20; }));
    if (widths.length < 4) widths.push(20);
    widths.forEach(function (w, i) { sheet.getColumn(i + 1).width = w; });
    var width = widths.length;
    sheet.addRow([title]);
    sheet.mergeCells(1, 1, 1, width);
    sheet.getRow(1).font = { bold: true, size: 16, color: { argb: XL.navy } };
    sheet.getRow(1).height = 34;
    sheet.getRow(1).alignment = { vertical: 'middle' };
    sheet.addRow(['ETHAN VRSC · VRSC SARL — ' + (meta.confidential || 'Document interne')]);
    sheet.mergeCells(2, 1, 2, width);
    sheet.getRow(2).font = { size: 9, color: { argb: XL.grey } };
    for (var b = 1; b <= width; b++) sheet.getRow(2).getCell(b).border = { bottom: { style: 'medium', color: { argb: b === 1 ? XL.orange : XL.navy } } };
    sheet.addRow([]);

    var section = function (text) {
      var row = sheet.addRow([text]);
      sheet.mergeCells(row.number, 1, row.number, width);
      row.height = 20;
      row.getCell(1).font = { bold: true, size: 10, color: { argb: XL.navy } };
      row.getCell(1).fill = xlFill(XL.band);
      row.getCell(1).alignment = { vertical: 'middle' };
      return row;
    };
    var pair = function (label, value, fmt, strong) {
      var row = sheet.addRow([label, value]);
      row.getCell(1).font = { size: 9, color: { argb: XL.grey } };
      row.getCell(2).font = { size: strong ? 12 : 10, bold: !!strong, color: { argb: strong ? XL.navy : 'FF1D2733' } };
      row.getCell(2).alignment = { horizontal: 'left', wrapText: typeof value === 'string' && value.length > 60 };
      if (fmt) row.getCell(2).numFmt = fmt;
      if (typeof value === 'string' && value.length > 14) sheet.mergeCells(row.number, 2, row.number, width);
      return row;
    };

    section(L.context || 'Contexte');
    pair(L.generated || 'Édité le', meta.date || new Date(), meta.locale === 'en' ? 'yyyy-mm-dd hh:mm' : 'dd/mm/yyyy hh:mm');
    if (meta.authorName || meta.author) pair(L.author || 'Par', meta.authorName || meta.author);
    var filterList = (meta.filterList || []).filter(function (x) { return x && x.value; });
    if (filterList.length) {
      filterList.forEach(function (x) { pair((L.filterPrefix || 'Filtre') + ' — ' + x.label, String(x.value)); });
    } else {
      pair(L.filters || 'Filtres', meta.filters || L.noFilter || 'Aucun filtre');
    }
    if (meta.subtitle) pair(L.source || 'Périmètre', meta.subtitle);
    sheet.addRow([]);

    section(L.keyFigures || 'Chiffres clés');
    pair(L.rows || meta.countLabel || 'Lignes', meta.count !== undefined ? Number(meta.count) : summary.rows, '#,##0', true);
    summary.sumCols.forEach(function (c) { pair(data.headers[c], data.totals[c], columnFormat(data, c) || '#,##0.00', true); });

    summary.dims.forEach(function (dim) {
      sheet.addRow([]);
      section((L.breakdown || 'Répartition par') + ' ' + String(dim.header).toLowerCase());
      var head = sheet.addRow([dim.header, L.count || 'Nombre', L.share || 'Part'].concat(summary.sumCols.map(function (c) { return data.headers[c]; })));
      for (var h = 1; h <= 3 + summary.sumCols.length; h++) {
        var hc = head.getCell(h);
        hc.font = { bold: true, size: 9, color: { argb: XL.white } };
        hc.fill = xlFill(XL.navy);
        hc.alignment = { horizontal: h === 1 ? 'left' : 'right', vertical: 'middle' };
      }
      var start = head.number + 1;
      dim.groups.forEach(function (g, i) {
        var row = sheet.addRow([g.label, g.count, summary.rows ? g.count / summary.rows : 0].concat(g.sums));
        row.getCell(1).font = { size: 9 };
        row.getCell(2).numFmt = '#,##0';
        row.getCell(3).numFmt = '0.0%';
        summary.sumCols.forEach(function (c, k) { row.getCell(4 + k).numFmt = columnFormat(data, c) || '#,##0.00'; });
        for (var x = 1; x <= 3 + summary.sumCols.length; x++) {
          if (x > 1) { row.getCell(x).alignment = { horizontal: 'right' }; row.getCell(x).font = { size: 9 }; }
          row.getCell(x).border = { bottom: { style: 'hair', color: { argb: XL.line } } };
          if (i % 2 === 1) row.getCell(x).fill = xlFill(XL.zebra);
        }
      });
      var end = start + dim.groups.length - 1;
      var total = sheet.addRow([L.total || meta.totalLabel || 'Total', { formula: 'SUM(B' + start + ':B' + end + ')', result: summary.rows }, 1]
        .concat(summary.sumCols.map(function (c, k) {
          var letter = columnLetter(4 + k);
          return { formula: 'SUM(' + letter + start + ':' + letter + end + ')', result: Math.round(dim.groups.reduce(function (s, g) { return s + g.sums[k]; }, 0) * 100) / 100 };
        })));
      total.getCell(2).numFmt = '#,##0';
      total.getCell(3).numFmt = '0.0%';
      for (var y = 1; y <= 3 + summary.sumCols.length; y++) {
        total.getCell(y).font = { bold: true, size: 9, color: { argb: XL.navy } };
        total.getCell(y).fill = xlFill(XL.band);
        total.getCell(y).border = { top: { style: 'thin', color: { argb: XL.navy } } };
        if (y > 1) total.getCell(y).alignment = { horizontal: 'right' };
        if (y > 3) total.getCell(y).numFmt = columnFormat(data, summary.sumCols[y - 4]) || '#,##0.00';
      }
    });

    sheet.addRow([]);
    var link = sheet.addRow([{ text: (L.seeDetails || 'Voir le détail des lignes') + ' →', hyperlink: "#'" + detailName.replace(/'/g, "''") + "'!A4" }]);
    link.getCell(1).font = { size: 10, underline: true, color: { argb: XL.navy } };
    sheet.headerFooter.oddFooter = '&L&8ETHAN VRSC · VRSC SARL&R&8&P / &N';
  }

  /**
   * Classeur d'export d'une liste : feuille « Résumé » (contexte, chiffres clés, répartitions) puis feuille « Détails »
   * (toutes les lignes, valeurs natives). Remplace les classeurs à une seule feuille pour tous les exports de listes.
   */
  function buildDetailedWorkbook(ExcelJS, title, data, meta) {
    meta = meta || {};
    var L = meta.labels || {};
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    wb.created = meta.date || new Date();
    var page = { orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9, margins: { left: 0.4, right: 0.4, top: 0.5, bottom: 0.6, header: 0.3, footer: 0.3 } };
    var summaryName = sheetName(L.summary || 'Résumé');
    var detailName = sheetName(L.details || 'Détails');
    var summarySheet = wb.addWorksheet(summaryName, { views: [{ showGridLines: false }], pageSetup: { orientation: 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9 }, properties: { tabColor: { argb: XL.orange } } });
    var detailSheet = wb.addWorksheet(detailName, { views: [{ state: 'frozen', ySplit: 4, xSplit: 1, showGridLines: false }], pageSetup: page, properties: { tabColor: { argb: XL.navy } } });
    fillSummarySheet(summarySheet, title, data, meta, summarize(data, meta), detailName);
    fillDetailSheet(detailSheet, title, data, meta);
    return wb;
  }

  function columnLetter(n) {
    var s = '';
    while (n > 0) {
      var m = (n - 1) % 26;
      s = String.fromCharCode(65 + m) + s;
      n = Math.floor((n - 1) / 26);
    }
    return s;
  }

  /**
   * PDF « exécutif » : bandeau (logo VRSC, titre, contexte), cartes de synthèse (lignes, totaux), tableau zébré
   * avec en-tête répété et ligne de total, pied de page (confidentialité, pagination).
   */
  function executiveDocDefinition(title, data, meta) {
    meta = meta || {};
    var NAVY = '#0D5487';
    var GREY = '#5B6573';
    // Montants et quantités à droite ; dates et textes à gauche.
    var numeric = (data.types || data.numeric || []).map(function (type) { return !!type && type !== 'date' && type !== 'datetime'; });
    // Compact : la taille du texte suit le nombre de colonnes ; codes et dates au plus juste, textes longs en largeur souple.
    var size = data.headers.length <= 8 ? 8 : (data.headers.length <= 12 ? 7 : 6.5);
    var lengths = data.headers.map(function (h, i) {
      return data.body.reduce(function (m, r) { return Math.max(m, String(r[i] === null || r[i] === undefined ? '' : r[i]).length); }, 0);
    });
    var widths = data.headers.map(function (_, i) { return numeric[i] || (data.types || [])[i] || lengths[i] <= 18 ? 'auto' : '*'; });
    if (widths.indexOf('*') === -1 && widths.length) widths[lengths.indexOf(Math.max.apply(null, lengths))] = '*';
    var head = data.headers.map(function (h, i) { return { text: h, style: 'th', alignment: numeric[i] ? 'right' : 'left' }; });
    var body = [head].concat(data.body.map(function (r) {
      return r.map(function (v, i) {
        var empty = v === '' || v === null || v === undefined;
        var cell = { text: empty ? '—' : v, alignment: numeric[i] ? 'right' : 'left', noWrap: !!numeric[i] };
        if (empty) cell.color = '#B6BDC7';
        else if (numeric[i] && /^[-−]\s?\d/.test(String(v))) cell.color = '#B42318';
        return cell;
      });
    }));
    var hasTotals = (data.totals || []).some(function (v) { return v !== null; }) && data.body.length > 0;
    if (hasTotals) {
      body.push(data.headers.map(function (_, i) {
        if (i === 0) return { text: meta.totalLabel || 'Total', bold: true, fillColor: '#E8EEF4' };
        return { text: data.totalsText[i] || '', bold: true, alignment: 'right', noWrap: true, fillColor: '#E8EEF4' };
      }));
    }
    var cards = [{ label: meta.countLabel || 'Lignes', value: String(meta.count !== undefined ? meta.count : data.body.length) }];
    (data.totals || []).forEach(function (v, i) {
      if (v !== null) cards.push({ label: data.headers[i], value: data.totalsText[i] });
    });
    if (meta.cards === false) cards = []; // états où la ligne de total suffit
    var L = meta.labels || {};
    var ORANGE = '#F5A369';
    var LINE = '#DDE1E6';
    var pageWidth = 786; // A4 paysage, marges de 28
    var brand = meta.logo
      ? { svg: meta.logo, width: 118 }
      : { text: 'VRSC', bold: true, fontSize: 18, color: NAVY };
    // Filtres appliqués : liste {label, value} (recherche comprise) ; à défaut le texte libre meta.filters.
    var filterList = (meta.filterList || []).filter(function (x) { return x && x.value; });
    var filterText = [];
    filterList.forEach(function (x, i) {
      if (i) filterText.push({ text: '   |   ', color: '#B6BDC7' });
      filterText.push({ text: x.label + ' : ', color: GREY });
      filterText.push({ text: String(x.value), bold: true, color: '#1D2733' });
    });
    if (!filterText.length) {
      filterText = meta.filters
        ? [{ text: String(meta.filters), bold: true, color: '#1D2733' }]
        : [{ text: L.noFilter || 'Aucun filtre : toutes les données de votre périmètre', italics: true, color: GREY }];
    }
    var shortFilters = filterList.length
      ? filterList.map(function (x) { return x.label + ' : ' + x.value; }).join(' · ')
      : (meta.filters || '');
    var edited = [meta.dateText ? (L.generated || 'Édité le') + ' ' + meta.dateText : '', meta.authorName || ''].filter(Boolean).join(' · ') || meta.author || '';
    var box = function (cells, fill) {
      return { table: { widths: cells.map(function (c) { return c.width || '*'; }), body: [cells.map(function (c) { return c.cell; })] }, layout: {
        hLineWidth: function () { return 0.5; }, vLineWidth: function (i) { return i === 0 ? 2.5 : 0.5; },
        hLineColor: function () { return LINE; }, vLineColor: function (i) { return i === 0 ? ORANGE : LINE; },
        fillColor: function () { return fill || null; },
        paddingLeft: function () { return 8; }, paddingRight: function () { return 8; }, paddingTop: function () { return 5; }, paddingBottom: function () { return 5; }
      } };
    };
    var context = box([
      { cell: { stack: [
        { text: (L.filtersApplied || 'Filtres appliqués').toUpperCase(), fontSize: 6, bold: true, color: NAVY, characterSpacing: 0.6 },
        { text: filterText, fontSize: 8, margin: [0, 2, 0, 0] }
      ] } },
      { width: 'auto', cell: { stack: [
        { text: (L.edition || 'Édition').toUpperCase(), fontSize: 6, bold: true, color: NAVY, characterSpacing: 0.6, alignment: 'right' },
        { text: edited || '—', fontSize: 8, margin: [0, 2, 0, 0], alignment: 'right', noWrap: true }
      ] } }
    ], '#F5F7FA');
    var cardRow = cards.length ? { columns: cards.slice(0, 5).map(function (c) {
      return { width: cards.length < 4 ? 170 : '*', table: { widths: ['*'], body: [[{ stack: [
        { text: String(c.label).toUpperCase(), fontSize: 6, bold: true, color: GREY, characterSpacing: 0.5 },
        { text: c.value, fontSize: 13, bold: true, color: NAVY, margin: [0, 2, 0, 0], noWrap: true }
      ], margin: [4, 3, 4, 3] }]] }, layout: {
        hLineWidth: function () { return 0.5; }, vLineWidth: function (i) { return i === 0 ? 2.5 : 0.5; },
        hLineColor: function () { return LINE; }, vLineColor: function (i) { return i === 0 ? NAVY : LINE; }
      } };
    }), columnGap: 8, margin: [0, 8, 0, 0] } : { text: '' };
    return {
      pageOrientation: 'landscape',
      pageSize: 'A4',
      pageMargins: [28, 34, 28, 40],
      defaultStyle: { fontSize: size, color: '#1D2733' },
      styles: { th: { bold: true, color: '#FFFFFF', fillColor: NAVY, fontSize: size } },
      info: { title: title, author: meta.authorName || meta.author || 'ETHAN VRSC', creator: 'ETHAN VRSC', subject: shortFilters },
      // Pages suivantes : rappel du titre et des filtres, pour qu'une page isolée reste compréhensible.
      header: function (current) {
        if (current === 1) return null;
        return { margin: [28, 14, 28, 0], stack: [
          { columns: [
            { text: title, fontSize: 8, bold: true, color: NAVY },
            { text: shortFilters, fontSize: 7, color: GREY, alignment: 'right' }
          ] },
          { canvas: [{ type: 'line', x1: 0, y1: 0, x2: pageWidth, y2: 0, lineWidth: 0.5, lineColor: LINE }], margin: [0, 3, 0, 0] }
        ] };
      },
      footer: function (current, count) {
        return { margin: [28, 10, 28, 0], stack: [
          { canvas: [{ type: 'line', x1: 0, y1: 0, x2: pageWidth, y2: 0, lineWidth: 0.5, lineColor: LINE }] },
          { columns: [
            { text: 'ETHAN VRSC · VRSC SARL — ' + (meta.confidential || 'Document interne'), fontSize: 7, color: GREY },
            { text: edited, fontSize: 7, color: GREY, alignment: 'center' },
            { text: (L.page || 'Page') + ' ' + current + ' / ' + count, alignment: 'right', fontSize: 7, color: GREY }
          ], margin: [0, 4, 0, 0] }
        ] };
      },
      content: [
        { columns: [
          brand,
          { stack: [
            { text: (meta.kicker || L.kicker || 'ETHAN VRSC').toUpperCase(), fontSize: 7, bold: true, color: ORANGE, alignment: 'right', characterSpacing: 1 },
            { text: title, fontSize: 17, bold: true, color: NAVY, alignment: 'right', margin: [0, 2, 0, 0] },
            { text: meta.subtitle || '', fontSize: 8, color: GREY, alignment: 'right', margin: [0, 3, 0, 0] }
          ] }
        ] },
        { canvas: [
          { type: 'line', x1: 0, y1: 0, x2: pageWidth, y2: 0, lineWidth: 1.5, lineColor: NAVY },
          { type: 'line', x1: 0, y1: 0, x2: 90, y2: 0, lineWidth: 1.5, lineColor: ORANGE }
        ], margin: [0, 8, 0, 8] },
        { stack: [context, cardRow], margin: [0, 0, 0, 10] },
        {
          table: { headerRows: 1, widths: widths, body: body, dontBreakRows: true },
          layout: {
            hLineColor: function (i) { return i === 1 ? ORANGE : LINE; },
            hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : (i === 1 ? 1.2 : 0.5); },
            vLineWidth: function () { return 0; },
            fillColor: function (rowIndex, node) { return rowIndex > 0 && rowIndex % 2 === 0 && !(hasTotals && rowIndex === node.table.body.length - 1) ? '#F5F7FA' : null; },
            paddingTop: function (i) { return i === 0 ? 5 : 3; },
            paddingBottom: function (i) { return i === 0 ? 5 : 3; },
            paddingLeft: function () { return 4; },
            paddingRight: function () { return 4; }
          }
        },
        { text: (L.endOfDocument || 'Fin du document') + ' — ' + data.body.length + ' ' + (L.rowsLower || 'ligne(s)'), fontSize: 7, color: GREY, alignment: 'right', margin: [0, 6, 0, 0] }
      ]
    };
  }

  /**
   * Rapport de direction d'une page (A4 paysage) à partir de la vue Exécutive : bandeau (logo, titre, période),
   * 6 indicateurs (valeur, variation colorée selon le sens favorable, mini-courbe), comparaison des sites,
   * engins les plus coûteux, alertes, avancement des clôtures, pied de page (auteur, date, confidentialité).
   * Les montants arrivent déjà formatés par le serveur : le PDF reprend exactement les chiffres de l'écran.
   */
  function execReportDocDefinition(p, logo) {
    var NAVY = '#0D5487';
    var ORANGE = '#F5A369';
    var GREY = '#5B6573';
    var LINE = '#DDE1E6';
    var TONE = { good: '#1E7A4C', bad: '#B42318', warn: '#B54708', neutral: NAVY, flat: GREY };
    var W = 786; // largeur utile (842 - 2 × 28)
    var tileW = (W - 5 * 8) / 6;

    function spark(series, width) {
      var values = (series || []).map(Number);
      if (values.length < 2 || Math.max.apply(null, values) <= 0) return { text: '' };
      var max = Math.max.apply(null, values);
      var min = Math.min.apply(null, values);
      var range = Math.max(0.0001, max - min);
      var step = width / (values.length - 1);
      var points = values.map(function (v, i) { return { x: Math.round(i * step * 10) / 10, y: Math.round((16 - ((v - min) / range) * 14) * 10) / 10 }; });
      return { canvas: [{ type: 'polyline', lineWidth: 1.2, lineColor: '#9DB8D2', points: points }], margin: [0, 4, 0, 0] };
    }

    function tile(k) {
      return {
        width: tileW,
        table: { widths: ['*'], body: [[{ stack: [
          { text: k.label, fontSize: 7, color: GREY, bold: true },
          { text: k.value, fontSize: 13, bold: true, color: k.tone === 'bad' && !k.delta ? TONE.bad : '#1D2733', margin: [0, 3, 0, 1] },
          { text: [k.delta ? { text: k.delta + '  ', bold: true, color: TONE[k.tone] || GREY } : '', { text: k.hint || '', color: GREY }], fontSize: 6.5 },
          spark(k.series, tileW - 16)
        ], margin: [6, 6, 6, 6] }]] },
        layout: {
          hLineWidth: function () { return 0.5; }, vLineWidth: function (i) { return i === 0 ? 2 : 0.5; },
          hLineColor: function () { return LINE; }, vLineColor: function (i) { return i === 0 ? (TONE[k.tone] && k.tone !== 'flat' && k.tone !== 'neutral' ? TONE[k.tone] : LINE) : LINE; }
        }
      };
    }

    function heading(text) {
      return { text: text, fontSize: 9, bold: true, color: NAVY, margin: [0, 0, 0, 4] };
    }

    function grid(headers, rows, widths, rightFrom, toneCol) {
      return {
        table: {
          headerRows: 1,
          widths: widths,
          body: [headers.map(function (h, i) { return { text: h, bold: true, color: '#FFFFFF', fillColor: NAVY, fontSize: 7, alignment: i >= rightFrom ? 'right' : 'left' }; })]
            .concat(rows.map(function (r) {
              return headers.map(function (_, i) {
                var cell = { text: String(r[i] === undefined ? '' : r[i]), fontSize: 7.5, alignment: i >= rightFrom ? 'right' : 'left', noWrap: i >= rightFrom };
                if (toneCol !== undefined && i === toneCol && r[headers.length]) cell.color = TONE[r[headers.length]] || '#1D2733';
                if (i === 0) cell.bold = true;
                return cell;
              });
            }))
        },
        layout: {
          hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; }, vLineWidth: function () { return 0; },
          hLineColor: function () { return LINE; },
          fillColor: function (row) { return row > 0 && row % 2 === 0 ? '#F5F7FA' : null; },
          paddingTop: function () { return 3; }, paddingBottom: function () { return 3; }
        }
      };
    }

    var sites = p.sites.rows.slice(0, 8);
    var top = p.top.rows.slice(0, 5);
    var alerts = (p.alerts.rows || []).slice(0, 7);
    var ratio = p.closing.expected > 0 ? p.closing.done / p.closing.expected : 0;

    return {
      pageOrientation: 'landscape',
      pageSize: 'A4',
      pageMargins: [28, 26, 28, 34],
      defaultStyle: { fontSize: 8, color: '#1D2733' },
      info: { title: p.title, author: 'ETHAN VRSC', creator: 'ETHAN VRSC' },
      footer: function (current, count) {
        return { columns: [
          { text: 'ETHAN VRSC · VRSC SARL — ' + (p.confidential || '') + ' · ' + (p.generated || ''), fontSize: 6.5, color: GREY, margin: [28, 12, 0, 0] },
          { text: current + ' / ' + count, alignment: 'right', fontSize: 6.5, color: GREY, margin: [0, 12, 28, 0] }
        ] };
      },
      content: [
        { columns: [
          logo ? { svg: logo, width: 112 } : { text: 'VRSC', fontSize: 18, bold: true, color: NAVY },
          { stack: [
            { text: p.title, fontSize: 16, bold: true, color: NAVY, alignment: 'right' },
            { text: p.subtitle, fontSize: 8, color: GREY, alignment: 'right', margin: [0, 3, 0, 0] }
          ] }
        ] },
        { canvas: [
          { type: 'line', x1: 0, y1: 0, x2: W, y2: 0, lineWidth: 1.5, lineColor: NAVY },
          { type: 'line', x1: 0, y1: 0, x2: 90, y2: 0, lineWidth: 1.5, lineColor: ORANGE }
        ], margin: [0, 6, 0, 10] },
        { columns: p.kpis.slice(0, 6).map(tile), columnGap: 8, margin: [0, 0, 0, 12] },
        { columns: [
          { width: '*', stack: [
            heading(p.sites.title),
            grid(p.sites.headers, sites, ['*', 52, 70, 70, 70, 34], 1, 1),
            { text: '', margin: [0, 0, 0, 10] },
            heading(p.top.title),
            top.length ? grid(p.top.headers, top, [14, '*', 110, 80], 3) : { text: '—', color: GREY },
            { text: p.top.note, fontSize: 6.5, color: GREY, margin: [0, 3, 0, 0] },
            p.trend ? { stack: [heading(p.trend.title), grid(p.trend.headers, p.trend.rows, [70, '*', '*', '*'], 1)], margin: [0, 10, 0, 0] } : { text: '' }
          ] },
          { width: 230, stack: [
            heading(p.alerts.title),
            alerts.length
              ? { stack: alerts.map(function (a) {
                return { table: { widths: [3, '*'], body: [[{ text: '', fillColor: TONE[a[1]] || NAVY }, { text: a[0], fontSize: 7.5, margin: [4, 2, 0, 2] }]] },
                  layout: 'noBorders', margin: [0, 0, 0, 4] };
              }) }
              : { text: p.alerts.empty, color: GREY },
            { text: '', margin: [0, 0, 0, 8] },
            heading(p.closing.title),
            { text: p.closing.text, fontSize: 7.5, color: GREY, margin: [0, 0, 0, 4] },
            { canvas: [
              { type: 'rect', x: 0, y: 0, w: 230, h: 6, r: 3, color: '#EEF0F3' },
              { type: 'rect', x: 0, y: 0, w: Math.max(0, Math.min(230, 230 * ratio)), h: 6, r: 3, color: ratio >= 1 ? '#1E7A4C' : '#F5A524' }
            ] }
          ] }
        ], columnGap: 18 }
      ]
    };
  }

  /**
   * Fiche d'un état de besoins (A4 portrait), version de direction : bandeau (logo, référence, objet, statut),
   * parcours en quatre étapes, chiffres clés, détails, puis les tableaux utiles (lignes, devis, commandes,
   * preuves d'exécution, circuit d'approbation). Les sections vides ne sont pas imprimées.
   * Les valeurs arrivent déjà formatées par le serveur : le PDF reprend exactement les chiffres de l'écran.
   * p : { reference, subject, kicker, status, tone, urgency, meta, steps, stats, progress, details, note, sections }
   */
  function edbDocDefinition(p, meta) {
    meta = meta || {};
    var L = meta.labels || {};
    var NAVY = '#0D5487';
    var ORANGE = '#F5A369';
    var GREY = '#5B6573';
    var LINE = '#DDE1E6';
    var INK = '#1D2733';
    var TONE = { good: '#1E7A4C', bad: '#B42318', warn: '#B54708', neutral: GREY, info: NAVY };
    var W = 539; // largeur utile (595 - 2 × 28)
    var logo = meta.logo === undefined ? brandLogo : meta.logo;
    var edited = [meta.dateText ? (L.generated || 'Édité le') + ' ' + meta.dateText : '', meta.authorName || ''].filter(Boolean).join(' · ');
    var caps = function (text, extra) {
      var node = { text: String(text || '').toUpperCase(), fontSize: 6, bold: true, color: GREY, characterSpacing: 0.5 };
      Object.keys(extra || {}).forEach(function (k) { node[k] = extra[k]; });
      return node;
    };
    var heading = function (title, count) {
      return { columns: [
        { text: title + (count !== undefined ? '  (' + count + ')' : ''), fontSize: 9.5, bold: true, color: NAVY },
      ], margin: [0, 12, 0, 4] };
    };

    // Parcours : une barre de couleur par étape (faite, en cours, à venir).
    var stepColor = { done: TONE.good, current: NAVY, warn: TONE.warn, todo: LINE };
    var steps = (p.steps || []).length ? {
      table: { widths: p.steps.map(function () { return '*'; }), body: [
        p.steps.map(function (s) { return { text: '', fillColor: stepColor[s.state] || LINE, margin: [0, 1, 0, 1] }; }),
        p.steps.map(function (s, i) {
          return { stack: [
            { text: (i + 1) + '. ' + s.label, fontSize: 8, bold: s.state !== 'todo', color: s.state === 'todo' ? GREY : INK },
            { text: s.sub || ' ', fontSize: 7, color: GREY }
          ], margin: [0, 3, 0, 0] };
        })
      ] },
      layout: { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function (i) { return i === 0 ? 0 : 3; }, paddingRight: function (i, node) { return i === node.table.widths.length - 1 ? 0 : 3; }, paddingTop: function () { return 0; }, paddingBottom: function () { return 0; } },
      margin: [0, 0, 0, 10]
    } : { text: '' };

    var stats = (p.stats || []).map(function (s) {
      return { stack: [caps(s.label), { text: s.value, fontSize: 12, bold: true, color: s.off ? '#B6BDC7' : NAVY, margin: [0, 2, 0, 0], noWrap: true }], margin: [2, 2, 2, 2] };
    });
    if (p.progress) {
      var pct = Math.max(0, Math.min(100, Number(p.progress.percent) || 0));
      stats.push({ stack: [
        caps(p.progress.label),
        { text: pct + ' %  ' + (p.progress.detail || ''), fontSize: 12, bold: true, color: pct >= 100 ? TONE.good : NAVY, margin: [0, 2, 0, 3], noWrap: true },
        { canvas: [
          { type: 'rect', x: 0, y: 0, w: 110, h: 4, r: 2, color: '#E6E9ED' },
          { type: 'rect', x: 0, y: 0, w: Math.max(pct ? 4 : 0, 110 * pct / 100), h: 4, r: 2, color: TONE.good }
        ] }
      ], margin: [2, 2, 2, 2] });
    }
    var statRow = stats.length ? {
      table: { widths: stats.map(function () { return '*'; }), body: [stats] },
      layout: {
        hLineWidth: function () { return 0.5; }, vLineWidth: function (i) { return i === 0 ? 2.5 : 0.5; },
        hLineColor: function () { return LINE; }, vLineColor: function (i) { return i === 0 ? ORANGE : LINE; },
        paddingLeft: function () { return 7; }, paddingRight: function () { return 7; }, paddingTop: function () { return 5; }, paddingBottom: function () { return 5; }
      }
    } : { text: '' };

    // Détails : paires libellé / valeur sur deux colonnes.
    var pairs = (p.details || []).filter(function (d) { return d && d[1]; });
    var detailRows = [];
    for (var i = 0; i < pairs.length; i += 2) {
      var row = [];
      [pairs[i], pairs[i + 1]].forEach(function (d) {
        row.push(d ? { text: d[0], fontSize: 7.5, color: GREY, noWrap: true } : '');
        row.push(d ? { text: String(d[1]), fontSize: 8, bold: true } : '');
      });
      detailRows.push(row);
    }
    var details = detailRows.length ? {
      table: { widths: ['auto', '*', 'auto', '*'], body: detailRows },
      layout: { hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; }, vLineWidth: function () { return 0; }, hLineColor: function () { return LINE; }, paddingTop: function () { return 3; }, paddingBottom: function () { return 3; }, paddingLeft: function (i) { return i === 0 ? 0 : 6; } },
      margin: [0, 10, 0, 0]
    } : { text: '' };

    var note = p.note && p.note.text ? {
      table: { widths: ['*'], body: [[{ text: [{ text: p.note.label + '  ', bold: true, color: TONE[p.note.tone] || TONE.warn }, { text: String(p.note.text) }], fontSize: 8 }]] },
      layout: { hLineWidth: function () { return 0; }, vLineWidth: function (i) { return i === 0 ? 2.5 : 0; }, vLineColor: function () { return TONE[p.note.tone] || TONE.warn; }, fillColor: function () { return '#F5F7FA'; }, paddingLeft: function () { return 8; }, paddingTop: function () { return 5; }, paddingBottom: function () { return 5; } },
      margin: [0, 0, 0, 10]
    } : { text: '' };

    function section(s) {
      if (!s || !(s.rows || []).length) return [];
      var right = s.right || [];
      var isRight = function (c) { return right.indexOf(c) !== -1; };
      var head = s.headers.map(function (h, c) { return { text: h, bold: true, color: '#FFFFFF', fillColor: NAVY, fontSize: 7, alignment: isRight(c) ? 'right' : 'left' }; });
      var body = [head].concat(s.rows.map(function (r) {
        return s.headers.map(function (_, c) {
          var v = r[c];
          var tone = v && typeof v === 'object' ? v.tone : null;
          var text = v && typeof v === 'object' ? v.text : v;
          var empty = text === '' || text === null || text === undefined;
          var cell = { text: empty ? '—' : String(text), fontSize: 7.5, alignment: isRight(c) ? 'right' : 'left', noWrap: isRight(c) };
          if (empty) cell.color = '#B6BDC7';
          else if (tone) { cell.color = TONE[tone] || INK; cell.bold = true; }
          if (c === 0 && !empty) cell.bold = true;
          return cell;
        });
      }));
      return [
        heading(s.title, s.rows.length),
        { table: { headerRows: 1, widths: s.widths || s.headers.map(function (_, c) { return c === (s.wide === undefined ? 0 : s.wide) ? '*' : 'auto'; }), body: body, dontBreakRows: true },
          layout: {
            hLineColor: function (r) { return r === 1 ? ORANGE : LINE; },
            hLineWidth: function (r, node) { return r === 0 || r === node.table.body.length ? 0 : (r === 1 ? 1.2 : 0.5); },
            vLineWidth: function () { return 0; },
            fillColor: function (r) { return r > 0 && r % 2 === 0 ? '#F5F7FA' : null; },
            paddingTop: function (r) { return r === 0 ? 4 : 3; }, paddingBottom: function (r) { return r === 0 ? 4 : 3; },
            paddingLeft: function () { return 4; }, paddingRight: function () { return 4; }
          } }
      ];
    }
    var sections = [];
    (p.sections || []).forEach(function (s) { sections = sections.concat(section(s)); });

    var title = p.reference + ' — ' + p.subject;
    return {
      pageSize: 'A4',
      pageMargins: [28, 30, 28, 40],
      defaultStyle: { fontSize: 8, color: INK },
      info: { title: title, author: meta.authorName || 'ETHAN VRSC', creator: 'ETHAN VRSC', subject: p.status || '' },
      header: function (current) {
        if (current === 1) return null;
        return { margin: [28, 12, 28, 0], stack: [
          { columns: [{ text: title, fontSize: 8, bold: true, color: NAVY }, { text: p.status || '', fontSize: 7, color: GREY, alignment: 'right' }] },
          { canvas: [{ type: 'line', x1: 0, y1: 0, x2: W, y2: 0, lineWidth: 0.5, lineColor: LINE }], margin: [0, 3, 0, 0] }
        ] };
      },
      footer: function (current, count) {
        return { margin: [28, 10, 28, 0], stack: [
          { canvas: [{ type: 'line', x1: 0, y1: 0, x2: W, y2: 0, lineWidth: 0.5, lineColor: LINE }] },
          { columns: [
            { text: 'ETHAN VRSC · VRSC SARL — ' + (meta.confidential || 'Document interne'), fontSize: 7, color: GREY },
            { text: edited, fontSize: 7, color: GREY, alignment: 'center' },
            { text: (L.page || 'Page') + ' ' + current + ' / ' + count, alignment: 'right', fontSize: 7, color: GREY, width: 70 }
          ], margin: [0, 4, 0, 0] }
        ] };
      },
      content: [
        { columns: [
          logo ? { svg: logo, width: 108 } : { text: 'VRSC', bold: true, fontSize: 18, color: NAVY },
          { stack: [
            { text: String(p.kicker || '').toUpperCase(), fontSize: 7, bold: true, color: ORANGE, alignment: 'right', characterSpacing: 1 },
            { text: p.reference, fontSize: 16, bold: true, color: NAVY, alignment: 'right', margin: [0, 2, 0, 0] },
            { text: [
              { text: p.status || '', bold: true, color: TONE[p.tone] || NAVY },
              p.urgency ? { text: '  ·  ' + p.urgency, bold: true, color: TONE.warn } : ''
            ], fontSize: 8, alignment: 'right', margin: [0, 2, 0, 0] }
          ] }
        ] },
        { canvas: [
          { type: 'line', x1: 0, y1: 0, x2: W, y2: 0, lineWidth: 1.5, lineColor: NAVY },
          { type: 'line', x1: 0, y1: 0, x2: 90, y2: 0, lineWidth: 1.5, lineColor: ORANGE }
        ], margin: [0, 8, 0, 10] },
        { text: p.subject, fontSize: 13, bold: true, color: INK },
        { text: p.meta || '', fontSize: 8, color: GREY, margin: [0, 2, 0, 10] },
        note,
        steps,
        statRow,
        details
      ].concat(sections).concat([
        { text: L.endOfDocument || 'Fin du document', fontSize: 7, color: GREY, alignment: 'right', margin: [0, 8, 0, 0] }
      ])
    };
  }

  function exportExecReport(pdfMake, payload, logo) {
    downloadPdf(pdfMake, execReportDocDefinition(payload, logo), (payload.filename || 'rapport-direction') + '.pdf');
  }

  /**
   * Bon de travail imprimable d'un OT : en-tête avec référence et statut, fiches engin / intervention,
   * description, travaux réalisés, intervenants, pièces chiffrées, signatures, pied de page paginé.
   * @param {Array} [technicians] intervenants (nom, métier, minutes)
   */
  function workOrderDocDefinition(wo, parts, t, locale, technicians) {
    var d = function (v, time) { return Core.formatDate(v, locale, time) || '—'; };
    var n = function (v, dec) { return Core.formatNumber(v, locale, dec); };
    var GREY = '#5B6573';
    var LINE = '#D5DBE3';
    var SOFT = '#F3F6F9';
    var STATUS_COLORS = { open: '#B54708', in_progress: '#1F4E79', waiting_part: '#B54708', done: '#067647', cancelled: '#5E6166' };
    var PRIORITY_COLORS = { critical: '#B42318', high: '#B54708', medium: '#1F4E79', low: '#5E6166' };

    // Tableau sans bordures verticales, filets fins, en-tête accentué, lignes alternées.
    var tableLayout = {
      hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; },
      vLineWidth: function () { return 0; },
      hLineColor: function () { return LINE; },
      fillColor: function (row, node) { return row > 0 && row % 2 === 0 && row < node.table.body.length ? SOFT : null; },
      paddingTop: function () { return 4; },
      paddingBottom: function () { return 4; }
    };
    var boxLayout = {
      hLineWidth: function () { return 0.5; }, vLineWidth: function () { return 0.5; },
      hLineColor: function () { return LINE; }, vLineColor: function () { return LINE; },
      paddingLeft: function () { return 8; }, paddingRight: function () { return 8; },
      paddingTop: function () { return 6; }, paddingBottom: function () { return 6; }
    };

    function section(title) {
      return {
        margin: [0, 14, 0, 6],
        table: { widths: ['*'], body: [[{ text: title.toUpperCase(), bold: true, fontSize: 8.5, color: '#FFFFFF', fillColor: ACCENT, characterSpacing: 0.6 }]] },
        layout: { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function () { return 6; }, paddingTop: function () { return 3; }, paddingBottom: function () { return 3; } }
      };
    }

    function card(title, rows) {
      return {
        table: {
          widths: [78, '*'],
          body: [[{ text: title.toUpperCase(), colSpan: 2, bold: true, fontSize: 8, color: ACCENT, characterSpacing: 0.6, fillColor: SOFT }, '']]
            .concat(rows.map(function (r) { return [{ text: r[0], color: GREY, fontSize: 8 }, { text: String(r[1]), bold: !!r[2], color: r[3] || '#1D2733' }]; }))
        },
        layout: boxLayout
      };
    }

    // Opérations du préventif : une case par réponse (OK, anomalie, N/A) et une observation, à cocher à la main si vierge.
    function checklistBlock(checks) {
      if (!checks || !checks.length) return [];
      var MARK = { ok: '#067647', nok: '#B42318', na: GREY };
      var box = function (c, s) {
        return { text: c.status === s ? 'X' : '', bold: true, alignment: 'center', color: MARK[s] };
      };
      return [
        section(t('js.wo_doc.checklist')),
        {
          table: {
            headerRows: 1,
            widths: [14, '*', 30, 46, 30, 130],
            body: [['#', t('js.wo_doc.operation'), t('js.wo_doc.check_ok'), t('js.wo_doc.check_nok'), t('js.wo_doc.check_na'), t('js.wo_doc.observation')]
              .map(function (h, i) { return { text: h, style: 'th', alignment: i >= 2 && i <= 4 ? 'center' : 'left' }; })]
              .concat(checks.map(function (c) {
                return [{ text: String(c.position), color: GREY }, c.label, box(c, 'ok'), box(c, 'nok'), box(c, 'na'), { text: c.note || '', fontSize: 8 }];
              }))
          },
          layout: boxLayout
        }
      ];
    }

    // Zone à remplir à la main si l'information manque (bon imprimé avant intervention).
    function textOrLines(text, lines) {
      if (text) return { text: text, lineHeight: 1.25 };
      return { stack: [{ text: '—', color: GREY }].concat(Array.apply(null, Array(lines)).map(function () {
        return { canvas: [{ type: 'line', x1: 0, y1: 0, x2: 523, y2: 0, lineWidth: 0.5, lineColor: LINE }], margin: [0, 16, 0, 0] };
      })) };
    }

    var meters = [];
    if (wo.hour_meter !== null && wo.hour_meter !== undefined) meters.push(n(wo.hour_meter, 0) + ' h');
    else if (wo.equipment_hour_meter !== null && wo.equipment_hour_meter !== undefined) meters.push(n(wo.equipment_hour_meter, 0) + ' h');
    if (wo.odometer_km !== null && wo.odometer_km !== undefined) meters.push(n(wo.odometer_km, 0) + ' km');
    // OT préventif encore ouvert : plan déclencheur et seuils de l'échéance (date, heures, km).
    var planRows = [];
    if (wo.plan_title && wo.status !== 'done' && wo.status !== 'cancelled') {
      var due = [];
      if (wo.plan_due_date) due.push(d(wo.plan_due_date));
      if (wo.plan_due_hours !== null && wo.plan_due_hours !== undefined) due.push(n(wo.plan_due_hours, 0) + ' h');
      if (wo.plan_due_km !== null && wo.plan_due_km !== undefined) due.push(n(wo.plan_due_km, 0) + ' km');
      planRows.push([t('js.wo_doc.plan'), wo.plan_title]);
      if (due.length) planRows.push([t('js.wo_doc.plan_due'), due.join(' · '), true]);
    }
    else if (wo.equipment_odometer !== null && wo.equipment_odometer !== undefined) meters.push(n(wo.equipment_odometer, 0) + ' km');

    var labor = wo.labor_minutes !== null && wo.labor_minutes !== undefined ? wo.labor_minutes + ' min' : '—';

    var header = {
      columns: [
        {
          width: '*',
          stack: [
            { text: 'VRSC SARL', fontSize: 8, bold: true, color: GREY, characterSpacing: 1.2 },
            { text: t('js.work_order') + ' ' + wo.reference, fontSize: 17, bold: true, color: ACCENT, margin: [0, 3, 0, 2] },
            { text: wo.title, fontSize: 11, color: '#1D2733' }
          ]
        },
        {
          width: 150,
          table: {
            widths: ['*'],
            body: [
              [{ text: t('wo_status.' + wo.status), alignment: 'center', bold: true, characterSpacing: 0.4, color: '#FFFFFF', fillColor: STATUS_COLORS[wo.status] || ACCENT, fontSize: 9, margin: [0, 2, 0, 2] }],
              [{ text: t('fields.priority') + ' : ' + t('priority.' + wo.priority), alignment: 'center', bold: true, color: PRIORITY_COLORS[wo.priority] || ACCENT, fontSize: 8.5 }],
              [{ text: t('js.wo_doc.issued', { date: d(new Date().toISOString().slice(0, 10)) }), alignment: 'center', color: GREY, fontSize: 7.5 }]
            ]
          },
          layout: boxLayout
        }
      ]
    };

    var content = [
      header,
      { canvas: [{ type: 'line', x1: 0, y1: 0, x2: 523, y2: 0, lineWidth: 2, lineColor: ACCENT }], margin: [0, 10, 0, 12] },
      {
        columns: [
          card(t('js.wo_doc.equipment'), [
            [t('fields.code'), wo.equipment_code, true],
            [t('fields.name'), wo.equipment_name],
            [t('fields.site_id'), wo.site],
            [t('js.wo_doc.meters'), meters.join(' · ') || '—']
          ]),
          card(t('js.wo_doc.intervention'), [
            [t('fields.type'), t('wo_type.' + wo.type), true],
            [t('fields.reported_by'), (wo.reporter || '—') + ' · ' + d(wo.reported_at, true)],
            [t('fields.assigned_to'), wo.assignee || '—'],
            [t('fields.due_date'), d(wo.due_date)],
            [t('fields.completed_at'), d(wo.completed_at, true)],
            [t('fields.labor_minutes'), labor, true]
          ].concat(planRows))
        ],
        columnGap: 12
      },
      section(t('fields.description')),
      textOrLines(wo.description, 2)
    ].concat(checklistBlock(wo.checks)).concat([
      section(t('fields.resolution')),
      textOrLines(wo.resolution, 4)
    ]);

    if (wo.failure_cause) {
      content.push({ text: [{ text: t('fields.failure_cause') + ' : ', color: GREY }, { text: t('cause.' + wo.failure_cause), bold: true }], margin: [0, 6, 0, 0] });
    }

    // Intervenants
    if (technicians && technicians.length) {
      var minutes = 0;
      content.push(section(t('js.wo_doc.technicians')));
      content.push({
        table: {
          headerRows: 1,
          widths: ['*', 120, 70],
          body: [[t('fields.name'), t('js.wo_doc.job'), t('fields.minutes')].map(function (h, i) { return { text: h, style: 'th', alignment: i === 2 ? 'right' : 'left' }; })]
            .concat(technicians.map(function (p) {
              minutes += Number(p.minutes) || 0;
              return [p.name, p.job ? t('job.' + p.job) : '—', { text: p.minutes ? n(p.minutes, 0) + ' min' : '—', alignment: 'right' }];
            }))
            .concat([[{ text: t('js.total'), bold: true, colSpan: 2 }, '', { text: n(minutes, 0) + ' min', bold: true, alignment: 'right' }]])
        },
        layout: tableLayout
      });
    }

    // Pièces et consommables
    var total = 0;
    var partRows = (parts || []).map(function (p) {
      var line = Number(p.quantity) * Number(p.unit_cost);
      total += line;
      return [
        { text: p.reference, color: GREY },
        p.name,
        { text: n(p.quantity) + ' ' + p.unit, alignment: 'right' },
        { text: Core.formatMoney(p.unit_cost, locale), alignment: 'right' },
        { text: Core.formatMoney(line, locale), alignment: 'right' }
      ];
    });
    content.push(section(t('js.parts_used')));
    if (partRows.length) {
      content.push({
        table: {
          headerRows: 1,
          widths: [80, '*', 60, 70, 75],
          body: [[t('fields.reference'), t('fields.name'), t('fields.quantity'), t('fields.unit_cost'), t('js.total')]
            .map(function (h, i) { return { text: h, style: 'th', alignment: i >= 2 ? 'right' : 'left' }; })]
            .concat(partRows)
            .concat([[{ text: t('js.wo_doc.parts_total'), bold: true, colSpan: 4, alignment: 'right' }, '', '', '',
              { text: Core.formatMoney(total, locale), bold: true, alignment: 'right', color: ACCENT }]])
        },
        layout: tableLayout
      });
    } else {
      content.push({ text: '—', color: GREY });
    }

    // Signatures : nom, date et visa de chaque partie.
    function signature(title) {
      return {
        table: {
          widths: ['*'],
          heights: [12, 14, 14, 46],
          body: [
            [{ text: title.toUpperCase(), bold: true, fontSize: 7.5, color: ACCENT, characterSpacing: 0.5, fillColor: SOFT }],
            [{ text: t('js.wo_doc.sign_name'), fontSize: 7.5, color: GREY }],
            [{ text: t('js.wo_doc.sign_date'), fontSize: 7.5, color: GREY }],
            [{ text: t('js.wo_doc.sign_visa'), fontSize: 7.5, color: GREY }]
          ]
        },
        layout: boxLayout
      };
    }
    content.push({
      margin: [0, 20, 0, 0],
      unbreakable: true,
      columns: [signature(t('js.signature_tech')), signature(t('js.signature_manager')), signature(t('js.wo_doc.sign_reception'))],
      columnGap: 10
    });

    return {
      pageSize: 'A4',
      pageMargins: [36, 36, 36, 46],
      info: { title: t('js.work_order') + ' ' + wo.reference, author: 'ETHAN VRSC', subject: wo.title },
      defaultStyle: { fontSize: 9, color: '#1D2733' },
      styles: pdfStyles(),
      footer: function (current, count) {
        return {
          margin: [36, 12, 36, 0],
          columns: [
            { text: 'ETHAN VRSC · ' + wo.reference + ' · ' + wo.site, fontSize: 7, color: GREY },
            { text: t('js.wo_doc.editor'), fontSize: 7, color: GREY, alignment: 'center' },
            { text: current + ' / ' + count, fontSize: 7, color: GREY, alignment: 'right' }
          ]
        };
      },
      content: content
    };
  }

  // --- Planning : matrice engins × jours --------------------------------------

  var PLAN_COLORS = {
    preventive: { fg: '5B3FA6', bg: 'F3F0FB' },
    preventive_planned: { fg: '1F4E79', bg: 'E8EEF4' },
    work_order: { fg: 'B54708', bg: 'FCEFE3' },
    contract: { fg: '5E6166', bg: 'EEEFF0' },
    document: { fg: '0E7490', bg: 'E6F4F7' }
  };

  /**
   * Matrice exécutive : une ligne par engin (groupée par site), une colonne par jour.
   * Cellule = libellés courts des événements du jour ; « ! » signale un retard.
   * @return {{days: Array, groups: Array<{site: string, rows: Array}>, dayTotals: number[], total: number, counts: Object}}
   */
  function planningMatrix(payload) {
    var days = payload.days;
    var index = {};
    days.forEach(function (d, i) { index[d.key] = i; });
    var rowsByKey = {};
    var counts = {};
    var dayTotals = days.map(function () { return 0; });
    payload.events.forEach(function (ev) {
      var col = index[ev.date];
      if (col === undefined) return;
      var key = ev.site + '\u0000' + ev.code;
      if (!rowsByKey[key]) {
        rowsByKey[key] = { site: ev.site, code: ev.code, name: ev.equipment_name || '', cells: days.map(function () { return []; }), total: 0 };
      }
      var row = rowsByKey[key];
      row.cells[col].push({ kind: ev.kind, overdue: !!ev.overdue, text: payload.labels.short[ev.kind] + (ev.overdue ? ' !' : ''), title: ev.title });
      row.total++;
      dayTotals[col]++;
      counts[ev.kind] = (counts[ev.kind] || 0) + 1;
    });
    var groups = {};
    Object.keys(rowsByKey).sort(function (a, b) { return a.localeCompare(b); }).forEach(function (k) {
      var row = rowsByKey[k];
      (groups[row.site] = groups[row.site] || []).push(row);
    });
    return {
      days: days,
      groups: Object.keys(groups).map(function (site) { return { site: site, rows: groups[site] }; }),
      dayTotals: dayTotals,
      total: dayTotals.reduce(function (s, n) { return s + n; }, 0),
      counts: counts
    };
  }

  function cellText(cell) {
    return cell.map(function (c) { return c.text; }).join('\n');
  }

  /** Classeur Excel : titre, périmètre, matrice colorée, totaux, légende ; volets figés sur engins et jours. */
  function buildPlanningWorkbook(ExcelJS, payload, matrix) {
    var L = payload.labels;
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    var sheet = wb.addWorksheet('Planning', {
      views: [{ state: 'frozen', xSplit: 2, ySplit: 4 }],
      pageSetup: { orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9 }
    });
    var lastCol = 3 + matrix.days.length;
    var thin = { style: 'thin', color: { argb: 'FFDDE1E6' } };
    var border = { top: thin, left: thin, bottom: thin, right: thin };

    sheet.mergeCells(1, 1, 1, lastCol);
    sheet.getCell(1, 1).value = L.title;
    sheet.getCell(1, 1).font = { bold: true, size: 15, color: { argb: 'FF1F4E79' } };
    sheet.mergeCells(2, 1, 2, lastCol);
    sheet.getCell(2, 1).value = L.scope + ' · ' + L.generated + ' · ' + matrix.total + ' ' + L.legend.toLowerCase();
    sheet.getCell(2, 1).font = { size: 9, color: { argb: 'FF5B6573' } };
    sheet.getRow(1).height = 24;

    var header = sheet.getRow(4);
    header.values = [L.equipment, ''].concat(matrix.days.map(function (d) { return d.label; })).concat([L.total]);
    header.height = 30;
    header.eachCell(function (cell, col) {
      var day = matrix.days[col - 3];
      cell.font = { bold: true, color: { argb: 'FFFFFFFF' }, size: 9 };
      cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: day && day.weekend ? 'FF3B5F85' : 'FF1F4E79' } };
      cell.alignment = { horizontal: col <= 2 ? 'left' : 'center', vertical: 'middle', wrapText: true };
      cell.border = border;
    });
    sheet.mergeCells(4, 1, 4, 2);

    var r = 5;
    matrix.groups.forEach(function (group) {
      sheet.mergeCells(r, 1, r, lastCol);
      var g = sheet.getCell(r, 1);
      g.value = group.site + ' — ' + group.rows.length;
      g.font = { bold: true, color: { argb: 'FF1F4E79' } };
      g.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEF4' } };
      r++;
      group.rows.forEach(function (row) {
        var excelRow = sheet.getRow(r);
        excelRow.values = [row.code, row.name].concat(row.cells.map(cellText)).concat([row.total]);
        excelRow.eachCell({ includeEmpty: true }, function (cell, col) {
          cell.border = border;
          cell.alignment = { vertical: 'middle', horizontal: col <= 2 ? 'left' : 'center', wrapText: true };
          cell.font = { size: 9, bold: col === 1 || col === lastCol };
          var dayCell = row.cells[col - 3];
          if (dayCell && dayCell.length) {
            var first = dayCell[0];
            var c = PLAN_COLORS[first.kind];
            cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + c.bg } };
            cell.font = { size: 8, bold: true, color: { argb: dayCell.some(function (x) { return x.overdue; }) ? 'FFB42318' : 'FF' + c.fg } };
            cell.note = dayCell.map(function (x) { return x.title; }).join('\n');
          } else if (matrix.days[col - 3] && matrix.days[col - 3].weekend) {
            cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF7F8F9' } };
          }
        });
        r++;
      });
    });
    var totalRow = sheet.getRow(r);
    totalRow.values = [L.total, ''].concat(matrix.dayTotals).concat([matrix.total]);
    totalRow.eachCell({ includeEmpty: true }, function (cell, col) {
      cell.font = { bold: true, size: 9 };
      cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFEEF0F3' } };
      cell.alignment = { horizontal: col <= 2 ? 'left' : 'center' };
      cell.border = border;
    });
    sheet.mergeCells(r, 1, r, 2);

    r += 2;
    sheet.getCell(r, 1).value = L.legend;
    sheet.getCell(r, 1).font = { bold: true, size: 9 };
    Object.keys(PLAN_COLORS).forEach(function (kind) {
      r++;
      var codeCell = sheet.getCell(r, 1);
      codeCell.value = L.short[kind];
      codeCell.font = { bold: true, size: 8, color: { argb: 'FF' + PLAN_COLORS[kind].fg } };
      codeCell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + PLAN_COLORS[kind].bg } };
      codeCell.alignment = { horizontal: 'center' };
      sheet.getCell(r, 2).value = L.kinds[kind] + ' (' + (matrix.counts[kind] || 0) + ')';
      sheet.getCell(r, 2).font = { size: 9 };
    });
    r++;
    sheet.getCell(r, 1).value = '!';
    sheet.getCell(r, 1).font = { bold: true, color: { argb: 'FFB42318' } };
    sheet.getCell(r, 1).alignment = { horizontal: 'center' };
    sheet.getCell(r, 2).value = L.overdue;
    sheet.getCell(r, 2).font = { size: 9 };

    sheet.getColumn(1).width = 16;
    sheet.getColumn(2).width = 26;
    matrix.days.forEach(function (d, i) { sheet.getColumn(3 + i).width = matrix.days.length > 10 ? 9 : 14; });
    sheet.getColumn(lastCol).width = 8;
    return wb;
  }

  /** PDF paysage (A3 au-delà de 10 jours) : matrice colorée, en-tête répété, légende. */
  function planningDocDefinition(payload, matrix) {
    var L = payload.labels;
    var many = matrix.days.length > 10;
    var head = [{ text: L.equipment, style: 'th' }].concat(matrix.days.map(function (d) {
      return { text: d.label.replace(' ', '\n'), style: 'th', alignment: 'center', fillColor: d.weekend ? '#3B5F85' : '#1F4E79' };
    })).concat([{ text: L.total, style: 'th', alignment: 'center' }]);
    var body = [head];
    matrix.groups.forEach(function (group) {
      body.push([{ text: group.site + ' — ' + group.rows.length, colSpan: matrix.days.length + 2, bold: true, color: ACCENT, fillColor: '#E8EEF4' }]
        .concat(matrix.days.map(function () { return ''; })).concat(['']));
      group.rows.forEach(function (row) {
        body.push([{ text: [{ text: row.code, bold: true }, { text: '\n' + row.name, color: '#5B6573', fontSize: many ? 5.5 : 6.5 }] }]
          .concat(row.cells.map(function (cell, i) {
            if (!cell.length) return { text: '', fillColor: matrix.days[i].weekend ? '#F7F8F9' : null };
            var c = PLAN_COLORS[cell[0].kind];
            return {
              text: cellText(cell), alignment: 'center', bold: true, fontSize: many ? 5.5 : 7,
              color: cell.some(function (x) { return x.overdue; }) ? '#B42318' : '#' + c.fg, fillColor: '#' + c.bg
            };
          }))
          .concat([{ text: String(row.total), alignment: 'center', bold: true }]));
      });
    });
    body.push([{ text: L.total, bold: true, fillColor: '#EEF0F3' }]
      .concat(matrix.dayTotals.map(function (n) { return { text: n ? String(n) : '', alignment: 'center', bold: true, fillColor: '#EEF0F3' }; }))
      .concat([{ text: String(matrix.total), alignment: 'center', bold: true, fillColor: '#EEF0F3' }]));

    var legend = Object.keys(PLAN_COLORS).map(function (kind) {
      return { columns: [
        { width: 38, table: { body: [[{ text: L.short[kind], bold: true, fontSize: 7, alignment: 'center', color: '#' + PLAN_COLORS[kind].fg, fillColor: '#' + PLAN_COLORS[kind].bg }]] }, layout: 'noBorders' },
        { text: L.kinds[kind] + ' (' + (matrix.counts[kind] || 0) + ')', fontSize: 8, margin: [4, 2, 0, 0] }
      ], columnGap: 4, width: 'auto' };
    });
    legend.push({ text: [{ text: '!  ', bold: true, color: '#B42318' }, L.overdue], fontSize: 8, margin: [0, 2, 0, 0], width: 'auto' });

    return {
      pageOrientation: 'landscape',
      pageSize: many ? 'A3' : 'A4',
      pageMargins: [24, 28, 24, 34],
      defaultStyle: { fontSize: many ? 6 : 7.5 },
      styles: pdfStyles(),
      footer: function (current, count) {
        return { columns: [
          { text: 'ETHAN VRSC · ' + L.title, fontSize: 7, color: '#5B6573', margin: [24, 10, 0, 0] },
          { text: current + ' / ' + count, alignment: 'right', fontSize: 7, color: '#5B6573', margin: [0, 10, 24, 0] }
        ] };
      },
      content: [
        { text: L.title, style: 'title' },
        { text: L.scope + ' · ' + L.generated + ' · ' + matrix.total, style: 'meta' },
        {
          table: {
            headerRows: 1,
            dontBreakRows: true,
            widths: [many ? 70 : 110].concat(matrix.days.map(function () { return '*'; })).concat([many ? 22 : 30]),
            body: body
          },
          layout: {
            hLineColor: function () { return '#DDE1E6'; },
            vLineColor: function () { return '#DDE1E6'; },
            hLineWidth: function () { return 0.5; },
            vLineWidth: function () { return 0.5; },
            paddingTop: function () { return 3; },
            paddingBottom: function () { return 3; }
          }
        },
        { text: L.legend, bold: true, fontSize: 8, margin: [0, 12, 0, 4] },
        { columns: legend, columnGap: 14 }
      ]
    };
  }

  // --- Rapport de direction ----------------------------------------------------

  var LEVEL_HEX = { good: '1E7A4C', warn: 'B54708', bad: 'B42318' };
  function availabilityLevel(v) {
    return v === null || v === undefined ? '' : (v >= 85 ? 'good' : (v >= 70 ? 'warn' : 'bad'));
  }
  function kpiText(k, locale) {
    if (k.value === null || k.value === undefined) return '–';
    if (k.money) return Core.formatMoney(k.value, locale);
    return Core.formatNumber(k.value, locale, k.unit === '%' ? 1 : 0) + (k.unit ? ' ' + k.unit : '');
  }

  /** Format Excel d'une tuile d'indicateur (valeur numérique conservée). */
  function kpiFormat(k, currency) {
    if (k.value === null || k.value === undefined) return null;
    if (k.money) return '#,##0.00" ' + String(currency).replace(/"/g, '') + '"';
    if (k.unit === '%') return '0.0" %"';
    return k.unit ? '#,##0" ' + k.unit + '"' : '#,##0';
  }

  /** Nom de feuille Excel valide (31 caractères, sans : \ / ? * [ ]). */
  function sheetName(text) {
    return String(text).replace(/[:\\/?*[\]]/g, ' ').slice(0, 31).trim() || 'Feuille';
  }

  /**
   * Classeur exécutif multi-feuilles :
   * Synthèse (indicateurs, graphiques, sommaire) · Par site · Causes · Engins pénalisants · Conducteurs.
   * Chaque feuille : bandeau, tableau filtrable à en-tête figé, lignes alternées, totaux, mise en page d'impression.
   */
  function buildReportWorkbook(ExcelJS, p, images, locale) {
    var L = p.labels;
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    wb.title = L.title;
    var thin = { style: 'thin', color: { argb: 'FFDDE1E6' } };
    var border = { top: thin, left: thin, bottom: thin, right: thin };
    var money = '#,##0.00 "' + L.currency + '"';
    var names = {
      summary: sheetName(L.kpis), sites: sheetName(L.by_site), causes: sheetName(L.causes),
      top: sheetName(L.top), operators: sheetName(L.operators)
    };

    function newSheet(name, tab, landscape) {
      return wb.addWorksheet(name, {
        properties: { tabColor: { argb: 'FF' + tab } },
        views: [{ showGridLines: false }],
        pageSetup: { orientation: landscape ? 'landscape' : 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9,
          margins: { left: 0.4, right: 0.4, top: 0.5, bottom: 0.5, header: 0.2, footer: 0.2 } },
        headerFooter: { oddFooter: '&8ETHAN VRSC · ' + L.confidential + '&R&8&P / &N' }
      });
    }
    /** Bandeau titre + sous-titre + lien retour vers la synthèse. */
    function banner(ws, title, lastCol, back) {
      ws.mergeCells(1, 1, 1, lastCol);
      var c = ws.getCell(1, 1);
      c.value = title;
      c.font = { bold: true, size: 16, color: { argb: 'FFFFFFFF' } };
      c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF1F4E79' } };
      c.alignment = { vertical: 'middle', indent: 1 };
      ws.getRow(1).height = 32;
      ws.mergeCells(2, 1, 2, lastCol);
      ws.getCell(2, 1).value = L.subtitle;
      ws.getCell(2, 1).font = { size: 9, color: { argb: 'FF5B6573' } };
      ws.getCell(2, 1).alignment = { indent: 1 };
      if (back) {
        var b = ws.getCell(3, 1);
        b.value = { text: '← ' + names.summary, hyperlink: "#'" + names.summary + "'!A1" };
        b.font = { size: 9, color: { argb: 'FF1F4E79' }, underline: true };
      }
    }
    /** Tableau : en-tête, lignes alternées, formats, filtre auto, volets figés. */
    function table(ws, top, headers, rows, formats, opts) {
      opts = opts || {};
      var h = ws.getRow(top);
      h.values = headers;
      h.height = 30;
      h.eachCell(function (c, col) {
        c.font = { bold: true, size: 9, color: { argb: 'FFFFFFFF' } };
        c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF1F4E79' } };
        c.alignment = { vertical: 'middle', horizontal: col === 1 || (opts.textCols || []).indexOf(col) !== -1 ? 'left' : 'center', wrapText: true };
        c.border = border;
      });
      rows.forEach(function (values, i) {
        var r = ws.getRow(top + 1 + i);
        r.values = values;
        for (var col = 1; col <= headers.length; col++) {
          var c = r.getCell(col);
          var text = col === 1 || (opts.textCols || []).indexOf(col) !== -1;
          c.border = border;
          c.font = { size: 9, bold: col === 1 };
          c.alignment = { vertical: 'middle', horizontal: text ? 'left' : 'right' };
          if (formats[col - 1]) c.numFmt = formats[col - 1];
          if (i % 2 === 1) c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF7F8FA' } };
        }
        if (opts.style) opts.style(r, values);
      });
      var last = top + rows.length;
      if (opts.total) {
        last++;
        var t = ws.getRow(last);
        t.values = opts.total;
        for (var col2 = 1; col2 <= headers.length; col2++) {
          var tc = t.getCell(col2);
          tc.font = { size: 9, bold: true };
          tc.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEF4' } };
          tc.border = { top: { style: 'medium', color: { argb: 'FF1F4E79' } }, bottom: thin, left: thin, right: thin };
          tc.alignment = { horizontal: col2 === 1 ? 'left' : 'right' };
          if (formats[col2 - 1]) tc.numFmt = formats[col2 - 1];
        }
      }
      if (rows.length) {
        ws.autoFilter = { from: { row: top, column: 1 }, to: { row: top + rows.length, column: headers.length } };
      } else {
        ws.getCell(top + 1, 1).value = '—';
      }
      ws.views = [{ state: 'frozen', ySplit: top, xSplit: 1, showGridLines: false }];
      ws.pageSetup.printTitlesRow = top + ':' + top;
      return last;
    }
    function widths(ws, list) {
      list.forEach(function (w, i) { ws.getColumn(i + 1).width = w; });
    }
    function image(ws, dataUrl, col, row, w, h) {
      if (dataUrl) ws.addImage(wb.addImage({ base64: dataUrl, extension: 'png' }), { tl: { col: col, row: row }, ext: { width: w, height: h } });
    }

    // ---- 1. Synthèse : tuiles d'indicateurs, sommaire, graphiques
    var ws = newSheet(names.summary, '1F4E79', true);
    banner(ws, L.title, 12, false);
    ws.mergeCells(4, 1, 4, 12);
    ws.getCell(4, 1).value = L.kpis;
    ws.getCell(4, 1).font = { bold: true, size: 11, color: { argb: 'FF1F4E79' } };
    ws.getCell(4, 1).border = { bottom: { style: 'medium', color: { argb: 'FF1F4E79' } } };
    p.kpis.forEach(function (k, i) {
      var col = 1 + i * 2;
      [[5, k.label, { size: 8, bold: true, color: { argb: 'FF5B6573' } }],
        [6, k.value === null || k.value === undefined ? '–' : k.value, { size: 18, bold: true, color: { argb: 'FF' + (LEVEL_HEX[k.level] || '1B2430') } }, kpiFormat(k, L.currency)],
        [7, k.hint || '', { size: 8, color: { argb: 'FF5B6573' } }]].forEach(function (spec) {
        ws.mergeCells(spec[0], col, spec[0], col + 1);
        var c = ws.getCell(spec[0], col);
        c.value = spec[1];
        c.font = spec[2];
        if (spec[3]) c.numFmt = spec[3];
        c.alignment = { horizontal: 'center', vertical: 'middle', wrapText: true };
        c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF1F5F9' } };
        c.border = { left: { style: 'thick', color: { argb: 'FFFFFFFF' } }, right: { style: 'thick', color: { argb: 'FFFFFFFF' } },
          top: spec[0] === 5 ? { style: 'thick', color: { argb: 'FF' + (LEVEL_HEX[k.level] || '1F4E79') } } : undefined };
      });
    });
    ws.getRow(5).height = 28; ws.getRow(6).height = 34; ws.getRow(7).height = 26;

    // Sommaire (liens vers les feuilles)
    ws.getCell(9, 1).value = L.contents;
    ws.getCell(9, 1).font = { bold: true, size: 11, color: { argb: 'FF1F4E79' } };
    [[names.sites, p.sites.length], [names.causes, p.causes.length], [names.top, p.top.length], [names.operators, p.operators.length]].forEach(function (item, i) {
      var c = ws.getCell(10 + i, 1);
      c.value = { text: '→ ' + item[0], hyperlink: "#'" + item[0] + "'!A1" };
      c.font = { size: 10, color: { argb: 'FF1F4E79' }, underline: true };
      ws.mergeCells(10 + i, 1, 10 + i, 3);
      var n = ws.getCell(10 + i, 4);
      n.value = item[1];
      n.font = { size: 9, color: { argb: 'FF5B6573' } };
      n.numFmt = '0" ' + L.lines + '"';
    });
    image(ws, images && images.causes, 4.2, 8.5, 360, 205);
    image(ws, images && images.availability, 8.2, 8.5, 360, 205);
    ws.getCell(21, 1).value = L.confidential;
    ws.getCell(21, 1).font = { italic: true, size: 8, color: { argb: 'FF8D9098' } };
    widths(ws, [15, 15, 15, 15, 15, 15, 15, 15, 15, 15, 15, 15]);
    ws.views = [{ showGridLines: false }];

    // ---- 2. Par site
    var sites = newSheet(names.sites, '1E7A4C', true);
    banner(sites, L.by_site, L.cols_site.length, true);
    var siteFormats = [null, '0', '0.0" %"', '0', '0', '0', '0', '0.0', '0.0', money, '0.0'];
    var t = p.totals;
    var endSites = table(sites, 5, L.cols_site, p.sites, siteFormats, {
      total: [L.total, t[1], t[0], t[2], t[3], t[4], t[5], t[6], null, t[7], t[8]],
      style: function (row, values) {
        var lvl = availabilityLevel(values[2]);
        if (lvl) row.getCell(3).font = { size: 9, bold: true, color: { argb: 'FF' + LEVEL_HEX[lvl] } };
        if (values[4] > 0) row.getCell(5).font = { size: 9, bold: true, color: { argb: 'FFB42318' } };
      }
    });
    // Barre de données sur la disponibilité (lecture visuelle immédiate)
    if (p.sites.length) {
      sites.addConditionalFormatting({
        ref: 'C6:C' + (5 + p.sites.length),
        rules: [{ type: 'dataBar', minLength: 0, maxLength: 100, cfvo: [{ type: 'num', value: 0 }, { type: 'num', value: 100 }], color: { argb: 'FF8FB8DE' } }]
      });
    }
    image(sites, images && images.availability, 0, endSites + 1.5, 520, 250);
    widths(sites, [26, 9, 14, 10, 11, 11, 11, 15, 10, 18, 13]);

    // ---- 3. Causes des pannes
    var causes = newSheet(names.causes, 'B42318', false);
    banner(causes, L.causes, 3, true);
    var sum = p.causes.reduce(function (s, c) { return s + c[1]; }, 0);
    var endCauses = table(causes, 5, [L.causes, L.count, L.share], p.causes.map(function (c) { return [c[0], c[1], c[2] / 100]; }), [null, '0', '0.0%'], {
      total: p.causes.length ? [L.total, sum, 1] : null
    });
    if (p.causes.length) {
      causes.addConditionalFormatting({
        ref: 'C6:C' + (5 + p.causes.length),
        rules: [{ type: 'dataBar', cfvo: [{ type: 'num', value: 0 }, { type: 'num', value: 1 }], color: { argb: 'FFE59A92' } }]
      });
    }
    image(causes, images && images.causes, 0, endCauses + 1.5, 460, 260);
    widths(causes, [34, 12, 12]);

    // ---- 4. Engins pénalisants
    var top = newSheet(names.top, 'B54708', true);
    banner(top, L.top, L.cols_top.length, true);
    var topSum = p.top.reduce(function (acc, r) { return [acc[0] + r[2], acc[1] + r[3], acc[2] + r[4]]; }, [0, 0, 0]);
    table(top, 5, L.cols_top, p.top, [null, null, '0', '0.0', money], {
      textCols: [2],
      total: p.top.length ? [L.total, '', topSum[0], topSum[1], topSum[2]] : null
    });
    if (p.top.length) {
      top.addConditionalFormatting({
        ref: 'D6:D' + (5 + p.top.length),
        rules: [{ type: 'dataBar', cfvo: [{ type: 'min' }, { type: 'max' }], color: { argb: 'FFF2B77E' } }]
      });
    }
    widths(top, [40, 18, 12, 16, 18]);

    // ---- 5. Conducteurs
    var ops = newSheet(names.operators, '5B3FA6', false);
    banner(ops, L.operators, L.cols_ops.length, true);
    table(ops, 5, L.cols_ops, p.operators, [null, null, '0', '0'], {
      textCols: [2],
      style: function (row, values) {
        if (values[3] > 0) row.getCell(4).font = { size: 9, bold: true, color: { argb: 'FFB42318' } };
      }
    });
    widths(ops, [30, 18, 12, 22]);

    return wb;
  }

  /** PDF exécutif A4 paysage : bandeau, tuiles d'indicateurs, tableaux, graphiques. */
  function reportDocDefinition(p, images, locale) {
    var L = p.labels;
    var n = function (v, d) { return v === null || v === undefined ? '—' : Core.formatNumber(v, locale, d); };
    var tableLayout = {
      hLineColor: function () { return '#DDE1E6'; },
      vLineWidth: function () { return 0; },
      hLineWidth: function (i) { return i === 1 ? 1.2 : 0.5; },
      fillColor: function (i) { return i > 0 && i % 2 === 0 ? '#F7F8FA' : null; },
      paddingTop: function () { return 4; },
      paddingBottom: function () { return 4; }
    };
    function th(list, alignFirstLeft) {
      return list.map(function (h, i) { return { text: h, style: 'th', alignment: i === 0 && alignFirstLeft !== false ? 'left' : 'right' }; });
    }
    function section(text) {
      return { text: text, fontSize: 11, bold: true, color: ACCENT, margin: [0, 14, 0, 6] };
    }

    var kpiCells = p.kpis.map(function (k) {
      return {
        stack: [
          { text: k.label.toUpperCase(), fontSize: 7, bold: true, color: '#5B6573' },
          { text: kpiText(k, locale), fontSize: 17, bold: true, color: '#' + (LEVEL_HEX[k.level] || '1B2430'), margin: [0, 3, 0, 2] },
          { text: k.hint || ' ', fontSize: 7, color: '#5B6573' }
        ],
        fillColor: '#F1F5F9', margin: [8, 7, 8, 7]
      };
    });

    var siteBody = [th(L.cols_site)];
    p.sites.forEach(function (s) {
      var lvl = availabilityLevel(s[2]);
      siteBody.push([
        { text: s[0], bold: true }, { text: n(s[1], 0), alignment: 'right' },
        { text: s[2] === null ? '—' : n(s[2], 1) + ' %', alignment: 'right', bold: true, color: lvl ? '#' + LEVEL_HEX[lvl] : null },
        { text: n(s[3], 0), alignment: 'right' }, { text: n(s[4], 0), alignment: 'right', color: s[4] > 0 ? '#B42318' : null, bold: s[4] > 0 },
        { text: n(s[5], 0), alignment: 'right' }, { text: n(s[6], 0), alignment: 'right' }, { text: n(s[7], 1), alignment: 'right' },
        { text: n(s[8], 1), alignment: 'right' }, { text: Core.formatMoney(s[9], locale), alignment: 'right' }, { text: n(s[10], 0), alignment: 'right' }
      ]);
    });
    var t = p.totals;
    siteBody.push([L.total, n(t[1], 0), t[0] === null ? '—' : n(t[0], 1) + ' %', n(t[2], 0), n(t[3], 0), n(t[4], 0), n(t[5], 0), n(t[6], 1), '', Core.formatMoney(t[7], locale), n(t[8], 0)]
      .map(function (v, i) { return { text: v, bold: true, alignment: i === 0 ? 'left' : 'right', fillColor: '#E8EEF4' }; }));

    var causeRows = [th([L.causes, L.count, L.share])].concat(p.causes.map(function (c) {
      return [c[0], { text: n(c[1], 0), alignment: 'right' }, { text: n(c[2], 1) + ' %', alignment: 'right' }];
    }));
    var topRows = [th(L.cols_top)].concat(p.top.map(function (r) {
      return [{ text: r[0], bold: true }, r[1], { text: n(r[2], 0), alignment: 'right' }, { text: n(r[3], 1), alignment: 'right' }, { text: Core.formatMoney(r[4], locale), alignment: 'right' }];
    }));
    var opRows = [th(L.cols_ops)].concat(p.operators.map(function (r) {
      return [{ text: r[0], bold: true }, r[1], { text: n(r[2], 0), alignment: 'right' }, { text: n(r[3], 0), alignment: 'right', color: r[3] > 0 ? '#B42318' : null, bold: r[3] > 0 }];
    }));
    function block(title, rows, widths) {
      return rows.length > 1
        ? [section(title), { table: { headerRows: 1, widths: widths, body: rows }, layout: tableLayout }]
        : [section(title), { text: '—', color: '#5B6573' }];
    }

    var charts = [];
    if (images && images.causes) charts.push({ stack: [section(L.causes), { image: images.causes, fit: [360, 170] }], unbreakable: true });
    if (images && images.availability) charts.push({ stack: [section(L.availability_chart), { image: images.availability, fit: [360, 170] }], unbreakable: true });

    return {
      pageOrientation: 'landscape',
      pageSize: 'A4',
      pageMargins: [28, 28, 28, 36],
      defaultStyle: { fontSize: 8 },
      styles: pdfStyles(),
      footer: function (current, count) {
        return { columns: [
          { text: 'ETHAN VRSC · ' + L.confidential, fontSize: 7, color: '#8D9098', margin: [28, 12, 0, 0] },
          { text: current + ' / ' + count, alignment: 'right', fontSize: 7, color: '#5B6573', margin: [0, 12, 28, 0] }
        ] };
      },
      content: [
        {
          table: { widths: ['*'], body: [[{ stack: [
            { text: L.title, fontSize: 18, bold: true, color: '#FFFFFF' },
            { text: L.subtitle, fontSize: 8.5, color: '#D6E2EE', margin: [0, 3, 0, 0] }
          ], fillColor: ACCENT, margin: [12, 10, 12, 10] }]] },
          layout: 'noBorders'
        },
        section(L.kpis),
        { table: { widths: p.kpis.map(function () { return '*'; }), body: [kpiCells] }, layout: { hLineWidth: function () { return 0; }, vLineWidth: function () { return 4; }, vLineColor: function () { return '#FFFFFF'; } } },
        section(L.by_site),
        { table: { headerRows: 1, widths: ['*', 32, 56, 44, 38, 44, 44, 58, 40, 74, 50], body: siteBody }, layout: tableLayout },
        charts.length ? { columns: charts, columnGap: 20 } : { text: '' },
        { columns: [
          { width: '*', stack: block(images && images.causes ? L.causes + ' — ' + L.count : L.causes, causeRows, ['*', 40, 44]) },
          { width: '*', stack: block(L.operators, opRows, ['*', 70, 44, 60]) }
        ], columnGap: 20 },
        { stack: block(L.top, topRows, ['*', 90, 50, 70, 80]), unbreakable: true }
      ]
    };
  }

  function exportReportExcel(ExcelJS, payload, images, locale) {
    return brandWorkbook(buildReportWorkbook(ExcelJS, payload, images, locale)).xlsx.writeBuffer().then(function (buffer) {
      saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
        Core.exportFileName(payload.labels.title, 'xlsx'));
    });
  }

  function exportReportPdf(pdfMake, payload, images, locale) {
    downloadPdf(pdfMake, reportDocDefinition(payload, images, locale), Core.exportFileName(payload.labels.title, 'pdf'));
  }

  /**
   * La police Roboto embarquée par pdfmake ne contient pas les espaces fines (U+202F séparateur de milliers
   * français, U+2009) : elles s'affichent en caractères parasites. On les remplace par l'espace insécable U+00A0
   * dans tout le document (textes, cellules, pieds de page générés).
   */
  var PDF_UNSUPPORTED_SPACES = /[\u202F\u2009\u2007]/g;
  function pdfSafe(node) {
    if (typeof node === 'string') return node.replace(PDF_UNSUPPORTED_SPACES, '\u00A0');
    if (typeof node === 'function') {
      return function () { return pdfSafe(node.apply(this, arguments)); };
    }
    if (Array.isArray(node)) return node.map(pdfSafe);
    if (node && typeof node === 'object') {
      var out = {};
      Object.keys(node).forEach(function (k) {
        // Images (data URL) et couleurs : inchangées
        out[k] = k === 'image' || k === 'svg' ? node[k] : pdfSafe(node[k]);
      });
      return out;
    }
    return node;
  }

  // --- Logo VRSC dans les classeurs Excel ------------------------------------------------
  // Excel n'affiche pas le SVG : le navigateur fournit deux PNG (couleur, blanc pour les bandeaux foncés).
  var excelLogo = null;

  function setExcelLogo(logo) {
    excelLogo = logo && logo.color ? logo : null;
  }

  /** Couleur de fond (argb) foncée ? Le logo blanc est alors utilisé. */
  function isDark(argb) {
    if (!argb || argb.length < 8) return false;
    var r = parseInt(argb.substr(2, 2), 16), g = parseInt(argb.substr(4, 2), 16), b = parseInt(argb.substr(6, 2), 16);
    return (0.299 * r + 0.587 * g + 0.114 * b) < 140;
  }

  /** Dernière colonne du bandeau de la ligne 1 (fusion A1:…1), sinon dernière colonne utilisée. */
  function bannerLastCol(sheet) {
    var merges = (sheet.model && sheet.model.merges) || [];
    for (var i = 0; i < merges.length; i++) {
      var m = /^A1:([A-Z]+)1$/.exec(merges[i]);
      if (m) return m[1].split('').reduce(function (n, ch) { return n * 26 + ch.charCodeAt(0) - 64; }, 0);
    }
    return Math.max(1, sheet.columnCount || 1);
  }

  /**
   * Pose le logo VRSC à droite du bandeau titre (ligne 1) de chaque feuille, sans décaler aucune cellule :
   * formules, filtres, liens internes et volets figés restent intacts.
   */
  function brandWorkbook(wb, logo) {
    var lg = logo === undefined ? excelLogo : logo;
    if (!lg || !wb || typeof wb.addImage !== 'function') return wb;
    var ids = {};
    (wb.worksheets || []).forEach(function (sheet) {
      var row = sheet.getRow(1);
      if (!row || (row.height || 15) < 30) row.height = 30;
      var heightPx = Math.round((row.height || 30) * 96 / 72);
      var h = Math.min(heightPx - 8, 34);
      var w = Math.round(h * (lg.ratio || 3.2));
      var fill = sheet.getCell(1, 1).fill;
      var dark = fill && fill.fgColor && isDark(fill.fgColor.argb) && lg.white;
      var key = dark ? 'white' : 'color';
      if (!ids[key]) ids[key] = wb.addImage({ base64: lg[key], extension: 'png' });
      // Ancre : on remonte depuis la dernière colonne jusqu'à disposer de la largeur du logo (+ marge).
      var need = w + 10;
      var col = bannerLastCol(sheet);
      var acc = 0;
      var px = 0;
      while (col >= 1) {
        px = Math.round(((sheet.getColumn(col).width || 9) * 7) + 5);
        if (acc + px >= need) break;
        acc += px;
        col--;
      }
      var tlCol = col < 1 ? 0 : (col - 1) + (acc + px - need) / px;
      sheet.addImage(ids[key], { tl: { col: tlCol, row: (heightPx - h) / 2 / heightPx }, ext: { width: w, height: h }, editAs: 'oneCell' });
    });
    return wb;
  }

  // --- Logo VRSC en tête de tous les PDF ----------------------------------------------
  var brandLogo = null;

  /** Logo (SVG) utilisé en tête des PDF ; chargé une fois par le navigateur. */
  function setLogo(svg) {
    brandLogo = svg || null;
  }

  /** Largeur utile d'une page (points) selon le format, l'orientation et les marges. */
  function usableWidth(doc) {
    var sizes = { A4: [595.28, 841.89], A3: [841.89, 1190.55] };
    var size = sizes[doc.pageSize] || sizes.A4;
    var width = doc.pageOrientation === 'landscape' ? size[1] : size[0];
    var m = doc.pageMargins === undefined ? 40 : doc.pageMargins;
    var left = Array.isArray(m) ? m[0] : m;
    var right = Array.isArray(m) ? (m.length === 2 ? m[0] : m[2]) : m;
    return Math.round(width - left - right);
  }

  /** Le document affiche-t-il déjà le logo (rapports exécutifs) ? */
  function hasLogo(doc) {
    return JSON.stringify((doc.content || []).slice(0, 2)).indexOf('"svg"') !== -1;
  }

  /**
   * Ajoute le bandeau VRSC (logo, « ETHAN VRSC · VRSC SARL », filet bleu et orange) en tête de la première page,
   * sauf si le document l'a déjà ou le refuse (noBrand). Le document d'origine n'est pas modifié.
   */
  function brandDocument(doc, logo) {
    var svg = logo === undefined ? brandLogo : logo;
    if (!svg || !doc || doc.noBrand || !Array.isArray(doc.content) || hasLogo(doc)) return doc;
    var width = usableWidth(doc);
    var band = {
      stack: [
        { columns: [
          { svg: svg, width: 92 },
          { text: 'ETHAN VRSC · VRSC SARL', alignment: 'right', fontSize: 7, color: '#5B6573', margin: [0, 12, 0, 0] }
        ] },
        { canvas: [
          { type: 'line', x1: 0, y1: 0, x2: width, y2: 0, lineWidth: 1.2, lineColor: '#0D5487' },
          { type: 'line', x1: 0, y1: 0, x2: 80, y2: 0, lineWidth: 1.2, lineColor: '#F5A369' }
        ], margin: [0, 6, 0, 10] }
      ]
    };
    var out = {};
    Object.keys(doc).forEach(function (k) { out[k] = doc[k]; });
    out.content = [band].concat(doc.content);
    return out;
  }

  /** Génère et télécharge un PDF après normalisation des caractères non pris en charge par la police. */
  function downloadPdf(pdfMake, doc, filename) {
    // Dans l'application, le PDF est d'abord présenté dans une fenêtre d'aperçu (téléchargement ou impression ensuite).
    if (pdfPresenter) return pdfPresenter(pdfBlob(pdfMake, doc), filename, (doc.info && doc.info.title) || '');
    pdfMake.createPdf(pdfSafe(brandDocument(doc))).download(filename);
    return null;
  }

  var pdfPresenter = null;
  var savedListener = null;

  /** Fonction (promesse du Blob, nom de fichier, titre) qui présente le PDF au lieu de le télécharger directement. */
  function setPdfPresenter(fn) {
    pdfPresenter = typeof fn === 'function' ? fn : null;
  }

  /** Fonction appelée après l'enregistrement d'un fichier (fin de l'indicateur de chargement). */
  function setSavedListener(fn) {
    savedListener = typeof fn === 'function' ? fn : null;
  }

  /** PDF généré en Blob (aperçu dans une modale avant téléchargement ou impression). */
  function pdfBlob(pdfMake, doc) {
    return new Promise(function (resolve) { pdfMake.createPdf(pdfSafe(brandDocument(doc))).getBlob(resolve); });
  }

  // --- Navigateur -----------------------------------------------------------

  function saveBlob(blob, filename) {
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(url); a.remove(); }, 1000);
    if (savedListener) savedListener(filename);
  }

  // --- Fiche exécutive d'un engin (PDF A4 et classeur Excel multi-feuilles) -----------------

  /**
   * Fiche engin PDF : bandeau (logo, code, période), indicateurs clés, caractéristiques, coûts par nature
   * et sur 12 mois (barres), ordres de travail, préventif, documents, historique d'état. Pied de page paginé.
   */
  function equipmentReportDocDefinition(p, logo, locale) {
    var NAVY = '#0D5487';
    var ORANGE = '#F5A369';
    var GREY = '#5B6573';
    var LINE = '#DDE1E6';
    var TONE = { good: '#1E7A4C', bad: '#B42318', warn: '#B54708' };
    var W = 531; // 595 - 2 × 32
    var money = function (v) { return Core.formatMoney(v, locale); };
    var num = function (v, d) { return Core.formatNumber(v, locale, d); };
    var date = function (v, time) { return v ? Core.formatDate(v, locale, time) : ''; };
    var L = p.labels;

    function heading(text) { return { text: text.toUpperCase(), fontSize: 8, bold: true, color: NAVY, characterSpacing: 0.5, margin: [0, 12, 0, 5] }; }
    function grid(headers, rows, widths, align) {
      return {
        table: {
          headerRows: 1, widths: widths,
          body: [headers.map(function (h, i) { return { text: h, bold: true, color: '#FFFFFF', fillColor: NAVY, fontSize: 7, alignment: align[i] || 'left' }; })]
            .concat(rows.map(function (r) { return r.map(function (c, i) { return typeof c === 'object' && c !== null ? c : { text: String(c === null || c === undefined ? '' : c), fontSize: 7.5, alignment: align[i] || 'left' }; }); }))
        },
        layout: {
          hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; }, vLineWidth: function () { return 0; },
          hLineColor: function () { return LINE; }, fillColor: function (row) { return row > 0 && row % 2 === 0 ? '#F5F7FA' : null; },
          paddingTop: function () { return 3; }, paddingBottom: function () { return 3; }
        }
      };
    }
    function empty() { return { text: L.none, color: GREY, fontSize: 8 }; }

    var tiles = p.kpis.map(function (k) {
      return {
        table: { widths: ['*'], body: [[{ stack: [
          { text: k.label, fontSize: 6.5, color: GREY, bold: true },
          { text: k.value, fontSize: 12, bold: true, color: '#1D2733', margin: [0, 2, 0, 1] },
          { text: k.hint || ' ', fontSize: 6.5, color: GREY }
        ], margin: [5, 5, 5, 5] }]] },
        layout: { hLineWidth: function () { return 0.5; }, vLineWidth: function (i) { return i === 0 ? 2 : 0.5; }, hLineColor: function () { return LINE; }, vLineColor: function (i) { return i === 0 ? NAVY : LINE; } }
      };
    });

    var identity = {
      table: { widths: [92, '*'], body: p.identity.map(function (r) { return [{ text: r[0], color: GREY, fontSize: 7.5 }, { text: r[1], fontSize: 7.5, bold: true }]; }) },
      layout: { hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; }, vLineWidth: function () { return 0; }, hLineColor: function () { return LINE; }, paddingTop: function () { return 2.5; }, paddingBottom: function () { return 2.5; } }
    };

    var right;
    if (p.show_costs) {
      var months = p.months.rows;
      var max = Math.max.apply(null, months.map(function (m) { return m[1]; }).concat([1]));
      var bw = 230 / Math.max(1, months.length);
      var bars = [];
      months.forEach(function (m, i) {
        var h = Math.round((m[1] / max) * 56 * 10) / 10;
        bars.push({ type: 'rect', x: i * bw + 2, y: 60 - h, w: bw - 4, h: Math.max(0.5, h), color: i === months.length - 1 ? ORANGE : '#9DB8D2' });
      });
      right = { stack: [
        heading(L.cost_kinds),
        p.cost_kinds.rows.length
          ? grid(p.cost_kinds.headers, p.cost_kinds.rows.map(function (r) { return [r[0], money(r[1]), num(r[2], 1) + ' %']; })
            .concat([[{ text: L.total, bold: true, fontSize: 7.5 }, { text: money(p.cost_kinds.total), bold: true, fontSize: 7.5, alignment: 'right' }, '']]), ['*', 80, 40], ['left', 'right', 'right'])
          : empty(),
        heading(L.months),
        { canvas: bars },
        { columns: [{ text: months.length ? months[0][0] : '', fontSize: 6, color: GREY }, { text: months.length ? months[months.length - 1][0] : '', fontSize: 6, color: GREY, alignment: 'right' }], margin: [0, 2, 0, 0] }
      ] };
    } else {
      right = { stack: [heading(L.preventive), p.preventive.rows.length ? grid(p.preventive.headers.slice(0, 3), p.preventive.rows.map(function (r) { return r.slice(0, 3); }), ['*', 70, 70], []) : empty()] };
    }

    var wo = p.work_orders.rows.slice(0, 12).map(function (r) {
      return [{ text: r[0], fontSize: 7.5, bold: true }, r[1], r[2], r[3], date(r[4]), r[5] ? date(r[5]) : '—', r[6] > 0 ? money(r[6]) : '—'];
    });
    var docs = p.documents.rows.map(function (r) { return [r[0], r[1] || '—', r[2], { text: r[3], fontSize: 7.5, bold: true, color: TONE[r[4]] || '#1D2733' }]; });
    var hist = p.history.rows.slice(0, 8).map(function (r) { return [date(r[0], true), r[1], r[2], r[3], r[4]]; });

    var content = [
      { columns: [
        logo ? { svg: logo, width: 104 } : { text: 'VRSC', fontSize: 18, bold: true, color: NAVY },
        { stack: [
          { text: p.title, fontSize: 9, color: GREY, alignment: 'right', bold: true, characterSpacing: 0.5 },
          { text: p.code + ' — ' + p.name, fontSize: 15, bold: true, color: NAVY, alignment: 'right', margin: [0, 2, 0, 0] },
          { text: p.subtitle, fontSize: 7.5, color: GREY, alignment: 'right', margin: [0, 2, 0, 0] }
        ] }
      ] },
      { canvas: [{ type: 'line', x1: 0, y1: 0, x2: W, y2: 0, lineWidth: 1.5, lineColor: NAVY }, { type: 'line', x1: 0, y1: 0, x2: 80, y2: 0, lineWidth: 1.5, lineColor: ORANGE }], margin: [0, 6, 0, 10] },
      { columns: tiles, columnGap: 6 },
      { columns: [{ width: '*', stack: [heading(L.identity), identity] }, { width: 240, stack: right.stack }], columnGap: 16 },
      heading(L.work_orders),
      wo.length ? grid(p.work_orders.headers, wo, [62, '*', 52, 52, 48, 48, 54], ['left', 'left', 'left', 'left', 'left', 'left', 'right']) : empty()
    ];
    // Titre et tableau insécables : un titre ne reste jamais seul en bas de page.
    function block(title, body) { return { stack: [heading(title), body], unbreakable: true }; }
    if (p.show_costs) {
      content.push(block(L.preventive, p.preventive.rows.length ? grid(p.preventive.headers, p.preventive.rows, ['*', 120, 120, 40], []) : empty()));
    }
    content.push(block(L.documents, docs.length ? grid(p.documents.headers, docs, [70, '*', 50, 70], []) : empty()));
    content.push(block(L.history, hist.length ? grid(p.history.headers, hist, [62, 70, 70, '*', 70], []) : empty()));

    return {
      pageSize: 'A4',
      pageMargins: [32, 28, 32, 36],
      defaultStyle: { fontSize: 8, color: '#1D2733' },
      info: { title: p.title + ' ' + p.code, author: 'ETHAN VRSC', creator: 'ETHAN VRSC' },
      footer: function (current, count) {
        return { columns: [
          { text: 'ETHAN VRSC · VRSC SARL — ' + (p.confidential || '') + ' · ' + (p.generated || ''), fontSize: 6.5, color: GREY, margin: [32, 12, 0, 0] },
          { text: current + ' / ' + count, alignment: 'right', fontSize: 6.5, color: GREY, margin: [0, 12, 32, 0] }
        ] };
      },
      content: content
    };
  }

  /**
   * Fiche engin Excel : une feuille de synthèse (caractéristiques, indicateurs, coûts par nature avec total en formule)
   * puis une feuille par sujet (coûts mensuels, détail des coûts, OT, préventif, documents, historique, relevés),
   * chacune avec bandeau, en-tête figé, filtre automatique et formats natifs (montants, dates, nombres).
   */
  function buildEquipmentWorkbook(ExcelJS, p) {
    var L = p.labels;
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    wb.title = p.title + ' ' + p.code;
    var MONEY = '#,##0.00 "' + (p.currency || '$') + '"';
    var thin = { style: 'thin', color: { argb: 'FFDDE1E6' } };
    var border = { top: thin, left: thin, bottom: thin, right: thin };

    function toDate(s) {
      if (!s) return null;
      var d = new Date(String(s).replace(' ', 'T') + (String(s).length <= 10 ? 'T00:00:00' : ''));
      return isNaN(d.getTime()) ? s : d;
    }
    function sheet(name, landscape) {
      return wb.addWorksheet(String(name).replace(/[\\/?*[\]:]/g, ' ').slice(0, 31), {
        views: [{ showGridLines: false }],
        pageSetup: { orientation: landscape ? 'landscape' : 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9 },
        headerFooter: { oddFooter: '&8ETHAN VRSC · ' + (p.confidential || '') + '&R&8&P / &N' }
      });
    }
    function banner(ws, title, lastCol) {
      ws.mergeCells(1, 1, 1, lastCol);
      var c = ws.getCell(1, 1);
      c.value = title;
      c.font = { bold: true, size: 15, color: { argb: 'FF0D5487' } };
      c.alignment = { vertical: 'middle' };
      ws.getRow(1).height = 30;
      ws.mergeCells(2, 1, 2, lastCol);
      ws.getCell(2, 1).value = p.code + ' — ' + p.name + ' · ' + p.subtitle;
      ws.getCell(2, 1).font = { size: 9, color: { argb: 'FF5B6573' } };
    }
    /** Tableau à partir de la ligne `top` ; fmts : 'money' | 'date' | 'datetime' | 'int' | 'num' | 'pct' | null par colonne. */
    function table(ws, top, headers, rows, fmts, widths) {
      var head = ws.getRow(top);
      headers.forEach(function (h, i) {
        var cell = head.getCell(i + 1);
        cell.value = h;
        cell.font = { bold: true, color: { argb: 'FFFFFFFF' } };
        cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF0D5487' } };
        cell.alignment = { vertical: 'middle', wrapText: true };
        cell.border = border;
      });
      head.height = 20;
      rows.forEach(function (r, ri) {
        var row = ws.getRow(top + 1 + ri);
        r.slice(0, headers.length).forEach(function (v, ci) {
          var cell = row.getCell(ci + 1);
          var f = fmts[ci];
          cell.value = f === 'date' || f === 'datetime' ? toDate(v) : (v === '' ? null : v);
          if (f === 'money') cell.numFmt = MONEY;
          else if (f === 'date') cell.numFmt = 'dd/mm/yyyy';
          else if (f === 'datetime') cell.numFmt = 'dd/mm/yyyy hh:mm';
          else if (f === 'int') cell.numFmt = '#,##0';
          else if (f === 'num') cell.numFmt = '#,##0.00';
          else if (f === 'pct') cell.numFmt = '0.0" %"';
          cell.border = border;
          if (ri % 2 === 1) cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F7FA' } };
        });
      });
      (widths || []).forEach(function (w, i) { ws.getColumn(i + 1).width = w; });
      if (rows.length) ws.autoFilter = { from: { row: top, column: 1 }, to: { row: top, column: headers.length } };
      return top + 1 + rows.length;
    }
    function listSheet(name, block, fmts, widths, landscape) {
      var ws = sheet(name, landscape);
      banner(ws, name, block.headers.length);
      ws.views = [{ state: 'frozen', ySplit: 4, showGridLines: false }];
      var end = table(ws, 4, block.headers, block.rows, fmts, widths);
      if (!block.rows.length) ws.getCell(5, 1).value = L.none;
      return { ws: ws, end: end };
    }

    // Synthèse
    var s = sheet(L.summary, false);
    banner(s, p.title + ' — ' + p.code, 4);
    var r = 4;
    s.getCell(r, 1).value = L.kpis; s.getCell(r, 1).font = { bold: true, color: { argb: 'FF0D5487' } };
    r = table(s, r + 1, [L.kpis, '', ''], p.kpis.map(function (k) { return [k.label, k.value, k.hint || '']; }), [null, null, null], [30, 26, 34, 16]) + 1;
    s.getCell(r, 1).value = L.identity; s.getCell(r, 1).font = { bold: true, color: { argb: 'FF0D5487' } };
    r = table(s, r + 1, [L.identity, ''], p.identity, [null, null]) + 1;
    if (p.show_costs) {
      s.getCell(r, 1).value = L.cost_kinds; s.getCell(r, 1).font = { bold: true, color: { argb: 'FF0D5487' } };
      var first = r + 2;
      r = table(s, r + 1, p.cost_kinds.headers, p.cost_kinds.rows, [null, 'money', 'pct']);
      if (p.cost_kinds.rows.length) {
        var tot = s.getRow(r);
        tot.getCell(1).value = L.total;
        tot.getCell(2).value = { formula: 'SUM(B' + first + ':B' + (r - 1) + ')', result: p.cost_kinds.total };
        tot.getCell(2).numFmt = MONEY;
        [1, 2, 3].forEach(function (c) { tot.getCell(c).font = { bold: true }; tot.getCell(c).border = border; tot.getCell(c).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEF4' } }; });
      }
      s.autoFilter = undefined;
    }
    s.autoFilter = undefined;

    if (p.show_costs) {
      var m = listSheet(L.months, p.months, ['text', 'money', 'num'], [14, 18, 14]);
      if (p.months.rows.length) {
        var t2 = m.ws.getRow(m.end);
        t2.getCell(1).value = L.total;
        t2.getCell(2).value = { formula: 'SUM(B5:B' + (m.end - 1) + ')' }; t2.getCell(2).numFmt = MONEY;
        t2.getCell(3).value = { formula: 'SUM(C5:C' + (m.end - 1) + ')' }; t2.getCell(3).numFmt = '#,##0.00';
        [1, 2, 3].forEach(function (c) { t2.getCell(c).font = { bold: true }; t2.getCell(c).border = border; });
      }
      listSheet(L.cost_lines, p.cost_lines, ['date', null, null, 'num', 'money', null], [12, 18, 44, 10, 14, 18], true);
    }
    listSheet(L.work_orders, p.work_orders, [null, null, null, null, 'date', 'date', 'money'], [16, 44, 14, 16, 12, 12, 14], true);
    listSheet(L.preventive, p.preventive, [null, null, null, null], [32, 30, 30, 10]);
    listSheet(L.documents, p.documents, [null, null, null, null], [26, 36, 14, 22]);
    listSheet(L.history, p.history, ['datetime', null, null, null, null], [17, 22, 22, 44, 22], true);
    listSheet(L.readings, p.readings, ['datetime', 'int', 'int', 'int', null], [17, 16, 16, 12, 22]);
    return wb;
  }

  // --- Fiche générique (article…) : PDF A4 et classeur Excel à partir d'une même description ---------------
  // p : { title, code, name, subtitle, currency, generated, confidential, filename, labels: { summary, kpis, identity, none },
  //       kpis: [{ label, value, hint }], identity: [[libellé, valeur]], sections: [{ title, headers, rows, formats, widths, pdf_widths, landscape }] }
  // formats par colonne : 'money' | 'qty' | 'delta' (quantité signée) | 'int' | 'date' | 'datetime' | null (texte)
  //   | 'pct' (fraction → %) | 'trend' (variation en fraction : repère ▲ rouge en hausse, ▼ vert en baisse).
  // Options : p.landscape (PDF en paysage), section.footer (ligne de total fournie, en gras).

  var SHEET_NUMERIC = { money: 1, qty: 1, delta: 1, int: 1, pct: 1, trend: 1 };

  /** Fiche PDF : bandeau (logo, code, nom), chiffres clés, identité, puis un tableau par section ; pied de page paginé. */
  function sheetDocDefinition(p, logo, locale) {
    var NAVY = '#0D5487';
    var ORANGE = '#F5A369';
    var GREY = '#5B6573';
    var LINE = '#DDE1E6';
    var W = p.landscape ? 778 : 531;
    var L = p.labels;
    function qty(v) { return Core.formatNumber(v, locale, Number(v) % 1 ? 2 : 0); }
    function cell(v, f) {
      if (v === null || v === undefined || v === '') return { text: '—', fontSize: 7.5, color: GREY, alignment: SHEET_NUMERIC[f] ? 'right' : 'left' };
      if (f === 'money') return { text: Core.formatMoney(v, locale), fontSize: 7.5, alignment: 'right' };
      if (f === 'qty' || f === 'int') return { text: qty(v), fontSize: 7.5, alignment: 'right' };
      if (f === 'delta' && Number(v) === 0) return { text: '0', fontSize: 7.5, alignment: 'right', color: GREY };
      if (f === 'delta') return { text: (Number(v) < 0 ? '−' : '+') + qty(Math.abs(Number(v))), fontSize: 7.5, bold: true, alignment: 'right', color: Number(v) < 0 ? '#B42318' : '#1E7A4C' };
      if (f === 'pct') return { text: Math.round(Number(v) * 100) + ' %', fontSize: 7.5, alignment: 'right' };
      if (f === 'trend') {
        var pct = Math.round(Number(v) * 100);
        if (pct === 0) return { text: '= 0 %', fontSize: 7, alignment: 'right', color: GREY, noWrap: true };
        // Le triangle est dessiné : il n'existe pas dans la police du PDF.
        var tone = pct > 0 ? '#B42318' : '#1E7A4C';
        return { columnGap: 2, columns: [
          { width: 6, canvas: [{ type: 'polyline', closePath: true, color: tone, lineWidth: 0, lineColor: tone, points: pct > 0 ? [{ x: 0, y: 7 }, { x: 3, y: 2 }, { x: 6, y: 7 }] : [{ x: 0, y: 3 }, { x: 6, y: 3 }, { x: 3, y: 8 }] }] },
          { width: '*', text: Math.abs(pct) + ' %', fontSize: 7, bold: true, color: tone, alignment: 'right', noWrap: true }
        ] };
      }
      if (f === 'date' || f === 'datetime') return { text: Core.formatDate(v, locale, f === 'datetime'), fontSize: 7.5, noWrap: true };
      // Les flèches ne sont pas dans la police du PDF.
      return { text: String(v).replace(/\s*→\s*/g, ' > ').replace(/\s*←\s*/g, ' < ').trim(), fontSize: 7.5 };
    }
    function heading(text) { return { text: String(text).toUpperCase(), fontSize: 8, bold: true, color: NAVY, characterSpacing: 0.5, margin: [0, 12, 0, 5] }; }
    function grid(s) {
      var formats = s.formats || [];
      return {
        table: {
          headerRows: 1, dontBreakRows: true, widths: s.pdf_widths || s.headers.map(function () { return '*'; }),
          body: [s.headers.map(function (h, i) { return { text: h, bold: true, color: '#FFFFFF', fillColor: NAVY, fontSize: 7, alignment: SHEET_NUMERIC[formats[i]] ? 'right' : 'left' }; })]
            .concat(s.rows.map(function (r) { return s.headers.map(function (h, i) { return cell(r[i], formats[i]); }); }))
            .concat(s.footer ? [s.headers.map(function (h, i) {
              var c = cell(s.footer[i] === null && i > 0 ? '' : s.footer[i], formats[i]);
              if (c.columns) return { stack: [c], fillColor: '#E8EEF4' };
              c.bold = true; c.fillColor = '#E8EEF4';
              if (c.text === '—') c.text = '';
              return c;
            })] : [])
        },
        layout: {
          hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; }, vLineWidth: function () { return 0; },
          hLineColor: function () { return LINE; }, fillColor: function (row) { return row > 0 && row % 2 === 0 ? '#F5F7FA' : null; },
          paddingTop: function () { return 3; }, paddingBottom: function () { return 3; }
        }
      };
    }
    var tiles = p.kpis.map(function (k) {
      return {
        table: { widths: ['*'], body: [[{ stack: [
          { text: k.label, fontSize: 6.5, color: GREY, bold: true },
          { text: k.value, fontSize: 12, bold: true, color: '#1D2733', margin: [0, 2, 0, 1] },
          { text: k.hint || ' ', fontSize: 6.5, color: GREY }
        ], margin: [5, 5, 5, 5] }]] },
        layout: { hLineWidth: function () { return 0.5; }, vLineWidth: function (i) { return i === 0 ? 2 : 0.5; }, hLineColor: function () { return LINE; }, vLineColor: function (i) { return i === 0 ? NAVY : LINE; } }
      };
    });
    // Identité sur deux colonnes de paires libellé / valeur.
    var half = Math.ceil(p.identity.length / 2);
    function pairs(list) {
      return {
        table: { widths: [86, '*'], body: list.map(function (r) { return [{ text: r[0], color: GREY, fontSize: 7.5 }, { text: String(r[1]), fontSize: 7.5, bold: true }]; }) },
        layout: { hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; }, vLineWidth: function () { return 0; }, hLineColor: function () { return LINE; }, paddingTop: function () { return 2.5; }, paddingBottom: function () { return 2.5; } }
      };
    }
    var content = [
      { columns: [
        logo ? { svg: logo, width: 104 } : { text: 'VRSC', fontSize: 18, bold: true, color: NAVY },
        { stack: [
          { text: p.title, fontSize: 9, color: GREY, alignment: 'right', bold: true, characterSpacing: 0.5 },
          { text: p.code + ' — ' + p.name, fontSize: 15, bold: true, color: NAVY, alignment: 'right', margin: [0, 2, 0, 0] },
          { text: p.subtitle, fontSize: 7.5, color: GREY, alignment: 'right', margin: [0, 2, 0, 0] }
        ] }
      ] },
      { canvas: [{ type: 'line', x1: 0, y1: 0, x2: W, y2: 0, lineWidth: 1.5, lineColor: NAVY }, { type: 'line', x1: 0, y1: 0, x2: 80, y2: 0, lineWidth: 1.5, lineColor: ORANGE }], margin: [0, 6, 0, 10] },
      { columns: tiles, columnGap: 6 },
      heading(L.identity),
      { columns: [pairs(p.identity.slice(0, half)), p.identity.length > half ? pairs(p.identity.slice(half)) : { text: '' }], columnGap: 16 }
    ];
    p.sections.forEach(function (s) {
      var body = s.rows.length ? grid(s) : { text: L.none, color: GREY, fontSize: 8 };
      // Un titre ne reste jamais seul en bas de page : les courts tableaux sont insécables, les longs gardent leur en-tête répété.
      if (s.rows.length <= 12) content.push({ stack: [heading(s.title), body], unbreakable: true });
      else { content.push(heading(s.title)); content.push(body); }
    });
    // Bon à signer : une case par signataire (nom, date, signature), jamais coupée entre deux pages.
    if (p.signatures && p.signatures.length) {
      content.push({ unbreakable: true, margin: [0, 22, 0, 0], columnGap: 14, columns: p.signatures.map(function (label) {
        return { stack: [
          { text: String(label).toUpperCase(), fontSize: 7, bold: true, color: GREY, characterSpacing: 0.5 },
          { canvas: [{ type: 'rect', x: 0, y: 4, w: 167, h: 58, r: 3, lineWidth: 0.6, lineColor: LINE }] }
        ] };
      }) });
    }
    return {
      pageSize: 'A4',
      pageOrientation: p.landscape ? 'landscape' : 'portrait',
      pageMargins: [32, 28, 32, 36],
      defaultStyle: { fontSize: 8, color: '#1D2733' },
      info: { title: p.title + ' ' + p.code, author: 'ETHAN VRSC', creator: 'ETHAN VRSC' },
      footer: function (current, count) {
        return { columns: [
          { text: 'ETHAN VRSC · VRSC SARL — ' + (p.confidential || '') + ' · ' + (p.generated || ''), fontSize: 6.5, color: GREY, margin: [32, 12, 0, 0] },
          { text: current + ' / ' + count, alignment: 'right', fontSize: 6.5, color: GREY, margin: [0, 12, 32, 0] }
        ] };
      },
      content: content
    };
  }

  /** Fiche Excel : une feuille de synthèse (chiffres clés, identité) puis une feuille par section, formats natifs, en-tête figé, filtre. */
  function buildSheetWorkbook(ExcelJS, p) {
    var L = p.labels;
    var wb = new ExcelJS.Workbook();
    wb.creator = 'ETHAN VRSC';
    wb.title = p.title + ' ' + p.code;
    var FMT = { money: '#,##0.00 "' + (p.currency || '$') + '"', qty: '#,##0.##', delta: '+#,##0.##;-#,##0.##;0', int: '#,##0', date: 'dd/mm/yyyy', datetime: 'dd/mm/yyyy hh:mm',
      pct: '0%', trend: '[Red]"▲" 0%;[Color10]"▼" 0%;"=" 0%' };
    var thin = { style: 'thin', color: { argb: 'FFDDE1E6' } };
    var border = { top: thin, left: thin, bottom: thin, right: thin };
    function toDate(s) {
      var d = new Date(String(s).replace(' ', 'T') + (String(s).length <= 10 ? 'T00:00:00' : ''));
      if (isNaN(d.getTime())) return s;
      // ExcelJS écrit les dates en UTC : on décale pour retrouver l'heure locale dans le classeur.
      return new Date(d.getTime() - d.getTimezoneOffset() * 60000);
    }
    function sheet(name, landscape) {
      return wb.addWorksheet(String(name).replace(/[\\/?*[\]:]/g, ' ').slice(0, 31), {
        views: [{ showGridLines: false }],
        pageSetup: { orientation: landscape ? 'landscape' : 'portrait', fitToPage: true, fitToWidth: 1, fitToHeight: 0, paperSize: 9 },
        headerFooter: { oddFooter: '&8ETHAN VRSC · ' + (p.confidential || '') + '&R&8&P / &N' }
      });
    }
    function banner(ws, title, lastCol) {
      ws.mergeCells(1, 1, 1, lastCol);
      var c = ws.getCell(1, 1);
      c.value = title;
      c.font = { bold: true, size: 15, color: { argb: 'FF0D5487' } };
      c.alignment = { vertical: 'middle' };
      ws.getRow(1).height = 30;
      ws.mergeCells(2, 1, 2, lastCol);
      ws.getCell(2, 1).value = p.code + ' — ' + p.name + ' · ' + p.subtitle;
      ws.getCell(2, 1).font = { size: 9, color: { argb: 'FF5B6573' } };
    }
    function table(ws, top, headers, rows, formats, widths) {
      var head = ws.getRow(top);
      headers.forEach(function (h, i) {
        var c = head.getCell(i + 1);
        c.value = h;
        c.font = { bold: true, color: { argb: 'FFFFFFFF' } };
        c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF0D5487' } };
        c.alignment = { vertical: 'middle', wrapText: true, horizontal: SHEET_NUMERIC[formats[i]] ? 'right' : 'left' };
        c.border = border;
      });
      head.height = 20;
      rows.forEach(function (r, ri) {
        var row = ws.getRow(top + 1 + ri);
        headers.forEach(function (h, ci) {
          var c = row.getCell(ci + 1);
          var f = formats[ci];
          var v = r[ci];
          var blank = v === null || v === undefined || v === '';
          c.value = blank ? null : (f === 'date' || f === 'datetime' ? toDate(v) : (SHEET_NUMERIC[f] ? Number(v) : v));
          if (FMT[f]) c.numFmt = FMT[f];
          if (f === 'delta' && !blank) c.font = { bold: true, color: { argb: Number(v) < 0 ? 'FFB42318' : 'FF1E7A4C' } };
          c.border = border;
          if (ri % 2 === 1) c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F7FA' } };
        });
      });
      (widths || []).forEach(function (w, i) { ws.getColumn(i + 1).width = w; });
      return top + 1 + rows.length;
    }
    function title(ws, row, text) {
      ws.getCell(row, 1).value = text;
      ws.getCell(row, 1).font = { bold: true, color: { argb: 'FF0D5487' } };
    }

    // Synthèse « direction » : cartes de chiffres clés, identité, puis sommaire cliquable vers chaque feuille.
    var s = sheet(L.summary, true);
    var cols = Math.max(4, p.kpis.length);
    banner(s, p.title + ' — ' + p.code, cols);
    for (var ci = 1; ci <= cols; ci++) s.getColumn(ci).width = 26;
    var band = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F7FA' } };
    var accent = { style: 'medium', color: { argb: 'FF0D5487' } };
    p.kpis.forEach(function (k, i) {
      var parts = [[4, k.label, { size: 8, bold: true, color: { argb: 'FF5B6573' } }], [5, k.value, { size: 14, bold: true, color: { argb: 'FF0D5487' } }], [6, k.hint || '', { size: 8, color: { argb: 'FF5B6573' } }]];
      parts.forEach(function (part) {
        var c = s.getCell(part[0], i + 1);
        c.value = part[1];
        c.font = part[2];
        c.fill = band;
        c.alignment = { vertical: 'middle', indent: 1 };
        c.border = { left: accent, top: part[0] === 4 ? thin : undefined, bottom: part[0] === 6 ? thin : undefined, right: thin };
      });
    });
    s.getRow(4).height = 18;
    s.getRow(5).height = 26;
    s.getRow(6).height = 16;
    title(s, 8, L.identity);
    p.identity.forEach(function (pair, i) {
      var row = 9 + i;
      s.getCell(row, 1).value = pair[0];
      s.getCell(row, 1).font = { color: { argb: 'FF5B6573' } };
      s.mergeCells(row, 2, row, cols);
      s.getCell(row, 2).value = pair[1];
      s.getCell(row, 2).font = { bold: true };
      s.getCell(row, 2).alignment = { wrapText: true, vertical: 'top' };
      for (var c2 = 1; c2 <= cols; c2++) s.getCell(row, c2).border = { bottom: thin };
    });
    var r = 10 + p.identity.length;
    if (p.sections.length) {
      title(s, r, L.contents || L.summary);
      p.sections.forEach(function (sec, i) {
        var name = String(sec.title).replace(/[\\/?*[\]:]/g, ' ').slice(0, 31);
        var link = s.getCell(r + 1 + i, 1);
        link.value = { text: sec.title, hyperlink: "#'" + name.replace(/'/g, "''") + "'!A1" };
        link.font = { color: { argb: 'FF0D5487' }, underline: true };
        s.getCell(r + 1 + i, 2).value = sec.rows.length;
        s.getCell(r + 1 + i, 2).alignment = { horizontal: 'left' };
        s.getCell(r + 1 + i, 2).font = { color: { argb: 'FF5B6573' } };
      });
    }

    p.sections.forEach(function (sec) {
      var formats = sec.formats || [];
      var ws = sheet(sec.title, !!sec.landscape);
      banner(ws, sec.title, sec.headers.length);
      ws.views = [{ state: 'frozen', ySplit: 4, showGridLines: false }];
      var end = table(ws, 4, sec.headers, sec.rows, formats, sec.widths);
      if (!sec.rows.length) { ws.getCell(5, 1).value = L.none; return; }
      ws.autoFilter = { from: { row: 4, column: 1 }, to: { row: 4, column: sec.headers.length } };
      // Ligne de total en formule pour les colonnes désignées.
      (sec.totals || []).forEach(function (ci) {
        var letter = columnLetter(ci + 1);
        var c = ws.getCell(end, ci + 1);
        c.value = { formula: 'SUM(' + letter + '5:' + letter + (end - 1) + ')' };
        if (FMT[formats[ci]]) c.numFmt = FMT[formats[ci]];
      });
      // Ligne de total fournie : les montants restent des sommes en formule, les autres valeurs sont reprises telles quelles.
      if (sec.footer) {
        sec.headers.forEach(function (h, i) {
          var c = ws.getCell(end, i + 1);
          var f = formats[i];
          var v = sec.footer[i];
          var letter = columnLetter(i + 1);
          if (f === 'money') c.value = { formula: 'SUM(' + letter + '5:' + letter + (end - 1) + ')', result: Number(v) };
          else c.value = v === null || v === undefined || v === '' ? null : (SHEET_NUMERIC[f] ? Number(v) : v);
          if (FMT[f]) c.numFmt = FMT[f];
          c.font = { bold: true }; c.border = border; c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEF4' } };
        });
      }
      if ((sec.totals || []).length) {
        ws.getCell(end, 1).value = L.total;
        sec.headers.forEach(function (h, i) { var c = ws.getCell(end, i + 1); c.font = { bold: true }; c.border = border; c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE8EEF4' } }; });
      }
    });
    return wb;
  }

  function exportSheetPdf(pdfMake, payload, logo, locale) {
    return downloadPdf(pdfMake, sheetDocDefinition(payload, logo, locale), payload.filename + '.pdf');
  }

  function exportSheetExcel(ExcelJS, payload) {
    return brandWorkbook(buildSheetWorkbook(ExcelJS, payload)).xlsx.writeBuffer().then(function (buffer) {
      saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), payload.filename + '.xlsx');
    });
  }

  function exportEquipmentReportPdf(pdfMake, payload, logo, locale) {
    downloadPdf(pdfMake, equipmentReportDocDefinition(payload, logo, locale), payload.filename + '.pdf');
  }

  function exportEquipmentReportExcel(ExcelJS, payload) {
    return brandWorkbook(buildEquipmentWorkbook(ExcelJS, payload)).xlsx.writeBuffer().then(function (buffer) {
      saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), payload.filename + '.xlsx');
    });
  }

  function exportExcel(ExcelJS, title, data, meta) {
    var wb = brandWorkbook(buildDetailedWorkbook(ExcelJS, title, data, meta));
    return wb.xlsx.writeBuffer().then(function (buffer) {
      saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
        Core.exportFileName(title, 'xlsx'));
    });
  }

  function exportPlanningExcel(ExcelJS, payload) {
    return brandWorkbook(buildPlanningWorkbook(ExcelJS, payload, planningMatrix(payload))).xlsx.writeBuffer().then(function (buffer) {
      saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
        Core.exportFileName(payload.labels.title, 'xlsx'));
    });
  }

  function exportPlanningPdf(pdfMake, payload) {
    downloadPdf(pdfMake, planningDocDefinition(payload, planningMatrix(payload)), Core.exportFileName(payload.labels.title, 'pdf'));
  }

  function exportPdf(pdfMake, title, data, meta) {
    // Toutes les listes sortent en mise en page exécutive ; le logo chargé avec pdfmake sert de repli.
    var full = {};
    Object.keys(meta || {}).forEach(function (k) { full[k] = meta[k]; });
    if (!full.logo && brandLogo) full.logo = brandLogo;
    return downloadPdf(pdfMake, executiveDocDefinition(title, data, full), Core.exportFileName(title, 'pdf'));
  }

  return {
    tableData: tableData,
    buildWorkbook: buildWorkbook,
    listDocDefinition: listDocDefinition,
    buildExecutiveWorkbook: buildExecutiveWorkbook,
    buildDetailedWorkbook: buildDetailedWorkbook,
    summarize: summarize,
    setPdfPresenter: setPdfPresenter,
    setSavedListener: setSavedListener,
    inferCell: inferCell,
    executiveDocDefinition: executiveDocDefinition,
    execReportDocDefinition: execReportDocDefinition,
    exportExecReport: exportExecReport,
    workOrderDocDefinition: workOrderDocDefinition,
    edbDocDefinition: edbDocDefinition,
    exportExcel: exportExcel,
    exportPdf: exportPdf,
    pdfSafe: pdfSafe,
    setLogo: setLogo,
    equipmentReportDocDefinition: equipmentReportDocDefinition,
    buildEquipmentWorkbook: buildEquipmentWorkbook,
    exportEquipmentReportPdf: exportEquipmentReportPdf,
    sheetDocDefinition: sheetDocDefinition,
    buildSheetWorkbook: buildSheetWorkbook,
    exportSheetPdf: exportSheetPdf,
    exportSheetExcel: exportSheetExcel,
    exportEquipmentReportExcel: exportEquipmentReportExcel,
    setExcelLogo: setExcelLogo,
    brandWorkbook: brandWorkbook,
    brandDocument: brandDocument,
    downloadPdf: downloadPdf,
    pdfBlob: pdfBlob,
    planningMatrix: planningMatrix,
    buildPlanningWorkbook: buildPlanningWorkbook,
    planningDocDefinition: planningDocDefinition,
    exportPlanningExcel: exportPlanningExcel,
    exportPlanningPdf: exportPlanningPdf,
    buildReportWorkbook: buildReportWorkbook,
    reportDocDefinition: reportDocDefinition,
    exportReportExcel: exportReportExcel,
    exportReportPdf: exportReportPdf
  };
});
