<?php
/**
 * NEW FILE: includes/rich_text.php — RICH DOCUMENT EDITOR (Document Templates; reusable).
 * rt_clean()   keeps only safe formatting from the editor: paragraphs, headings, bold / italic / underline, fonts, sizes,
 *              colours, alignment, line and paragraph spacing, indentation, bullet and numbered lists, tables, lines and
 *              page breaks. Scripts, links, images, events and unknown styles are removed (a template is safe to render).
 * rt_editor()  the editor (toolbar + editable page) for one field; rt_assets() its CSS / JS (once per page).
 * Works without any external library (the server has no internet access).
 */

const RT_FONTS = [
    'dejavuserif' => ['Serif (DejaVu Serif)', "'DejaVu Serif', Georgia, serif"],
    'dejavusans' => ['Sans (DejaVu Sans)', "'DejaVu Sans', Arial, sans-serif"],
    'freeserif' => ['Times-like (Free Serif)', "FreeSerif, 'Times New Roman', serif"],
    'freesans' => ['Arial-like (Free Sans)', "FreeSans, Arial, Helvetica, sans-serif"],
    'dejavuserifcondensed' => ['Condensed serif', "'DejaVu Serif Condensed', Georgia, serif"],
    'dejavusanscondensed' => ['Condensed sans', "'DejaVu Sans Condensed', 'Arial Narrow', sans-serif"],
    'freemono' => ['Typewriter (Free Mono)', "FreeMono, 'Courier New', monospace"],
];
const RT_TAGS = ['p', 'div', 'span', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'sub', 'sup', 'ol', 'ul', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'h1', 'h2', 'h3', 'h4', 'hr', 'blockquote', 'font'];
const RT_PROPS = ['text-align', 'font-family', 'font-size', 'color', 'background-color', 'line-height', 'margin-top', 'margin-bottom', 'margin-left', 'margin-right', 'padding-left', 'padding',
    'text-indent', 'font-weight', 'font-style', 'text-decoration', 'border', 'border-top', 'border-bottom', 'border-left', 'border-right', 'border-collapse', 'width', 'vertical-align', 'list-style-type', 'page-break-after'];

/** Keep only allowed tags, attributes and CSS; returns clean HTML (UTF-8). */
function rt_clean(string $html): string
{
    $html = trim($html);
    if ($html === '') { return ''; }
    if (mb_strlen($html) > 200000) { $html = mb_substr($html, 0, 200000); }
    $doc = new DOMDocument('1.0', 'UTF-8');
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="rtroot">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    $root = $doc->getElementById('rtroot');
    if (!$root) { return ''; }
    rt_walk($doc, $root);
    $out = '';
    foreach ($root->childNodes as $c) { $out .= $doc->saveHTML($c); }
    return $out;
}

function rt_style(string $style): string
{
    $keep = [];
    foreach (explode(';', $style) as $decl) {
        if (strpos($decl, ':') === false) { continue; }
        [$p, $v] = array_map('trim', explode(':', $decl, 2));
        $p = strtolower($p);
        if (!in_array($p, RT_PROPS, true) || $v === '' || preg_match('/url\s*\(|expression|javascript|[<>{}\\\\]/i', $v)) { continue; }
        if ($p === 'font-family') {
            $first = strtolower(preg_replace('/[\s\'"]/', '', explode(',', $v)[0])); // the first family named decides
            if (!isset(RT_FONTS[$first])) { continue; } $v = RT_FONTS[$first][1];
        }
        $keep[] = $p . ':' . mb_substr($v, 0, 120);
    }
    return implode(';', $keep);
}

