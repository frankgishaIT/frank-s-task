</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.bundle.min.js"></script>
<?php /* NEW: page navigation, filter and sorting for long tables that have no navigation of their own */ if (is_file(__DIR__ . '/table_pager.php')) { require_once __DIR__ . '/table_pager.php'; echo tp_assets(); } ?>
<?php /* NEW: Excel for tables, PNG/JPG for charts and summaries, wide tables fit the screen */ if (is_file(__DIR__ . '/export_kit.php')) { require_once __DIR__ . '/export_kit.php'; echo ek_assets(); } ?>
<?php /* NEW (spec 21): Best Employee / Best Customer cards save as PNG or JPG */ if (is_file(__DIR__ . '/card_export.php')) { require_once __DIR__ . '/card_export.php'; echo card_export_assets(); } ?>
<script>
(function () {
    const input = document.getElementById('topbarSearchInput');
    const form = document.getElementById('topbarSearchForm');
    if (!input || !form) return;

    // Always let the form submit normally to search/index.php, which queries
    // the full database (not just what's loaded on the current page/table).
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            form.submit();
        }
    });
})();
</script>

</body>
</html>