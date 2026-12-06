/* Kasir / POS list: draft/apply filter sheet and load-more helpers. Presentation only; /pos/data stays authoritative. */
(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.PosListUi = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';


    // Same growth rule as the other load-more lists: from the larger of the current length and one step.
    function nextLength(current, step) {
        return Math.max(Number(current) || 0, step) + step;
    }

    function remainingLabel(info) {
        const left = Math.max(0, (info.recordsDisplay || 0) - (info.end || 0));
        return left > 0 ? `(${left} tersisa)` : '';
    }

    // Same initials and colour hash as the reference list avatar.
    function customerInitial(name) {
        if (!name) return '??';
        const cleaned = String(name).replace(/\s*\(.*?\)\s*/g, '').replace(/#\d+/g, '').trim();
        const parts = cleaned.split(/\s+/).filter(Boolean);
        if (parts.length === 0) return '??';
        if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }

    function parseDetail(text) {
        try {
            const value = JSON.parse(text);
            return value && typeof value === 'object' ? value : null;
        } catch (error) {
            return null;
        }
    }

    // Reference popup: Pending continues the draft, unpaid/partial pays, everything else shows the receipt.
    function detailPrimary(row) {
        if (row.status_key === 'pending' && row.edit_url) return {label: 'Lanjutkan Transaksi', url: row.edit_url};
        if (['unpaid', 'partial'].includes(row.status_key) && row.pay_url) return {label: 'Bayar', url: row.pay_url};
        return {label: 'Lihat Transaksi', url: row.show_url};
    }

    // The server decides who may delete; settled and removed receipts never offer it.
    function canDelete(row) {
        // Trial mode (server flag) also offers it on settled sales.
        if (row.trial_delete) return !!row.can_delete && row.status_key !== 'canceled';
        return !!row.can_delete && !['paid', 'canceled'].includes(row.status_key);
    }

    // The reference shows numbers in local form (0812…), the stored value starts with the 62 country code.
    function localPhone(phone) {
        const digits = String(phone || '').replace(/\D/g, '');
        return digits.startsWith('62') ? '0' + digits.slice(2) : String(phone || '');
    }

    function whatsappUrl(phone) {
        const digits = String(phone || '').replace(/\D/g, '');
        return digits ? `https://wa.me/${digits}` : '';
    }

    // The filter sheet itself is <x-erp.filter-sheet id="pos">: it edits a draft and reports the chosen
    // values. This state holds what the list is using (applied) and talks to the sheet through events.
    function createFilters(config) {
        const cfg = config || {};
        const blank = () => ({status: 'all', branch: cfg.defaultBranch || 'all', start: '', end: ''});
        let detailLinkVersion = 0;
        return {
            filtersOpen: false,
            applied: blank(),
            onApply: null,
            onLoadMore: null,
            hasMore: false,
            remaining: '',
            loading: false,
            get hasActive() {
                const a = this.applied;
                return a.status !== 'all' || a.branch !== blank().branch || !!a.start || !!a.end;
            },
            open() {
                this.filtersOpen = true;
                this.$dispatch('erp-filter-open', {id: 'pos', values: {...this.applied}});
            },
            close() {
                this.filtersOpen = false;
            },
            applyFilters(values) {
                const next = values || {};
                this.applied = {status: next.status || 'all', branch: next.branch || blank().branch, start: next.start || '', end: next.end || ''};
                this.filtersOpen = false;
                if (typeof this.onApply === 'function') this.onApply({...this.applied});
            },
            reset() {
                this.applied = blank();
                this.filtersOpen = false;
                if (typeof this.onApply === 'function') this.onApply({...this.applied});
            },
            detail: null,
            detailOpen: false,
            detailLinkLoading: false,
            detailLinkError: '',
            detailPrimary,
            canDelete,
            whatsappUrl,
            localPhone,
            async openLinkedDetail(search, load) {
                const ids = new URLSearchParams(search).getAll('detail');
                if (!ids.length) return;
                const version = ++detailLinkVersion;
                this.detailLinkError = '';
                if (ids.length !== 1 || !/^[1-9][0-9]{0,18}$/.test(ids[0])) {
                    this.detailLinkError = 'Tautan detail transaksi tidak valid.';
                    return;
                }
                this.detailLinkLoading = true;
                try {
                    const detail = await load(ids[0]);
                    if (version !== detailLinkVersion) return;
                    if (!detail || String(detail.id) !== ids[0]) {
                        this.detailLinkError = 'Transaksi POS tidak ditemukan atau tidak dapat diakses.';
                        return;
                    }
                    this.openDetail(detail);
                } catch (error) {
                    if (version === detailLinkVersion) this.detailLinkError = 'Gagal memuat detail transaksi POS. Muat ulang halaman untuk mencoba lagi.';
                } finally {
                    if (version === detailLinkVersion) this.detailLinkLoading = false;
                }
            },
            openDetail(row) {
                if (!row) return;
                ++detailLinkVersion;
                this.detailLinkLoading = false;
                this.detailLinkError = '';
                this.detail = row;
                this.detailOpen = true;
            },
            closeDetail() { this.detailOpen = false; },
            onDrawn(info) {
                this.loading = false;
                this.hasMore = (info.end || 0) < (info.recordsDisplay || 0);
                this.remaining = remainingLabel(info);
            },
            loadMore() {
                if (this.loading || !this.hasMore || typeof this.onLoadMore !== 'function') return;
                this.loading = true;
                this.onLoadMore();
            },
        };
    }

    // Below 1280px a deletable row is swiped left to reveal "Hapus"; wider screens keep it in the popup.
    function addSwipeDelete(row) {
        const detail = parseDetail(row.dataset.detail || '');
        if (!detail || !canDelete(detail)) return;
        row.classList.add('pos-swipe');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'pos-swipe-delete';
        button.dataset.posSwipeDelete = detail.id;
        button.innerHTML = '<i class="ph-bold ph-trash" aria-hidden="true"></i><span>Hapus</span>';
        row.appendChild(button);
    }

    function initSwipe(table, remove, wide = () => window.matchMedia('(min-width: 1280px)').matches) {
        let start = null, open = null, swipedAt = 0;
        const close = () => { open?.classList.remove('is-swiped'); open = null; };
        table.addEventListener('pointerdown', event => {
            const row = event.target.closest('tr.pos-swipe');
            start = row && !wide() ? {row, x: event.clientX, y: event.clientY} : null;
        });
        table.addEventListener('pointermove', event => {
            if (!start) return;
            const dx = event.clientX - start.x;
            if (Math.abs(dx) < 35 || Math.abs(dx) < Math.abs(event.clientY - start.y)) return;
            if (open !== start.row) close();
            if (dx < 0) { open = start.row; open.classList.add('is-swiped'); } else close();
            swipedAt = Date.now();
        });
        ['pointerup', 'pointercancel'].forEach(type => table.addEventListener(type, () => { start = null; }));
        // A link dragged sideways would otherwise start the browser's own drag and swallow the swipe.
        table.addEventListener('dragstart', event => event.preventDefault());
        // Capture phase: runs before the row's popup handler, so it can hold the popup back.
        table.addEventListener('click', event => {
            const button = event.target.closest('[data-pos-swipe-delete]');
            const justSwiped = Date.now() - swipedAt < 400;
            if (!button && !justSwiped && !open) return;
            event.preventDefault();
            event.stopPropagation();
            if (button) { close(); remove(Number(button.dataset.posSwipeDelete)); } else if (!justSwiped) close();
        }, true);
    }

    return {addSwipeDelete, initSwipe, createFilters, parseDetail, detailPrimary, canDelete, whatsappUrl, localPhone, nextLength, remainingLabel, customerInitial};
});
