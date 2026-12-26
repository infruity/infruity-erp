@extends('template.root')
@section('title', 'Produksi')
@section('content')
    <div class="production-list-page">
    <link rel="stylesheet" href="{{ asset('assets/css/erp-operations.css') }}?v={{ filemtime(public_path('assets/css/erp-operations.css')) }}">
    <style>
        .production-row { display:flex; min-width:0; align-items:center; gap:12px; }
        .production-avatar { display:flex; width:40px; height:40px; flex:none; align-items:center; justify-content:center; border:1px solid #f3f4f6; border-radius:12px; background:#f3f4f6; font-size:13px; font-weight:700; line-height:1; }
        /* Per-product tint from Modules\Master\Support\ProductIcon, matching the /products list. */
        .production-avatar.bg-emerald-50 { background:#ecfdf5; }
        .production-avatar.bg-rose-50 { background:#fff1f2; }
        .production-avatar.bg-amber-50 { background:#fffbeb; }
        .production-avatar.bg-pink-100 { background:#fce7f3; }
        .production-avatar.bg-yellow-50 { background:#fefce8; }
        .production-avatar.bg-orange-50 { background:#fff7ed; }
        .production-avatar.bg-red-50 { background:#fef2f2; }
        .production-avatar.bg-purple-50 { background:#faf5ff; }
        .production-avatar.bg-lime-50 { background:#f7fee7; }
        .production-avatar.bg-green-50 { background:#f0fdf4; }
        .production-avatar.bg-stone-50 { background:#fafaf9; }
        .production-avatar.bg-gray-100 { background:#f3f4f6; }
        /* Pagination and the page-size select are replaced by the load-more button everywhere. */
        #production-table_wrapper :is(.dataTables_paginate, .dataTables_length) { display:none !important; }
        .production-load-more { padding:16px 20px; }
        .production-load-more[hidden] { display:none; }
        .production-copy { display:flex; min-width:0; flex-direction:column; gap:2px; text-decoration:none; }
        .production-product { overflow:hidden; color:#1f2937; font-size:14px; font-weight:700; text-overflow:ellipsis; white-space:nowrap; }
        .production-copy:hover .production-product { color:#0b595b; }
        .production-sub { overflow:hidden; color:#6b7280; font-size:12px; text-overflow:ellipsis; white-space:nowrap; }
        .production-status-cell { display:flex; flex-direction:column; align-items:center; gap:3px; }
        .production-status { display:inline-flex; align-items:center; border-radius:999px; padding:3px 9px; font-size:11px; font-weight:700; }
        .production-status.is-draft { background:#fffbeb; color:#b45309; }
        .production-status.is-temp { background:#f3f4f6; color:#6b7280; }
        .production-status.is-posting, .production-status.is-complete { background:#f0fdf4; color:#166534; }
        .production-status.is-muted { background:#f3f4f6; color:#4b5563; }
        .production-qty { color:#111827; font-size:13px; font-weight:700; font-variant-numeric:tabular-nums; }
        .production-pos { color:#6b7280; font-size:11px; }
        #production-table tbody tr.is-openable { cursor:pointer; }
        .production-empty-state { display:flex; min-height:260px; flex-direction:column; align-items:center; justify-content:center; gap:8px; text-align:center; }
        .production-empty-state i { display:flex; width:56px; height:56px; align-items:center; justify-content:center; border:1px solid #d1fae5; border-radius:20px; background:#ecfdf5; color:#0b595b; font-size:26px; }
        .production-empty-state strong { color:#1f2937; font-size:14px; }
        .production-empty-state span { max-width:280px; color:#6b7280; font-size:12px; line-height:1.55; }
        .production-swipe-delete { display:none; }
        @media (max-width:1279px) {
            /* Swipe a row left to reveal "Hapus"; the popup no longer carries it. */
            .production-list-page #production-table_wrapper, .production-list-page #production-table_wrapper .table-responsive { overflow-x:clip !important; }
            .production-list-page #production-table tbody tr.is-swipable { position:relative; touch-action:pan-y; user-select:none; transition:transform .2s ease-out; }
            .production-list-page #production-table tbody tr.is-swipable a { -webkit-user-drag:none; }
            .production-list-page #production-table tbody tr.is-swiped { transform:translateX(-72px); }
            #production-table .production-swipe-delete { position:absolute; top:0; bottom:0; left:100%; display:flex; width:72px; flex-direction:column; align-items:center; justify-content:center; gap:2px; background:#ef4444; color:#fff; font-size:16px; text-decoration:none; }
            #production-table .production-swipe-delete span { font-size:10px; font-weight:700; }
            #production-table, #production-table tbody { display:block; width:100% !important; }
            #production-table thead { display:none; }
            #production-table tbody tr { display:grid; grid-template-columns:minmax(0,1fr) auto 36px; align-items:center; gap:4px 12px; padding:12px 16px; border-bottom:1px solid #f1f3f5; }
            #production-table tbody td { display:block; width:auto !important; border:0 !important; padding:0 !important; }
            #production-table tbody td:nth-child(3) { display:none; }
            #production-table tbody td:nth-child(2) { text-align:right; }
            #production-table .production-status-cell { align-items:flex-end; }
            #production-table .production-status { padding:0; background:transparent !important; font-size:12px; }
            #production-table .production-status.is-draft { color:#b45309; }
            #production-table .production-status.is-temp, #production-table .production-status.is-muted { color:#6b7280; }
            #production-table .production-status.is-posting, #production-table .production-status.is-complete { color:#0b595b; }
            #production-table_wrapper .dataTables_info, #production-table_wrapper .dataTables_paginate { display:none !important; }
            #production-table td.dataTables_empty { grid-column:1 / -1; }
        }
        @media (max-width:767px) {
            .production-avatar { width:36px; height:36px; border-radius:11px; font-size:16px; }
            .production-product { font-size:13px; }
            .production-sub { font-size:11px; }
            .production-qty { font-size:12px; }
            .production-load-more { padding:8px 14px 12px; }
        }
    </style>
    <link rel="stylesheet" href="{{ asset('assets/css/production-list-reference.css') }}?v={{ filemtime(public_path('assets/css/production-list-reference.css')) }}">
    <link rel="stylesheet" href="{{ asset('assets/css/production-detail-reference.css') }}?v={{ filemtime(public_path('assets/css/production-detail-reference.css')) }}">
    <div x-data="productionFilterState()" @erp-filter-apply.window="if ($event.detail.id === 'production') applyProductionFilters($event.detail.values)" @erp-filter-close.window="if ($event.detail.id === 'production') productionFilterSheetOpen = false">
    <x-erp.workspace count-table="production-table" count-noun="produksi" title="Produksi" subtitle="Pantau produksi, bahan baku dan status pengerjaan." icon="cooking-pot">
        <x-slot:toolbar>
            <label class="erp-search production-desktop-search"><i class="ph ph-magnifying-glass" aria-hidden="true"></i><input type="search" data-production-search id="search-desktop" aria-label="Cari produksi" placeholder="Cari produksi..."></label>
            <x-erp.mobile-search class="production-mobile-search"><x-slot:input><input type="search" data-production-search id="search" class="erp-mobile-search__input" aria-label="Cari produksi" placeholder="Cari..."></x-slot:input><x-slot:filter><button type="button" class="erp-mobile-search__filter" aria-label="Buka filter produksi" :class="(productionFilterSheetOpen || productionFilterApplied) ? 'is-active' : ''" @click="openProductionFilters()"><span class="icon-rounded" aria-hidden="true">tune</span></button></x-slot:filter></x-erp.mobile-search>
            <div class="erp-operations-toolbar-actions production-list-tools"><a href="{{ url('production/create') }}" class="erp-action erp-action--primary"><i class="ph ph-plus" aria-hidden="true"></i>Tambah Produksi</a></div>
        </x-slot:toolbar>
        <div class="erp-operations-collection production-list">
            <table class="table erp-operations-table align-middle" id="production-table" width="100%">
                    <thead>
                        <tr class="text-start">

                            <th class="text-start min-w-100px">Nama</th>
                            <th class="text-center min-w-100px">Status</th>
                            <th class="text-center min-w-100px">Tanggal Produksi</th>
                            <th class="text-end min-w-70px" style="position: relative; z-index: 1;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class=""></tbody>
                </table>
            <div id="production-load-more" class="production-load-more" hidden>
                <x-erp.load-more>Muat Produk Lagi</x-erp.load-more>
            </div>
        </div>
    </x-erp.workspace>
    </div>
    <x-erp.filter-sheet id="production" title="Filter Produksi" subtitle="Saring cabang, status, dan periode tanggal" branch-label="Cabang" branch-all-label="Semua Cabang" status-label="Status Produksi" reset-label="Reset Filter" apply-label="Terapkan Filter" :branches="$branches" :show-branch-all="count($branches) > 1" :statuses="['all' => 'Semua', 'draft' => 'Pending', 'complete' => 'Selesai']" />
    </div>
    <div data-production-detail-modal x-data="ProductionListUi.createDetailModal('{{ route('production.index') }}')">
        <template x-teleport="body">
            <x-erp.detail-dialog open="productionDetailOpen" close="closeProductionDetail()" title="Detail Produksi" title-binding="productionDetailTitle" labelledby="production-detail-modal-title" closeLabel="Tutup detail produksi" id="production-detail-modal" class="production-detail-dialog" tabindex="-1" x-on:keydown.tab="trapProductionDetailFocus($event)">
                <div x-show="productionDetailLoading" class="production-detail-dialog__loading" role="status" aria-live="polite">Memuat detail produksi…</div>
                <div x-show="!productionDetailLoading" class="production-detail-dialog__body" x-html="productionDetailHtml"></div>
            </x-erp.detail-dialog>
        </template>
    </div>
@section('script')
    <script src="{{ asset('assets/js/production-list-reference.js') }}?v={{ filemtime(public_path('assets/js/production-list-reference.js')) }}"></script>
    <script type="text/javascript">
        var dataTable;
        window.productionFilters = { status: 'all', branch: 'all', start: '', end: '' };
        function productionFilterState() {
            return {
                productionFilterSheetOpen: false,
                productionFilterApplied: false,
                openProductionFilters() {
                    this.productionFilterSheetOpen = true;
                    const f = window.productionFilters;
                    this.$dispatch('erp-filter-open', { id: 'production', values: { branch: f.branch || 'all', status: f.status || 'all', start: f.start, end: f.end } });
                },
                applyProductionFilters(values) {
                    window.productionFilters = { status: values.status || 'all', branch: values.branch || 'all', start: values.start || '', end: values.end || '' };
                    const f = window.productionFilters;
                    this.productionFilterApplied = f.status !== 'all' || f.branch !== 'all' || Boolean(f.start || f.end);
                    if (dataTable) dataTable.draw();
                }
            };
        }
        const canDeleteProduction = @json((bool) check_access('production.destroy'));
        (function () {
            let swipe = null;
            let swipedAt = 0;
            const rowOf = event => event.target.closest?.('#production-table tbody tr');
            const closeSwiped = except => document.querySelectorAll('#production-table tr.is-swiped').forEach(row => { if (row !== except) row.classList.remove('is-swiped'); });
            document.addEventListener('pointerdown', event => {
                const row = rowOf(event);
                swipe = row?.classList.contains('is-swipable') && !event.target.closest('.production-swipe-delete') ? { row, x: event.clientX, y: event.clientY } : null;
            });
            document.addEventListener('pointermove', event => {
                if (!swipe) return;
                const dx = event.clientX - swipe.x;
                if (Math.abs(dx) < 35 || Math.abs(dx) < Math.abs(event.clientY - swipe.y)) return;
                closeSwiped(swipe.row);
                swipe.row.classList.toggle('is-swiped', dx < 0);
                swipedAt = Date.now();
            });
            ['pointerup', 'pointercancel'].forEach(name => document.addEventListener(name, () => { swipe = null; }));
            // Capture phase: the click that ends a swipe, or a tap while a row is open, must not open the popup.
            document.addEventListener('click', event => {
                if (!rowOf(event)) return;
                if (event.target.closest('.production-swipe-delete')) { closeSwiped(); return; }
                if (Date.now() - swipedAt >= 400 && !document.querySelector('#production-table tr.is-swiped')) return;
                if (Date.now() - swipedAt >= 400) closeSwiped();
                event.preventDefault();
                event.stopPropagation();
            }, true);
        })();
        $(document).ready(function() {
            const productionEmptyState = '<div class="production-empty-state"><i class="ph ph-cooking-pot" aria-hidden="true"></i><strong>Belum ada produksi</strong><span>Data produksi yang tersimpan akan muncul di sini.</span></div>';

            dataTable = $('#production-table').DataTable({
                language: { emptyTable: productionEmptyState, zeroRecords: productionEmptyState },
                createdRow: function(row, data) {
                    ProductionListUi.enhanceRow(row, data);
                    const link = row.querySelector('a.production-copy');
                    if (link) {
                        row.classList.add('is-openable');
                        row.dataset.href = link.getAttribute('href');
                    }
                    // Rows the action column lets you delete (not locked to a POS sale) can be swiped.
                    const status = row.querySelector('td:nth-child(2)');
                    if (canDeleteProduction && link && status && row.querySelector('td:last-child .dropdown-item.text-danger')) {
                        row.classList.add('is-swipable');
                        // The detail modal's click handler confirms and deletes for this class and href.
                        status.insertAdjacentHTML('beforeend', '<a class="production-swipe-delete production-detail-ref__delete" aria-label="Hapus produksi"><i class="ph-bold ph-trash" aria-hidden="true"></i><span>Hapus</span></a>');
                        status.lastElementChild.setAttribute('href', link.getAttribute('href'));
                    }
                },
                drawCallback: function() {
                    const info = this.api().page.info();
                    $(this.api().table().container()).toggleClass('production-single-page', info.pages <= 1);
                    // Hide the button once every matching row is already on screen; if it owned
                    // focus, hand focus to the table so it does not fall back to <body>.
                    const $more = $('#production-load-more');
                    const hadFocus = $more.length && $more[0].contains(document.activeElement);
                    const done = info.end >= info.recordsDisplay;
                    $more.prop('hidden', done);
                    if (done && hadFocus) {
                        const table = document.getElementById('production-table');
                        if (table) {
                            table.setAttribute('tabindex', '-1');
                            table.focus({preventScroll: true});
                        }
                    }
                },
                pageLength: 50,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                processing: true,
                serverSide: true,
                fixedColumns: {
                    leftColumns: 0,
                    rightColumns: 1
                },
                columnDefs: [{
                    orderable: false,
                    targets: -1 // Disable sorting for action column
                }],
                ajax: {
                    url: "{{ route('production-data') }}",
                    data: function(d) {
                        d.url = "{{ request()->segment(1) }}";
                        const f = window.productionFilters || {};
                        if (f.status && f.status !== 'all') d.status_filter = f.status;
                        if (f.branch && f.branch !== 'all') d.cabang_filter = f.branch;
                        if (f.start && f.end) { d.start_date = f.start; d.end_date = f.end; }
                    },
                    error: function(xhr, error, code) {
                        console.error('DataTable AJAX Error:', error, code);
                        console.error('Response:', xhr.responseText);
                    }
                },
                order: [
                    [2, 'desc'], // Sort by production_date DESC
                    [0, 'desc'] // Then by name DESC
                ],
                columns: [{
                        data: 'name',
                        name: 'name'
                    },
                    {
                        data: 'status',
                        name: 'status',
                        className: 'text-center'
                    },
                    {
                        data: 'production_date',
                        name: 'production_date',
                        className: 'text-center'
                    },
                    {
                        data: 'action',
                        name: 'action',
                        className: 'text-end',
                        orderable: false,
                        searchable: false
                    }
                ]
            });

            // page.len() only sets the length in DataTables 1.13 (its own page-size select calls
            // the setter and then draws), so the draw is required. Clamp the base so an
            // unexpected length can never shrink the list instead of growing it.
            $('#production-load-more button').on('click', function() {
                dataTable.page.len(Math.max(dataTable.page.len(), 50) + 50).draw();
            });

            // /production/{id}/detail visited directly (or reloaded) lands here as ?detail={id}: open the popup over the list.
            (function () {
                const id = new URLSearchParams(window.location.search).get('detail');
                if (!/^\d+$/.test(id || '')) return;
                window.history.replaceState(window.history.state, '', window.location.pathname);
                const open = () => typeof window.openProductionDetail === 'function' ? window.openProductionDetail(@json(url('production')) + '/' + id + '/detail') : setTimeout(open, 50);
                open();
            })();

            // A tap on the row opens the detail popup; the route remains the no-JS fallback.
            $('#production-table tbody').on('click', 'tr.is-openable', function(event) {
                if ($(event.target).closest('a, button, .dropdown, .dropdown-menu').length) return;
                if (typeof window.openProductionDetail === 'function') window.openProductionDetail(this.dataset.href);
                else window.location.href = this.dataset.href;
            });

            // Search manual lewat input
            $('[data-production-search]').on('input', function() {
                $('[data-production-search]').not(this).val(this.value);
                dataTable.search(this.value).draw();
            });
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
                text: 'Data yang dihapus tidak bisa dikembalikan!',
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
                        url: `/production/${id}`, // Ganti dengan URL yang sesuai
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
                                timer: 1500 // notifikasi akan hilang otomatis setelah 1.5 detik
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

        function receiveProduct(id) {
            Swal.fire({
                title: 'Apakah Anda yakin?',
                text: 'Data yang diproses tidak bisa dikembalikan!',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ya, Proses!',
                cancelButtonText: 'Batal',
                customClass: {
                    confirmButton: 'btn btn-success',
                    cancelButton: 'btn btn-secondary'
                },
                buttonsStyling: false
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: `/wholesale/receive/${id}`, // Ganti dengan URL yang sesuai
                        type: 'POST',
                        data: {
                            _token: $('meta[name="csrf-token"]').attr('content'),
                            id: id
                        },
                        success: function(response) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Berhasil',
                                text: response.message || 'Data berhasil diterima.'
                            });

                            // Reload DataTable setelah berhasil menghapus data
                            reloadDataTable();
                        },
                        error: function(xhr) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: xhr.responseJSON?.message ||
                                    'Terjadi kesalahan saat menerima data.'
                            });
                        }
                    });
                }
            });
        }
    </script>
@endsection
@endsection
