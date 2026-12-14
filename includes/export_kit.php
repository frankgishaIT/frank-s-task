<?php
/**
 * NEW FILE: includes/export_kit.php — EXPORTS AND SCREEN FIT on every staff page (printed once by includes/footer.php).
 *
 *   Excel  - every data table on a page (3+ rows, not an entry form) gets a small "Excel" button: the table as a real .xlsx
 *            (numbers stay numbers, header frozen, totals kept, the page title, active filters, date and author on top),
 *            built by modules/exports/table_xlsx.php with includes/xlsx_writer.php. Report pages with a server export
 *            (report_screen.php, rk_pdf) have their own "Excel" button with every row and mark their table data-no-export.
 *            Opt out: data-no-export on the table.
 *   Images - every chart gets "PNG" / "JPG" buttons (white background, title and date drawn on the picture).
 *            Charts that already have a JPG button (analytics_ui.php) keep theirs.
 *   Report - (spec 21) every page with key figures, charts or a table gets "Report: PDF · PNG · JPG" beside its title:
 *            the page as a report (figures, charts and every table row, in page order) with the company header, the
 *            filters and the date. The PDF is built in the browser (A4 pages, column headings repeated on each page).
 *            Opt out: data-no-report on a table, .ek-skip on a block, data-no-report-export on <body>.
 *   Fit    - wide tables are put in a sideways-scrolling box (every organization), with a "swipe" hint on small screens
 *            when part of the table is out of view (see assets/css/rm-responsive.css).
 */
