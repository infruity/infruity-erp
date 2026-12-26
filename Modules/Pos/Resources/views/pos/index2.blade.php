@extends('template.root')
@section('title', 'Kasir / POS')

@section('content')
@php
    $posBranches = collect($branches)->map(fn ($branch) => ['id' => (string) $branch->id, 'name' => ucwords($branch->name)])->values();
    $posFilterConfig = [
        'branches' => $posBranches,
        'defaultBranch' => $posBranches->count() === 1 ? $posBranches->first()['id'] : 'all',
        'timezone' => config('app.timezone', 'Asia/Jakarta'),
        'step' => 50,
    ];
    $posStatuses = ['all' => 'Semua', 'draft' => 'Pending', 'unpaid' => 'Belum Bayar', 'partial' => 'Kurang Bayar', 'paid' => 'Lunas'];
@endphp
<style>
    .pos-list-row { display:flex; min-width:0; align-items:center; gap:12px; }
    .pos-list-avatar-wrap { position:relative; flex:none; }
    .pos-list-avatar { display:flex; width:36px; height:36px; align-items:center; justify-content:center; border:1px solid #a7f3d0; border-radius:12px; background:#ecfdf5; color:#047857; font-size:12px; font-weight:700; line-height:1; }
    .pos-list-parcel-badge { position:absolute; right:-4px; bottom:-4px; display:flex; width:18px; height:18px; align-items:center; justify-content:center; border-radius:999px; background:#fff; box-shadow:0 0 0 1px #fff, 0 1px 2px rgba(0,0,0,.12); }
    .pos-list-parcel-badge i { display:flex; width:14px; height:14px; align-items:center; justify-content:center; border-radius:999px; background:#f59e0b; color:#fff; font-size:9px; }
    .pos-list-copy { display:flex; min-width:0; flex-direction:column; gap:2px; text-decoration:none; }
    .pos-list-customer { display:flex; min-width:0; align-items:baseline; gap:4px; color:#111827; font-size:14px; font-weight:600; }
    .pos-list-customer span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .pos-list-customer .pos-list-phone { flex:none; color:#6b7280; font-size:12px; font-weight:400; }
    .pos-list-copy:hover .pos-list-customer { color:#0b595b; }
    .pos-list-sub { color:#6b7280; font-size:12px; font-variant-numeric:tabular-nums; }
    .pos-list-backdated { display:inline-block; margin-left:4px; padding:0 6px; border-radius:999px; background:#fffbeb; color:#b45309; font-size:10px; font-weight:700; line-height:16px; }
    .pos-list-status-cell { display:flex; flex-direction:column; align-items:flex-end; gap:3px; font-variant-numeric:tabular-nums; }
    .pos-list-status { display:inline-flex; align-items:center; font-size:12px; font-weight:700; }
    .pos-list-status.is-paid { color:#047857; }
    .pos-list-status.is-pending { color:#6b7280; }
    .pos-list-status.is-unpaid { color:#be123c; }
    .pos-list-status.is-partial { color:#b45309; }
    .pos-list-status.is-canceled { color:#374151; }
    .pos-list-status.is-other { color:#b45309; }
    .pos-list-total { display:inline-flex; align-items:baseline; gap:2px; color:#111827; font-size:13px; white-space:nowrap; }
    .pos-list-total strong { font-weight:700; }
    .pos-list-paid { color:#1f2937; font-weight:500; }
    .pos-list-sep { margin:0 2px; color:#d1d5db; }
    .pos-list-meta { color:#6b7280; font-size:11px; }
    #pos-table thead th { color:#6b7280; font-size:11px; font-weight:700; letter-spacing:.05em; text-transform:uppercase; }
    #pos-table tbody tr.is-openable { cursor:pointer; }
    /* The whole row slides and "Hapus" comes in from its right edge, so the two never overlap while moving. */
    #pos-table tbody tr.pos-swipe { position:relative; user-select:none; transition:transform .2s ease-out; }
    /* touch-action is ignored on table rows in some browsers, so the cells and their contents carry it too. */
    #pos-table tbody tr.pos-swipe, #pos-table tbody tr.pos-swipe * { touch-action:pan-y; }
    #pos-table tbody tr.pos-swipe.is-swiped { transform:translateX(-72px); }
    #pos-table .pos-swipe-delete { position:absolute; top:0; bottom:0; left:100%; display:flex; width:72px; flex-direction:column; align-items:center; justify-content:center; gap:2px; border:0; background:#ef4444; color:#fff; font-size:16px; cursor:pointer; }
    #pos-table .pos-swipe-delete span { font-size:10px; font-weight:700; }
    @media (max-width:1279.98px) { #pos-table_wrapper .table-responsive { overflow:hidden !important; } }
    @media (min-width:1280px) { #pos-table tr.pos-swipe > .pos-swipe-delete { display:none; } }
    @media (max-width:1279.98px) { [data-pos-detail] .pos-detail-delete { display:none !important; } }
    @media (min-width:1280px) { #pos-table tr.pos-swipe > .pos-swipe-delete { display:none; } }
    #pos-table :is(thead th, tbody td):first-child { padding-left:20px; }
    #pos-table :is(thead th, tbody td):last-child { padding-right:20px; }
    #pos-table_wrapper :is(.dataTables_info, .dataTables_paginate, .dataTables_length, .dataTables_filter) { display:none !important; }
    .pos-list-more { padding:16px 20px 24px; }
    .pos-list-empty { display:flex; min-height:260px; flex-direction:column; align-items:center; justify-content:center; gap:8px; text-align:center; }
    .pos-list-empty i { display:flex; width:56px; height:56px; align-items:center; justify-content:center; border:1px solid #d1fae5; border-radius:20px; background:#ecfdf5; color:#0b595b; font-size:26px; }
    .pos-list-empty strong { color:#1f2937; font-size:14px; }
    .pos-list-empty span { max-width:280px; color:#6b7280; font-size:12px; line-height:1.55; }
    .pos-list-empty button { margin-top:6px; border:1px solid #d1d5db; border-radius:999px; background:#fff; padding:8px 16px; color:#374151; font-size:12px; font-weight:600; }
    .pos-list-empty button:hover { border-color:#34a684; color:#0b595b; }
    .pos-list-empty__reset { display:inline-flex; align-items:center; gap:6px; margin-top:16px; border:1px solid #e5e7eb; border-radius:999px; background:#fff; padding:8px 16px; color:#4b5563; font-size:12px; font-weight:600; }
    .pos-list-empty__reset:hover { border-color:#a7f3d0; background:#f9fafb; color:#047857; }
    .pos-toolbar-search { min-width:0; flex:1; padding:0; }
    .pos-toolbar-search .erp-mobile-search { height:44px; box-shadow:none; }
    .pos-toolbar-search .erp-mobile-search { border-color:#868e98; }
    /* The shell root is 12px and Metronic utilities are !important, so the shared dialog's rem sizes are pinned to the reference pixels. */
    [data-pos-detail] { padding-inline:16px; } /* px-4 is 12px under the 12px shell root; the reference uses 16px */
    [data-pos-detail] > section { max-width:384px; border-radius:16px; }
    [data-pos-detail] > section > div:first-child { padding:24px !important; }
    [data-pos-detail] > section > div:first-child > div:first-child { margin-bottom:24px !important; }
    [data-pos-detail] h2 { font-size:18px; line-height:28px; color:#1f2937; }
    [data-pos-detail] button[aria-label^="Tutup detail"] { display:none; } /* the reference closes on backdrop or Esc */
    @media (max-width:1279px) {
        #pos-table, #pos-table tbody { display:block; width:100% !important; }
        #pos-table thead { display:none; }
        #pos-table tbody tr { display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:center; gap:4px 12px; padding:12px 16px; border-bottom:1px solid #f1f3f5; }
        #pos-table tbody td { display:block; width:auto !important; border:0 !important; padding:0 !important; }
        #pos-table tbody td:nth-child(2) { text-align:right; }
        #pos-table .pos-list-meta { display:none; }
        #pos-table td.dataTables_empty { grid-column:1 / -1; }
    }
    @media (max-width:767px) {
        .pos-list-customer { font-size:11px; }
        .pos-list-customer .pos-list-phone { font-size:11px; }
        .pos-list-sub { font-size:10px; }
        .pos-list-total { font-size:11px; }
        #pos-table tbody tr { padding:14.5px 16px; }
        #kt_content:has(.pos-list-page) { padding-inline:0 !important; }
        #kt_content:has(.pos-list-page) { overflow-y:hidden !important; }
        #kt_content:has(.pos-list-page) #kt_post { flex:1 1 0%; min-height:0; }
        #kt_content:has(.pos-list-page) #kt_content_container { height:100%; min-height:0; }
        .pos-list-page .erp-workspace { height:100%; min-height:0; border:0; border-radius:0; }
        .pos-list-page .erp-workspace-sticky { position:relative; flex:none; }
        .pos-list-page .erp-workspace-content { min-height:0; overflow-y:auto; overscroll-behavior:contain; -webkit-overflow-scrolling:touch; }
        .pos-list-page .table-responsive { overflow:visible; }
        .pos-list-page .erp-workspace-heading { display:none; }
        .pos-list-page .erp-workspace-toolbar { position:relative; z-index:25; padding:10px 14px; background:#fff; }
        .pos-toolbar-search .erp-mobile-search { height:36px; }
        .pos-toolbar-search .erp-mobile-search__icon { font-size:16px; }
        /* Search field and list rows follow the Kasir / POS reference (measured at 400px). */
        .pos-toolbar-search .erp-mobile-search { gap:0; padding:0 6px 0 16px; }
        .pos-toolbar-search .erp-mobile-search { border-color:rgba(229,231,235,.8); }
        .pos-toolbar-search .erp-mobile-search__icon { margin-right:10px; }
        .pos-toolbar-search .erp-mobile-search__divider { height:16px; margin:0 4px; }
        .pos-toolbar-search .erp-mobile-search__input { font-weight:500; }
        .pos-toolbar-search .erp-mobile-search__filter .icon-rounded { font-family:'Material Symbols Rounded'; font-size:20px; font-weight:300; line-height:1; }
        .pos-toolbar-search .erp-mobile-search__filter.is-active .icon-rounded { font-variation-settings:'FILL' 1, 'wght' 400; }
        #pos-table tbody tr { box-sizing:border-box; height:48px; padding:10px 14px; align-items:start; }
        .pos-list-row { align-items:flex-start; gap:10px; }
        #pos-table .pos-list-avatar { width:26px; height:26px; border-radius:8px; font-size:10px; }
        .pos-list-avatar-wrap { margin-top:0; }
        .pos-list-copy { gap:2px; margin-top:0; }
        .pos-list-customer { line-height:13px; }
        .pos-list-customer .pos-list-phone { color:#9ca3af; line-height:14px; }
        .pos-list-sub { color:#9ca3af; line-height:12px; }
        .pos-list-status-cell { gap:2px; margin-top:0; }
        .pos-list-status { font-size:10px; line-height:13px; }
        .pos-list-total { font-size:11px; line-height:13px; }
        /* DataTables leaves an empty footer row (info and paging are hidden) that adds 24px above the load-more button. */
        #pos-table_wrapper > .row { display:none; }
        .pos-list-more { padding:8px 14px 12px; }
        .pos-list-more button { height:36px; gap:6px; border-radius:10px; font-size:12px; }
        .pos-list-more button i { font-size:14px; }
    }
    @media (max-width:639px) {
        .erp-workspace-toolbar > .pos-add { display:none; }
    }
</style>
<script src="{{ asset('assets/js/pos-list-reference.js') }}?v={{ filemtime(public_path('assets/js/pos-list-reference.js')) }}"></script>
<div class="contents pos-list-page" data-pos-list x-data="PosListUi.createFilters(@js($posFilterConfig))" x-init="(() => { onApply = (applied) => window.posApplyFilters(applied); onLoadMore = () => window.posLoadMore(); })()" @pos-list-drawn.window="onDrawn($event.detail)" @erp-filter-apply.window="if ($event.detail.id === 'pos') applyFilters($event.detail.values)" @erp-filter-close.window="if ($event.detail.id === 'pos') close()">
<x-erp.workspace title="Kasir / POS" subtitle="Kelola kasir / pos dan lihat rincian transaksi.">
    <x-slot:toolbar>
        <x-erp.mobile-search class="pos-toolbar-search erp-mobile-search-shell--always-visible erp-mobile-search-shell--flush">
            <x-slot:input><input id="search" type="search" class="erp-mobile-search__input" placeholder="Cari..." autocomplete="off" aria-label="Cari transaksi kasir"></x-slot:input>
            <x-slot:clear><button id="search-clear" type="button" class="erp-mobile-search__clear hidden" aria-label="Hapus pencarian"><i class="ph-bold ph-x text-xs" aria-hidden="true"></i></button></x-slot:clear>
            <x-slot:filter><button type="button" @click="open()" :aria-expanded="filtersOpen" aria-haspopup="dialog" aria-label="Buka filter transaksi" class="erp-mobile-search__filter" :class="(filtersOpen || hasActive) ? 'is-active' : ''"><span class="icon-rounded" aria-hidden="true">tune</span><span x-show="hasActive" x-cloak class="erp-mobile-search__filter-dot"></span></button></x-slot:filter>
        </x-erp.mobile-search>
        @if(check_access('pos.create'))<a href="{{ url('pos/create') }}" class="erp-action erp-action--primary pos-add" aria-label="Tambah Transaksi"><i class="ph-bold ph-plus" aria-hidden="true"></i><span>Tambah Transaksi</span></a>@endif
    </x-slot:toolbar>
    <p role="status" class="px-[20px] py-[12px] text-[13px] text-[#6b7280]" x-show="detailLinkLoading" x-cloak>Memuat detail transaksi POS...</p>
    <p role="alert" class="px-[20px] py-[12px] text-[13px] text-[#be123c]" x-show="detailLinkError" x-text="detailLinkError" x-cloak></p>
    <div class="pos-list"><table class="table align-middle table-row-dashed fs-6 gy-5" id="pos-table" width="100%">
        <thead>
            <tr class="text-start gs-0">
                <th class="text-start min-w-150px">Pelanggan</th>
                <th class="text-end">Total &amp; Status</th>
            </tr>
        </thead>
        <tbody class="fw-semibold text-gray-600"></tbody>
    </table></div>
    <div class="pos-list-more" x-show="hasMore" x-cloak>
        <x-erp.load-more @click="loadMore()" loading="loading"><span>Muat Lebih Banyak <span x-text="remaining"></span></span></x-erp.load-more>
    </div>
</x-erp.workspace>

<x-erp.filter-sheet
    id="pos"
    title="Filter Transaksi"
    aria-label="Filter transaksi"
    subtitle="Saring cabang, status, dan periode tanggal transaksi"
    branch-label="Cabang"
    branch-all-label="Semua Cabang"
    status-label="Status Transaksi"
    :branches="$posBranches"
    :show-branch-all="$posBranches->count() > 1"
    :default-branch="$posFilterConfig['defaultBranch']"
    :statuses="$posStatuses"
    :timezone="$posFilterConfig['timezone']"
    desktop="modal"
    reset-applies
    reset-label="Reset Filter"
    apply-label="Terapkan Filter"
/>

<template x-teleport="body">
    <x-erp.detail-dialog open="detailOpen" close="closeDetail()" title="Detail Transaksi" labelledby="pos-detail-title" close-label="Tutup detail transaksi" data-pos-detail>
        <x-slot:subtitle><p class="mt-[4px] truncate text-[12px] font-medium text-[#6b7280]" x-show="detail && detail.branch" x-text="detail?.branch"></p></x-slot:subtitle>
        <div class="flex flex-col gap-[16px] text-[14px]" x-show="detail">
            <div class="flex items-center gap-[12px]">
                <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-user text-[18px]" aria-hidden="true"></i></div>
                <div class="min-w-0 flex-1">
                    <div class="text-[14px] font-bold leading-snug text-[#1f2937]"><span x-text="detail?.customer"></span><span class="text-[12px] font-normal text-[#6b7280]" x-show="detail?.phone_last4" x-text="' (' + detail?.phone_last4 + ')'"></span></div>
                    <div class="mt-[2px]">
                        <a x-show="detail?.phone" :href="whatsappUrl(detail?.phone)" target="_blank" rel="noopener" class="inline-block cursor-pointer border-b border-dashed border-gray-300 pb-[2px] text-[12px] font-semibold text-[#1f2937]"><span x-text="localPhone(detail?.phone)"></span></a>
                        <span x-show="!detail?.phone" class="text-[12px] font-semibold text-[#6b7280]">Tidak ada nomor telepon</span>
                    </div>
                </div>
            </div>
            <div class="flex items-center gap-[12px]">
                <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-calendar-blank text-[18px]" aria-hidden="true"></i></div>
                <div class="min-w-0 flex-1">
                    <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="detail?.date_label"></div>
                    <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]" x-text="detail?.created_by ? 'Dibuat oleh ' + detail.created_by : 'Dibuat oleh -'"></div>
                </div>
            </div>
            <div class="flex items-center gap-[12px]">
                <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-pencil-simple text-[18px]" aria-hidden="true"></i></div>
                <div class="min-w-0 flex-1">
                    <div class="text-[14px] leading-snug" :class="detail?.edited_label ? 'font-bold text-[#1f2937]' : 'font-normal text-[#6b7280]'" x-text="detail?.edited_label || '-'"></div>
                    <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]" x-text="detail?.edited_label ? 'Waktu transaksi terakhir diubah' : 'Diedit'"></div>
                </div>
            </div>
        </div>
        <x-slot:actions>
            <div class="flex w-full items-center gap-[10px] px-[24px] py-[20px]" x-show="detail">
                <button type="button" x-show="detail && canDelete(detail)" @click="const id = detail.id; closeDetail(); deleteProduct(id)" class="pos-detail-delete flex h-[44px] cursor-pointer items-center justify-center gap-[6px] rounded-[12px] border border-[#fecaca] px-[16px] text-[14px] font-semibold text-red-600 transition hover:bg-red-50 active:scale-95"><i class="ph-bold ph-trash text-[16px]" aria-hidden="true"></i><span>Hapus</span></button>
                <a :href="detail ? detailPrimary(detail).url : '#'" class="flex h-[44px] flex-1 cursor-pointer items-center justify-center rounded-[12px] bg-[#0b595b] text-[14px] font-bold text-white shadow-md shadow-[#0b595b]/20 transition hover:bg-[#08484a] active:scale-95"><span x-text="detail ? detailPrimary(detail).label : ''"></span></a>
            </div>
        </x-slot:actions>
    </x-erp.detail-dialog>
</template>
</div>


@section('script')
    <script type="text/javascript">
        // Data stock kosong dari server
        const emptyStockData = @json($emptyStockData ?? []);
        let hasShownInitialAlert = false;

        function showStockAlert(selectedBranchId) {
            let filteredProducts = emptyStockData;
            if (selectedBranchId && selectedBranchId !== 'all') {
                filteredProducts = emptyStockData.filter(p => p.branch_id == selectedBranchId);
            }

            if (filteredProducts.length > 0) {
                const count = filteredProducts.length;
                const badges = filteredProducts.slice(0, 10).map(p => {
                    return `<span class="badge badge-light-danger me-1 mb-1">${p.name} (${p.branch_name})</span>`;
                }).join('');

                const remainingHtml = count > 10 ?
                    `<br><small>...dan ${count - 10} produk lainnya</small>` :
                    '';

                const scopeText = selectedBranchId === 'all' ? 'pada seluruh cabang' : 'pada cabang ini';
                const alertHtml = `Terdapat <strong>${count}</strong> produk dengan stok kosong ${scopeText}.<br><br>` +
                    `<div style="text-align: left; max-height: 200px; overflow-y: auto;">` +
                    badges +
                    remainingHtml +
                    `</div>`;

                Swal.fire({
                    title: 'Peringatan Stok Minus!',
                    html: alertHtml,
                    icon: 'warning',
                    confirmButtonText: 'Mengerti',
                    confirmButtonColor: '#b45309',
                    allowOutsideClick: false
                });
            }
        }

        @if (session('error'))
            document.addEventListener("DOMContentLoaded", function() {
                Swal.fire({
                    icon: 'error',
                    title: 'Tidak Bisa Diedit',
                    text: "{{ session('error') }}"
                });
            });
        @endif

        var dataTable;
        const POS_PAGE_STEP = {{ $posFilterConfig['step'] }};
        const posRoot = () => document.querySelector('[data-pos-list]');
        const posUi = () => Alpine.$data(posRoot());

        async function loadLinkedPosDetail(id) {
            const url = new URL("{{ route('pos-data') }}");
            url.searchParams.set('detail_id', id);
            url.searchParams.set('start', '0');
            url.searchParams.set('length', '1');
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                signal: AbortSignal.timeout(15000),
            });
            if (!response.ok || response.redirected) throw new Error('POS lookup failed');
            const payload = await response.json();
            if (payload.error || !Array.isArray(payload.data)) throw new Error('Invalid POS response');
            if (payload.data.length !== 1 || String(payload.data[0].id) !== id) return null;
            // Parse the existing escaped metadata in an inert template; never mount response HTML.
            const template = document.createElement('template');
            template.innerHTML = payload.data[0].name || '';
            return PosListUi.parseDetail(template.content.querySelector('a.pos-list-copy[data-detail]')?.getAttribute('data-detail') || '');
        }

        // Reference avatar: initials on a tinted tile, with the parcel flag as a micro-badge.
        function decoratePosRow(row) {
            const label = row.querySelector('.pos-list-customer > span:last-child');
            const avatar = row.querySelector('.pos-list-avatar');
            if (!label || !avatar) return;
            const full = label.textContent.trim();
            const match = full.match(/^(.*?)\s*\((\d{4})\)$/);
            const name = match ? match[1] : full;
            avatar.className = 'pos-list-avatar ' + ErpTone.customerClassName(name);
            avatar.textContent = PosListUi.customerInitial(name);
            avatar.setAttribute('aria-hidden', 'true');
            const wrap = document.createElement('span');
            wrap.className = 'pos-list-avatar-wrap';
            avatar.replaceWith(wrap);
            wrap.appendChild(avatar);
            const parcel = row.querySelector('.pos-list-parcel');
            if (parcel) {
                parcel.remove();
                const badge = document.createElement('span');
                badge.className = 'pos-list-parcel-badge';
                badge.title = 'Ada Parcel';
                badge.innerHTML = '<i class="ph-fill ph-gift" role="img" aria-label="Ada Parcel"></i>';
                wrap.appendChild(badge);
            }
            if (match) {
                label.textContent = name;
                const phone = document.createElement('span');
                phone.className = 'pos-list-phone';
                phone.textContent = '(' + match[2] + ')';
                label.after(phone);
            }
        }

        $(document).ready(function() {
            // Reference empty state: receipt tile, title and a "+" tile that opens the cashier; filtering adds a reset button.
            const posEmptyBase = '<div class="erp-record-empty erp-record-empty--reference"><span class="erp-record-empty__tile"><i class="ph-duotone ph-receipt" aria-hidden="true"></i></span><h3>Belum ada data transaksi</h3><p>Klik tombol <a class="erp-record-empty__add" href="{{ route('pos.create') }}" aria-label="Tambah Transaksi" title="Tambah Transaksi"><i class="ph-bold ph-plus" aria-hidden="true"></i></a> untuk menambahkan<br>transaksi baru</p>';
            const posEmptyState = posEmptyBase + '</div>';
            const posEmptyFiltered = posEmptyBase + '<button type="button" class="pos-list-empty__reset" data-pos-clear><i class="ph-bold ph-arrow-counter-clockwise" aria-hidden="true"></i><span>Reset Pencarian &amp; Filter</span></button></div>';
            let lastBranch = '{{ $posFilterConfig['defaultBranch'] }}';

            dataTable = $('#pos-table').DataTable({
                language: { emptyTable: posEmptyState, zeroRecords: posEmptyState },
                createdRow: function(row) {
                    const link = row.querySelector('a.pos-list-copy');
                    if (link) {
                        row.classList.add('is-openable');
                        row.dataset.href = link.getAttribute('href');
                        row.dataset.detail = link.dataset.detail || '';
                        PosListUi.addSwipeDelete(row);
                    }
                    decoratePosRow(row);
                },
                drawCallback: function() {
                    const info = this.api().page.info();
                    if (info.recordsDisplay === 0) {
                        const filtered = posUi().hasActive || $('#search').val().trim() !== '';
                        $('#pos-table td.dataTables_empty').html(filtered ? posEmptyFiltered : posEmptyState);
                    }
                    window.dispatchEvent(new CustomEvent('pos-list-drawn', { detail: { end: info.end, recordsDisplay: info.recordsDisplay } }));
                },
                pageLength: POS_PAGE_STEP,
                processing: true,
                serverSide: true,
                ordering: false, // The server always returns newest transactions first.
                ajax: {
                    url: "{{ route('pos-data') }}",
                    data: function(d) {
                        const applied = posUi().applied;
                        d.url = "{{ request()->segment(1) }}";
                        d.status_filter = applied.status;
                        d.cabang_filter = applied.branch;
                        // A single picked date means that day, like the old range picker.
                        const start = applied.start || applied.end;
                        const end = applied.end || applied.start;
                        if (start && end) {
                            d.start_date = start;
                            d.end_date = end;
                        }
                    }
                },
                columns: [{
                        data: 'name',
                        name: 'name'
                    },
                    {
                        data: 'date',
                        name: 'date',
                        className: 'text-end'
                    },
                ]
            });

            window.posApplyFilters = function(applied) {
                dataTable.page.len(POS_PAGE_STEP).draw();
                if (applied.branch !== lastBranch) {
                    lastBranch = applied.branch;
                    showStockAlert(applied.branch);
                }
            };
            window.posLoadMore = function() {
                const info = dataTable.page.info();
                dataTable.page.len(PosListUi.nextLength(info.end, POS_PAGE_STEP)).draw(false);
            };

            PosListUi.initSwipe(document.getElementById('pos-table'), deleteProduct);

            // A tap on a row opens the detail popup; the link stays a real URL for open-in-new-tab.
            $('#pos-table tbody').on('click', 'tr.is-openable', function(event) {
                if ($(event.target).closest('button, .dropdown, .dropdown-menu').length) return;
                if (event.metaKey || event.ctrlKey || event.shiftKey) return;
                const detail = PosListUi.parseDetail(this.dataset.detail || '');
                if (!detail) return; // no popup data: let the link navigate as before
                event.preventDefault();
                posUi().openDetail(detail);
            });

            // Search manual lewat input
            let searchTimer;
            $('#search').on('input', function() {
                const value = this.value;
                $('#search-clear').toggleClass('hidden', !value);
                clearTimeout(searchTimer);
                searchTimer = setTimeout(function() {
                    dataTable.search(value).page.len(POS_PAGE_STEP).draw();
                }, 250);
            });
            $('#search-clear').on('click', function() {
                $('#search').val('').trigger('input').trigger('focus');
            });
            $('#pos-table').on('click', '[data-pos-clear]', function() {
                $('#search').val('').trigger('input');
                posUi().reset();
            });

            showStockAlert(lastBranch);
            posUi().openLinkedDetail(window.location.search, loadLinkedPosDetail);
        });

        function reloadDataTable() {
            // Pastikan dataTable sudah terinisialisasi sebelumnya
            if (typeof dataTable !== 'undefined') {
                dataTable.ajax.reload(null, false); // 'false' untuk tidak mereset ke halaman pertama
            } else {
                console.error('DataTable tidak terinisialisasi.');
            }
        }

        function deleteProduct(id) {
            Swal.fire({
                title: 'Apakah Anda yakin?',
                text: @json(config('features.pos_trial_full_delete') ? 'Transaksi beserta pembayarannya akan dihapus, stok dan laporan ikut berubah.' : 'Data yang dihapus tidak bisa dikembalikan!'),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, hapus!',
                cancelButtonText: 'Batal',
                customClass: {
                    confirmButton: 'btn btn-danger',
                    cancelButton: 'btn btn-secondary'
                },
                buttonsStyling: false
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: `/pos/${id}`, // Ganti dengan URL yang sesuai
                        type: 'DELETE',
                        data: {
                            _token: $('meta[name="csrf-token"]').attr('content')
                        },
                        success: function(response) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Berhasil',
                                text: response.message || 'Data berhasil dihapus.',
                                showConfirmButton: false,
                                timer: 1500
                            });

                            // Reload DataTable setelah berhasil menghapus data
                            reloadDataTable();
                        },
                        error: function(xhr) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: xhr.responseJSON?.message ||
                                    'Terjadi kesalahan saat menghapus data.'
                            });
                        }
                    });
                }
            });
        }
    </script>
@endsection
@endsection
