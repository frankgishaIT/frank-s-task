<?php
/**
 * NEW FILE: includes/portal_pdf_viewer.php — SHOWS A PDF INSIDE A CUSTOMER PORTAL PAGE, ON EVERY DEVICE (Task 6, spec 19).
 *
 * Phones cannot show a PDF in a frame: Android shows an empty box, iPhone shows only the first page, and the size is
 * wrong on small screens. This viewer draws each page itself with PDF.js (assets/vendor/pdfjs, served by MY MOTIVE, so it
 * works without any outside site) at the width of the screen, sharp on high-resolution screens:
 *   - every page, one under the other, fitted to the width; zoom out / fit / zoom in; page count;
 *   - "Open full screen" and "Download" buttons stay above it;
 *   - if the browser cannot run the viewer (very old browser, scripts blocked), the PDF is shown in a frame as before,
 *     with a short note to use Open or Download.
 * The PDF itself is unchanged (same file, same COPY watermark): this only changes how it is shown.
 */

/**
 * $src: address of the PDF (same site; the customer's session is sent with it). $openUrl / $downloadUrl: buttons
 * (null = no button). Returns the HTML.
 */
function portal_pdf_viewer(string $src, string $title, ?string $openUrl = null, ?string $downloadUrl = null): string
{
    static $n = 0;
    $n++;
    $id = 'ppv' . $n;
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
    $lib = $base . '/assets/vendor/pdfjs/pdf.min.js?v=6.2.108';
    $worker = $base . '/assets/vendor/pdfjs/pdf.worker.min.js?v=6.2.108';
    ob_start(); ?>
<div class="ppv ek-skip" id="<?= $id; ?>" data-src="<?= $e($src); ?>" data-lib="<?= $e($lib); ?>" data-worker="<?= $e($worker); ?>">
    <div class="ppv-bar">
        <span class="ppv-info small text-muted"><span class="spinner-border spinner-border-sm me-1" role="status"></span>Loading the document…</span>
        <span class="ppv-tools">
            <span class="btn-group btn-group-sm ppv-zoom" role="group" aria-label="Zoom">
                <button type="button" class="btn btn-outline-secondary" data-z="out" title="Zoom out" aria-label="Zoom out"><i class="bi bi-zoom-out"></i></button>
                <button type="button" class="btn btn-outline-secondary" data-z="fit" title="Fit to the width">Fit</button>
                <button type="button" class="btn btn-outline-secondary" data-z="in" title="Zoom in" aria-label="Zoom in"><i class="bi bi-zoom-in"></i></button>
            </span>
            <?php if ($openUrl) { ?><a class="btn btn-sm btn-outline-primary" href="<?= $e($openUrl); ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> <span class="ppv-lbl">Open</span></a><?php } ?>
            <?php if ($downloadUrl) { ?><a class="btn btn-sm btn-primary" href="<?= $e($downloadUrl); ?>"><i class="bi bi-download"></i> <span class="ppv-lbl">Download</span></a><?php } ?>
        </span>
    </div>
    <div class="ppv-pages" tabindex="0" aria-label="<?= $e($title); ?>"></div>
    <noscript><iframe src="<?= $e($src); ?>" title="<?= $e($title); ?>" style="width:100%;height:80vh;border:0;"></iframe></noscript>
</div>
<?php if ($n === 1) { ?>
<style>
.ppv { border: 1px solid #E4E7EF; border-radius: 12px; overflow: hidden; background: #fff; }
.ppv-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; padding: 6px 8px; border-bottom: 1px solid #E4E7EF; background: #F7F8FC; }
.ppv-tools { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.ppv-pages { background: #E9ECF2; padding: 10px; overflow: auto; max-height: 82vh; max-height: 82dvh; -webkit-overflow-scrolling: touch; }
.ppv-page { display: block; margin: 0 auto 10px; background: #fff; box-shadow: 0 1px 4px rgba(20, 30, 60, .18); }
.ppv-page:last-child { margin-bottom: 0; }
.ppv-more { display: block; margin: 0 auto; }
.ppv-fallback iframe { width: 100%; height: 80vh; border: 0; display: block; }
@media (max-width: 575.98px) { .ppv-pages { padding: 6px; max-height: none; } .ppv-lbl { display: none; } }
</style>
<script type="module">
// One loader for every viewer on the page.
const viewers = document.querySelectorAll('.ppv');
let lib = null;
async function pdfjs(el) {
    if (!lib) {
        lib = import(el.dataset.lib).then(m => { m.GlobalWorkerOptions.workerSrc = el.dataset.worker; return m; });
    }
    return lib;
}
function fallback(el, why) {
    const box = el.querySelector('.ppv-pages');
    el.querySelector('.ppv-zoom')?.remove();
    // the document is not there / not this customer's (the PDF file answered 404 or 403): say so, no frame
    if (why && (why.status === 404 || why.status === 403 || why.name === 'MissingPDFException')) {
        el.querySelector('.ppv-info').textContent = '';
        box.innerHTML = '<div class="text-center text-muted py-5">This document is not available in your account.</div>';
        el.querySelectorAll('.ppv-tools a').forEach(a => a.remove());
        return;
    }
    el.querySelector('.ppv-info').textContent = 'If the document does not appear below, use Open or Download.';
    box.className = 'ppv-fallback';
    box.innerHTML = '';
    const f = document.createElement('iframe'); f.src = el.dataset.src; f.title = 'Document'; box.appendChild(f);
    if (why) { console.warn('PDF viewer:', why); }
}
viewers.forEach(async (el) => {
    const box = el.querySelector('.ppv-pages'), info = el.querySelector('.ppv-info');
    let doc, zoom = 1, drawn = 0, limit = 30, timer, busy = 0;
    try {
        const m = await pdfjs(el);
        doc = await m.getDocument({ url: el.dataset.src, withCredentials: true, isEvalSupported: false }).promise;
    } catch (err) { fallback(el, err); return; }
    const total = doc.numPages;
    async function draw() {
        const job = ++busy;
        const width = Math.max(200, box.clientWidth - (window.innerWidth < 576 ? 12 : 20));
        const dpr = Math.min(window.devicePixelRatio || 1, 3);
        const frag = document.createDocumentFragment();
        const n = Math.min(total, limit);
        for (let i = 1; i <= n; i++) {
            const page = await doc.getPage(i);
            if (job !== busy) { return; }                       // a newer drawing (resize / zoom) took over
            const base = page.getViewport({ scale: 1 });
            const vp = page.getViewport({ scale: (width / base.width) * zoom });
            const c = document.createElement('canvas');
            c.className = 'ppv-page'; c.width = Math.floor(vp.width * dpr); c.height = Math.floor(vp.height * dpr);
            c.style.width = Math.floor(vp.width) + 'px'; c.style.height = Math.floor(vp.height) + 'px';
            c.setAttribute('role', 'img'); c.setAttribute('aria-label', 'Page ' + i + ' of ' + total);
            await page.render({ canvas: c, canvasContext: c.getContext('2d'), viewport: vp, transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : null }).promise;
            if (job !== busy) { return; }
            frag.appendChild(c);
        }
        box.innerHTML = ''; box.appendChild(frag);
        if (total > limit) {
            const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-primary ppv-more';
            b.textContent = 'Show more pages (' + (total - limit) + ' left)'; b.onclick = () => { limit += 30; draw(); }; box.appendChild(b);
        }
        drawn = n;
        info.textContent = total + (total === 1 ? ' page' : ' pages') + (zoom !== 1 ? ' · ' + Math.round(zoom * 100) + '%' : '');
    }
    try { await draw(); } catch (err) { fallback(el, err); return; }
    el.querySelectorAll('[data-z]').forEach(b => b.addEventListener('click', () => {
        const z = b.dataset.z; zoom = z === 'fit' ? 1 : Math.min(3, Math.max(0.5, zoom + (z === 'in' ? 0.25 : -0.25))); draw().catch(err => fallback(el, err));
    }));
    let lastW = box.clientWidth;
    window.addEventListener('resize', () => { clearTimeout(timer); timer = setTimeout(() => { if (Math.abs(box.clientWidth - lastW) > 30) { lastW = box.clientWidth; draw().catch(() => {}); } }, 250); });
});
// a browser too old for this viewer (no module scripts) never runs this code: the nomodule script below shows the frame
</script>
<script nomodule>
document.querySelectorAll('.ppv').forEach(function (el) {
    var box = el.querySelector('.ppv-pages'); box.className = 'ppv-fallback'; box.innerHTML = '<iframe src="' + el.getAttribute('data-src').replace(/"/g, '&quot;') + '" title="Document"></iframe>';
    var z = el.querySelector('.ppv-zoom'); if (z) { z.parentNode.removeChild(z); }
    el.querySelector('.ppv-info').textContent = 'If the document does not appear below, use Open or Download.';
});
</script>
<?php }
    return (string) ob_get_clean();
}