function ek_assets(): string
{
    $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
    $endpoint = htmlspecialchars($base . '/modules/exports/table_xlsx.php', ENT_QUOTES, 'UTF-8');
    return '<script data-ek-endpoint="' . $endpoint . '">' . <<<'JS'
(function () {
  'use strict';
  var ENDPOINT = document.currentScript && document.currentScript.getAttribute('data-ek-endpoint');
  var MIN_ROWS = 3;
  function txt(el) {
    if (el && el.querySelector && el.querySelector('.ek-page, .ek-btn')) { el = el.cloneNode(true); el.querySelectorAll('.ek-page, .ek-btn').forEach(function (x) { x.remove(); }); }
    return (el && (el.textContent || '') || '').replace(/\s+/g, ' ').trim();
  }
  function slug(s) { return String(s || 'export').replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '').toLowerCase().slice(0, 60) || 'export'; }
  function today() { var d = new Date(); return d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0'); }
  function stamp() { return new Date().toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }); }
  function inChrome(el) { return el.closest('.sidebar, .topbar, .dropdown-menu, .offcanvas, nav, header'); }

  /* ---------- page title and active filters ---------- */
  function pageTitle() {
    var h = document.querySelector('.content h1, .content h2, .content h3, .content h4');
    var t = h && !inChrome(h) ? txt(h) : '';
    return t || (document.title || 'MY MOTIVE').replace(/\s*[|·-]\s*MY MOTIVE.*$/i, '');
  }
  function titleFor(el) {
    var n = el;
    for (var depth = 0; n && depth < 6; depth++) {
      var p = n.previousElementSibling;
      while (p) {
        if (/^H[1-6]$/.test(p.tagName) || p.classList.contains('card-header')) { return txt(p); }
        var h = p.querySelector && p.querySelector('h1,h2,h3,h4,h5,h6,.card-header');
        if (h && !inChrome(h) && p.offsetHeight < 140) { return txt(h); }
        p = p.previousElementSibling;
      }
      n = n.parentElement;
      if (!n || n.classList.contains('content')) { break; }
      var own = n.querySelector(':scope > .card-header, :scope > h1, :scope > h2, :scope > h3, :scope > h4, :scope > h5, :scope > h6');
      if (own && !own.contains(el)) { return txt(own); }
    }
    return pageTitle();
  }
  function labelOf(f) {
    var l = f.id && document.querySelector('label[for="' + f.id + '"]');
    if (!l) { var p = f.previousElementSibling; if (p && p.tagName === 'LABEL') { l = p; } }
    for (var n = f.parentElement, d = 0; !l && n && d < 3; n = n.parentElement, d++) { l = n.querySelector(':scope > label'); }
    return (l ? txt(l) : (f.getAttribute('aria-label') || f.getAttribute('placeholder') || f.name || '')).replace(/[:*]\s*$/, '');
  }
  function activeFilters() {
    var out = [];
    document.querySelectorAll('.content form').forEach(function (form) {
      if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get' || inChrome(form)) { return; }
      form.querySelectorAll('select, input').forEach(function (f) {
        if (!f.name || f.closest('.tp-bar, .ek-bar, .tk-nav, .ss-wrap > input') || /^(per|per_page|page|pg|sort|dir|order|limit)$/i.test(f.name) || f.type === 'hidden' || f.type === 'submit' || f.type === 'button' || ((f.type === 'checkbox' || f.type === 'radio') && !f.checked)) { return; }
        var v = f.tagName === 'SELECT' ? (f.selectedIndex >= 0 && f.value !== '' ? txt(f.options[f.selectedIndex]) : '') : String(f.value || '').trim();
        if (v === '' || /^(all|any|—|-)$/i.test(v) || out.length >= 8) { return; }
        out.push([labelOf(f) || f.name, v.slice(0, 120)]);
      });
    });
    return out;
  }

  /* ---------- tables: fit the screen ---------- */
  function fit(root) {
    (root || document).querySelectorAll('.content table, .p-main table').forEach(function (t) {
      if (t.closest('.table-responsive, [style*="overflow-x"], [style*="overflow:auto"], [style*="overflow: auto"], .dropdown-menu, .rm-no-wrap') || t.parentElement.closest('table')) { return; }
      var w = document.createElement('div'); w.className = 'table-responsive';
      t.parentNode.insertBefore(w, t); w.appendChild(t);
    });
    hints();
  }
  function hints() {
    document.querySelectorAll('.table-responsive').forEach(function (box) {
      var more = box.scrollWidth > box.clientWidth + 4;
      box.classList.toggle('ek-scrolls', more);
      var h = box.nextElementSibling && box.nextElementSibling.classList.contains('ek-swipe') ? box.nextElementSibling : null;
      if (more && !h) { h = document.createElement('div'); h.className = 'ek-swipe'; h.innerHTML = '<i class="bi bi-arrow-left-right"></i> Swipe sideways to see every column'; box.parentNode.insertBefore(h, box.nextSibling); }
    });
  }

  /* ---------- tables: Excel ---------- */
  function headRow(t) { if (t.tHead && t.tHead.rows.length) { return t.tHead.rows[t.tHead.rows.length - 1]; } var r = t.rows[0]; return r && r.cells.length && Array.prototype.every.call(r.cells, function (c) { return c.tagName === 'TH'; }) ? r : null; }
  function isTotal(r) { return /total/i.test(r.className) || (r.parentNode && r.parentNode.tagName === 'TFOOT'); }
  function cellText(c, actionCol) {
    var k = c.cloneNode(true), src = c.querySelectorAll('*'), dst = k.querySelectorAll('*');
    for (var h = src.length - 1; h >= 0; h--) { if (src[h].getClientRects().length === 0 && getComputedStyle(src[h]).display === 'none' && dst[h]) { dst[h].remove(); } }   // (spec 21) text hidden at this screen size is not exported twice
    k.querySelectorAll('button, form, script, style, select, input, textarea, .dropdown, .rm-actions-menu, .visually-hidden, .ek-skip' + (actionCol ? ', a' : '')).forEach(function (x) { x.remove(); });
    k.querySelectorAll('br').forEach(function (b) { b.replaceWith(' · '); });
    k.querySelectorAll('div, p, li').forEach(function (d) { if (d.previousSibling && txt(d)) { d.insertAdjacentText('beforebegin', ' · '); } });   // (spec 21) lines inside a cell stay apart: "24 Nov 2026 · Bulk order confirmed"
    return txt(k).replace(/^·\s*|\s*·$/g, '');
  }
  function expand(r, actionCols) {
    var out = [];
    Array.prototype.forEach.call(r.cells, function (c) { var i = out.length; out.push(cellText(c, actionCols && actionCols[i])); for (var s = 1; s < (c.colSpan || 1); s++) { out.push(''); } });
    return out;
  }
  function tableData(t, visibleOnly) {
    var head = headRow(t), names = head ? expand(head) : [];
    var shown = head && visibleOnly ? (function () { var o = []; Array.prototype.forEach.call(head.cells, function (c) { for (var s = 0; s < (c.colSpan || 1); s++) { o.push(getComputedStyle(c).display !== 'none'); } }); return o; })() : null;   // (spec 21) the report shows the columns on screen
    var actionCols = names.map(function (n) { return /^(actions?|options|manage|operations?|tools)$/i.test(n); });
    var body = [], foot = [];
    Array.prototype.forEach.call(t.rows, function (r) {
      if (r === head || (t.tHead && t.tHead.contains(r))) { return; }
      if (r.cells.length === 1 && (r.cells[0].colSpan || 1) > 1 && names.length > 1) { return; }   // "No records" / group label lines
      (isTotal(r) ? foot : body).push(expand(r, actionCols));
    });
    var keep = names.length ? names.map(function (n, i) { return !actionCols[i] && !(shown && shown[i] === false) && !(n === '' && body.every(function (r) { return !r[i]; })); }) : null;
    function cut(r) { return keep ? r.filter(function (v, i) { return keep[i] !== false; }) : r; }
    return { head: cut(names), rows: body.map(cut), foot: foot.map(cut) };
  }
  function qualifies(t) {
    if (t.dataset.noExport !== undefined || t.closest('[data-no-export], .modal, .dropdown-menu, .sidebar, .topbar, .ek-skip') || t.querySelector('table')) { return false; }
    if (t.querySelector('tbody input:not([type=checkbox]):not([type=radio]):not([type=hidden]), tbody select, tbody textarea')) { return false; }   // an entry form, not a list
    var head = headRow(t), n = 0;
    Array.prototype.forEach.call(t.rows, function (r) { if (r !== head && !(t.tHead && t.tHead.contains(r)) && !isTotal(r) && r.cells.length > 1) { n++; } });
    return n >= MIN_ROWS && (head ? head.cells.length : (t.rows[0] ? t.rows[0].cells.length : 0)) >= 2;
  }
  function sendXlsx(t) {
    var d = tableData(t), title = titleFor(t.closest('.table-responsive') || t);
    var f = document.createElement('form'); f.method = 'post'; f.action = ENDPOINT; f.style.display = 'none';
    var i = document.createElement('input'); i.type = 'hidden'; i.name = 'p';
    i.value = JSON.stringify({ title: title, page: pageTitle(), filters: activeFilters(), head: d.head, rows: d.rows, foot: d.foot });
    f.appendChild(i); document.body.appendChild(f); f.submit(); setTimeout(function () { f.remove(); }, 1000);
  }
  function excelButtons() {
    if (!ENDPOINT) { return; }
    var list = Array.prototype.filter.call(document.querySelectorAll('.content table'), function (t) { return !t.dataset.ekDone && qualifies(t); });
    // A page whose own export already gives this list as Excel (CSV or report export) does not get a second button.
    if (list.length === 1 && document.querySelector('.content a[href*="as=xlsx"], .content a[href*="format=xlsx"], .content a[href*="export=csv"]')) { list[0].dataset.ekDone = '1'; return; }
    list.forEach(function (t) {
      if (t.dataset.ekDone) { return; }
      t.dataset.ekDone = '1';
      var box = t.closest('.table-responsive') || t;
      var b = document.createElement('button'); b.type = 'button'; b.className = 'ek-btn'; b.title = 'Download this table as an Excel file (every row, also those on other pages of the list)';
      b.innerHTML = '<i class="bi bi-file-earmark-excel"></i> Excel';
      b.addEventListener('click', function () { sendXlsx(t); });
      var prev = box.previousElementSibling;
      if (prev && prev.classList.contains('tp-bar')) { prev.appendChild(b); return; }       // the table pager's filter bar
      var bar = document.createElement('div'); bar.className = 'ek-bar'; bar.appendChild(b);
      box.parentNode.insertBefore(bar, box);
    });
  }


  /* ---------- existing CSV exports: an Excel button next to each (includes/csv_xlsx.php converts) ---------- */
  function csvLinks() {
    document.querySelectorAll('.content a[href]').forEach(function (a) {
      var h = a.getAttribute('href') || '';
      if (a.dataset.ekDone || !/[?&]export=(csv|1)(&|#|$)/.test(h) || /[?&]as=xlsx/.test(h)) { return; }
      if (/[?&]export=1(&|#|$)/.test(h) && !/csv/i.test(a.textContent)) { return; }
      a.dataset.ekDone = '1';
      var x = a.cloneNode(false);
      x.setAttribute('href', h.replace(/#.*$/, '') + (h.indexOf('?') >= 0 ? '&' : '?') + 'as=xlsx'); x.removeAttribute('target'); x.dataset.ekDone = '1';
      x.title = 'The same export as an Excel workbook (.xlsx)';
      x.innerHTML = '<i class="bi bi-file-earmark-excel"></i> Excel';
      a.innerHTML = a.innerHTML.replace(/Excel\s*\/\s*CSV|CSV\s*\/\s*Excel|Excel\s*\(CSV\)/i, 'CSV').replace(/\(Excel\)/i, '(CSV)').replace(/bi-file-earmark-excel/, 'bi-filetype-csv');
      a.parentNode.insertBefore(x, a); a.parentNode.insertBefore(document.createTextNode(' '), a);
    });
  }

  /* ---------- charts and summaries: images ---------- */
  function chartTitle(cv) {
    var a = cv.getAttribute('data-an-title'); if (a) { return a; }
    try { var c = window.Chart && Chart.getChart && Chart.getChart(cv), t = c && c.options && c.options.plugins && c.options.plugins.title; if (t && t.display && t.text) { return [].concat(t.text).join(' '); } } catch (e) {}
    return titleFor(cv.parentElement);
  }
  function charts() {
    return Array.prototype.filter.call(document.querySelectorAll('.content canvas'), function (cv) {
      return cv.width >= 120 && cv.height >= 60 && cv.offsetParent !== null && !inChrome(cv) && !cv.closest('.ek-skip');
    });
  }
  function download(url, name) { var a = document.createElement('a'); a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove(); }
  function wrapText(x, s, maxW) { var words = String(s).split(' '), line = '', out = []; words.forEach(function (w) { var t = line ? line + ' ' + w : w; if (x.measureText(t).width > maxW && line) { out.push(line); line = w; } else { line = t; } }); if (line) { out.push(line); } return out; }
  var FONT = '"Segoe UI", Arial, sans-serif';
  function chartImage(cv, type) {
    var title = chartTitle(cv), pad = 24, scale = Math.max(1, cv.width / Math.max(1, cv.clientWidth));
    var o = document.createElement('canvas'); o.width = cv.width + pad * 2 * scale; o.height = cv.height + (pad + 34 + 26) * scale;
    var x = o.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, o.width, o.height); x.scale(scale, scale);
    var W = o.width / scale;
    x.fillStyle = '#1E2333'; x.font = 'bold 15px ' + FONT; x.fillText(title.slice(0, 110), pad, pad + 6);
    x.drawImage(cv, pad, pad + 20, cv.width / scale, cv.height / scale);
    x.fillStyle = '#6B7280'; x.font = '11px ' + FONT; x.fillText('RISE MOTIVE · MY MOTIVE · ' + stamp(), pad, o.height / scale - 12);
    x.textAlign = 'right'; x.fillText(pageTitle().slice(0, 60), W - pad, o.height / scale - 12);
    download(o.toDataURL(type === 'jpg' ? 'image/jpeg' : 'image/png', 0.92), slug(title) + '-' + today() + '.' + type);
  }
  function chartButtons() {
    charts().forEach(function (cv) {
      if (cv.dataset.ekDone) { return; }
      cv.dataset.ekDone = '1';
      var card = cv.closest('.card') || cv.parentElement;
      if (card && card.querySelector('[onclick*="rmChartJpg"]')) { return; }                 // analytics cards keep their JPG button
      var host = cv.parentElement; host.classList.add('ek-chart');
      var tools = document.createElement('div'); tools.className = 'ek-chart-tools';
      ['png', 'jpg'].forEach(function (k) {
        var b = document.createElement('button'); b.type = 'button'; b.className = 'ek-btn'; b.title = 'Save this chart as a ' + k.toUpperCase() + ' picture';
        b.innerHTML = (k === 'png' ? '<i class="bi bi-image"></i> ' : '') + k.toUpperCase();
        b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); chartImage(cv, k); });
        tools.appendChild(b);
      });
      host.appendChild(tools);
    });
  }
  /* ---------- whole page as a report: PDF, PNG, JPG (NEW, spec 21 Task 3) ----------
     The page is read in the order it shows: key-figure tiles, charts (two per row), tables (every row, header repeated
     on each PDF page, numbers right-aligned), and drawn again on white with the company header, the page title, the
     active filters and the date. PNG/JPG: one picture of the whole report. PDF: A4 pages, built in the browser
     (nothing is sent to the server; the figures are the ones on screen, from the system records). */
  var TILE_SEL = '.ek-figs > *, .stat-card, .fr-k, .mi-k, [data-ek-fig]';
  try { document.querySelector(':has(*)'); TILE_SEL += ', .card-body:has(> .text-muted:first-child + [class*="fw-bold"])'; } catch (e) {}   // plain key-figure cards: label, then a bold value
  function tileOf(tile) {
    var l = tile.querySelector('.stat-label, .l, .lbl, .text-muted, .small'), v = tile.querySelector('.stat-value, .v, .val, .fw-bold, .fw-semibold, strong, b, .h4, .h5, h4, h5');
    if (!l || !v || l === v || v.contains(l)) { return null; }
    var s = tile.querySelector('.s, .sub'); var lt = txt(l), vt = txt(v);
    if (!lt || !vt || vt.length > 40) { return null; }
    return [lt, vt, s && s !== l && s !== v ? txt(s) : ''];
  }
  function figures() {
    var seen = [], out = [];
    document.querySelectorAll('.content ' + TILE_SEL.split(', ').join(', .content ')).forEach(function (tile) {
      if (seen.some(function (s) { return s.contains(tile) || tile.contains(s); }) || inChrome(tile) || tile.closest('.ek-skip, .modal') || tile.offsetParent === null) { return; }
      var f = tileOf(tile); if (f) { seen.push(tile); out.push(f); }
    });
    return out.slice(0, 40);
  }
  function reportTable(t) {
    if (t.dataset.noReport !== undefined || t.closest('.modal, .dropdown-menu, .sidebar, .topbar, .ek-skip, [data-no-report]') || t.querySelector('table') || t.offsetParent === null) { return false; }   // data-no-export only removes the Excel button
    if (t.querySelector('tbody input:not([type=checkbox]):not([type=radio]):not([type=hidden]), tbody select, tbody textarea')) { return false; }
    return t.rows.length >= 1;
  }
  /* blocks in page order */
  function collect() {
    var nodes = [], tiles = [];
    document.querySelectorAll('.content ' + TILE_SEL.split(', ').join(', .content ')).forEach(function (n) { if (!tiles.some(function (s) { return s.contains(n) || n.contains(s); }) && tileOf(n) && !inChrome(n) && n.offsetParent !== null && !n.closest('.ek-skip, .modal')) { tiles.push(n); } });
    tiles.forEach(function (n) { nodes.push({ k: 'fig', el: n }); });
    charts().forEach(function (cv) { nodes.push({ k: 'chart', el: cv }); });
    Array.prototype.forEach.call(document.querySelectorAll('.content table'), function (t) { if (reportTable(t)) { nodes.push({ k: 'table', el: t }); } });
    nodes.sort(function (a, b) { return a.el === b.el ? 0 : (a.el.compareDocumentPosition(b.el) & 4 ? -1 : 1); });
    var blocks = [];
    nodes.forEach(function (n) {
      var last = blocks[blocks.length - 1];
      if (n.k === 'fig') { if (last && last.k === 'figs') { last.items.push(tileOf(n.el)); } else { blocks.push({ k: 'figs', items: [tileOf(n.el)] }); } return; }
      if (n.k === 'chart') { if (last && last.k === 'charts') { last.items.push(n.el); } else { blocks.push({ k: 'charts', items: [n.el] }); } return; }
      blocks.push({ k: 'table', el: n.el });
    });
    return blocks;
  }
  var RW = 1240, RP = 48, RC = RW - RP * 2;          // report width (A4 at 150 dpi), margin, content width
  var NUM = /^[-−+(]?\s*(RWF|FRW|USD|\$)?\s*[-−+(]?[\d.,]+\s*(%|\)|k|m)?\s*(RWF)?$/i;
  function layout() {
    var m = document.createElement('canvas').getContext('2d'), items = [], filters = activeFilters(), title = pageTitle();
    function add(h, draw, opt) { var it = { h: h, draw: draw }; for (var k in (opt || {})) { it[k] = opt[k]; } items.push(it); return it; }
    // heading
    m.font = 'bold 26px ' + FONT; var tl = wrapText(m, title, RC - 260).slice(0, 2);
    add(18 + tl.length * 32 + 26 + filters.length * 20 + 14, function (x, y) {
      x.fillStyle = '#1E2333'; x.font = 'bold 26px ' + FONT; tl.forEach(function (l, i) { x.fillText(l, RP, y + 26 + i * 32); });
      x.textAlign = 'right'; x.fillStyle = '#1E2FE0'; x.font = 'bold 14px ' + FONT; x.fillText('RISE MOTIVE · MY MOTIVE', RW - RP, y + 22); x.textAlign = 'left';
      var yy = y + 18 + tl.length * 32 + 8; x.font = '13px ' + FONT; x.fillStyle = '#6B7280'; x.fillText('Generated ' + stamp() + ' · from the system records', RP, yy);
      filters.forEach(function (f) { yy += 20; x.fillStyle = '#1E2333'; x.font = 'bold 13px ' + FONT; x.fillText(f[0] + ':', RP, yy); var lw = x.measureText(f[0] + ': ').width; x.font = '13px ' + FONT; x.fillText(String(f[1]).slice(0, 140), RP + lw, yy); });
    });
    collect().forEach(function (b) {
      if (b.k === 'figs') {
        var per = 4, fw = (RC - (per - 1) * 12) / per;
        for (var i = 0; i < b.items.length; i += per) {
          (function (row) {
            var hasSub = row.some(function (f) { return f[2]; });
            add((hasSub ? 86 : 70) + 12, function (x, y) {
              row.forEach(function (f, k) {
                var cx = RP + k * (fw + 12);
                x.fillStyle = '#F2F5F9'; x.fillRect(cx, y, fw, hasSub ? 86 : 70);
                x.fillStyle = '#6B7280'; x.font = '12px ' + FONT; x.fillText(fitText(x, f[0], fw - 24), cx + 12, y + 22);
                x.fillStyle = '#0B1A8C'; x.font = 'bold 19px ' + FONT; x.fillText(fitText(x, f[1], fw - 24), cx + 12, y + 50);
                if (f[2]) { x.fillStyle = '#8A90A2'; x.font = '11.5px ' + FONT; x.fillText(fitText(x, f[2], fw - 24), cx + 12, y + 72); }
              });
            });
          })(b.items.slice(i, i + per));
        }
        add(6, function () {});
        return;
      }
      if (b.k === 'charts') {
        var col = (RC - 20) / 2;
        for (var j = 0; j < b.items.length; j += 2) {
          (function (pair) {
            var bl = pair.map(function (cv) { m.font = 'bold 15px ' + FONT; var w = pair.length === 1 ? Math.min(RC, cv.clientWidth * 1.4 || RC) : col; var s = w / cv.width; return { cv: cv, lines: wrapText(m, chartTitle(cv), w).slice(0, 2), w: w, h: Math.min(cv.height * s, 560) }; });
            bl.forEach(function (o) { if (o.h === 560) { o.w = o.cv.width * 560 / o.cv.height; } });
            var h = Math.max.apply(null, bl.map(function (o) { return o.lines.length * 20 + 10 + o.h; }));
            add(h + 22, function (x, y) {
              bl.forEach(function (o, k) {
                var cx = RP + k * (col + 20), cy = y;
                x.fillStyle = '#1E2333'; x.font = 'bold 15px ' + FONT; o.lines.forEach(function (l) { cy += 18; x.fillText(l, cx, cy); });
                cy += 10; x.drawImage(o.cv, cx, cy, o.w, o.h);
              });
            });
          })(b.items.slice(j, j + 2));
        }
        return;
      }
      // table
      var t = b.el, d = tableData(t, true), name = titleFor(t.closest('.table-responsive') || t);
      var cols = Math.max(d.head.length, d.rows.reduce(function (a, r) { return Math.max(a, r.length); }, 0), d.foot.reduce(function (a, r) { return Math.max(a, r.length); }, 0));
      if (!cols || (!d.rows.length && !d.foot.length)) { return; }
      var all = [d.head].concat(d.rows, d.foot), FS = cols > 9 ? 11.5 : 12.5;
      m.font = FS + 'px ' + FONT;
      var nat = [], num = [], minW = [];
      for (var c = 0; c < cols; c++) {
        var w = 30, n = 0, tot = 0, word = 0;
        all.forEach(function (r, ri) { var s = String(r[c] || ''); if (!s) { return; } w = Math.max(w, Math.min(m.measureText(s).width, 420)); s.split(' ').forEach(function (p) { word = Math.max(word, Math.min(m.measureText(p).width, 190)); }); if (ri > 0 && !/^[—–-]$/.test(s.trim())) { tot++; if (NUM.test(s.replace(/\s+/g, ' ').replace(/\s·\s.*$/, ''))) { n++; } } });
        nat.push(w + 16); num.push(tot > 0 && n / tot >= 0.6); minW.push(word + 16);
      }
      var sum = nat.reduce(function (a, v) { return a + v; }, 0), widths = nat.slice();
      if (sum > RC) {                                   // shrink the widest text columns first, numbers keep their width
        var fixed = 0, flex = 0; nat.forEach(function (v, i) { if (num[i] || v < 110) { fixed += v; } else { flex += v; } });
        var room = Math.max(RC - fixed, cols * 40);
        widths = nat.map(function (v, i) { return num[i] || v < 110 ? v : Math.max(minW[i], 60, v * room / flex); });
        var s2 = widths.reduce(function (a, v) { return a + v; }, 0); if (s2 > RC) { widths = widths.map(function (v) { return v * RC / s2; }); }
      } else if (cols > 2) { widths = nat.map(function (v) { return v * RC / sum; }); }
      var LH = FS + 5;
      function rowItem(r, kind) {
        if (kind === 'body' && /^(sub-?)?totals?\b|^net (profit|loss)|^gross profit/i.test(String(r[0] || '') + ' ' + String(r[1] || '').trim() ? (String(r[0] || '').trim() || String(r[1] || '').trim()) : '')) { kind = 'foot'; }   // statement totals in bold
        var lines = []; for (var c = 0; c < cols; c++) { m.font = (kind === 'body' ? '' : 'bold ') + FS + 'px ' + FONT; lines.push(wrapText(m, String(r[c] || ''), widths[c] - 14).slice(0, 4)); }
        var h = Math.max(1, Math.max.apply(null, lines.map(function (l) { return l.length; }))) * LH + 10;
        return add(h, function (x, y) {
          if (kind === 'head') { x.fillStyle = '#EEF1F7'; x.fillRect(RP, y, RC, h); } else if (kind === 'foot') { x.fillStyle = '#F5F6FA'; x.fillRect(RP, y, RC, h); }
          x.fillStyle = '#E4E7EF'; x.fillRect(RP, y + h - 1, RC, 1);
          var cx = RP;
          for (var c = 0; c < cols; c++) {
            x.font = (kind === 'body' ? '' : 'bold ') + FS + 'px ' + FONT; x.fillStyle = kind === 'head' ? '#3A4256' : '#1E2333';
            var right = num[c] && kind !== 'head' || (kind === 'head' && num[c]);
            lines[c].forEach(function (l, i) { if (right) { x.textAlign = 'right'; x.fillText(l, cx + widths[c] - 7, y + 5 + FS + i * LH); x.textAlign = 'left'; } else { x.fillText(l, cx + 7, y + 5 + FS + i * LH); } });
            cx += widths[c];
          }
        }, { kind: kind });
      }
      m.font = 'bold 15px ' + FONT;
      var tLines = wrapText(m, name, RC).slice(0, 2);
      add(tLines.length * 20 + 12, function (x, y) { x.fillStyle = '#1E2333'; x.font = 'bold 15px ' + FONT; tLines.forEach(function (l, i) { x.fillText(l, RP, y + 18 + i * 20); }); }, { keepNext: true });
      var head = d.head.length ? rowItem(d.head, 'head') : null; if (head) { head.keepNext = true; }
      var MAXR = 2000;
      d.rows.slice(0, MAXR).forEach(function (r) { var it = rowItem(r, 'body'); it.head = head; });
      d.foot.forEach(function (r) { var it = rowItem(r, 'foot'); it.head = head; });
      if (d.rows.length > MAXR) { add(24, function (x, y) { x.fillStyle = '#6B7280'; x.font = '12px ' + FONT; x.fillText('First ' + MAXR + ' of ' + d.rows.length + ' rows — use the Excel button for every row.', RP, y + 16); }); }
      add(18, function () {});
    });
    return items;
  }
  function fitText(x, s, w) { s = String(s); if (x.measureText(s).width <= w) { return s; } while (s.length > 1 && x.measureText(s + '…').width > w) { s = s.slice(0, -1); } return s + '…'; }
  function footer(x, y, H, page, pages) {
    x.fillStyle = '#6B7280'; x.font = '11px ' + FONT; x.fillText('RISE MOTIVE · MY MOTIVE · ' + pageTitle().slice(0, 70), RP, y);
    if (pages) { x.textAlign = 'right'; x.fillText('Page ' + page + ' of ' + pages, RW - RP, y); x.textAlign = 'left'; }
  }
  function reportImage(type) {
    var items = layout(), H = 6 + 20 + items.reduce(function (a, it) { return a + it.h; }, 0) + 44, cut = false;
    var dpr = H * 2 <= 16000 ? 2 : (H <= 30000 ? 1 : 1);
    if (H > 30000) { H = 30000; cut = true; }
    var o = document.createElement('canvas'); o.width = RW * dpr; o.height = H * dpr;
    var x = o.getContext('2d'); x.scale(dpr, dpr); x.fillStyle = '#fff'; x.fillRect(0, 0, RW, H); x.fillStyle = '#1E2FE0'; x.fillRect(0, 0, RW, 6);
    var y = 26;
    for (var i = 0; i < items.length; i++) { if (y + items[i].h > H - 44) { cut = true; break; } items[i].draw(x, y); y += items[i].h; }
    if (cut) { x.fillStyle = '#9B1C1C'; x.font = 'bold 12px ' + FONT; x.fillText('The picture ends here: download the PDF for the full report.', RP, H - 34); }
    footer(x, H - 14, H);
    download(o.toDataURL(type === 'jpg' ? 'image/jpeg' : 'image/png', 0.92), slug(pageTitle()) + '-' + today() + '.' + type);
  }
  function paginate(items, PH) {
    var top = 70, bottom = 56, room = PH - top - bottom, pages = [], cur = [], used = 0;
    for (var i = 0; i < items.length; i++) {
      var it = items[i], need = it.h, j = i;
      while (items[j] && items[j].keepNext && items[j + 1]) { j++; need += items[j].h; }   // keep a table title/header with its first row
      if (used + need > room && cur.length) {
        pages.push(cur); cur = []; used = 0;
        if (it.head && it.kind !== 'head') { cur.push(it.head); used += it.head.h; }     // repeat the column headings
      }
      cur.push(it); used += it.h;
    }
    if (cur.length) { pages.push(cur); }
    return { pages: pages, top: top };
  }
  function bytes(dataUrl) { var b = atob(dataUrl.split(',')[1]), u = new Uint8Array(b.length); for (var i = 0; i < b.length; i++) { u[i] = b.charCodeAt(i); } return u; }
  function pdfFrom(jpegs, W, H) {
    var enc = new TextEncoder(), parts = [], off = 0, xref = [];
    function put(s) { var u = typeof s === 'string' ? enc.encode(s) : s; parts.push(u); off += u.length; }
    var n = jpegs.length, kids = [];
    for (var i = 0; i < n; i++) { kids.push((3 + i * 3) + ' 0 R'); }
    put('%PDF-1.4\n%\xE2\xE3\xCF\xD3\n');
    xref[1] = off; put('1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');
    xref[2] = off; put('2 0 obj\n<< /Type /Pages /Kids [' + kids.join(' ') + '] /Count ' + n + ' >>\nendobj\n');
    jpegs.forEach(function (j, i) {
      var p = 3 + i * 3, im = p + 1, ct = p + 2, cs = 'q 595.28 0 0 841.89 0 0 cm /Im0 Do Q';
      xref[p] = off; put(p + ' 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /XObject << /Im0 ' + im + ' 0 R >> >> /Contents ' + ct + ' 0 R >>\nendobj\n');
      xref[im] = off; put(im + ' 0 obj\n<< /Type /XObject /Subtype /Image /Width ' + W + ' /Height ' + H + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + j.length + ' >>\nstream\n'); put(j); put('\nendstream\nendobj\n');
      xref[ct] = off; put(ct + ' 0 obj\n<< /Length ' + cs.length + ' >>\nstream\n' + cs + '\nendstream\nendobj\n');
    });
    var total = 3 + n * 3, xo = off, s = 'xref\n0 ' + total + '\n0000000000 65535 f \n';
    for (var k = 1; k < total; k++) { s += String(xref[k]).padStart(10, '0') + ' 00000 n \n'; }
    put(s + 'trailer\n<< /Size ' + total + ' /Root 1 0 R /Info << /Producer (MY MOTIVE) /Title (' + pageTitle().replace(/[()\\]/g, '').replace(/[^\x20-\x7E]/g, '') + ') >> >>\nstartxref\n' + xo + '\n%%EOF');
    return new Blob(parts, { type: 'application/pdf' });
  }
  function reportPdf() {
    var PH = Math.round(RW * 841.89 / 595.28), items = layout(), P = paginate(items, PH), jpegs = [], dpr = 1.6;
    P.pages.forEach(function (pg, i) {
      var o = document.createElement('canvas'); o.width = Math.round(RW * dpr); o.height = Math.round(PH * dpr);
      var x = o.getContext('2d'); x.scale(dpr, dpr); x.fillStyle = '#fff'; x.fillRect(0, 0, RW, PH); x.fillStyle = '#1E2FE0'; x.fillRect(0, 0, RW, 6);
      if (i > 0) { x.fillStyle = '#6B7280'; x.font = '12px ' + FONT; x.fillText(pageTitle().slice(0, 90), RP, 40); }
      var y = i > 0 ? P.top - 12 : 26;
      pg.forEach(function (it) { it.draw(x, y); y += it.h; });
      footer(x, PH - 24, PH, i + 1, P.pages.length);
      jpegs.push(bytes(o.toDataURL('image/jpeg', 0.9)));
      if (i === 0) { pdfFrom.W = o.width; pdfFrom.H = o.height; }
    });
    var blob = pdfFrom(jpegs, pdfFrom.W, pdfFrom.H), url = URL.createObjectURL(blob);
    download(url, slug(pageTitle()) + '-' + today() + '.pdf'); setTimeout(function () { URL.revokeObjectURL(url); }, 20000);
  }
  function busy(btn, fn) {
    var old = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm" style="width:10px;height:10px"></span> …';
    setTimeout(function () { try { fn(); } catch (e) { alert('The export could not be made: ' + e.message); } btn.disabled = false; btn.innerHTML = old; }, 30);
  }
  /* CHANGED (spec 22): one compact "Export" button (menu: Report PDF, PNG, JPG) placed with the page's own buttons,
     instead of three buttons inside the title — the title stays short, so the page's buttons no longer wrap onto a
     second line. A page with no buttons gets it just after its title. */
  function summaryButton() {
    if (document.querySelector('.ek-page') || document.body.dataset.noReportExport !== undefined) { return; }
    var hasTable = Array.prototype.some.call(document.querySelectorAll('.content table'), function (t) { return reportTable(t) && t.rows.length >= 2; });
    if (!charts().length && !figures().length && !hasTable) { return; }
    var h = document.querySelector('.content h1, .content h2, .content h3, .content h4');
    if (!h || inChrome(h)) { return; }
    var wrap = document.createElement('div'); wrap.className = 'ek-page ek-dd';
    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'btn btn-sm btn-outline-secondary ek-dd-btn';
    btn.setAttribute('aria-haspopup', 'true'); btn.setAttribute('aria-expanded', 'false');
    btn.title = 'Download this page as a report: key figures, charts and tables, with the filters and the date';
    btn.innerHTML = '<i class="bi bi-download"></i> Export <i class="bi bi-chevron-down ek-dd-caret"></i>';
    var menu = document.createElement('div'); menu.className = 'ek-dd-menu'; menu.setAttribute('role', 'menu');
    [['PDF report', 'bi-file-earmark-pdf', reportPdf], ['PNG picture', 'bi-file-earmark-image', function () { reportImage('png'); }], ['JPG picture', 'bi-image', function () { reportImage('jpg'); }]].forEach(function (k) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'ek-dd-item'; b.setAttribute('role', 'menuitem');
      b.innerHTML = '<i class="bi ' + k[1] + '"></i> ' + k[0];
      b.addEventListener('click', function () { close(); busy(btn, k[2]); });
      menu.appendChild(b);
    });
    function close() { wrap.classList.remove('open'); btn.setAttribute('aria-expanded', 'false'); }
    btn.addEventListener('click', function (e) { e.stopPropagation(); var o = !wrap.classList.contains('open'); wrap.classList.toggle('open', o); btn.setAttribute('aria-expanded', o ? 'true' : 'false'); });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) { close(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
    wrap.appendChild(btn); wrap.appendChild(menu);
    // where: the button group beside the title (same row), else right after the title
    var row = h.parentElement, holder = h;
    if (row && !/\bd-flex\b/.test(row.className) && row.parentElement && /\bd-flex\b/.test(row.parentElement.className)) { holder = row; row = row.parentElement; }
    var group = null;
    if (row && /\bd-flex\b/.test(row.className)) {
      Array.prototype.forEach.call(row.children, function (c) { if (!group && c !== holder && !c.contains(h) && c.querySelector('.btn, .rm-btn, a.btn, .dropdown')) { group = c; } });
      if (!group && Array.prototype.some.call(row.children, function (c) { return c !== holder && /\b(btn|rm-btn)\b/.test(c.className || ''); })) { group = row; }
    }
    if (group === row && row) { row.insertBefore(wrap, Array.prototype.filter.call(row.children, function (c) { return c !== holder && /\b(btn|rm-btn|dropdown)\b/.test(c.className || ''); })[0] || null); }
    else if (group) { if (!/\bd-flex\b/.test(group.className)) { group.classList.add('d-inline-flex', 'align-items-center', 'gap-2'); } group.insertBefore(wrap, group.firstChild); }
    else if (row && /\bd-flex\b/.test(row.className)) { holder.insertAdjacentElement('afterend', wrap); wrap.classList.add('ms-2'); }
    else { wrap.classList.add('ms-2', 'ek-dd-inline'); h.appendChild(wrap); }
  }

  function run() {
    fit(document); excelButtons(); csvLinks();
    setTimeout(function () { chartButtons(); summaryButton(); hints(); }, 900);              // charts draw after the page loads
    var tm; window.addEventListener('resize', function () { clearTimeout(tm); tm = setTimeout(hints, 200); });
    var results = document.getElementById('pageResultsContainer');
    if (results && window.MutationObserver) { new MutationObserver(function () { fit(results); excelButtons(); }).observe(results, { childList: true }); }
  }
  window.rmExport = { table: sendXlsx, chart: chartImage, summary: reportImage, image: reportImage, pdf: reportPdf, refresh: function () { fit(document); excelButtons(); chartButtons(); } };
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { setTimeout(run, 0); }
})();
JS
    . '</script>';
}