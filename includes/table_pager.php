<?php
/**
 * NEW FILE: includes/table_pager.php — CONSISTENT NAVIGATION FOR LONG TABLES (printed once by includes/footer.php).
 *
 * Any data table on a MY MOTIVE page with more than 25 data rows and no page navigation of its own gets, in the browser:
 *   "Showing 1–20 of 96 records | Page 1 of 5", Previous / page numbers / Next, rows per page (10 / 20 / 50 / 100),
 *   a quick filter box (filters the rows of the table; the page count follows and returns to page 1) and sorting by clicking
 *   a column title (numbers, amounts and dates sort as values). Totals rows stay at the end; nothing is removed from the page,
 *   so forms and actions in the rows keep working.
 * Not applied to: tables already paginated by the server (a .pagination / .tk-nav right after them), tables marked
 *   data-no-pager, tables with merged cells (rowspan) or nested tables, and tables of 25 rows or fewer.
 * Opt in with fewer rows: data-pager="10". The choice of rows per page is remembered per page in the browser.
 */
function tp_assets(): string
{
    return <<<'HTML'
<style>.tp-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;font-size:12.5px;color:#5B6275;margin:6px 0}
.tp-bar .tp-pg{display:flex;gap:3px;flex-wrap:wrap}.tp-bar .tp-pg button{min-width:28px;padding:2px 8px;border:1px solid #E4E7EF;border-radius:6px;background:#fff;color:#1E2333;font-size:12px}
.tp-bar .tp-pg button.on{background:#1E2FE0;border-color:#1E2FE0;color:#fff;font-weight:600}.tp-bar .tp-pg button:disabled{color:#B0B5C3}
.tp-bar select,.tp-bar input{font-size:12px;padding:2px 6px;border:1px solid #E4E7EF;border-radius:6px}.tp-sort{cursor:pointer;user-select:none}.tp-sort:after{content:' \2195';color:#B0B5C3;font-size:10px}
.tp-sort.asc:after{content:' \25B4';color:#1E2FE0}.tp-sort.desc:after{content:' \25BE';color:#1E2FE0}@media print{.tp-bar{display:none}}</style>
<script>
(function () {
  var SIZES = [10, 20, 50, 100], MIN = 25;
  function txt(c) { return (c.innerText || c.textContent || '').trim(); }
  function val(s) {
    var t = s.replace(/RWF|FRW|%|−/g, function (m) { return m === '−' ? '-' : ''; }).replace(/[\s,]/g, '');
    if (/^-?\d+(\.\d+)?$/.test(t)) { return parseFloat(t); }
    var d = Date.parse(s); if (!isNaN(d) && /\d{4}|\d{1,2} [A-Z][a-z]{2}/.test(s)) { return d; }
    return null;
  }
  function headRow(tb) { if (tb.tHead && tb.tHead.rows.length) { return tb.tHead.rows[tb.tHead.rows.length - 1]; } var r = tb.rows[0]; if (r && r.cells.length && Array.prototype.every.call(r.cells, function (c) { return c.tagName === 'TH'; })) { return r; } return null; }
  function isTotal(r) { return /total/i.test(r.className) || (r.cells.length && Array.prototype.every.call(r.cells, function (c) { return c.tagName === 'TH'; })) || (r.parentNode && r.parentNode.tagName === 'TFOOT'); }
  function after(tb) {
    var n = (tb.closest('.table-responsive') || tb).nextElementSibling;
    if (n && (n.matches('.tk-nav, .rm-pager, nav, .tp-bar') || (n.querySelector && n.querySelector('.pagination')))) { return n; }
    var scope = tb.closest('.card, .sb-card, .dt-card, .pi-card') || tb.parentNode;   // the server already paginates this list
    return scope && scope.querySelector('.rm-pager, .tk-nav') ? scope : null;
  }
  function enhance(tb) {
    if (tb.dataset.noPager !== undefined || tb.dataset.tpDone) { return; }
    if (tb.querySelector('table') || tb.querySelector('[rowspan]:not([rowspan="1"])')) { return; }
    if (after(tb)) { return; }
    var head = headRow(tb);
    var rows = Array.prototype.filter.call(tb.rows, function (r) { return r !== head && !(tb.tHead && tb.tHead.contains(r)) && !isTotal(r); });
    var forced = tb.dataset.pager ? parseInt(tb.dataset.pager, 10) : 0;
    if (rows.length <= (forced ? forced : MIN)) { return; }
    tb.dataset.tpDone = '1';
    var key = 'tp:' + location.pathname + ':' + Array.prototype.indexOf.call(document.querySelectorAll('table'), tb);
    var per = forced || 20; try { var s = parseInt(localStorage.getItem(key), 10); if (SIZES.indexOf(s) >= 0) { per = s; } } catch (e) {}
    var page = 1, q = '', shown = rows.slice();
    var top = document.createElement('div'); top.className = 'tp-bar';
    top.innerHTML = '<input type="search" placeholder="Filter these rows…" aria-label="Filter rows" style="min-width:200px"><span class="tp-note"></span>';
    var bar = document.createElement('div'); bar.className = 'tp-bar';
    bar.innerHTML = '<div class="tp-info"></div><div class="d-flex align-items-center gap-2 flex-wrap"><div class="tp-pg"></div><select aria-label="Rows per page">' + SIZES.map(function (s) { return '<option value="' + s + '"' + (s === per ? ' selected' : '') + '>' + s + ' per page</option>'; }).join('') + '</select></div>';
    var box = tb.closest('.table-responsive') || tb;
    box.parentNode.insertBefore(top, box); box.parentNode.insertBefore(bar, box.nextSibling);
    var cap = tb.dataset.cap ? parseInt(tb.dataset.cap, 10) : 0;
    function draw() {
      var pages = Math.max(1, Math.ceil(shown.length / per)); if (page > pages) { page = pages; }
      rows.forEach(function (r) { r.style.display = 'none'; });
      shown.slice((page - 1) * per, page * per).forEach(function (r) { r.style.display = ''; });
      var a = shown.length ? (page - 1) * per + 1 : 0, b = Math.min(shown.length, page * per);
      bar.querySelector('.tp-info').textContent = 'Showing ' + a.toLocaleString() + '–' + b.toLocaleString() + ' of ' + shown.length.toLocaleString() + ' records' + (q ? ' (filtered from ' + rows.length.toLocaleString() + ')' : '') + ' | Page ' + page + ' of ' + pages;
      top.querySelector('.tp-note').textContent = cap && rows.length >= cap ? 'The latest ' + cap + ' are listed: use the page filters for older records.' : '';
      var pg = bar.querySelector('.tp-pg'), h = '', nums = [1, page - 1, page, page + 1, pages].filter(function (n, i, a) { return n >= 1 && n <= pages && a.indexOf(n) === i; }).sort(function (x, y) { return x - y; }), prev = 0;
      h += '<button type="button" data-p="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>‹ Previous</button>';
      nums.forEach(function (n) { if (prev && n > prev + 1) { h += '<button type="button" disabled>…</button>'; } h += '<button type="button" data-p="' + n + '"' + (n === page ? ' class="on"' : '') + '>' + n + '</button>'; prev = n; });
      h += '<button type="button" data-p="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>Next ›</button>';
      pg.innerHTML = pages > 1 ? h : '';
    }
    bar.addEventListener('click', function (e) { var p = e.target.getAttribute && e.target.getAttribute('data-p'); if (p) { page = parseInt(p, 10); draw(); top.scrollIntoView({ block: 'nearest' }); } });
    bar.querySelector('select').addEventListener('change', function () { per = parseInt(this.value, 10); page = 1; try { localStorage.setItem(key, per); } catch (e) {} draw(); });
    top.querySelector('input').addEventListener('input', function () { q = this.value.trim().toLowerCase(); shown = rows.filter(function (r) { return !q || txt(r).toLowerCase().indexOf(q) >= 0; }); page = 1; draw(); });
    if (head) {
      Array.prototype.forEach.call(head.cells, function (th, ci) {
        if (th.querySelector('a, input, select, button') || !txt(th)) { return; }
        th.classList.add('tp-sort'); th.title = 'Sort';
        th.addEventListener('click', function () {
          var dir = th.classList.contains('asc') ? 'desc' : 'asc';
          Array.prototype.forEach.call(head.cells, function (o) { o.classList.remove('asc', 'desc'); }); th.classList.add(dir);
          var parent = rows[0].parentNode, totals = Array.prototype.filter.call(parent.rows, isTotal).filter(function (r) { return r !== head; });
          rows.sort(function (x, y) {
            var a = x.cells[ci] ? txt(x.cells[ci]) : '', b = y.cells[ci] ? txt(y.cells[ci]) : '', va = val(a), vb = val(b);
            var c = va !== null && vb !== null ? va - vb : a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
            return dir === 'asc' ? c : -c;
          });
          rows.forEach(function (r) { parent.appendChild(r); }); totals.forEach(function (r) { parent.appendChild(r); });
          shown = rows.filter(function (r) { return !q || txt(r).toLowerCase().indexOf(q) >= 0; }); page = 1; draw();
        });
      });
    }
    draw();
  }
  function run() { Array.prototype.forEach.call(document.querySelectorAll('.content table, main table, .main-content table, #content table, table.table'), enhance); }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
})();
</script>
HTML;
}