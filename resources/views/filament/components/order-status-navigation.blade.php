<style>
    .fi-sidebar-open .fi-sidebar-item[data-order-status-url] {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
    }
    .order-status-badge-link { display: none; }
    .fi-sidebar-open .order-status-badge-link {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 2.5rem;
        padding-inline: 0.5rem;
        border-radius: 0.5rem;
    }
    .order-status-badge-link:is(:hover, :focus-visible) .fi-badge {
        outline: 2px solid currentColor;
        outline-offset: 2px;
    }
</style>
<script>
    window.configureOrderStatusNavigation = (item) => {
        const badge = item.querySelector(':scope > .fi-sidebar-item-btn > .fi-sidebar-item-badge-ctn');
        if (!badge) return;

        const link = document.createElement('a');
        link.href = item.dataset.orderStatusUrl;
        link.className = 'order-status-badge-link';
        link.setAttribute('aria-label', item.dataset.orderStatusLabel);
        link.append(badge);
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
