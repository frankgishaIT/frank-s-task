<?php
/**
 * NEW FILE: includes/tasks_theme.php — TASKS colours (spec "UI/UX – Tasks"): RISE MOTIVE green and white for buttons,
 * badges and interactive elements; no black text on dark backgrounds. Printed only on Tasks pages and scoped to the
 * page content (.content), so the sidebar, top bar and other modules are not affected. Functionality is unchanged.
 * Contrast: white on #0A7A4B ≈ 5.4:1, #0A6B43 on white ≈ 6.6:1 (WCAG AA for normal text).
 */
?>
<style>
.content .btn-primary,.content .btn-success,.content .btn-info,.content .btn-warning{background:#0A7A4B!important;border-color:#0A7A4B!important;color:#fff!important}
.content .btn-primary:hover,.content .btn-success:hover,.content .btn-info:hover,.content .btn-warning:hover,
.content .btn-primary:focus-visible,.content .btn-success:focus-visible,.content .btn-info:focus-visible,.content .btn-warning:focus-visible{background:#086A40!important;border-color:#086A40!important;color:#fff!important}
/* View / Edit / Reports / Back: white with green text and border */
.content a.btn-info,.content .btn-outline-primary,.content .btn-secondary,.content .btn-outline-secondary,.content .btn-light{background:#fff!important;border:1px solid #0A7A4B!important;color:#0A6B43!important}
.content a.btn-info:hover,.content .btn-outline-primary:hover,.content .btn-secondary:hover,.content .btn-outline-secondary:hover,.content .btn-light:hover{background:#E7F7EF!important;color:#065536!important}
.content a.btn-primary[href*="edit.php"]{background:#fff!important;border:1px solid #0A7A4B!important;color:#0A6B43!important}
.content a.btn-primary[href*="edit.php"]:hover{background:#E7F7EF!important}
/* Delete stays clearly destructive, readable: white with red text */
.content .btn-danger{background:#fff!important;border:1px solid #D92D20!important;color:#B42318!important}
.content .btn-danger:hover{background:#FDECEC!important}
/* Badges: no black text; green family for progress, soft red / amber for attention */
.content .badge{font-weight:600;padding:.35em .65em;border:1px solid transparent}
.content .badge.bg-success{background:#0A7A4B!important;color:#fff!important}
.content .badge.bg-primary,.content .badge.bg-info{background:#E7F7EF!important;color:#0A6B43!important;border-color:#BFE8D3}
.content .badge.bg-warning{background:#FFF6E5!important;color:#7A4E00!important;border-color:#F5DFA6}
.content .badge.bg-secondary{background:#F2F4F7!important;color:#344054!important;border-color:#E4E7EC}
.content .badge.bg-danger{background:#FDECEC!important;color:#B42318!important;border-color:#F6C9C9}
.content .badge.text-dark{color:inherit!important}
.content .rm-btn-primary{background:#0A7A4B!important;color:#fff!important}.content .rm-btn-primary:hover{background:#086A40!important}
.content .rm-btn-secondary,.content .rm-btn-light{background:#fff!important;border:1px solid #0A7A4B!important;color:#0A6B43!important}
.content .form-control:focus,.content .form-select:focus{border-color:#0A7A4B;box-shadow:0 0 0 .2rem rgba(10,122,75,.15)}
.content .page-link{color:#0A6B43}.content .page-item.active .page-link{background:#0A7A4B;border-color:#0A7A4B;color:#fff}
</style>