function rt_walk(DOMDocument $doc, DOMNode $node): void
{
    for ($i = $node->childNodes->length - 1; $i >= 0; $i--) {
        $c = $node->childNodes->item($i);
        if ($c instanceof DOMComment) { $node->removeChild($c); continue; }
        if (!($c instanceof DOMElement)) { continue; }
        $tag = strtolower($c->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'img', 'svg', 'math', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta'], true)) { $node->removeChild($c); continue; }
        if (!in_array($tag, RT_TAGS, true)) { // unknown tag: keep its content
            rt_walk($doc, $c);
            while ($c->firstChild) { $node->insertBefore($c->firstChild, $c); }
            $node->removeChild($c); continue;
        }
        if ($tag === 'font') { // <font face / color / size> from the browser → <span style>
            $span = $doc->createElement('span'); $st = [];
            if ($c->hasAttribute('face')) { $st[] = 'font-family:' . $c->getAttribute('face'); }
            if ($c->hasAttribute('color')) { $st[] = 'color:' . $c->getAttribute('color'); }
            if ($c->hasAttribute('style')) { $st[] = $c->getAttribute('style'); }
            $span->setAttribute('style', implode(';', $st));
            while ($c->firstChild) { $span->appendChild($c->firstChild); }
            $node->replaceChild($span, $c); $c = $span; $tag = 'span';
        }
        $keepAttrs = [];
        foreach (['style', 'colspan', 'rowspan', 'class'] as $a) { if ($c->hasAttribute($a)) { $keepAttrs[$a] = $c->getAttribute($a); } }
        while ($c->attributes->length) { $c->removeAttribute($c->attributes->item(0)->nodeName); }
        if (isset($keepAttrs['style']) && ($st = rt_style($keepAttrs['style'])) !== '') { $c->setAttribute('style', $st); }
        foreach (['colspan', 'rowspan'] as $a) { if (isset($keepAttrs[$a]) && ctype_digit($keepAttrs[$a])) { $c->setAttribute($a, (string) min(20, (int) $keepAttrs[$a])); } }
        if (($keepAttrs['class'] ?? '') === 'rt-pb') { $c->setAttribute('class', 'rt-pb'); }
        rt_walk($doc, $c);
    }
}

/** Old plain body (blank lines = paragraphs, "## " headings, **bold**) to editor HTML. */
function rt_from_plain(string $text): string
{
    $out = '';
    foreach (preg_split('/\R[ \t]*\R/', trim($text)) as $p) {
        $p = trim($p); if ($p === '') { continue; }
        $h = htmlspecialchars($p, ENT_QUOTES, 'UTF-8');
        $h = preg_replace('/\*\*(.+?)\*\*/s', '<b>$1</b>', $h);
        if (strpos($p, '## ') === 0 && strpos($p, "\n") === false) { $out .= '<h3>' . substr($h, 3) . '</h3>'; continue; }
        $out .= '<p>' . nl2br($h, false) . '</p>';
    }
    return $out;
}

/** Fill {placeholders} in editor HTML: values escaped; table blocks ({fees_table}) replace the paragraph they stand in. */
function rt_fill(string $html, array $values, array $blocks = []): string
{
    foreach ($blocks as $k => $b) { $html = preg_replace('#<(p|div)\b[^>]*>\s*\{' . preg_quote($k, '#') . '\}\s*</\1>#', str_replace(['\\', '$'], ['\\\\', '\$'], $b), $html); }
    $html = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($values, $blocks) {
        if (isset($blocks[$m[1]])) { return $blocks[$m[1]]; }
        if ($m[1] === 'page') { return '{PAGENO}'; } if ($m[1] === 'pages') { return '{nbpg}'; }
        return array_key_exists($m[1], $values) ? htmlspecialchars((string) $values[$m[1]], ENT_QUOTES, 'UTF-8') : '';
    }, $html);
    $html = preg_replace('#<p\b[^>]*>\s*</p>#', '', $html); // paragraphs left empty (e.g. no {custom_text})
    return str_replace(['<div class="rt-pb"></div>', '<p class="rt-pb"></p>'], '<pagebreak />', $html);
}

