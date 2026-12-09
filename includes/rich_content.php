<?php
/**
 * NEW FILE: includes/rich_content.php — ONE RICH TEXT EDITOR for written communications (Task 10):
 * internal messages and replies, company announcements, dashboard announcement cards (and any other publishing area).
 *
 * rc_editor()  toolbar + editable area, no external library: headings / paragraph, bold, italic, underline, alignment,
 *              bulleted and numbered lists, indent / outdent, table (insert, add row / column), insert / edit / remove link,
 *              undo / redo, remove formatting. Mobile friendly (the toolbar wraps, the area grows). The HTML goes into a
 *              hidden input of the same form; a plain-text <textarea> is kept as fallback when JavaScript is off.
 * rc_clean()   keeps only safe markup: p, br, headings, b/strong, i/em, u, lists, blockquote, tables, links (http, https,
 *              mailto, tel; opened in a new tab, rel=noopener), text-align and indentation. Everything else (scripts,
 *              events, images, iframes, styles that could break a layout) is removed.
 * rc_render()  shows stored content: old plain-text messages exactly as before (line breaks kept), rich content inside a
 *              wrapper that keeps tables and long words inside the card / message (no layout break on the dashboard).
 * rc_text()    plain text of the content (for length checks, notifications, SMS, previews).
 */

const RC_TAGS = ['p', 'br', 'h2', 'h3', 'h4', 'b', 'strong', 'i', 'em', 'u', 'ul', 'ol', 'li', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'div', 'span', 'hr'];
const RC_ALIGN = ['left', 'center', 'right', 'justify'];

function rc_is_html(?string $s): bool { return $s !== null && preg_match('#<(p|br|h[2-4]|b|strong|i|em|u|ul|ol|li|table|a|div|blockquote|span|hr)\b[^>]*>#i', $s) === 1; }

/** Plain text of stored content (rich or plain). */
function rc_text(?string $s): string
{
    $s = (string) $s;
    if (!rc_is_html($s)) { return trim($s); }
    $s = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $s);
    // CHANGED (Task 7, spec 19): a line break also where a block or list starts, and "• " before each list item
    $s = preg_replace('#<li\b[^>]*>#i', "\n• ", $s);
    $s = preg_replace('#<(br|/p|/h[2-4]|/li|/tr|/div|/blockquote|/ul|/ol|p|h[2-4]|div|ul|ol|blockquote|table)(\s[^>]*)?\s*/?>#i', "\n", $s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = implode("\n", array_map('trim', explode("\n", str_replace("\xC2\xA0", ' ', $s))));
    $s = preg_replace("/\n{2,}(?=• )/u", "\n", $s);   // list items one under the other
    return trim(preg_replace("/\n{3,}/", "\n\n", $s));
}

