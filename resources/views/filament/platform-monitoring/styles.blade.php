<style>
    .platform-monitor {
        --pm-line: oklch(92% .005 285);
        --pm-soft: oklch(98% .003 285);
        --pm-muted: oklch(46% .018 285);
        --pm-drawer: oklch(100% 0 0);
        display: grid;
        min-width: 0;
        gap: 1rem;
    }

    .dark .platform-monitor {
        --pm-line: oklch(33% .012 285);
        --pm-soft: oklch(23% .012 285);
        --pm-muted: oklch(74% .018 285);
        --pm-drawer: oklch(20% .012 285);
    }

    .platform-monitor > .fi-tabs,
    .platform-monitor-toolbar > .fi-tabs {
        justify-content: flex-start;
        min-width: 0;
        max-width: 100%;
        overflow-x: auto;
    }

    .platform-monitor .fi-tabs-item { flex-shrink: 0; }
    .platform-monitor > .fi-tabs { margin-inline: auto; }
    .platform-monitor-toolbar > .fi-tabs { margin-inline: 0; }
    .platform-monitor-toolbar > .fi-btn { grid-column: 3; justify-self: end; }

    .platform-monitor-controls,
    .platform-monitor-links,
    .platform-monitor-filters {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: .75rem;
    }

    .platform-monitor-toolbar {
        display: grid;
        grid-template-columns: minmax(10rem, 1fr) minmax(0, max-content) minmax(10rem, 1fr);
        align-items: center;
        gap: .75rem;
    }
    .platform-monitor-toolbar > .fi-tabs { grid-column: 2; }
    .platform-monitor-controls { margin-block-end: 1rem; }
    .platform-monitor-result { margin-inline-start: auto; }
    .platform-monitor-links { font-size: .875rem; }
    .platform-monitor-summary {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
        gap: .875rem;
    }
    .platform-monitor-summary > div {
        padding: .75rem;
        border: 1px solid var(--pm-line);
        border-radius: .625rem;
        background: var(--pm-soft);
    }
    .platform-monitor-summary dt { font-size: .875rem; color: var(--pm-muted); }
    .platform-monitor-summary dd { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-block-start: .375rem; font-weight: 650; }
    .platform-monitor-summary ~ p { margin-block-start: .75rem; }
    .platform-monitor-incidents { margin: 0; }
    .platform-monitor-incident {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: flex-start;
        gap: .5rem 1rem;
        padding-block: .75rem;
        font-size: .875rem;
    }
    .platform-monitor-incident + .platform-monitor-incident { border-block-start: 1px solid var(--pm-line); }
    .platform-monitor-incident:last-child { padding-block-end: 0; }
    .platform-monitor-incident h3 { margin-block: .375rem .125rem; font-weight: 650; }
    .platform-monitor-source-note { padding: .625rem .75rem; border-radius: .5rem; background: var(--pm-soft); color: var(--pm-muted); }
    .platform-monitor-diagnosis {
        display: grid;
        gap: .625rem;
        padding: .875rem;
        border: 1px solid var(--pm-line);
        border-radius: .625rem;
        background: var(--pm-soft);
        font-size: .875rem;
    }
    .platform-monitor-diagnosis-cause { font-weight: 650; }
    .platform-monitor-diagnosis-evidence { display: grid; gap: .375rem; border-block: 1px solid var(--pm-line); padding-block: .5rem; }
    .platform-monitor-diagnosis-evidence li { display: flex; flex-wrap: wrap; align-items: center; gap: .375rem .5rem; }
    .platform-monitor-diagnosis-next strong { display: block; }
    .platform-monitor-order-impact { display: grid; gap: .5rem; min-width: 0; }
    .platform-monitor-impact-table table { min-width: 27rem; }
    .platform-monitor-impact-table :is(td, th) { padding: .5rem .625rem; }
    .platform-monitor-impact-table td { overflow-wrap: anywhere; }
    .platform-monitor-filters { align-items: end; margin-block-end: 1rem; }
    .platform-monitor-mark { margin-inline-start: auto; min-height: 2.25rem; }
    .platform-monitor-check { display: flex; align-items: center; gap: .5rem; min-height: 2.25rem; font-size: .875rem; }
    .platform-monitor-alert-filters {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-end;
        align-items: center;
        gap: .75rem;
        margin-inline-start: auto;
    }
    .platform-monitor-severity-filter { gap: .75rem; }
    .platform-monitor-severity-filter > .fi-sc { width: 9rem; }
    .platform-monitor-filter-indicator {
        flex: none;
        width: 1.25rem;
        height: 1.25rem;
        color: var(--pm-muted);
    }

    .platform-monitor-alert-toolbar-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: .75rem;
    }

    .platform-monitor-queue-filter {
        display: flex;
        align-items: center;
        gap: .5rem;
        max-width: 100%;
        margin-inline-start: auto;
    }

    .platform-monitor-queue-filter-icon {
        flex: none;
        width: 1.25rem;
        height: 1.25rem;
        color: var(--pm-muted);
    }

    .platform-monitor-queue-filter > .fi-sc { width: 14rem; min-width: 0; }

    .platform-monitor-detail-meta {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .625rem;
    }

    .platform-monitor-detail-meta > div {
        min-width: 0;
        padding: .625rem .75rem;
        border: 1px solid var(--pm-line);
        border-radius: .5rem;
        background: var(--pm-soft);
        overflow-wrap: anywhere;
        font-size: .875rem;
    }

    .platform-monitor-sub,
    .platform-monitor-detail-meta dt,
    .platform-monitor-timeline time {
        display: block;
        color: var(--pm-muted);
        font-size: .8125rem;
    }

    .platform-monitor-table {
        overflow-x: auto;
        border: 1px solid var(--pm-line);
        border-radius: .625rem;
    }

    .platform-monitor-table table { width: 100%; border-collapse: collapse; font-size: .875rem; }
    .platform-monitor-table :is(td, th) { padding: .75rem .8125rem; text-align: start; vertical-align: middle; }
    .platform-monitor-table .platform-monitor-business-number { width: 5rem; text-align: center; font-variant-numeric: tabular-nums; }
    .platform-monitor-table .platform-monitor-business-action { width: 8rem; text-align: end; white-space: nowrap; }
    .platform-monitor-table thead th { background: var(--pm-soft); color: var(--pm-muted); font-size: .8125rem; white-space: nowrap; }
    .platform-monitor-table tbody tr { border-block-start: 1px solid var(--pm-line); }
    .platform-monitor-table tr[data-monitor-status="critical"] { background: oklch(63% .21 25 / .07); }
    .platform-monitor-table tr[data-monitor-status="warning"] { background: oklch(78% .14 75 / .09); }
    .platform-monitor-table .platform-monitor-queue-group + .platform-monitor-queue-group { border-block-start: 2px solid var(--pm-line); }
    .platform-monitor-queue-group tr[id] { scroll-margin-top: 5rem; }
    .platform-monitor-queue-heading { background: var(--pm-soft); }
    .platform-monitor-queue-heading .fi-badge { margin-inline-start: .5rem; }
    .platform-monitor-queue-group tr:target > * { background: oklch(78% .14 75 / .18); }
    .platform-monitor-emphasis { font-weight: 650; }
    .platform-monitor-table th[scope="row"] { font-weight: 650; }
    .platform-monitor-unread { color: var(--primary-600); font-size: .75rem; }

    .platform-monitor-drawer {
        position: fixed;
        inset: 0 0 0 auto;
        inset-inline: auto 0;
        box-sizing: border-box;
        width: min(35rem, 100%);
        height: 100dvh;
        max-width: none;
        max-height: none;
        margin: 0;
        padding: 0;
        border: 0;
        overflow: auto;
        background: var(--pm-drawer);
        color: inherit;
        box-shadow: -12px 0 40px oklch(17% .01 285 / .18);
    }

    .platform-monitor-drawer::backdrop { background: oklch(17% .01 285 / .4); }

    .platform-monitor-drawer-head {
        position: sticky;
        inset-block-start: 0;
        z-index: 1;
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 1rem;
        padding: 1.25rem 1.5rem 1rem;
        border-block-end: 1px solid var(--pm-line);
        background: var(--pm-drawer);
    }

    .platform-monitor-drawer-actions {
        position: sticky;
        inset-block-end: 0;
        z-index: 1;
        padding: .75rem 1.5rem;
        border-block-start: 1px solid var(--pm-line);
        background: var(--pm-drawer);
    }

    .platform-monitor-drawer-head h2 { margin-block-start: .5rem; font-size: 1.375rem; font-weight: 700; }
    .platform-monitor-drawer-body { display: grid; gap: 1rem; padding: 1.125rem 1.5rem 1.5rem; }
    .platform-monitor-drawer-body h3 { font-size: .875rem; font-weight: 650; }
    .platform-monitor-drawer-body .platform-monitor-summary { grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr)); }
    .platform-monitor-drawer-body .platform-monitor-summary dd { overflow-wrap: anywhere; }
    .platform-monitor-drawer-body section[tabindex="-1"] { scroll-margin-block-start: 10rem; }
    .platform-monitor-detail-meta dd { margin-block-start: .25rem; font-weight: 600; }
    .platform-monitor-timeline { margin-inline-start: .375rem; border-inline-start: 1px solid var(--pm-line); }
    .platform-monitor-timeline li { position: relative; padding: 0 0 1rem 1rem; padding-inline: 1rem 0; font-size: .875rem; }
    .platform-monitor-timeline li::before {
        position: absolute;
        inset-block-start: .4375rem;
        inset-inline-start: -.25rem;
        width: .4375rem;
        height: .4375rem;
        border-radius: 50%;
        background: var(--primary-500);
        content: "";
    }

    .platform-monitor-incident-deliveries { display: grid; gap: .5rem; font-size: .875rem; }
    .platform-monitor-delivery-entry {
        display: grid;
        gap: .625rem;
        padding: .75rem;
        border: 1px solid var(--pm-line);
        border-radius: .625rem;
        background: var(--pm-soft);
    }
    .platform-monitor-delivery-entry dl { display: flex; flex-wrap: wrap; gap: .625rem 1.25rem; }
    .platform-monitor-delivery-entry dt { color: var(--pm-muted); font-size: .8125rem; }

    @media (max-width: 1100px) {
        .platform-monitor-toolbar { grid-template-columns: minmax(0, 1fr); }
        .platform-monitor-toolbar > .fi-tabs { grid-column: 1; justify-self: center; }
        .platform-monitor-toolbar > .fi-btn { grid-column: 1; }
    }

    @media (max-width: 640px) {
        .platform-monitor-result { margin-inline-start: 0; }
        .platform-monitor-alert-toolbar-actions { width: 100%; flex-wrap: nowrap; }
        .platform-monitor-drawer-head, .platform-monitor-drawer-body, .platform-monitor-drawer-actions { padding-inline: 1rem; }
    }
</style>