/** The editor for one field: toolbar + editable area; the HTML is posted in <input name=$name>. $chips: placeholder => description. */
function rt_editor(string $name, string $html, int $minHeight, array $chips = [], array $blockChips = [], string $fontCss = ''): string
{
    $id = 'rt_' . preg_replace('/[^a-z0-9_]/i', '_', $name);
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $fonts = ''; foreach (RT_FONTS as $k => [$l, $css]) { $fonts .= '<option value="' . $e($css) . '">' . $e($l) . '</option>'; }
    $sizes = ''; foreach ([8, 9, 10, 10.5, 11, 12, 13, 14, 16, 18, 20, 24, 28, 32, 40] as $sz) { $sizes .= '<option value="' . $sz . '">' . $sz . ' pt</option>'; }
    $b = function ($cmd, $title, $icon, $val = '') use ($e) { return '<button type="button" class="rt-b" data-cmd="' . $cmd . '"' . ($val !== '' ? ' data-val="' . $e($val) . '"' : '') . ' title="' . $e($title) . '"><i class="bi bi-' . $icon . '"></i></button>'; };
    $h = '<div class="rt-wrap" data-rt="' . $id . '"><div class="rt-bar">'
        . '<select class="rt-s" data-cmd="block" title="Paragraph style"><option value="">Style</option><option value="p">Normal text</option><option value="h1">Heading 1</option><option value="h2">Heading 2</option><option value="h3">Heading 3</option><option value="blockquote">Quote / indented</option></select>'
        . '<select class="rt-s" data-cmd="font" title="Font"><option value="">Font</option>' . $fonts . '</select>'
        . '<select class="rt-s" data-cmd="size" title="Font size"><option value="">Size</option>' . $sizes . '</select>'
        . '<span class="rt-g">' . $b('bold', 'Bold', 'type-bold') . $b('italic', 'Italic', 'type-italic') . $b('underline', 'Underline', 'type-underline') . $b('strikeThrough', 'Strikethrough', 'type-strikethrough') . '</span>'
        . '<span class="rt-g"><label class="rt-c" title="Text colour"><i class="bi bi-fonts"></i><input type="color" data-cmd="foreColor" value="#1E2333"></label><label class="rt-c" title="Highlight"><i class="bi bi-highlighter"></i><input type="color" data-cmd="hiliteColor" value="#FFF3B0"></label></span>'
        . '<span class="rt-g">' . $b('justifyLeft', 'Align left', 'text-left') . $b('justifyCenter', 'Centre', 'text-center') . $b('justifyRight', 'Align right', 'text-right') . $b('justifyFull', 'Justify', 'justify') . '</span>'
        . '<select class="rt-s" data-cmd="lineheight" title="Line spacing"><option value="">Line spacing</option><option value="1">1.0</option><option value="1.15">1.15</option><option value="1.35">1.35</option><option value="1.5">1.5</option><option value="2">2.0</option></select>'
        . '<select class="rt-s" data-cmd="spacing" title="Space after paragraph"><option value="">Space after</option><option value="0">0</option><option value="3pt">3 pt</option><option value="6pt">6 pt</option><option value="10pt">10 pt</option><option value="16pt">16 pt</option></select>'
        . '<span class="rt-g">' . $b('outdent', 'Decrease indent', 'text-indent-right') . $b('indent', 'Increase indent', 'text-indent-left') . $b('firstline', 'First-line indent', 'arrow-bar-right') . '</span>'
        . '<span class="rt-g">' . $b('insertUnorderedList', 'Bullets', 'list-ul') . $b('insertOrderedList', 'Numbering', 'list-ol') . '</span>'
        . '<span class="rt-g">' . $b('table', 'Insert a table', 'table') . $b('rowadd', 'Add a row below', 'plus-square') . $b('coladd', 'Add a column to the right', 'layout-three-columns') . $b('rowdel', 'Delete row', 'dash-square') . $b('coldel', 'Delete column', 'x-square') . $b('tborder', 'Table borders on / off', 'border-all') . '</span>'
        . '<span class="rt-g">' . $b('insertHorizontalRule', 'Line', 'hr') . $b('pagebreak', 'Page break', 'file-break') . $b('removeFormat', 'Clear formatting', 'eraser') . $b('undo', 'Undo', 'arrow-counterclockwise') . $b('redo', 'Redo', 'arrow-clockwise') . '</span>'
        . '</div>';
    if ($chips || $blockChips) {
        $h .= '<div class="rt-chips">';
        foreach ($chips as $k => $d) { $h .= '<button type="button" class="rt-ph" title="' . $e($d) . '" data-ins="{' . $e($k) . '}">{' . $e($k) . '}</button>'; }
        foreach ($blockChips as $k => $d) { $h .= '<button type="button" class="rt-ph rt-blk" title="' . $e($d) . '" data-ins="{' . $e($k) . '}" data-block="1">{' . $e($k) . '}</button>'; }
        $h .= '</div>';
    }
    return $h . '<div class="rt-area" contenteditable="true" spellcheck="true" id="' . $id . '" style="min-height:' . $minHeight . 'px' . ($fontCss !== '' ? ';font-family:' . $e($fontCss) : '') . '">' . $html . '</div>'
        . '<input type="hidden" name="' . $e($name) . '" data-rt-out="' . $id . '"></div>';
}