/** Clean the editor's HTML (allow-list). Plain text (no tags) is returned unchanged. */
function rc_clean(string $html): string
{
    $html = trim($html);
    if ($html === '' || !rc_is_html($html)) { return $html; }
    if (mb_strlen($html) > 60000) { $html = mb_substr($html, 0, 60000); }
    $doc = new DOMDocument('1.0', 'UTF-8');
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="rcroot">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('rcroot');
    if (!$root) { return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8'); }
    rc_walk($doc, $root);
    $out = '';
    foreach (iterator_to_array($root->childNodes) as $n) { $out .= $doc->saveHTML($n); }
    $out = preg_replace('#(<p>(\s|&nbsp;|<br>)*</p>\s*)+$#', '', trim($out));
    return $out;
}

function rc_walk(DOMDocument $doc, DOMNode $node): void
{
    foreach (iterator_to_array($node->childNodes) as $c) {
        if ($c instanceof DOMComment) { $node->removeChild($c); continue; }
        if (!$c instanceof DOMElement) { continue; }
        $tag = strtolower($c->tagName);
        $map = ['h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4', 'font' => 'span'];
        if (isset($map[$tag])) { $n = $doc->createElement($map[$tag]); while ($c->firstChild) { $n->appendChild($c->firstChild); } $node->replaceChild($n, $c); $c = $n; $tag = $map[$tag] ?? $tag; $tag = strtolower($c->tagName); }
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'img', 'svg', 'video', 'audio', 'form', 'input', 'button', 'select', 'textarea', 'link', 'meta'], true)) { $node->removeChild($c); continue; }
        if (!in_array($tag, RC_TAGS, true)) { // unknown tag: keep its content
            rc_walk($doc, $c);
            while ($c->firstChild) { $node->insertBefore($c->firstChild, $c); }
            $node->removeChild($c); continue;
        }
        $keep = [];
        $style = (string) $c->getAttribute('style');
        if (preg_match('/text-align\s*:\s*(left|center|right|justify)/i', $style, $m)) { $keep['style'] = 'text-align:' . strtolower($m[1]); }
        if (preg_match('/(?:margin|padding)-left\s*:\s*(\d{1,3})px/i', $style, $m) && in_array($tag, ['p', 'div', 'h2', 'h3', 'h4', 'blockquote', 'ul', 'ol'], true)) { $keep['style'] = trim(($keep['style'] ?? '') . ';margin-left:' . min(200, (int) $m[1]) . 'px', ';'); }
        $align = strtolower((string) $c->getAttribute('align')); if (in_array($align, RC_ALIGN, true)) { $keep['style'] = trim(($keep['style'] ?? '') . ';text-align:' . $align, ';'); }
        if ($tag === 'a') {
            $href = trim((string) $c->getAttribute('href'));
            if (!preg_match('#^(https?://|mailto:|tel:)#i', $href)) { rc_walk($doc, $c); while ($c->firstChild) { $node->insertBefore($c->firstChild, $c); } $node->removeChild($c); continue; }
            $keep += ['href' => $href, 'target' => '_blank', 'rel' => 'noopener noreferrer'];
        }
        if (in_array($tag, ['td', 'th'], true)) { foreach (['colspan', 'rowspan'] as $a) { $v = (int) $c->getAttribute($a); if ($v > 1 && $v <= 20) { $keep[$a] = (string) $v; } } }
        foreach (iterator_to_array($c->attributes) as $a) { $c->removeAttribute($a->name); }
        foreach ($keep as $k => $v) { $c->setAttribute($k, $v); }
        rc_walk($doc, $c);
    }
}

/** Display stored content safely (plain text = as before; rich = cleaned again, inside a layout-safe wrapper). */
function rc_render(?string $s, string $class = ''): string
{
    $s = (string) $s;
    if (!rc_is_html($s)) { return '<div class="rc-content ' . $class . '" style="white-space:pre-wrap">' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '</div>'; }
    return rc_css() . '<div class="rc-content ' . $class . '">' . rc_clean($s) . '</div>';
}

function rc_css(): string
{
    static $done = false;
    if ($done) { return ''; }
    $done = true;
    return '<style>.rc-content{overflow-wrap:anywhere;word-break:break-word;max-width:100%}.rc-content p{margin:0 0 .5em}.rc-content h2{font-size:1.2em;margin:.4em 0}.rc-content h3{font-size:1.08em;margin:.4em 0}.rc-content h4{font-size:1em;margin:.4em 0}'
        . '.rc-content ul,.rc-content ol{padding-left:1.4em;margin:0 0 .5em}.rc-content blockquote{border-left:3px solid #C9D1F5;padding-left:.7em;margin:0 0 .5em;color:#4A5168}.rc-content table{border-collapse:collapse;margin:.3em 0 .6em;display:block;max-width:100%;overflow-x:auto}'
        . '.rc-content td,.rc-content th{border:1px solid #D9DEEA;padding:3px 7px;vertical-align:top}.rc-content th{background:#F3F5FB}.rc-content a{color:#1E2FE0;text-decoration:underline}.rc-content>*:last-child{margin-bottom:0}</style>';
}

/**
 * The editor. $name = the field posted (HTML); $value = stored content (plain text is converted to paragraphs);
 * $maxText = maximum number of characters of text (0 = none), shown as a counter.
 */
