@once
    <style>
        .fi-page.fi-resource-checkout-links:is(.fi-resource-create-record-page, .fi-resource-edit-record-page) {
            --cl-header-bg: var(--gray-50);
        }
        .dark .fi-resource-checkout-links:is(.fi-resource-create-record-page, .fi-resource-edit-record-page) { --cl-header-bg: var(--gray-950); }
        .fi-resource-checkout-links:has(.cl-link-main) {
            & .fi-page-header-main-ctn { padding-top: .5rem; row-gap: 1rem; }
            & .fi-header {
                position: sticky; top: var(--topbar-height, 4rem); z-index: 15;
                background: var(--cl-header-bg); padding-block: .875rem; gap: .75rem;
                border-bottom: 1px solid color-mix(in srgb, currentColor 10%, transparent);
            }
            & .fi-header-heading { font-size: 1.375rem; line-height: 1.35; }
            & .fi-header-actions-ctn { align-self: center; }
            & .fi-sc.fi-sc-has-gap:not(.fi-inline) { gap: 1.125rem; }
            & .fi-section { border-radius: .875rem; }
            & .fi-section-header { align-items: center; flex-wrap: wrap; gap: .625rem; }
            & .fi-section-header-heading { font-size: .9375rem; }
            & .fi-section-header-after-ctn { max-width: 100%; }
            & .fi-fo-field { scroll-margin-top: calc(var(--topbar-height, 4rem) + 7rem); }
            & .fi-fo-repeater-item-header-label { overflow-wrap: anywhere; }
            & .fi-fo-field:has(input[id$=".fixed_amount"]) input { font-weight: 600; font-variant-numeric: tabular-nums; }
            & :is(.cl-product-image, .cl-link-logo) {
                & .filepond--root:not(:has(.filepond--item)) .filepond--drop-label {
                    min-height: var(--cl-upload-height, 7rem);
                    background: color-mix(in srgb, currentColor 2%, transparent);
                }
                & .filepond--image-preview { background: white; }
                & .filepond--item[data-filepond-item-state="idle"]:has(.filepond--image-preview):not(:hover, :focus-within) {
                    & .filepond--image-preview-overlay-idle { visibility: hidden; }
                    & .filepond--file-info { opacity: 0; }
                }
            }
            @media (min-width: 640px) {
                & .cl-product-image { --cl-upload-height: 13rem; }
                & .cl-link-logo { --cl-upload-height: 9rem; }
            }
        }
        .cl-amount-range .fi-fo-field-content-col:has(input[id$=".min_amount"]) {
            position: relative;
            &::after {
                content: '–' / ''; position: absolute; inset-inline-start: 100%; top: 0;
                display: grid; place-items: center; width: 1.125rem; height: 2.25rem;
                color: var(--gray-500); pointer-events: none;
            }
        }
        .cl-amount-check {
            display: flex; align-items: center; justify-content: space-between; gap: .5rem; flex-wrap: wrap;
            padding: .875rem 1rem; border-radius: .625rem;
            font-size: .8125rem; color: var(--check-color, inherit);
            background: color-mix(in srgb, var(--check-color, var(--primary-500)) 8%, transparent);
        }
        .cl-amount-note { display: inline-flex; align-items: center; gap: .375rem; }
        .cl-amount-note svg { width: 1.125rem; height: 1.125rem; flex-shrink: 0; }
        .cl-amount-check strong { margin-inline-start: auto; font-size: .9375rem; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .cl-amount-check:not(.cl-amount-error) .cl-amount-warning { display: none; }
        .cl-amount-check[data-state="calculated"] { --check-color: var(--success-700); }
        .cl-amount-error { --check-color: var(--danger-700); }
        .dark .cl-amount-check[data-state="calculated"] { --check-color: var(--success-400); }
        .dark .cl-amount-error { --check-color: var(--danger-400); }
        @media (max-width: 639px) {
            .fi-resource-checkout-links:has(.cl-link-main) {
                & .fi-header { flex-flow: row wrap; align-items: center; justify-content: space-between; }
                & .fi-header-heading { font-size: 1.125rem; }
                & .fi-header-actions-ctn .fi-ac { gap: .5rem; }
                & .fi-section-header:has(.fi-section-header-after-ctn) .fi-section-header-text-ctn { flex-basis: auto; }
                & .fi-section-header-after-ctn { margin-inline-start: auto; }
                & .fi-sc.fi-sc-has-gap:not(.fi-inline) { gap: .875rem; }
                & .cl-amount-range .fi-sc.fi-sc-has-gap:not(.fi-inline) { column-gap: 1.125rem; }
                & .fi-input { font-size: 1rem; }
            }
        }
    </style>
@endonce
