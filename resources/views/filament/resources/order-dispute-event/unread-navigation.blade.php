<style>
    .dispute-event-number.fi-ta-text-has-descriptions { flex-direction: row; flex-wrap: wrap; align-items: center; gap: 0.375rem; }
</style>
<script>
    window.configureDisputeUnreadNavigation = (item) => {
        if (item.querySelector(':scope > .dispute-unread-link')) return;
        const nativeBadge = item.querySelector(':scope > .fi-sidebar-item-btn > .fi-sidebar-item-badge-ctn');
        const initialCount = Number(nativeBadge?.textContent.trim() || 0);
        const badge = document.getElementById('sidebar-dispute-count-badge').content.cloneNode(true);
        const link = window.createSidebarCountBadgeLink(item.dataset.disputeUnreadUrl, badge, 'dispute-unread-link');
        const number = link.querySelector('.fi-badge-label');
        link.hidden = true;
        item.append(link);
        nativeBadge?.remove();

        const update = (count) => {
            link.hidden = count <= 0;
            item.toggleAttribute('data-dispute-has-unread', count > 0);
            number.textContent = count;
            const label = item.dataset.disputeUnreadLabel.replace(':count', count);
            link.setAttribute('aria-label', label);
            link._tippy?.setContent(label);
            if (link.hidden) link._tippy?.hide();
        };

        item.addEventListener('dispute-unread-count', (event) => update(event.detail));
        update(initialCount);
    };

    window.addEventListener('dispute-unread-count', (event) => {
        for (const item of document.querySelectorAll('[data-dispute-unread-url]')) {
            item.dispatchEvent(new CustomEvent('dispute-unread-count', { detail: event.detail }));
        }
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted && document.querySelector('[data-dispute-unread-filter]')) window.location.reload();
    });
</script>
