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
 *            Pages with charts or key-figure tiles get "Summary image": one PNG/JPG with the page title, the active filters,
 *            the key figures (.ek-figs, .stat-card) and every chart, for sharing a dashboard or analytics view.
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
    var k = c.cloneNode(true);
    k.querySelectorAll('button, form, script, style, select, input, textarea, .dropdown, .rm-actions-menu, .visually-hidden, .ek-skip' + (actionCol ? ', a' : '')).forEach(function (x) { x.remove(); });
    k.querySelectorAll('br').forEach(function (b) { b.replaceWith(' · '); });
    return txt(k).replace(/^·\s*|\s*·$/g, '');
  }
  function expand(r, actionCols) {
    var out = [];
    Array.prototype.forEach.call(r.cells, function (c) { var i = out.length; out.push(cellText(c, actionCols && actionCols[i])); for (var s = 1; s < (c.colSpan || 1); s++) { out.push(''); } });
    return out;
  }
  function tableData(t) {
    var head = headRow(t), names = head ? expand(head) : [];
    var actionCols = names.map(function (n) { return /^(actions?|options|manage|operations?|tools)$/i.test(n); });
    var body = [], foot = [];
    Array.prototype.forEach.call(t.rows, function (r) {
      if (r === head || (t.tHead && t.tHead.contains(r))) { return; }
      if (r.cells.length === 1 && (r.cells[0].colSpan || 1) > 1 && names.length > 1) { return; }   // "No records" / group label lines
      (isTotal(r) ? foot : body).push(expand(r, actionCols));
    });
    var keep = names.length ? names.map(function (n, i) { return !actionCols[i] && !(n === '' && body.every(function (r) { return !r[i]; })); }) : null;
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
  function figures() {
    var out = [];
    document.querySelectorAll('.content .ek-figs > *').forEach(function (tile) {
      var l = tile.querySelector('.text-muted, .small'), v = tile.querySelector('.fw-bold, .fw-semibold, strong, b');
      if (l && v) { out.push([txt(l), txt(v)]); }
    });
    document.querySelectorAll('.content .stat-card').forEach(function (c) {
      var l = c.querySelector('.stat-label'), v = c.querySelector('.stat-value');
      if (l && v) { out.push([txt(l), txt(v)]); }
    });
    return out.slice(0, 24);
  }
  function summaryImage(type) {
    var W = 1400, pad = 32, gap = 20, col = (W - pad * 2 - gap) / 2, list = charts(), figs = figures(), filters = activeFilters();
    var meas = document.createElement('canvas').getContext('2d');
    var blocks = list.map(function (cv) { var t = chartTitle(cv); meas.font = 'bold 15px ' + FONT; var lines = wrapText(meas, t, col).slice(0, 2); var s = Math.min(col / cv.width, 1.6); return { cv: cv, lines: lines, h: cv.height * s, w: cv.width * s }; });
    var figRows = Math.ceil(figs.length / 4), H = pad + 40 + 22 + filters.length * 20 + 12 + (figs.length ? figRows * 78 + 12 : 0);
    for (var i = 0; i < blocks.length; i += 2) { var b1 = blocks[i], b2 = blocks[i + 1]; H += Math.max(b1.h + b1.lines.length * 20 + 12, b2 ? b2.h + b2.lines.length * 20 + 12 : 0) + gap; }
    H += 40;
    var o = document.createElement('canvas'), dpr = 2; o.width = W * dpr; o.height = H * dpr;
    var x = o.getContext('2d'); x.scale(dpr, dpr); x.fillStyle = '#fff'; x.fillRect(0, 0, W, H);
    x.fillStyle = '#1E2FE0'; x.fillRect(0, 0, W, 6);
    var y = pad + 18;
    x.fillStyle = '#1E2333'; x.font = 'bold 24px ' + FONT; x.fillText(pageTitle().slice(0, 90), pad, y);
    x.textAlign = 'right'; x.font = 'bold 14px ' + FONT; x.fillStyle = '#1E2FE0'; x.fillText('RISE MOTIVE · MY MOTIVE', W - pad, y); x.textAlign = 'left';
    y += 26; x.font = '13px ' + FONT; x.fillStyle = '#6B7280'; x.fillText('Generated ' + stamp(), pad, y);
    filters.forEach(function (f) { y += 20; x.fillStyle = '#1E2333'; x.font = 'bold 13px ' + FONT; x.fillText(f[0] + ':', pad, y); var lw = x.measureText(f[0] + ': ').width; x.font = '13px ' + FONT; x.fillText(f[1], pad + lw, y); });
    y += 18;
    if (figs.length) {
      var fw = (W - pad * 2 - 3 * 12) / 4;
      figs.forEach(function (f, k) {
        var cx = pad + (k % 4) * (fw + 12), cy = y + Math.floor(k / 4) * 78;
        x.fillStyle = '#F2F5F9'; x.fillRect(cx, cy, fw, 66);
        x.fillStyle = '#6B7280'; x.font = '12px ' + FONT; x.fillText(f[0].slice(0, 48), cx + 12, cy + 24);
        x.fillStyle = '#1E2333'; x.font = 'bold 19px ' + FONT; x.fillText(f[1].slice(0, 30), cx + 12, cy + 50);
      });
      y += figRows * 78 + 12;
    }
    for (var j = 0; j < blocks.length; j += 2) {
      var rowH = 0;
      [blocks[j], blocks[j + 1]].forEach(function (b, k) {
        if (!b) { return; }
        var cx = pad + k * (col + gap), cy = y;
        x.fillStyle = '#1E2333'; x.font = 'bold 15px ' + FONT;
        b.lines.forEach(function (l) { cy += 18; x.fillText(l, cx, cy); });
        cy += 8;
        var w = b.w, h = b.h;
        x.fillStyle = '#fff'; x.fillRect(cx, cy, w, h); x.drawImage(b.cv, cx, cy, w, h);
        rowH = Math.max(rowH, cy - y + h);
      });
      y += rowH + gap;
    }
    x.fillStyle = '#6B7280'; x.font = '11px ' + FONT; x.fillText('Figures and charts as shown on screen in MY MOTIVE, from the system records for the filters above.', pad, H - 16);
    var url = o.toDataURL(type === 'jpg' ? 'image/jpeg' : 'image/png', 0.92);
    download(url, slug(pageTitle()) + '-summary-' + today() + '.' + type);
  }
  function summaryButton() {
    if (document.querySelector('.ek-page') || (!charts().length && !figures().length)) { return; }
    var h = document.querySelector('.content h1, .content h2, .content h3, .content h4');
    if (!h || inChrome(h)) { return; }
    var span = document.createElement('span'); span.className = 'ek-page d-inline-flex gap-1 ms-2 align-middle';
    ['png', 'jpg'].forEach(function (k) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'ek-btn';
      b.title = 'Save the key figures and charts of this page as one ' + k.toUpperCase() + ' picture';
      b.innerHTML = k === 'png' ? '<i class="bi bi-card-image"></i> Summary PNG' : 'JPG';
      b.addEventListener('click', function () { summaryImage(k); });
      span.appendChild(b);
    });
    h.appendChild(span);
  }

  function run() {
    fit(document); excelButtons(); csvLinks();
    setTimeout(function () { chartButtons(); summaryButton(); hints(); }, 900);              // charts draw after the page loads
    var tm; window.addEventListener('resize', function () { clearTimeout(tm); tm = setTimeout(hints, 200); });
    var results = document.getElementById('pageResultsContainer');
    if (results && window.MutationObserver) { new MutationObserver(function () { fit(results); excelButtons(); }).observe(results, { childList: true }); }
  }
  window.rmExport = { table: sendXlsx, chart: chartImage, summary: summaryImage, refresh: function () { fit(document); excelButtons(); chartButtons(); } };
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { setTimeout(run, 0); }
})();
JS
    . '</script>';
}