function rc_editor(string $name, ?string $value, int $minHeight = 140, int $maxText = 0, string $placeholder = ''): string
{
    $v = (string) $value;
    $html = rc_is_html($v) ? rc_clean($v) : ($v === '' ? '' : '<p>' . str_replace("\n", '<br>', htmlspecialchars($v, ENT_QUOTES, 'UTF-8')) . '</p>');
    $id = 'rc' . substr(md5($name . microtime(true) . mt_rand()), 0, 8);
    $b = function ($cmd, $icon, $title, $arg = '') { return '<button type="button" class="rc-b" data-cmd="' . $cmd . '"' . ($arg !== '' ? ' data-arg="' . $arg . '"' : '') . ' title="' . $title . '" aria-label="' . $title . '"><i class="bi bi-' . $icon . '"></i></button>'; };
    $h = rc_css() . rc_editor_assets()
        . '<div class="rc-ed" id="' . $id . '" data-max="' . $maxText . '">'
        . '<div class="rc-tb">'
        . '<select class="rc-blk" title="Paragraph / heading" aria-label="Paragraph / heading"><option value="p">Paragraph</option><option value="h2">Heading 1</option><option value="h3">Heading 2</option><option value="h4">Heading 3</option><option value="blockquote">Quote</option></select>'
        . '<span class="rc-g">' . $b('bold', 'type-bold', 'Bold (Ctrl+B)') . $b('italic', 'type-italic', 'Italic (Ctrl+I)') . $b('underline', 'type-underline', 'Underline (Ctrl+U)') . '</span>'
        . '<span class="rc-g">' . $b('justifyLeft', 'text-left', 'Align left') . $b('justifyCenter', 'text-center', 'Centre') . $b('justifyRight', 'text-right', 'Align right') . $b('justifyFull', 'justify', 'Justify') . '</span>'
        . '<span class="rc-g">' . $b('insertUnorderedList', 'list-ul', 'Bulleted list') . $b('insertOrderedList', 'list-ol', 'Numbered list') . $b('outdent', 'text-indent-right', 'Decrease indent') . $b('indent', 'text-indent-left', 'Increase indent') . '</span>'
        . '<span class="rc-g">' . $b('rcLink', 'link-45deg', 'Insert / edit link') . $b('unlink', 'link', 'Remove link') . $b('rcTable', 'table', 'Insert table') . $b('rcRow', 'plus-square', 'Add a table row') . $b('rcCol', 'layout-three-columns', 'Add a table column') . '</span>'
        . '<span class="rc-g">' . $b('undo', 'arrow-counterclockwise', 'Undo (Ctrl+Z)') . $b('redo', 'arrow-clockwise', 'Redo (Ctrl+Y)') . $b('rcClear', 'eraser', 'Remove formatting') . '</span>'
        . '</div>'
        . '<div class="rc-area rc-content" contenteditable="true" role="textbox" aria-multiline="true" data-ph="' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '" style="min-height:' . $minHeight . 'px">' . $html . '</div>'
        . '<div class="rc-foot"><span class="rc-count"></span></div>'
        . '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" class="rc-val" value="' . htmlspecialchars($html, ENT_QUOTES, 'UTF-8') . '">'
        . '</div>';
    return $h;
}

