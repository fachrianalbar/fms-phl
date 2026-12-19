{{-- Gaya khusus halaman Laporan Pajak Tergrouping (Faktur Pajak & Bukti Potong). Mengikuti skill phl-table-design (light & dark mode). --}}
@include('report.partials.maintenance-report-style')

<style>
    /* ── Nav Tabs ── */
    .tax-report-tabs {
        border-bottom: 1px solid #e2e8f0;
        display: flex;
        gap: 6px;
        margin-bottom: 20px;
        padding-bottom: 0;
    }

    .tax-report-tabs .nav-link {
        align-items: center;
        background: transparent;
        border: 0;
        border-bottom: 2px solid transparent;
        border-radius: 8px 8px 0 0;
        color: #64748b;
        display: inline-flex;
        font-size: 13.5px;
        font-weight: 600;
        gap: 8px;
        margin-bottom: -1px;
        padding: 10px 16px;
        transition: color .15s ease, background-color .15s ease, border-color .15s ease;
    }

    .tax-report-tabs .nav-link:hover {
        background-color: #f8fafc;
        color: #334155;
    }

    .tax-report-tabs .nav-link.active {
        background-color: rgba(79, 70, 229, 0.06);
        border-bottom-color: #4f46e5;
        color: #4f46e5;
    }

    .tax-tab-count {
        background-color: #e2e8f0;
        border-radius: 999px;
        color: #475569;
        font-size: 11px;
        font-variant-numeric: tabular-nums;
        font-weight: 700;
        min-width: 22px;
        padding: 2px 7px;
        text-align: center;
    }

    .tax-report-tabs .nav-link.active .tax-tab-count {
        background-color: rgba(79, 70, 229, 0.14);
        color: #4f46e5;
    }

    /* ── KPI Subtext ── */
    .summary-card .summary-meta {
        font-size: 11.5px;
        font-variant-numeric: tabular-nums;
        margin-top: 4px;
        opacity: 0.78;
    }

    /* ── Tombol Expand Group ── */
    .btn-expand-group {
        align-items: center;
        background-color: #eef2ff;
        border: 1px solid #c7d2fe;
        border-radius: 7px;
        color: #4f46e5;
        display: inline-flex;
        height: 28px;
        justify-content: center;
        padding: 0;
        transition: background-color .15s ease, color .15s ease, border-color .15s ease, transform .15s ease;
        width: 28px;
    }

    .btn-expand-group:hover {
        background-color: #4f46e5;
        border-color: #4f46e5;
        color: #fff;
        transform: scale(1.04);
    }

    .btn-expand-group.is-open {
        background-color: #4f46e5;
        border-color: #4f46e5;
        color: #fff;
    }

    .btn-expand-group i {
        font-size: 16px;
        line-height: 1;
    }

    /* ── Child Row (Accordion Detail) ── */
    .tax-report-table tr.shown > td {
        background-color: #f8fafc !important;
    }

    .tax-report-table tr.tax-child-row > td {
        background-color: #f8fafc !important;
        padding: 0 !important;
        white-space: normal !important;
    }

    .tax-child-container {
        border-left: 3px solid #4f46e5;
        padding: 14px 16px 16px;
    }

    .tax-child-header {
        align-items: center;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        justify-content: space-between;
        margin-bottom: 10px;
    }

    .tax-child-title {
        color: #334155;
        font-size: 12.5px;
        font-weight: 700;
    }

    .tax-note-banner {
        background-color: #fffbeb;
        border: 1px solid #fde68a;
        border-radius: 8px;
        color: #92400e;
        font-size: 12px;
        margin-bottom: 10px;
        padding: 8px 12px;
    }

    .tax-child-scroll {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    .tax-detail-table {
        background-color: #fff;
        border: 1px solid #e2e8f0;
        border-collapse: separate;
        border-radius: 8px;
        border-spacing: 0;
        margin-bottom: 0;
        overflow: hidden;
        width: 100%;
    }

    .tax-detail-table thead th {
        background-color: #eef2ff !important;
        border-bottom: 1px solid #c7d2fe !important;
        color: #3730a3 !important;
        font-size: 11px !important;
        font-weight: 700;
        letter-spacing: 0.3px;
        padding: 8px 10px !important;
        text-transform: uppercase;
        white-space: nowrap;
    }

    .tax-detail-table tbody td {
        border-bottom: 1px solid #f1f5f9 !important;
        color: #334155 !important;
        font-size: 12px !important;
        padding: 8px 10px !important;
        vertical-align: middle;
        white-space: nowrap;
    }

    .tax-detail-table tbody td.wrap-cell {
        max-width: 240px;
        min-width: 140px;
        white-space: normal;
    }

    .tax-detail-table tfoot td {
        background-color: #f1f5f9 !important;
        border-top: 1px solid #cbd5e1 !important;
        color: #0f172a !important;
        font-size: 12px !important;
        font-weight: 700;
        padding: 8px 10px !important;
        white-space: nowrap;
    }

    /* ── Dark Mode ── */
    html[data-bs-theme="dark"] .tax-report-tabs {
        border-bottom-color: var(--bs-border-color);
    }

    html[data-bs-theme="dark"] .tax-report-tabs .nav-link {
        color: var(--bs-secondary-color);
    }

    html[data-bs-theme="dark"] .tax-report-tabs .nav-link:hover {
        background-color: var(--bs-tertiary-bg);
        color: var(--bs-body-color);
    }

    html[data-bs-theme="dark"] .tax-report-tabs .nav-link.active {
        background-color: rgba(99, 102, 241, 0.16);
        border-bottom-color: #818cf8;
        color: #c7d2fe;
    }

    html[data-bs-theme="dark"] .tax-tab-count {
        background-color: var(--bs-tertiary-bg);
        color: var(--bs-secondary-color);
    }

    html[data-bs-theme="dark"] .tax-report-tabs .nav-link.active .tax-tab-count {
        background-color: rgba(129, 140, 248, 0.25);
        color: #e0e7ff;
    }

    html[data-bs-theme="dark"] .btn-expand-group {
        background-color: rgba(99, 102, 241, 0.18);
        border-color: rgba(129, 140, 248, 0.45);
        color: #c7d2fe;
    }

    html[data-bs-theme="dark"] .btn-expand-group:hover,
    html[data-bs-theme="dark"] .btn-expand-group.is-open {
        background-color: #4f46e5;
        border-color: #6366f1;
        color: #fff;
    }

    html[data-bs-theme="dark"] .tax-report-table tr.shown > td,
    html[data-bs-theme="dark"] .tax-report-table tr.tax-child-row > td {
        background-color: var(--bs-secondary-bg) !important;
    }

    html[data-bs-theme="dark"] .tax-child-container {
        border-left-color: #818cf8;
    }

    html[data-bs-theme="dark"] .tax-child-title {
        color: var(--bs-body-color);
    }

    html[data-bs-theme="dark"] .tax-note-banner {
        background-color: rgba(245, 158, 11, 0.15);
        border-color: rgba(251, 191, 36, 0.35);
        color: #fde68a;
    }

    html[data-bs-theme="dark"] .tax-detail-table {
        background-color: var(--bs-card-bg);
        border-color: var(--bs-border-color);
    }

    html[data-bs-theme="dark"] .tax-detail-table thead th {
        background-color: rgba(79, 70, 229, 0.22) !important;
        border-bottom-color: rgba(129, 140, 248, 0.35) !important;
        color: #c7d2fe !important;
    }

    html[data-bs-theme="dark"] .tax-detail-table tbody td {
        border-bottom-color: var(--bs-border-color) !important;
        color: var(--bs-body-color) !important;
    }

    html[data-bs-theme="dark"] .tax-detail-table tfoot td {
        background-color: var(--bs-tertiary-bg) !important;
        border-top-color: var(--bs-border-color) !important;
        color: var(--bs-body-color) !important;
    }
</style>
