<?php
/**
 * NEW FILE: includes/table_kit.php — ONE pagination / sorting component for every data table.
 *   [$page, $per, $offset, $pages] = tk_paging($total);          // reads ?page= and ?per= (10/20/50/100), clamps to a valid page
 *   [$col, $dir] = tk_sort(['name' => 'u.names', ...], 'name');   // reads ?sort= and ?dir=, only whitelisted columns
 *   echo tk_th('Name', 'name');                                   // sortable header link that keeps the other filters
 *   echo tk_nav($total, $page, $per);                             // "Showing 1–20 of 96 records | Page 1 of 5", Previous / pages / Next, page size
 * Filters and search are kept in every link, and a changed filter that leaves fewer pages sends the user to the last valid page.
 */
const TK_SIZES = [10, 20, 50, 100];

function tk_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function tk_paging(int $total, int $default = 20): array
{
    $per = (int) ($_GET['per'] ?? $default);
    if (!in_array($per, TK_SIZES, true)) { $per = $default; }
    $pages = max(1, (int) ceil($total / $per));
    $page = max(1, min($pages, (int) ($_GET['page'] ?? 1)));
    return [$page, $per, ($page - 1) * $per, $pages];
}

function tk_sort(array $columns, string $default, string $defaultDir = 'asc'): array
{
    $k = (string) ($_GET['sort'] ?? $default);
    if (!isset($columns[$k])) { $k = $default; }
    $dir = strtolower((string) ($_GET['dir'] ?? $defaultDir)) === 'desc' ? 'DESC' : 'ASC';
    return [$columns[$k], $dir, $k];
}

function tk_url(array $changes): string
{
    $p = array_merge($_GET, $changes);
    foreach ($p as $k => $v) { if ($v === null || $v === '') { unset($p[$k]); } }
    return '?' . http_build_query($p);
}

function tk_th(string $label, string $key, string $class = ''): string
{
    $cur = (string) ($_GET['sort'] ?? '');
    $dir = strtolower((string) ($_GET['dir'] ?? 'asc'));
    $next = ($cur === $key && $dir === 'asc') ? 'desc' : 'asc';
    $arrow = $cur === $key ? ($dir === 'desc' ? ' ▾' : ' ▴') : '';
    return '<th class="' . tk_e($class) . '"><a class="tk-sort" href="' . tk_e(tk_url(['sort' => $key, 'dir' => $next, 'page' => null])) . '">' . tk_e($label) . $arrow . '</a></th>';
}

function tk_nav(int $total, int $page, int $per, string $noun = 'records'): string
{
    static $css = false;
    $out = '';
    if (!$css) {
        $css = true;
        $out .= '<style>.tk-nav{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;font-size:12.5px;color:#5B6275;margin-top:8px}
            .tk-nav .pg{display:flex;gap:3px;flex-wrap:wrap}.tk-nav .pg a,.tk-nav .pg span{min-width:28px;text-align:center;padding:3px 8px;border:1px solid #E4E7EF;border-radius:6px;color:#1E2333;text-decoration:none;background:#fff}
            .tk-nav .pg .on{background:#1E2FE0;border-color:#1E2FE0;color:#fff;font-weight:600}.tk-nav .pg .off{color:#B0B5C3}.tk-nav select{font-size:12px;padding:2px 6px;border:1px solid #E4E7EF;border-radius:6px}
            a.tk-sort{color:inherit;text-decoration:none}a.tk-sort:hover{text-decoration:underline}</style>';
    }
    $pages = max(1, (int) ceil($total / $per));
    $from = $total ? ($page - 1) * $per + 1 : 0;
    $to = min($total, $page * $per);
    $out .= '<div class="tk-nav"><div>Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . ' ' . tk_e($noun) . ' | Page ' . $page . ' of ' . $pages . '</div>';
    $out .= '<div class="d-flex align-items-center gap-2 flex-wrap">';
    if ($pages > 1) {
        $out .= '<div class="pg">' . ($page > 1 ? '<a href="' . tk_e(tk_url(['page' => $page - 1])) . '">‹ Previous</a>' : '<span class="off">‹ Previous</span>');
        $nums = array_unique(array_filter([1, $page - 1, $page, $page + 1, $pages], function ($n) use ($pages) { return $n >= 1 && $n <= $pages; }));
        sort($nums);
        $prev = 0;
        foreach ($nums as $n) {
            if ($prev && $n > $prev + 1) { $out .= '<span class="off">…</span>'; }
            $out .= $n === $page ? '<span class="on">' . $n . '</span>' : '<a href="' . tk_e(tk_url(['page' => $n])) . '">' . $n . '</a>';
            $prev = $n;
        }
        $out .= ($page < $pages ? '<a href="' . tk_e(tk_url(['page' => $page + 1])) . '">Next ›</a>' : '<span class="off">Next ›</span>') . '</div>';
    }
    if ($total > TK_SIZES[0]) {
        $out .= '<form method="get" class="m-0">';
        foreach ($_GET as $k => $v) { if (!in_array($k, ['per', 'page'], true) && is_scalar($v)) { $out .= '<input type="hidden" name="' . tk_e($k) . '" value="' . tk_e($v) . '">'; } }
        $out .= '<select name="per" onchange="this.form.submit()" aria-label="Rows per page">';
        foreach (TK_SIZES as $s) { $out .= '<option value="' . $s . '"' . ($s === $per ? ' selected' : '') . '>' . $s . ' per page</option>'; }
        $out .= '</select></form>';
    }
    return $out . '</div></div>';
}