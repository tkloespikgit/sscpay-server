<style>
    [data-dispute-unread-url] { position: relative; }
    .fi-sidebar-open [data-dispute-has-unread] > .fi-sidebar-item-btn { padding-inline-end: 3.75rem; }
    .dispute-unread-link {
        position: absolute; z-index: 1; inset-inline-end: 0.5rem; inset-block-start: 50%; transform: translateY(-50%);
        align-items: center; justify-content: center; gap: 0.25rem; padding: 0.125rem 0.4rem; border-radius: 0.375rem;
        background: light-dark(var(--info-50), var(--info-950)); color: light-dark(var(--info-700), var(--info-300));
        border: 1px solid light-dark(var(--info-200), var(--info-800)); font-size: 0.75rem; font-weight: 600;
        font-variant-numeric: tabular-nums; display: none;
    }
    .fi-sidebar-open [data-dispute-has-unread] > .dispute-unread-link:not([hidden]) { display: inline-flex; }
    .dispute-unread-link:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
    .dispute-unread-link:hover { background: light-dark(var(--info-100), var(--info-900)); }
    .dispute-unread-icon { position: relative; width: 0.75rem; height: 0.625rem; border: 1px solid currentColor; border-radius: 0.1875rem; margin-block-end: 2px; }
    .dispute-unread-icon::after {
        content: ''; position: absolute; inset-inline-start: 1px; bottom: -2px; width: 3px; height: 3px;
        border-inline-start: 1px solid currentColor; border-bottom: 1px solid currentColor; background: inherit; transform: skewY(-30deg);
    }
    .dispute-event-number.fi-ta-text-has-descriptions { flex-direction: row; flex-wrap: wrap; align-items: center; gap: 0.375rem; }
</style>
<script>
    window.configureDisputeUnreadNavigation = (item) => {
        if (item.querySelector(':scope > .dispute-unread-link')) return;
        const nativeBadge = item.querySelector(':scope > .fi-sidebar-item-btn > .fi-sidebar-item-badge-ctn');
        const initialCount = Number(nativeBadge?.textContent.trim() || 0);
        const link = document.createElement('a');
        link.href = item.dataset.disputeUnreadUrl;
        link.className = 'dispute-unread-link';

        const icon = document.createElement('span');
        icon.className = 'dispute-unread-icon';
        icon.setAttribute('aria-hidden', 'true');
        const number = document.createElement('span');
        link.append(icon, number);
        item.append(link);
        nativeBadge?.remove();

        const update = (count) => {
            link.hidden = count <= 0;
            item.toggleAttribute('data-dispute-has-unread', count > 0);
            number.textContent = count;
            link.title = item.dataset.disputeUnreadLabel.replace(':count', count);
            link.setAttribute('aria-label', link.title);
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