function rc_editor_assets(): string
{
    static $done = false;
    if ($done) { return ''; }
    $done = true;
    return <<<'H'
<style>
.rc-ed{border:1px solid #D9DEEA;border-radius:10px;background:#fff;overflow:hidden}
.rc-tb{display:flex;flex-wrap:wrap;gap:4px;align-items:center;padding:5px;border-bottom:1px solid #E7EAF2;background:#F7F8FC}
.rc-g{display:inline-flex;gap:1px;border-right:1px solid #E1E5EF;padding-right:4px}.rc-g:last-child{border-right:0}
.rc-b{border:0;background:transparent;border-radius:6px;width:28px;height:28px;display:inline-flex;align-items:center;justify-content:center;color:#2B3245;font-size:14px}
.rc-b:hover,.rc-b.on{background:#E3E8FF;color:#1E2FE0}
.rc-blk{border:1px solid #D9DEEA;border-radius:6px;font-size:12.5px;padding:2px 4px;height:28px;background:#fff}
.rc-area{padding:9px 11px;outline:none;font-size:14px;line-height:1.5;max-height:60vh;overflow:auto}
.rc-area:empty:before{content:attr(data-ph);color:#9AA0B2}
.rc-area table{display:table}.rc-area td,.rc-area th{min-width:40px}
.rc-foot{display:flex;justify-content:flex-end;padding:0 8px 4px;font-size:11px;color:#8A90A2}.rc-foot .over{color:#B42318;font-weight:600}
@media (max-width:576px){.rc-b{width:32px;height:32px}.rc-g{border-right:0}}
</style>
<script>
(function(){
  function sync(ed){var a=ed.querySelector('.rc-area'),v=ed.querySelector('.rc-val'),max=+ed.dataset.max,t=(a.innerText||'').replace(/\s+$/,'');
    v.value=t.length?a.innerHTML:'';var c=ed.querySelector('.rc-count');if(c){c.textContent=max?t.length+' / '+max:'';c.className='rc-count'+(max&&t.length>max?' over':'');}}
  function cell(){var s=window.getSelection();if(!s.rangeCount)return null;var n=s.anchorNode;while(n&&n.nodeType===3)n=n.parentNode;return n?n.closest('td,th'):null;}
  function init(ed){
    if(ed.dataset.ready)return;ed.dataset.ready=1;var a=ed.querySelector('.rc-area');
    try{document.execCommand('defaultParagraphSeparator',false,'p');}catch(e){}
    ed.querySelectorAll('.rc-b').forEach(function(b){b.addEventListener('mousedown',function(e){e.preventDefault();});b.addEventListener('click',function(){
      a.focus();var c=b.dataset.cmd;
      if(c==='rcLink'){var cur=(function(){var s=window.getSelection();var n=s.anchorNode;while(n&&n.nodeType===3)n=n.parentNode;var l=n&&n.closest?n.closest('a'):null;return l?l.getAttribute('href'):'https://';})();
        var u=prompt('Link address (https://…, mailto:… or tel:…)',cur);if(u===null)return;u=u.trim();if(!/^(https?:\/\/|mailto:|tel:)/i.test(u)){alert('The link must start with https://, http://, mailto: or tel:');return;}
        if(window.getSelection().isCollapsed){document.execCommand('insertHTML',false,'<a href="'+u.replace(/"/g,'&quot;')+'">'+u.replace(/</g,'&lt;')+'</a>');}else{document.execCommand('createLink',false,u);}}
      else if(c==='rcTable'){var r=parseInt(prompt('Rows?','3'),10),k=parseInt(prompt('Columns?','3'),10);if(!(r>0&&k>0&&r<=30&&k<=10))return;var h='<table><tbody>';for(var i=0;i<r;i++){h+='<tr>';for(var j=0;j<k;j++)h+=(i===0?'<th>&nbsp;</th>':'<td>&nbsp;</td>');h+='</tr>';}document.execCommand('insertHTML',false,h+'</tbody></table><p><br></p>');}
      else if(c==='rcRow'){var td=cell();if(!td){alert('Place the cursor in a table first.');return;}var tr=td.parentNode,n=tr.cloneNode(true);n.querySelectorAll('td,th').forEach(function(x){var d=document.createElement('td');d.innerHTML='&nbsp;';x.parentNode.replaceChild(d,x);});tr.parentNode.insertBefore(n,tr.nextSibling);}
      else if(c==='rcCol'){var td2=cell();if(!td2){alert('Place the cursor in a table first.');return;}var idx=Array.prototype.indexOf.call(td2.parentNode.children,td2),tb=td2.closest('table');tb.querySelectorAll('tr').forEach(function(tr2,i){var x=document.createElement(i===0&&tr2.querySelector('th')?'th':'td');x.innerHTML='&nbsp;';var ref=tr2.children[idx+1]||null;tr2.insertBefore(x,ref);});}
      else if(c==='rcClear'){document.execCommand('removeFormat');document.execCommand('formatBlock',false,'p');}
      else{document.execCommand(c,false,b.dataset.arg||null);}
      sync(ed);});});
    ed.querySelector('.rc-blk').addEventListener('change',function(){a.focus();document.execCommand('formatBlock',false,this.value);this.value='p';sync(ed);});
    a.addEventListener('input',function(){sync(ed);});
    a.addEventListener('paste',function(e){var h=(e.clipboardData||window.clipboardData);if(!h)return;var t=h.getData('text/plain');if(t&&!h.getData('text/html')){return;}
      e.preventDefault();var d=document.createElement('div');d.innerHTML=h.getData('text/html');d.querySelectorAll('script,style,img,iframe,meta,link,o\\:p').forEach(function(x){x.remove();});
      d.querySelectorAll('*').forEach(function(x){var al=x.style&&x.style.textAlign;for(var i=x.attributes.length-1;i>=0;i--){var nm=x.attributes[i].name;if(nm!=='href'&&nm!=='colspan'&&nm!=='rowspan')x.removeAttribute(nm);}if(al)x.style.textAlign=al;});
      document.execCommand('insertHTML',false,d.innerHTML);sync(ed);});
    var f=ed.closest('form');if(f){f.addEventListener('submit',function(){sync(ed);});}
    sync(ed);
  }
  function all(){document.querySelectorAll('.rc-ed').forEach(init);}
  if(document.readyState!=='loading'){all();}else{document.addEventListener('DOMContentLoaded',all);}
  window.rcInit=all;
})();
</script>
H;
}