/** CSS + JS of the editor (print once, after the editors). Every form containing editors gets their HTML on submit. */
function rt_assets(): string
{
    return <<<'HTML'
<style>
.rt-wrap{border:1px solid #D9DEEA;border-radius:8px;background:#fff;margin-bottom:6px}
.rt-bar{display:flex;flex-wrap:wrap;gap:3px;align-items:center;padding:4px;border-bottom:1px solid #E4E7EF;background:#F7F8FB;border-radius:8px 8px 0 0;position:sticky;top:60px;z-index:5}
.rt-b{border:1px solid transparent;background:none;border-radius:5px;padding:1px 5px;font-size:13px;line-height:1.4}.rt-b:hover{background:#E8ECF7;border-color:#D9DEEA}
.rt-s{font-size:11.5px;padding:1px 3px;border:1px solid #D9DEEA;border-radius:5px;max-width:118px;background:#fff}
.rt-g{display:inline-flex;gap:1px;padding:0 3px;border-left:1px solid #E1E4EE}
.rt-c{position:relative;padding:1px 5px;cursor:pointer;font-size:13px}.rt-c input{position:absolute;inset:0;opacity:0;cursor:pointer}
.rt-chips{padding:4px 6px;border-bottom:1px solid #EEF0F5}
.rt-ph{font-size:10.5px;padding:0 6px;margin:0 3px 3px 0;border-radius:10px;border:0;background:#EEF3FF;color:#0B1A8C}.rt-ph.rt-blk{background:#E7F7EF;color:#0A6B43}
.rt-area{padding:14px 18px;outline:none;font-size:11pt;line-height:1.5;color:#1E2333;overflow-x:auto}
.rt-area h1,.rt-area h2,.rt-area h3,.rt-area h4{font-family:inherit;font-weight:bold;color:#1E2333;letter-spacing:0;margin:6pt 0 4pt}.rt-area h1{font-size:20pt}.rt-area h2{font-size:16pt}.rt-area h3{font-size:13pt;color:#0B1A8C}.rt-area blockquote{margin:0 0 6pt 10mm}.rt-area ul,.rt-area ol{padding-left:22px}
.rt-area p{margin:0 0 6pt}.rt-area table{border-collapse:collapse;width:100%;margin:6pt 0}.rt-area td,.rt-area th{border:1px solid #C9CFDD;padding:3px 6px;min-width:30px;vertical-align:top}
.rt-area table.rt-nob td,.rt-area table.rt-nob th{border:1px dashed #E4E7EF}
.rt-area .rt-pb{border-top:2px dashed #9AA3B8;margin:10px 0;height:0}.rt-area .rt-pb::after{content:'page break';font-size:10px;color:#9AA3B8;position:relative;top:-8px;background:#fff;padding:0 4px;margin-left:45%}
</style>
<script>
(function () {
    var last = null;
    function area(el) { return el && el.closest ? el.closest('.rt-wrap').querySelector('.rt-area') : null; }
    function blocksInSel(a) {
        var sel = window.getSelection(); if (!sel.rangeCount) return [];
        var r = sel.getRangeAt(0), out = [];
        a.querySelectorAll('p,h1,h2,h3,h4,li,blockquote,div:not(.rt-pb),td,th').forEach(function (b) { if (r.intersectsNode(b) && !b.querySelector('p,h1,h2,h3,h4,li,blockquote,td')) out.push(b); });
        if (!out.length) { var n = r.startContainer; n = n.nodeType === 3 ? n.parentNode : n; var b = n.closest('p,h1,h2,h3,h4,li,blockquote,td,th'); if (b && a.contains(b)) out.push(b); }
        return out;
    }
    function cell() { var s = window.getSelection(); if (!s.rangeCount) return null; var n = s.anchorNode; n = n && n.nodeType === 3 ? n.parentNode : n; return n ? n.closest('td,th') : null; }
    function run(a, cmd, val) {
        a.focus(); document.execCommand('styleWithCSS', false, true);
        if (cmd === 'block') { document.execCommand('formatBlock', false, val); return; }
        if (cmd === 'font') { document.execCommand('fontName', false, val); return; }
        if (cmd === 'size') { document.execCommand('styleWithCSS', false, false); document.execCommand('fontSize', false, '7');
            a.querySelectorAll('font[size="7"]').forEach(function (f) { var s = document.createElement('span'); s.style.fontSize = val + 'pt'; while (f.firstChild) s.appendChild(f.firstChild); f.parentNode.replaceChild(s, f); });
            a.querySelectorAll('span[style*="xxx-large"]').forEach(function (s) { s.style.fontSize = val + 'pt'; }); return; }
        if (cmd === 'lineheight') { blocksInSel(a).forEach(function (b) { b.style.lineHeight = val; }); return; }
        if (cmd === 'spacing') { blocksInSel(a).forEach(function (b) { b.style.marginBottom = val; }); return; }
        if (cmd === 'indent' || cmd === 'outdent') { var bl = blocksInSel(a); if (bl.length && !bl.some(function (b) { return b.tagName === 'LI'; })) { bl.forEach(function (b) { var v = parseFloat(b.style.marginLeft) || 0; v = cmd === 'indent' ? v + 10 : Math.max(0, v - 10); b.style.marginLeft = v ? v + 'mm' : ''; }); return; } document.execCommand(cmd); return; }
        if (cmd === 'firstline') { blocksInSel(a).forEach(function (b) { b.style.textIndent = b.style.textIndent ? '' : '10mm'; }); return; }
        if (cmd === 'pagebreak') { document.execCommand('insertHTML', false, '<div class="rt-pb"></div><p><br></p>'); return; }
        if (cmd === 'table') { var r = parseInt(prompt('Rows?', '3'), 10), c = parseInt(prompt('Columns?', '3'), 10); if (!(r > 0 && c > 0)) return; r = Math.min(r, 40); c = Math.min(c, 10);
            var h = '<table style="width:100%;border-collapse:collapse">'; for (var i = 0; i < r; i++) { h += '<tr>'; for (var j = 0; j < c; j++) { h += (i === 0 ? '<th style="border:1px solid #9AA3B8;padding:3pt 5pt;background-color:#EEF3FF">' : '<td style="border:1px solid #9AA3B8;padding:3pt 5pt">') + '&nbsp;' + (i === 0 ? '</th>' : '</td>'); } h += '</tr>'; }
            document.execCommand('insertHTML', false, h + '</table><p><br></p>'); return; }
        var td = cell();
        if (cmd === 'rowadd' || cmd === 'rowdel' || cmd === 'coladd' || cmd === 'coldel' || cmd === 'tborder') {
            if (!td) { alert('Click first inside a table cell.'); return; }
            var tr = td.parentNode, tb = td.closest('table'), idx = Array.prototype.indexOf.call(tr.children, td);
            if (cmd === 'rowadd') { var n = tr.cloneNode(true); n.querySelectorAll('td,th').forEach(function (x) { var d = document.createElement('td'); d.setAttribute('style', x.getAttribute('style') || ''); d.style.backgroundColor = ''; d.innerHTML = '&nbsp;'; x.parentNode.replaceChild(d, x); }); tr.parentNode.insertBefore(n, tr.nextSibling); }
            if (cmd === 'rowdel') { if (tb.rows.length > 1) tr.parentNode.removeChild(tr); else tb.parentNode.removeChild(tb); }
            if (cmd === 'coladd') { Array.prototype.forEach.call(tb.rows, function (row) { var ref = row.children[idx]; var d = document.createElement(ref ? ref.tagName : 'td'); d.setAttribute('style', ref ? ref.getAttribute('style') || '' : ''); d.innerHTML = '&nbsp;'; row.insertBefore(d, ref ? ref.nextSibling : null); }); }
            if (cmd === 'coldel') { Array.prototype.forEach.call(tb.rows, function (row) { if (row.children[idx]) row.removeChild(row.children[idx]); }); }
            if (cmd === 'tborder') { var on = !tb.classList.contains('rt-nob'); tb.classList.toggle('rt-nob'); tb.querySelectorAll('td,th').forEach(function (x) { x.style.border = on ? 'none' : '1px solid #9AA3B8'; }); }
            return;
        }
        document.execCommand(cmd, false, val || null);
    }
    document.addEventListener('focusin', function (e) { if (e.target.classList && e.target.classList.contains('rt-area')) last = e.target; });
    document.addEventListener('mousedown', function (e) { if (e.target.closest('.rt-b, .rt-ph')) e.preventDefault(); });
    document.addEventListener('click', function (e) {
        var bt = e.target.closest('.rt-b'); if (bt) { run(area(bt), bt.getAttribute('data-cmd'), bt.getAttribute('data-val')); return; }
        var ph = e.target.closest('.rt-ph'); if (ph) { var a = area(ph); a.focus(); if (ph.getAttribute('data-block')) document.execCommand('insertHTML', false, '<p>' + ph.getAttribute('data-ins') + '</p>'); else document.execCommand('insertText', false, ph.getAttribute('data-ins')); }
    });
    document.addEventListener('change', function (e) {
        var s = e.target.closest('.rt-s'); if (s && s.value !== '') { run(area(s), s.getAttribute('data-cmd'), s.value); s.value = ''; return; }
        var c = e.target.closest('.rt-c input'); if (c) { run(area(c), c.getAttribute('data-cmd'), c.value); }
    });
    document.addEventListener('input', function (e) { var c = e.target.closest && e.target.closest('.rt-c input'); if (c) { run(area(c), c.getAttribute('data-cmd'), c.value); } });
    // Before any submit (save, preview, PDF): copy each editor into its hidden input.
    document.addEventListener('submit', function (e) { e.target.querySelectorAll('[data-rt-out]').forEach(function (i) { var a = document.getElementById(i.getAttribute('data-rt-out')); if (a) i.value = a.innerHTML; }); }, true);
    window.rtSync = function (form) { form.querySelectorAll('[data-rt-out]').forEach(function (i) { var a = document.getElementById(i.getAttribute('data-rt-out')); if (a) i.value = a.innerHTML; }); };
    // Paste: plain text only (formatting from Word or web pages is unpredictable in the PDF)
    document.addEventListener('paste', function (e) { var a = e.target.closest && e.target.closest('.rt-area'); if (!a) return; e.preventDefault(); var t = (e.clipboardData || window.clipboardData).getData('text/plain'); document.execCommand('insertText', false, t); });
})();
</script>
HTML;
}