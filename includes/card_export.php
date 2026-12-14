<?php
/**
 * NEW FILE (spec 21, Task 4): includes/card_export.php — SAVE A CARD AS A PICTURE (JPG / PNG).
 *
 * Any element with data-card-export="<file name>" gets two small buttons, "PNG" and "JPG", in its top-right corner:
 * the Best Employee of the Month banner, the Best Customer of the Month / of the Year cards and the Best Employee card
 * of the dashboard rotation. The picture is the card exactly as designed (colours, gradients, photo, icons, layout),
 * drawn at 3× the screen size (at least 1,800 px wide) on a white margin, so it stays sharp when shared, printed or put
 * in a presentation. Animations (confetti, bouncing trophy) are stopped for the picture; the buttons are left out.
 * Works on computers and phones (the file is downloaded; if the phone cannot download, the picture opens in a tab).
 * Uses assets/vendor/html-to-image (MIT licence), loaded only when a button is pressed. Printed by includes/footer.php.
 */
function card_export_assets(): string
{
    $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
    $lib = htmlspecialchars($base . '/assets/vendor/html-to-image/html-to-image.min.js?v=1', ENT_QUOTES, 'UTF-8');
    return '<script data-ce-lib="' . $lib . '">' . <<<'JS'
(function () {
  'use strict';
  var LIB = document.currentScript && document.currentScript.getAttribute('data-ce-lib'), loading = null;
  function lib() {
    if (window.htmlToImage) { return Promise.resolve(window.htmlToImage); }
    if (!loading) { loading = new Promise(function (ok, no) { var s = document.createElement('script'); s.src = LIB; s.onload = function () { ok(window.htmlToImage); }; s.onerror = function () { loading = null; no(new Error('the picture tool could not be loaded (check the connection)')); }; document.head.appendChild(s); }); }
    return loading;
  }
  function slug(s) { return String(s || 'card').replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '').toLowerCase().slice(0, 70) || 'card'; }
  function today() { var d = new Date(); return d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0'); }
  function save(url, name) {
    var a = document.createElement('a');
    if (typeof a.download === 'undefined') { window.open(url, '_blank'); return; }
    a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove();
  }
  function shoot(card, type) {
    return lib().then(function (H) {
      var w = card.getBoundingClientRect().width || card.offsetWidth || 600;
      var ratio = Math.min(6, Math.max(3, 1800 / w));                                  // sharp: at least 1,800 px wide
      var opts = { pixelRatio: ratio, cacheBust: true, imagePlaceholder: 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7',   // a photo that cannot be read leaves an empty circle, not an error
        filter: function (n) { return !(n.classList && n.classList.contains('ce-tools')); } };
      card.classList.add('ce-snap');
      var swaps = icons(card, ratio);
      var done = function (c) { card.classList.remove('ce-snap'); swaps.forEach(function (p) { p[1].remove(); p[0].style.display = ''; }); return c; };
      return H.toCanvas(card, opts).catch(function () { opts.skipFonts = true; return H.toCanvas(card, opts); })
        .catch(function () { var f = opts.filter; opts.filter = function (n) { return f(n) && n.tagName !== 'IMG'; }; return H.toCanvas(card, opts); })   // last try: without the photo.then(done, function (e) { done(); throw e; });
    }).then(function (c) {
      var pad = Math.round(c.width * 0.03), o = document.createElement('canvas');
      o.width = c.width + pad * 2; o.height = c.height + pad * 2;
      var x = o.getContext('2d'); x.fillStyle = '#ffffff'; x.fillRect(0, 0, o.width, o.height); x.drawImage(c, pad, pad);
      return o.toDataURL(type === 'jpg' ? 'image/jpeg' : 'image/png', 0.95);
    });
  }
  /* Icons (trophy, calendar…) are drawn from the icon font already on the page into small pictures for the moment of
     the capture, so they appear even when the font file cannot be copied into the picture. */
  function icons(card, ratio) {
    var out = [];
    card.querySelectorAll('i.bi, i[class*="bi-"]').forEach(function (i) {
      if (i.closest('.ce-tools') || i.offsetParent === null) { return; }
      var b = getComputedStyle(i, '::before'), ch = (b.content || '').replace(/^["']|["']$/g, '');
      if (!ch || ch === 'none') { return; }
      var r = i.getBoundingClientRect(), fs = parseFloat(b.fontSize) || parseFloat(getComputedStyle(i).fontSize) || 14;
      var w = Math.max(r.width, fs), h = Math.max(r.height, fs), cv = document.createElement('canvas');
      cv.width = Math.ceil(w * ratio); cv.height = Math.ceil(h * ratio);
      var x = cv.getContext('2d'); x.scale(ratio, ratio); x.fillStyle = b.color || getComputedStyle(i).color; x.font = fs + 'px ' + (b.fontFamily || 'bootstrap-icons');
      x.textAlign = 'center'; x.textBaseline = 'middle'; x.fillText(ch, w / 2, h / 2 + fs * 0.06);
      var img = document.createElement('img'); img.src = cv.toDataURL('image/png'); img.alt = '';
      img.style.cssText = 'width:' + w + 'px;height:' + h + 'px;display:inline-block;vertical-align:' + getComputedStyle(i).verticalAlign;
      i.style.display = 'none'; i.parentNode.insertBefore(img, i.nextSibling); out.push([i, img]);
    });
    return out;
  }
  function tools(card) {
    if (card.dataset.ceDone) { return; }
    card.dataset.ceDone = '1';
    if (getComputedStyle(card).position === 'static') { card.style.position = 'relative'; }
    var t = document.createElement('div'); t.className = 'ce-tools';
    ['png', 'jpg'].forEach(function (k) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'ce-btn';
      b.title = 'Save this card as a ' + k.toUpperCase() + ' picture'; b.innerHTML = (k === 'png' ? '<i class="bi bi-download"></i> ' : '') + k.toUpperCase();
      b.addEventListener('click', function (ev) {
        ev.preventDefault(); ev.stopPropagation();
        var old = b.innerHTML; b.disabled = true; b.textContent = '…';
        shoot(card, k).then(function (url) { save(url, slug(card.getAttribute('data-card-export')) + '-' + today() + '.' + k); })
          .catch(function (e) { alert('The picture could not be made: ' + (e && e.message ? e.message : 'a picture or font on the card could not be read')); })
          .then(function () { b.disabled = false; b.innerHTML = old; });
      });
      t.appendChild(b);
    });
    var slot = card.querySelector('[data-ce-slot]');
    if (slot) { t.classList.add('ce-inline'); slot.appendChild(t); } else { if (card.getAttribute('data-ce-pos') === 'bottom') { t.classList.add('ce-bottom'); } card.appendChild(t); }
  }
  function run() { document.querySelectorAll('[data-card-export]').forEach(tools); }
  window.rmCardExport = { png: function (el) { return shoot(el, 'png'); }, jpg: function (el) { return shoot(el, 'jpg'); }, refresh: run };
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
  var tm = null; if (window.MutationObserver) { new MutationObserver(function () { if (!tm) { tm = setTimeout(function () { tm = null; run(); }, 300); } }).observe(document.body, { childList: true, subtree: true }); }
})();
JS
    . '</script><style>
.ce-tools{position:absolute;top:8px;right:8px;z-index:5;display:flex;gap:4px}
.ce-tools.ce-inline{position:static;display:inline-flex}.ce-tools.ce-bottom{top:auto;bottom:8px}
.ce-btn{font-size:11px;line-height:1.2;padding:3px 8px;border-radius:7px;border:1px solid rgba(255,255,255,.55);background:rgba(255,255,255,.18);color:#fff;font-weight:600;cursor:pointer;backdrop-filter:blur(2px)}
.ce-btn:hover{background:rgba(255,255,255,.32)}
.ce-light .ce-btn{border-color:#D8DCE6;background:#fff;color:#1E2333}
.ce-snap, .ce-snap *{animation:none !important;transition:none !important}
.ce-snap .be-confetti{display:none !important}
.ce-snap [class*="pill"], .ce-snap [class*="chip"], .ce-snap .badge, .ce-snap [class*="-tag"], .ce-snap .text-nowrap{white-space:nowrap !important;overflow:visible !important} /* (spec 22) in the picture, short labels never break onto two lines */
@media print{.ce-tools{display:none !important}}
</style>';
}