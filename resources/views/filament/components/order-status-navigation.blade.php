<style>
    .fi-sidebar-open .fi-sidebar-item:is([data-order-status-url], [data-dispute-has-unread]) {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        column-gap: 0.25rem;
    }
    .sidebar-count-badge-link { display: none; }
    .fi-sidebar-open .sidebar-count-badge-link:not([hidden]) {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding-inline-end: 0.5rem;
    }
    .sidebar-count-badge-link .fi-badge {
        min-inline-size: 2.25rem;
        min-block-size: 1.5rem;
        padding: 0.125rem 0.375rem;
        border-radius: 0.375rem;
        font-variant-numeric: tabular-nums;
    }
    .sidebar-count-badge-link:is(:hover, :focus-visible) .fi-badge {
        outline: 2px solid currentColor;
        outline-offset: -2px;
    }
    .sidebar-count-badge-icon {
        width: 0.75rem;
        height: 0.75rem;
        flex: none;
    }
</style>
<template id="sidebar-count-badge-icon">
    <svg class="sidebar-count-badge-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M7 17H6a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3v7a3 3 0 0 1-3 3h-7l-4 4z" />
    </svg>
</template>
<template id="sidebar-dispute-count-badge">
    <x-filament::badge color="info">0</x-filament::badge>
</template>
<script>
    window.createSidebarCountBadgeLink = (href, badge, className) => {
        const link = document.createElement('a');
        link.href = href;
        link.classList.add('sidebar-count-badge-link', className);
        link.setAttribute('x-tooltip', `{
            content: $el.getAttribute('aria-label'),
            theme: $store.theme,
            placement: 'right',
            appendTo: () => document.body,
            popperOptions: { strategy: 'fixed' },
            delay: [40, 0],
            duration: [80, 0],
        }`);
        link.append(badge);
        const badgeElement = link.querySelector('.fi-badge');
        badgeElement.removeAttribute('x-tooltip');
        const icon = document.getElementById('sidebar-count-badge-icon').content.cloneNode(true);
        badgeElement.prepend(icon);
        return link;
    };

    window.configureOrderStatusNavigation = (item) => {
        const badge = item.querySelector(':scope > .fi-sidebar-item-btn > .fi-sidebar-item-badge-ctn');
        if (!badge) return;

        const link = window.createSidebarCountBadgeLink(item.dataset.orderStatusUrl, badge, 'order-status-badge-link');
        link.setAttribute('aria-label', item.dataset.orderStatusLabel);
        item.append(link);
    };

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;

        const links = document.querySelectorAll('a.order-status-badge-link');
        if (!links.length) return;

        if (Array.from(links).some(link => link.pathname === window.location.pathname)) {
            window.location.reload();
            return;
        }

        window.Livewire.dispatch('refresh-sidebar');
    });
</script>
