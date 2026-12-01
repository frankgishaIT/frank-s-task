<?php
/**
 * Shared pagination helpers used by every long list table.
 * CHANGED (table usability): every paginated list now shows "Showing 1–10 of 96 records | Page 1 of 10", Previous / page numbers /
 * Next, and a page-size choice (10 / 20 / 50 / 100). The current search and filters are kept in every link, and a page number
 * beyond the last page (e.g. after a filter change) is brought back to a valid page by the list itself.
 * Pages call define('PER_PAGE', pagination_per_page(10)) and keep their $totalRows; render_pagination() reads both.
 */

const PAGINATION_SIZES = [10, 20, 50, 100];

function get_current_page() {
    $page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
    if (!$page && isset($_GET['page'])) { $page = (int) $_GET['page']; } // NEW: also when filter_input is unavailable
    return ($page && $page > 0) ? $page : 1;
}

/** NEW: the rows per page chosen in the list (?per=), or the page's default. */
function pagination_per_page(int $default = 10): int
{
    $per = (int) ($_GET['per'] ?? 0);
    $GLOBALS['PAGINATION_PER'] = in_array($per, PAGINATION_SIZES, true) ? $per : $default;
    return $GLOBALS['PAGINATION_PER'];
}

function pagination_build_url($page, $queryParams) {
    // CHANGED: keep the current search / filters / page size from the address, then the page's own parameters.
    $params = $_GET;
    unset($params['page'], $params['success'], $params['error']);
    $params = array_merge($params, $queryParams);
    $params['page'] = $page;
    return '?' . http_build_query($params);
}

/**
 * CHANGED: shows the record count and page position, and the page-size choice. $totalRows / $perPage default to the page's
 * $totalRows and the page size from pagination_per_page() (or the PER_PAGE constant).
 */
function render_pagination($currentPage, $totalPages, $queryParams = [], ?int $totalRows = null, ?int $perPage = null) {
    $totalRows = $totalRows ?? (isset($GLOBALS['totalRows']) ? (int) $GLOBALS['totalRows'] : null);
    $perPage = $perPage ?? ($GLOBALS['PAGINATION_PER'] ?? (defined('PER_PAGE') ? PER_PAGE : null));
    $currentPage = max(1, min((int) $currentPage, max(1, (int) $totalPages)));
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    echo '<div class="rm-pager d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" style="font-size:12.5px">';
    if ($totalRows !== null && $perPage) {
        $from = $totalRows ? ($currentPage - 1) * $perPage + 1 : 0;
        $to = min($totalRows, $currentPage * $perPage);
        echo '<div class="text-muted">Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($totalRows) . ' records | Page ' . $currentPage . ' of ' . max(1, (int) $totalPages) . '</div>';
    } else {
        echo '<div class="text-muted">Page ' . $currentPage . ' of ' . max(1, (int) $totalPages) . '</div>';
    }
    echo '<div class="d-flex align-items-center gap-2 flex-wrap">';
    if ($totalPages > 1) {
        echo '<nav><ul class="pagination pagination-sm mb-0">';
        echo '<li class="page-item ' . ($currentPage <= 1 ? 'disabled' : '') . '"><a class="page-link" href="' . $e(pagination_build_url(max(1, $currentPage - 1), $queryParams)) . '">Previous</a></li>';
        $start = max(1, $currentPage - 2);
        $end = min($totalPages, $currentPage + 2);
        if ($start > 1) {
            echo '<li class="page-item"><a class="page-link" href="' . $e(pagination_build_url(1, $queryParams)) . '">1</a></li>';
            if ($start > 2) { echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>'; }
        }
        for ($p = $start; $p <= $end; $p++) {
            echo '<li class="page-item ' . ($p === $currentPage ? 'active' : '') . '"><a class="page-link" href="' . $e(pagination_build_url($p, $queryParams)) . '">' . $p . '</a></li>';
        }
        if ($end < $totalPages) {
            if ($end < $totalPages - 1) { echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>'; }
            echo '<li class="page-item"><a class="page-link" href="' . $e(pagination_build_url($totalPages, $queryParams)) . '">' . $totalPages . '</a></li>';
        }
        echo '<li class="page-item ' . ($currentPage >= $totalPages ? 'disabled' : '') . '"><a class="page-link" href="' . $e(pagination_build_url(min($totalPages, $currentPage + 1), $queryParams)) . '">Next</a></li>';
        echo '</ul></nav>';
    }
    if ($perPage && ($totalRows === null || $totalRows > PAGINATION_SIZES[0])) {
        echo '<form method="get" class="m-0">';
        foreach (array_merge($_GET, $queryParams) as $k => $v) { if (!in_array($k, ['per', 'page', 'success', 'error'], true) && is_scalar($v)) { echo '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">'; } }
        echo '<select name="per" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Rows per page">';
        foreach (array_unique(array_merge(PAGINATION_SIZES, [(int) $perPage])) as $s) { echo '<option value="' . $s . '"' . ($s === (int) $perPage ? ' selected' : '') . '>' . $s . ' per page</option>'; }
        echo '</select></form>';
    }
    echo '</div></div>';
}