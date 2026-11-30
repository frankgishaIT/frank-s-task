<?php
/**
 * NEW FILE: includes/library_theme.php — LIBRARY colours (spec "UI/UX – Library"): official RISE MOTIVE blue and white
 * for the audience choice ("All customers", "Staff only", …), buttons and badges; no black text on coloured
 * backgrounds. Printed only on Library pages, scoped to the page content (.content). Functionality is unchanged.
 * Contrast: white on #1E2FE0 ≈ 7.4:1, #1E2FE0 on #EEF1FD ≈ 6.6:1 (WCAG AA).
 */
?>
<style>
/* Audience choice (All customers, Staff only, Enrolled students…): white with blue text; chosen = solid blue with white text */
.content .btn-check + .btn-outline-primary{background:#fff!important;color:#1E2FE0!important;border:1px solid #1E2FE0!important;font-weight:600}
.content .btn-check + .btn-outline-primary:hover{background:#EEF1FD!important}
.content .btn-check:checked + .btn-outline-primary,.content .btn-check:active + .btn-outline-primary{background:#1E2FE0!important;color:#fff!important;border-color:#1E2FE0!important}
.content .btn-check:focus-visible + .btn-outline-primary{box-shadow:0 0 0 .2rem rgba(30,47,224,.25)}
.content .btn-primary,.content .rm-btn-primary{background:#1E2FE0!important;border-color:#1E2FE0!important;color:#fff!important}
.content .btn-primary:hover,.content .rm-btn-primary:hover{background:#1726B8!important;border-color:#1726B8!important;color:#fff!important}
.content .btn-outline-primary:not(.btn-check + .btn-outline-primary),.content .btn-info,.content .rm-btn-info,.content .btn-outline-secondary,.content .btn-light,.content .rm-btn-light,.content .rm-btn-secondary{background:#fff!important;border:1px solid #1E2FE0!important;color:#1E2FE0!important}
.content .btn-outline-primary:not(.btn-check + .btn-outline-primary):hover,.content .btn-info:hover,.content .rm-btn-info:hover,.content .btn-outline-secondary:hover,.content .btn-light:hover{background:#EEF1FD!important;color:#0B1A8C!important}
/* Badges: no black text */
.content .badge{font-weight:600;border:1px solid transparent}
.content .badge.bg-info,.content .badge.bg-primary{background:#EEF1FD!important;color:#1E2FE0!important;border-color:#D5DCFB}
.content .badge.text-dark{color:#1E2FE0!important}
.content .badge.bg-dark{background:#0B1A8C!important;color:#fff!important}
.content .badge.bg-warning{background:#FFF6E5!important;color:#7A4E00!important;border-color:#F5DFA6}
.content .badge.bg-secondary{background:#F2F4F7!important;color:#344054!important;border-color:#E4E7EC}
.content .nav-tabs .nav-link.active,.content .nav-pills .nav-link.active{color:#1E2FE0}
.content .page-link{color:#1E2FE0}.content .page-item.active .page-link{background:#1E2FE0;border-color:#1E2FE0;color:#fff}
</style>