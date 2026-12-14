@extends('layouts.erp-tailwind')

@section('title', 'Produk - Master')

@section('page-title', 'Produk')
@section('page-breadcrumb')
    <span>Master</span>
    <i class="ph ph-caret-right text-[0.55rem]"></i>
    <span>Produk</span>
@endsection

@push('styles')
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
@endpush

@section('extra-style')
    .product-create-overlay #add_product_form { flex-direction: column !important; padding: 0 !important; }
    .product-create-overlay #add_product_form > div:first-child { width: 100% !important; margin: 0 !important; }
    .product-create-overlay #add_product_form > div:last-child { width: 100% !important; }
    .product-create-overlay #add_product_form .product-form-actions { display: none !important; }
@endsection

@section('content')
    <x-erp.master-list-style />
    <style>
        .icon-rounded.is-bold { font-variation-settings: 'wght' 600; }
        #products-table.dataTable { border-collapse: collapse !important; border: none !important; table-layout: fixed !important; width: 100% !important; margin-top: 0 !important; margin-bottom: 0 !important; }
        @media (max-width: 767px) {
            .product-list-fullbleed { width: 100vw !important; max-width: 100vw !important; margin-left: calc(50% - 50vw) !important; margin-right: calc(50% - 50vw) !important; }
            #products-table.dataTable,
            #products-table.dataTable tbody,
            #products-table.dataTable tbody tr { display: block !important; width: 100% !important; }
            #products-table.dataTable tbody td:nth-child(1) { display: block !important; width: 100% !important; }
            #products-table.dataTable { table-layout: auto !important; }
        }
        @media (min-width: 768px) {
            .product-list-fullbleed { width: 100% !important; max-width: 100% !important; margin-left: 0 !important; margin-right: 0 !important; }
        }
        #products-table.dataTable tbody td { overflow: hidden; }
        #products-table.dataTable tbody td:nth-child(1) { width: 64% !important; }
        #products-table.dataTable tbody td:nth-child(2) { width: 36% !important; }
        @media (max-width: 767px) {
            #products-table.dataTable tbody td:nth-child(1) { width: 100% !important; }
            #products-table.dataTable tbody td:nth-child(2),
            #products-table.dataTable tbody td:nth-child(3),
            #products-table.dataTable tbody td:nth-child(4) { display: none !important; }
        }
        /* Referensi halaman Produk (mobile): header 80%, dock 45%. Pencarian ada di x-erp.master-list-style. */
        @media (max-width: 767px) {
            .erp-topbar-mobile { background: rgba(255, 255, 255, .8); }
            .erp-mobile-nav .erp-mobile-nav__dock { background: rgba(255, 255, 255, .45); border-color: rgba(255, 255, 255, .6); }
        }
        #products-table.dataTable tbody tr:has(td.dataTables_empty) { border-bottom: 0 !important; }
        /* Editor harga: kursor emerald-900 seperti referensi */
        .erp-ui #products-table .price-editor input { caret-color: #064e3b; -webkit-touch-callout: none; }
        #products-table_processing { display: none !important; }
        #products-table.is-first-load .dataTables_empty { visibility: hidden; }
        #products-table.dataTable thead { display: none !important; }
        #products-table.dataTable thead th { border: none !important; }
        #products-table.dataTable tbody td { border: none !important; padding: 0 !important; }
        #products-table.dataTable tbody tr { background: transparent !important; border-bottom: 1px solid #f3f4f6 !important; }
        #products-table.dataTable tbody tr td { background: transparent !important; }
        #products-table_wrapper .dataTables_length,
        #products-table_wrapper .dataTables_filter,
        #products-table_wrapper .dataTables_info,
        #products-table_wrapper .dataTables_paginate { display: none !important; }
    </style>

    <div x-data="{
            filterOpen: false,
            typeExpanded: false,
            mobileSearchQuery: '',
            productCreateOpen: @js($errors->any()),
            productEditId: null,
            productDetailOpen: false,
            productDetail: null,
            openProductCreate() {
                resetProductDrawer();
                this.productEditId = null;
                this.productCreateOpen = true;
            },
            async openProductEdit(detail) {
                this.productDetailOpen = false;
                try {
                    const branchId = this.selectedBranchId;
                    const response = await fetch(detail.editUrl + '?branch_id=' + encodeURIComponent(branchId), { headers: { Accept: 'application/json' } });
                    if (!response.ok) throw new Error('Data produk tidak dapat dimuat.');
                    const product = await response.json();
                    populateProductDrawer(product, branchId);
                    this.productEditId = product.id;
                    this.productCreateOpen = true;
                } catch (error) {
                    Swal.fire('Gagal', error.message, 'error');
                }
            },
            isScrolling: false,
            scrollTimer: null,
            branchFilterQuery: '',
            allBranches: @js($branch->map(fn($item) => ['id' => $item->id, 'name' => ucwords($item->name)])->values()),
            allTypes: @js($productTypes->values()),
            defaultBranchId: {{ $branch->first()->id ?? 0 }},
            selectedBranchId: {{ $branch->first()->id ?? 0 }},
            selectedType: [],
            tempSelectedType: [],
            tempSelectedBranchId: {{ $branch->first()->id ?? 0 }},
            hasActiveFilters: false,
            get typeLabel() {
                if (this.selectedType.length === 0) return 'Semua';
                if (this.selectedType.length === 1) {
                    return this.allTypes.find(type => String(type.value) === String(this.selectedType[0]))?.name || this.selectedType[0];
                }
                return this.selectedType.length + ' Tipe';
            },
            get filteredBranches() {
                const q = this.branchFilterQuery.toLowerCase();
                return this.allBranches.filter(b => b.name.toLowerCase().includes(q));
            },
            syncHiddenInputs() {
                $('#branch-filter-value').val(this.selectedBranchId);
                $('#type-filter-value').val(JSON.stringify(this.selectedType));
            },
            refreshActiveFilters() {
                this.hasActiveFilters = this.selectedBranchId !== this.defaultBranchId || this.selectedType.length > 0;
                Alpine.store('productFilters', { active: this.hasActiveFilters });
            },
            toggleType(t) {
                if (t === 'Semua') {
                    this.selectedType = [];
                } else if (this.selectedType.includes(t)) {
                    this.selectedType = this.selectedType.filter(x => x !== t);
                } else {
                    this.selectedType.push(t);
                }
                this.syncHiddenInputs();
                this.refreshActiveFilters();
                reloadProductFilters();
            },
            toggleTempType(t) {
                if (t === 'Semua') {
                    this.tempSelectedType = [];
                } else if (this.tempSelectedType.includes(t)) {
                    this.tempSelectedType = this.tempSelectedType.filter(x => x !== t);
                } else {
                    this.tempSelectedType.push(t);
                }
            },
            openMobileFilter() {
                this.tempSelectedType = [...this.selectedType];
                this.tempSelectedBranchId = this.selectedBranchId;
                this.branchFilterQuery = '';
                this.filterOpen = true;
            },
            applyMobileFilters() {
                this.selectedType = [...this.tempSelectedType];
                this.selectedBranchId = this.tempSelectedBranchId;
                this.syncHiddenInputs();
                this.refreshActiveFilters();
                reloadProductFilters();
                this.filterOpen = false;
            }
        }"
         x-effect="document.body.classList.toggle('overflow-hidden', productCreateOpen || productDetailOpen)"
         x-init="syncHiddenInputs(); refreshActiveFilters()"
         @product-detail-open.window="productDetail = $event.detail; productDetailOpen = true"
         @mobile-search-toggle.window="isScrolling = false; $nextTick(() => $refs.mobileSearch.focus())"
         @mobile-add-toggle.window="openProductCreate(); filterOpen = false"
         @keydown.escape.window="productCreateOpen = false; productDetailOpen = false"
         class="product-list-fullbleed w-[calc(100%+2rem)] flex-1 flex flex-col min-h-0 -mx-4 md:w-full md:mx-0">
        <!-- Main Content Card -->
        <div class="erp-surface bg-white rounded-none lg:rounded-2xl shadow-none lg:shadow-sm border-0 lg:border lg:border-gray-100 overflow-hidden flex-1 flex flex-col min-h-0 relative">
            <x-erp.mobile-search class="md:hidden">
                <x-slot:input>
                    <input x-ref="mobileSearch" x-model="mobileSearchQuery" type="search" placeholder="Cari..." oninput="$('#search').val(this.value).trigger('keyup')" aria-label="Cari produk atau varian" class="erp-mobile-search__input">
                </x-slot:input>
                <x-slot:clear>
                    <button type="button" x-show="mobileSearchQuery" x-cloak @click="mobileSearchQuery = ''; $('#search').val('').trigger('keyup'); $refs.mobileSearch.focus()" aria-label="Hapus pencarian" class="erp-mobile-search__clear"><i class="ph-bold ph-x text-xs" aria-hidden="true"></i></button>
                </x-slot:clear>
                <x-slot:filter>
                    <button type="button" @click="openMobileFilter()" aria-label="Filter produk" class="erp-mobile-search__filter">
                        <span class="icon-rounded" aria-hidden="true" style="font-size: 20px;">tune</span>
                        <span x-show="hasActiveFilters" x-cloak class="erp-mobile-search__filter-dot"></span>
                    </button>
                </x-slot:filter>
            </x-erp.mobile-search>

            <!-- ================================ -->
            <!-- MOBILE FILTER BOTTOM SHEET       -->
            <!-- ================================ -->
            <template x-teleport="body">
            <div x-show="filterOpen" class="md:hidden fixed top-0 left-0 right-0 bottom-0 z-[100] overflow-hidden flex flex-col justify-end" x-cloak>
                <!-- Backdrop -->
                <div class="absolute inset-0 bg-black/70" @click="filterOpen = false"
                     x-show="filterOpen"
                     x-transition:enter="transition-opacity ease-out duration-300"
                     x-transition:enter-start="opacity-0"
                     x-transition:enter-end="opacity-100"
                     x-transition:leave="transition-opacity ease-in duration-300"
                     x-transition:leave-start="opacity-100"
                     x-transition:leave-end="opacity-0"></div>

                <!-- Drawer Panel -->
                <div x-show="filterOpen"
                     x-transition:enter="transition ease-out duration-300 transform"
                     x-transition:enter-start="translate-y-full"
                     x-transition:enter-end="translate-y-0"
                     x-transition:leave="transition ease-in duration-300 transform"
                     x-transition:leave-start="translate-y-0"
                     x-transition:leave-end="translate-y-full"
                     class="w-full bg-white shadow-2xl flex flex-col max-h-[85vh] overflow-hidden rounded-t-3xl relative z-10 pb-[env(safe-area-inset-bottom)]">

                    <!-- Drag Handle -->
                    <div class="w-full flex justify-center pt-3 pb-1 shrink-0" @click="filterOpen = false" style="cursor: pointer;">
                        <div class="w-16 h-1.5 bg-gray-300 rounded-full"></div>
                    </div>

                    <!-- Header -->
                    <div class="bg-white shrink-0 px-5 py-4 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="font-bold text-gray-800 text-lg">Filter</h3>
                        <button @click="filterOpen = false" class="w-8 h-8 flex items-center justify-center bg-gray-100 hover:bg-gray-200 text-gray-500 rounded-full transition-colors active:scale-95">
                            <i class="ph-bold ph-x"></i>
                        </button>
                    </div>

                    <!-- Content -->
                    <div class="flex-1 overflow-y-auto overscroll-none p-4 scrollbar-hide">
                        <!-- Cabang -->
                        <div class="mb-6 px-2">
                            <div class="flex justify-between items-center mb-1.5">
                                <label class="block text-xs font-bold text-gray-500 uppercase tracking-wider">Cabang</label>
                            </div>
                            <div class="bg-white border border-gray-200 rounded-lg flex flex-col overflow-hidden shadow-sm">
                                <!-- Search Box -->
                                <div class="relative border-b border-gray-100 shrink-0">
                                    <i class="ph-bold ph-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                                    <input type="text" x-model="branchFilterQuery" placeholder="Cari cabang..."
                                           class="w-full bg-transparent pl-8 pr-3 py-3 text-xs outline-none focus:bg-gray-50 transition-colors">
                                </div>

                                <!-- List -->
                                <div class="relative w-full h-[220px]"
                                     x-data="{
                                         isScrolling: false,
                                         scrollTimeout: null,
                                         scrollPos: 0,
                                         thumbHeight: 20,
                                         updateScroll() {
                                             const el = $refs.scrollArea;
                                             if (!el) return;
                                             if (el.scrollHeight <= el.clientHeight) {
                                                 this.isScrolling = false;
                                                 return;
                                             }
                                             const ratio = el.clientHeight / el.scrollHeight;
                                             this.thumbHeight = Math.max(ratio * el.clientHeight, 20);
                                             this.scrollPos = (el.scrollTop / el.scrollHeight) * el.clientHeight;
                                             this.isScrolling = true;
                                             clearTimeout(this.scrollTimeout);
                                             this.scrollTimeout = setTimeout(() => { this.isScrolling = false; }, 800);
                                         }
                                     }"
                                     x-init="$watch('branchFilterQuery', () => { $nextTick(() => updateScroll()) })">
                                    <div x-ref="scrollArea" @scroll="updateScroll()" class="h-full overflow-y-auto overscroll-none bg-gray-50/30 scrollbar-hide">
                                        <template x-for="b in filteredBranches" :key="b.id">
                                            <label class="flex items-center gap-3 px-3 py-3 border-b border-gray-100 cursor-pointer hover:bg-gray-50 transition-colors last:border-b-0">
                                                <div class="relative flex items-center justify-center w-4 h-4 shrink-0">
                                                    <input type="radio" name="cabangFilter" :value="b.id" x-model.number="tempSelectedBranchId" class="peer appearance-none w-4 h-4 border-2 border-gray-300 rounded-full checked:border-emerald-500 transition-colors cursor-pointer">
                                                    <div class="absolute w-2 h-2 bg-emerald-500 rounded-full scale-0 peer-checked:scale-100 transition-transform duration-200"></div>
                                                </div>
                                                <span class="text-xs text-gray-700" :class="tempSelectedBranchId == b.id ? 'font-bold text-gray-900' : 'font-medium'" x-text="b.name"></span>
                                            </label>
                                        </template>
                                        <div x-show="filteredBranches.length === 0" class="text-center py-4 text-xs text-gray-400">
                                            Cabang tidak ditemukan
                                        </div>
                                    </div>
                                    <div class="absolute top-0 right-0.5 w-1 h-full pointer-events-none py-1">
                                        <div class="w-full bg-gray-300 rounded-full transition-opacity duration-300 ease-in-out"
                                             :style="`height: ${thumbHeight}px; transform: translateY(${scrollPos}px);`"
                                             :class="isScrolling ? 'opacity-100' : 'opacity-0'"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Tipe Produk -->
                        <div class="mb-0 px-2">
                            <div class="flex justify-between items-center mb-1.5">
                                <label class="block text-xs font-bold text-gray-500 uppercase tracking-wider">Tipe Produk</label>
                                <button type="button" x-show="tempSelectedType.length > 0" @click="tempSelectedType = []"
                                    class="text-[11px] text-[#0b595b] font-semibold hover:underline">Reset</button>
                            </div>
                            <div class="flex flex-wrap gap-2 mt-2">
                                <button @click="toggleTempType('Semua')"
                                    class="px-3 py-1.5 rounded-full border text-xs font-medium transition-colors"
                                    :class="tempSelectedType.length === 0 ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-white border-gray-200 text-gray-600 hover:border-emerald-300'">
                                    Semua
                                </button>
                                <template x-for="t in allTypes" :key="t.value">
                                    <button @click="toggleTempType(t.value)"
                                        class="px-3 py-1.5 rounded-full border text-xs font-medium transition-colors capitalize"
                                        :class="tempSelectedType.includes(t.value) ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-white border-gray-200 text-gray-600 hover:border-emerald-300'">
                                        <span x-text="t.name"></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- Footer -->
                    <div class="shrink-0 px-4 pt-4 pb-[calc(1rem+env(safe-area-inset-bottom))] border-t border-gray-100 bg-white flex items-center gap-2">
                        <button @click="filterOpen = false" class="flex-1 h-11 rounded-xl border border-gray-200 text-sm font-semibold text-gray-600 hover:bg-gray-50 transition-colors">
                            Batal
                        </button>
                        <button @click="applyMobileFilters()" class="flex-1 h-11 rounded-xl bg-[#0b595b] hover:bg-[#0a4e50] text-white text-sm font-semibold transition-colors shadow-sm">
                            Terapkan
                        </button>
                    </div>
                </div>
            </div>
            </template>

            <!-- Toolbar: Search + Filter + Add (desktop only; mobile uses the bottom nav pill + mobile header) -->
            <div class="hidden md:flex flex-row gap-3 items-center p-4 border-b border-gray-100 bg-white relative z-10">
                <!-- Search with the filter built into the same pill (as in the reference) -->
                <div x-data="{ isSearchFocused: false, searchText: '' }"
                    class="flex-1 relative flex items-center rounded-full h-11 pl-4 pr-1.5 transition-all"
                    :class="isSearchFocused ? 'bg-white border border-emerald-500 ring-1 ring-emerald-500' : 'bg-gray-50/50 border border-gray-200/80'">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-[18px] h-[18px] text-[#0b595b]/80 shrink-0 mr-2.5" aria-hidden="true">
                        <circle cx="11" cy="11" r="8"></circle>
                        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                    </svg>
                    <input type="text" data-kt-ecommerce-product-filter="search" id="search" x-model="searchText"
                        @focus="isSearchFocused = true" @blur="isSearchFocused = false"
                        class="flex-1 bg-transparent text-[13.5px] font-medium text-gray-800 placeholder-gray-400 outline-none h-full"
                        placeholder="Cari produk atau varian..." aria-label="Cari produk atau varian" />

                    <button type="button" x-show="searchText" x-cloak @click="searchText = ''; $('#search').val('').trigger('keyup'); $el.parentElement.querySelector('input').focus()"
                        class="w-6 h-6 rounded-full hover:bg-black/5 flex items-center justify-center text-gray-400 hover:text-gray-600 transition-colors shrink-0 mr-1"
                        title="Hapus pencarian" aria-label="Hapus pencarian">
                        <i class="ph-bold ph-x text-xs"></i>
                    </button>

                    <div class="h-4 w-px bg-gray-200 shrink-0 mx-1"></div>

                    <!-- Filter (Tipe Produk) -->
                    <div class="relative shrink-0">
                        <button type="button" @click="filterOpen = !filterOpen" aria-label="Filter tipe produk" title="Filter Tipe Produk"
                            style="-webkit-tap-highlight-color: transparent; outline: none;"
                            class="w-8 h-8 rounded-full flex items-center justify-center transition-all shrink-0 relative focus:outline-none select-none active:scale-95"
                            :class="(filterOpen || selectedType.length > 0) ? 'text-[#0b595b]' : 'text-gray-400 hover:text-[#0b595b]'">
                            <span class="icon-rounded" :class="(filterOpen || selectedType.length > 0) ? 'is-bold' : ''" style="font-size: 20px;" aria-hidden="true">tune</span>
                            <span x-show="selectedType.length > 0" x-cloak class="absolute top-1 right-1 w-2 h-2 rounded-full bg-[#0b595b] ring-2 ring-white"></span>
                        </button>

                        <div x-show="filterOpen" x-cloak @click.stop.prevent="filterOpen = false"
                            class="hidden md:block fixed inset-0 z-40 bg-transparent cursor-default pointer-events-auto"></div>

                        <div x-show="filterOpen" x-cloak data-erp-modal @click.outside="filterOpen = false"
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 translate-y-1 scale-95"
                            x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                            x-transition:leave="transition ease-in duration-100"
                            x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                            x-transition:leave-end="opacity-0 translate-y-1 scale-95"
                            class="absolute right-0 top-10 w-56 bg-white rounded-2xl shadow-xl border border-gray-100 overflow-hidden z-50 py-2">
                            <div class="px-4 py-2 border-b border-gray-50 flex items-center justify-between">
                                <p class="text-[11px] font-bold text-gray-500 uppercase tracking-wider">Tipe Produk</p>
                                <button type="button" x-show="selectedType.length > 0" @click="toggleType('Semua')"
                                    class="text-[11px] text-[#0b595b] font-semibold hover:underline">Reset</button>
                            </div>
                            <div class="max-h-60 overflow-y-auto divide-y divide-gray-50/50">
                                <button type="button" @click="toggleType('Semua')"
                                    class="w-full text-left px-4 py-2.5 text-xs hover:bg-gray-50 transition flex items-center justify-between"
                                    :class="selectedType.length === 0 ? 'text-emerald-700 font-semibold bg-emerald-50/50' : 'text-gray-600'">
                                    <span>Semua</span>
                                    <i x-show="selectedType.length === 0" class="ph-fill ph-circle text-emerald-500 text-[8px] shrink-0"></i>
                                </button>
                                <template x-for="t in allTypes" :key="t.value">
                                    <button type="button" @click="toggleType(t.value)"
                                        class="w-full text-left px-4 py-2.5 text-xs hover:bg-gray-50 transition flex items-center justify-between capitalize"
                                        :class="selectedType.includes(t.value) ? 'text-emerald-700 font-semibold bg-emerald-50/50' : 'text-gray-600'">
                                        <span x-text="t.name"></span>
                                        <i x-show="selectedType.includes(t.value)" class="ph-fill ph-circle text-emerald-500 text-[8px] shrink-0"></i>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Add Button -->
                @if ($canCreateProduct)
                    <button type="button" @click="openProductCreate()"
                        class="flex items-center gap-2 bg-[#0b595b] hover:bg-[#0a4e50] text-white rounded-full h-11 px-5 text-[13px] font-semibold transition-colors shadow-sm shrink-0">
                        <i class="ph-bold ph-plus text-sm"></i>
                        <span>Tambah Produk</span>
                    </button>
                @endif
            </div>

            <!-- Hidden request-contract inputs (read by DataTables ajax.data) -->
            <input type="hidden" id="branch-filter-value" data-kt-ecommerce-product-filter="branch">
            <input type="hidden" id="type-filter-value" data-kt-ecommerce-product-filter="type">
            <input type="hidden" id="category-filter-value" data-kt-ecommerce-product-filter="category" value="all">
            <x-erp.list-count noun="produk" shown-id="products-count-display" total-id="products-count-total" reference />

            <!-- Table -->
            <div class="mobile-list-edge-fade relative z-0 -mt-[72px] flex-1 overflow-auto pt-[72px] pb-20 md:mt-0 md:pt-0 md:pb-0" style="--mobile-list-fade-top:72px; --mobile-list-fade-bottom:72px" @scroll.passive="isScrolling = true; clearTimeout(scrollTimer); scrollTimer = setTimeout(() => isScrolling = false, 600)">
                <table class="w-full text-sm" id="products-table" width="100%">
                    <thead class="hidden md:table-header-group">
                        <tr class="text-left text-gray-400 font-semibold text-[11px] uppercase tracking-wide">
                            <th class="py-2 px-5 min-w-[200px]">Product</th>
                            <th class="py-2 px-5 text-right min-w-[100px]">Harga</th>
                            <th class="py-2 px-5 text-right min-w-[70px]">Satuan</th>
                            <th class="py-2 px-5 text-right min-w-[70px]"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50 text-gray-700"></tbody>
                </table>
                <div id="products-load-more" data-load-more class="hidden px-5 py-4">
                    <x-erp.load-more>Muat Produk Lagi</x-erp.load-more>
                </div>
            </div>
        </div>
    @if ($canCreateProduct)
        <template x-teleport="body">
            <div x-show="productCreateOpen" x-cloak
                class="fixed inset-0 z-[100] overflow-hidden flex flex-col justify-end lg:flex-row lg:justify-end"
                role="dialog" aria-modal="true" aria-labelledby="product-create-title">
                <div x-show="productCreateOpen" x-transition:enter="transition-opacity ease-out duration-300"
                    x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                    x-transition:leave="transition-opacity ease-in duration-200"
                    x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                    @click="productCreateOpen = false" class="absolute inset-0 bg-black/60"></div>

                <section x-show="productCreateOpen" x-init="initializeProductCreateForm($el)"
                    x-transition:enter="transition ease-out duration-300 transform"
                    x-transition:enter-start="translate-y-full lg:translate-y-0 lg:translate-x-full"
                    x-transition:enter-end="translate-y-0 lg:translate-x-0"
                    x-transition:leave="transition ease-in duration-200 transform"
                    x-transition:leave-start="translate-y-0 lg:translate-y-0 lg:translate-x-0"
                    x-transition:leave-end="translate-y-full lg:translate-y-0 lg:translate-x-full"
                    class="product-create-overlay relative z-10 flex h-[85vh] max-h-[100dvh] w-full flex-col overflow-hidden rounded-t-3xl border-t border-gray-100 bg-white shadow-2xl md:mx-auto md:max-w-lg lg:mx-0 lg:h-full lg:max-w-sm lg:rounded-none lg:border-l lg:border-t-0">
                    <div class="flex shrink-0 justify-center pt-3 pb-1 lg:hidden" @click="productCreateOpen = false" style="cursor: pointer;">
                        <div class="h-1.5 w-16 rounded-full bg-gray-300"></div>
                    </div>
                    <header class="flex shrink-0 items-center justify-between border-b border-gray-100 bg-white px-5 py-4">
                        <div>
                            <h2 id="product-create-title" class="text-[15px] font-bold text-gray-900" x-text="productEditId ? 'Edit Produk' : 'Tambah Produk'"></h2>
                            <p class="mt-0.5 text-[12px] text-gray-400" x-text="productEditId ? 'Perbarui data produk' : 'Isi data produk baru'"></p>
                        </div>
                        <button type="button" @click="productCreateOpen = false"
                            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 transition hover:bg-gray-200"
                            aria-label="Tutup formulir">
                            <i class="ph-bold ph-x text-base"></i>
                        </button>
                    </header>
                    <div class="relative min-h-0 flex-1 bg-gray-50/60"
                        x-data="{
                            scrollPos: 0, thumbHeight: 0, isScrolling: false, scrollTimeout: null,
                            updateScroll() {
                                const el = this.$refs.scrollArea;
                                if (!el) return;
                                this.thumbHeight = Math.max(el.clientHeight * (el.clientHeight / el.scrollHeight), 30);
                                const maxScrollTop = el.scrollHeight - el.clientHeight;
                                const maxThumbTop = el.clientHeight - this.thumbHeight - 16;
                                this.scrollPos = maxScrollTop <= 0 ? 0 : (el.scrollTop / maxScrollTop) * maxThumbTop;
                            }
                        }"
                        x-init="$nextTick(() => updateScroll())" @resize.window="updateScroll()">
                        <div x-ref="scrollArea"
                            @scroll="updateScroll(); isScrolling = true; clearTimeout(scrollTimeout); scrollTimeout = setTimeout(() => isScrolling = false, 800)"
                            class="h-full overflow-y-auto overscroll-none scrollbar-hide">
                            @include('master::products.partials.create-form')
                        </div>
                        <!-- Custom smooth scrollbar thumb -->
                        <div class="pointer-events-none absolute right-1 top-0 h-full w-1.5 py-2">
                            <div class="w-full rounded-full bg-gray-400/50 transition-opacity duration-300 ease-in-out"
                                :style="`height: ${thumbHeight}px; transform: translateY(${scrollPos}px);`"
                                :class="isScrolling ? 'opacity-100' : 'opacity-0'"></div>
                        </div>
                    </div>
                    <footer class="flex shrink-0 items-center gap-3 border-t border-gray-100 bg-white px-5 pt-3 pb-[calc(1rem+env(safe-area-inset-bottom))]">
                        <button type="button" @click="productCreateOpen = false"
                            class="h-11 flex-1 rounded-xl border border-gray-200 text-sm font-semibold text-gray-600 transition hover:bg-gray-50">Batal</button>
                        <button type="submit" form="add_product_form" id="product-create-submit"
                            class="h-11 flex-1 rounded-xl bg-[#0b595b] text-sm font-semibold text-white shadow-sm transition hover:bg-[#0a4e50]">
                            <span x-text="productEditId ? 'Simpan Perubahan' : 'Tambah Produk'"></span>
                        </button>
                    </footer>
                </section>
            </div>
        </template>
    @endif
    <template x-teleport="body">
    <div x-show="productDetailOpen" x-cloak data-erp-modal @keydown.escape.window="productDetailOpen = false"
         class="fixed inset-0 z-[120] flex items-center justify-center px-4"
         role="dialog" aria-modal="true" aria-labelledby="product-detail-title">
        <div class="absolute inset-0 bg-black/60" @click="productDetailOpen = false"
             x-transition:enter="transition-opacity duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
             x-transition:leave="transition-opacity duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"></div>
        <div class="relative z-10 flex w-full max-w-sm max-h-[calc(100dvh-2rem)] flex-col overflow-hidden rounded-2xl bg-white shadow-xl"
             x-transition:enter="transition-all duration-300" x-transition:enter-start="opacity-0 scale-95 translate-y-4" x-transition:enter-end="opacity-100 scale-100 translate-y-0"
             x-transition:leave="transition-all duration-200" x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-95 translate-y-2">
            <div class="min-h-0 overflow-y-auto flex flex-col gap-5 p-6 text-sm break-words">
                <div class="mb-1 flex items-center justify-between">
                    <h2 id="product-detail-title" class="text-lg font-bold text-gray-800">Detail Produk</h2>
                    <button type="button" @click="productDetailOpen = false" aria-label="Tutup detail produk" class="flex h-8 w-8 items-center justify-center rounded-full bg-gray-100 text-gray-500 hover:bg-gray-200">
                        <i class="ph-bold ph-x"></i>
                    </button>
                </div>
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-tag text-lg"></i></div>
                    <div class="min-w-0">
                        <div class="font-bold leading-snug text-gray-800" x-text="productDetail?.name"></div>
                        <div class="mt-0.5 text-[11px] font-medium text-gray-400" x-text="productDetail?.type"></div>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-coins text-lg"></i></div>
                    <div>
                        <div class="font-bold text-gray-800" x-text="productDetail?.price"></div>
                        <div class="text-[11px] font-medium text-gray-400">Harga Jual</div>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                    <div class="min-w-0">
                        <div class="text-xs font-bold leading-snug text-gray-800" x-text="productDetail?.updatedBy || 'Administrator'"></div>
                        <div class="mt-0.5 text-[11px] font-medium text-gray-400" x-text="'Memperbarui pada ' + (productDetail?.updatedAt || '-')"></div>
                    </div>
                </div>
            </div>
            <div class="flex shrink-0 w-full border-t border-gray-100">
                @if (check_access('products.edit'))
                    <button type="button" @click="openProductEdit(productDetail)" class="flex flex-1 items-center justify-center gap-2 py-4 text-sm font-semibold text-[#0b595b] hover:bg-emerald-50">
                        <i class="ph-bold ph-pencil-simple"></i> Edit
                    </button>
                @endif
                @if (check_access('products.edit') && check_access('products.destroy'))
                    <div class="w-px bg-gray-100"></div>
                @endif
                @if (check_access('products.destroy'))
                    <button type="button" @click="productDetailOpen = false; deleteProduct(productDetail.id)" class="flex flex-1 items-center justify-center gap-2 py-4 text-sm font-semibold text-red-500 hover:bg-red-50">
                        <i class="ph-bold ph-trash"></i> Hapus
                    </button>
                @endif
            </div>
        </div>
    </div>
    </template>
    </div>

    @include('master::products.partials.create-script')

    <script type="text/javascript">
        var dataTable;

        // Price field: thousands dots while typing (1.000, 15.000); empty when there is no value.
        function formatPriceInput(value) {
            var digits = String(value === null || value === undefined ? '' : value).replace(/\D/g, '').replace(/^0+(?=\d)/, '');
            return digits === '' ? '' : formatNumber(digits);
        }

        function formatNumber(num) {
            if (num === null || num === undefined) return '0';
            return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
        }

        function ucwordsJs(str) {
            return (str || '').toString().replace(/\w\S*/g, function(txt) {
                return txt.charAt(0).toUpperCase() + txt.substr(1).toLowerCase();
            });
        }

        function reloadProductFilters() {
            if (typeof dataTable !== 'undefined') {
                dataTable.draw();
            }
        }

        /** The product's own icon (emoji on a tint) in the photo slot, like the reference. icon: { emoji, tint } or null to remove it. */
        window.setProductAvatarEmoji = function (form, icon) {
            const slot = form.querySelector('label[for="product-avatar"]');
            const emoji = form.querySelector('#product-image-emoji');
            if (!slot || !emoji) return;
            if (slot.dataset.tint) slot.classList.remove(slot.dataset.tint);
            delete slot.dataset.tint;
            emoji.classList.toggle('hidden', !icon);
            emoji.textContent = icon ? icon.emoji : '';
            slot.classList.toggle('bg-white', !icon);
            if (icon) {
                slot.classList.add(icon.tint);
                slot.dataset.tint = icon.tint;
                form.querySelector('#product-image-placeholder')?.classList.add('hidden');
            }
        };

        function resetProductDrawer() {
            const form = document.getElementById('add_product_form');
            if (!form) return;
            form.reset();
            form.action = @js(route('products.store'));
            form.querySelector('input[name="_method"]')?.remove();
            form.querySelector('input[name="selected_branch_id"]')?.remove();
            form.querySelector('#product-type').value = '';
            form.querySelector('#product-status').value = '';
            form.querySelector('#category_id').value = '';
            form.querySelector('#product-unit').value = '';
            window.Alpine?.$data(form.querySelector('#product-variants'))?.reset();
            const variantToggle = form.querySelector('#product-has-variants');
            variantToggle.checked = false;
            variantToggle.setAttribute('aria-checked', 'false');
            form.querySelector('#product-variants').classList.add('hidden');
            form.querySelector('#product-branch-prices').classList.remove('hidden');
            const pricing = window.Alpine?.$data(form.querySelector('[data-branch-pricing]'));
            if (pricing) pricing.priceRules = [{ id: Date.now(), price: '', branches: ['all'] }];
            form.querySelector('#product-image-preview').removeAttribute('src');
            form.querySelector('#product-image-preview').classList.add('hidden');
            form.querySelector('#product-image-placeholder').classList.remove('hidden');
            window.setProductAvatarEmoji(form, null);
            form.querySelectorAll('[data-picker-option], [data-product-type-option]').forEach(option => {
                option.classList.remove('bg-emerald-50/60');
                option.querySelector('.product-picker-radio')?.classList.remove('!border-emerald-500');
                option.querySelector('.product-picker-radio span')?.classList.remove('!scale-100');
            });
            const submit = document.getElementById('product-create-submit');
            if (submit) submit.disabled = false;
        }

        function populateProductDrawer(product, branchId) {
            resetProductDrawer();
            const form = document.getElementById('add_product_form');
            form.action = product.updateUrl;
            const method = document.createElement('input');
            method.type = 'hidden'; method.name = '_method'; method.value = 'PUT';
            form.appendChild(method);
            if (branchId) {
                const selectedBranch = document.createElement('input');
                selectedBranch.type = 'hidden'; selectedBranch.name = 'selected_branch_id'; selectedBranch.value = branchId;
                form.appendChild(selectedBranch);
            }
            const setValue = (selector, value) => { const field = form.querySelector(selector); if (field) field.value = value ?? ''; };
            setValue('#product-name', product.name);
            setValue('#description_input', product.description);
            setValue('#product-sku', product.sku);
            setValue('#product-barcode', product.barcode);
            setValue('#product-limit', product.limit);
            setValue('#product-handling', product.handling);
            setValue('#product-price', product.price);
            setValue('#category_id', product.categoryId);
            setValue('#product-type', product.tipe);
            setValue('#product-status', product.status);
            const typeOption = [...form.querySelectorAll('[data-product-type-option]')]
                .find(option => String(option.dataset.categoryValue) === String(product.categoryId))
                || [...form.querySelectorAll('[data-product-type-option]')]
                    .find(option => option.dataset.productTipe === product.tipe && option.dataset.productStatus === product.status);
            typeOption?.click();
            setValue('#product-unit', product.unitId);
            form.querySelector(`[data-picker-select="product-unit"][data-picker-value="${product.unitId}"]`)?.click();
            if (!product.imageUrl && product.icon) window.setProductAvatarEmoji(form, { emoji: product.icon, tint: product.iconClass });
            if (product.imageUrl) {
                const preview = form.querySelector('#product-image-preview');
                preview.src = product.imageUrl;
                preview.classList.remove('hidden');
                form.querySelector('#product-image-placeholder').classList.add('hidden');
            }

            const pricing = window.Alpine?.$data(form.querySelector('[data-branch-pricing]'));
            if (pricing) {
                const groups = new Map();
                for (const branch of product.branchPrices || []) {
                    const key = String(branch.price ?? 0);
                    if (!groups.has(key)) groups.set(key, []);
                    groups.get(key).push(String(branch.branchId));
                }
                const allIds = pricing.branches.map(branch => String(branch.id));
                const rules = groups.size
                    ? [...groups].map(([price, ids], index) => ({
                        id: Date.now() + index,
                        price,
                        branches: ids.length === allIds.length && allIds.every(id => ids.includes(id)) ? ['all'] : ids.filter(id => allIds.includes(id))
                    })).filter(rule => rule.branches.length)
                    : [{ id: Date.now(), price: product.price || '', branches: ['all'] }];
                pricing.priceRules = rules.length ? rules : [{ id: Date.now(), price: product.price || '', branches: ['all'] }];
            }

            if ((product.variants || []).length) {
                window.Alpine?.$data(form.querySelector('#product-variants'))?.setVariants(product.variants);
                const toggle = form.querySelector('#product-has-variants');
                toggle.checked = true;
                toggle.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }

        $(document).ready(function() {
            $.fn.dataTable.ext.errMode = 'none';
            // Until the first answer arrives DataTables shows its empty-table row; keep that message invisible so the list never flashes "tidak ditemukan" first.
            $('#products-table').addClass('is-first-load').one('xhr.dt error.dt', function () { $(this).removeClass('is-first-load'); });
            dataTable = $('#products-table').DataTable({
                pageLength: 50,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                processing: true,
                serverSide: true,
                language: {
                    emptyTable: '<div class="py-12 text-center"><div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-gray-100"><i class="ph ph-magnifying-glass text-xl text-gray-400"></i></div><p class="text-sm font-medium text-gray-500">Produk tidak ditemukan</p><p class="mt-1 text-xs text-gray-400">Coba ubah pencarian atau filter</p></div>',
                    zeroRecords: '<div class="py-12 text-center"><div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-gray-100"><i class="ph ph-magnifying-glass text-xl text-gray-400"></i></div><p class="text-sm font-medium text-gray-500">Produk tidak ditemukan</p><p class="mt-1 text-xs text-gray-400">Coba ubah pencarian atau filter</p></div>'
                },
                order: [],
                columnDefs: [{
                    orderable: false,
                    targets: -1
                }],
                drawCallback: function(settings) {
                    var info = this.api().page.info();
                    $('#products-count-display, #products-count-display-mobile').text(formatNumber(info.end - info.start));
                    $('#products-count-total, #products-count-total-mobile').text(formatNumber(info.recordsDisplay));
                    $('#products-load-more').toggleClass('hidden', info.end >= info.recordsDisplay);
                    $('#products-load-more button span').text('Muat ' + formatNumber(Math.min(50, info.recordsDisplay - info.end)) + ' Produk Lagi');
                },
                ajax: {
                    url: "{{ route('products-data') }}",
                    headers: { Accept: 'application/json' },
                    error: function(xhr) {
                        if (xhr.status === 401 || xhr.status === 419 || (xhr.responseURL && xhr.responseURL.includes('/login')) || (xhr.responseText && xhr.responseText.includes('Login ERP'))) {
                            window.location.assign(@js(url('/login')));
                            return;
                        }
                        Swal.fire('Gagal', 'Daftar produk tidak dapat dimuat. Coba muat ulang halaman.', 'error');
                    },
                    data: function(d) {
                        d.searchValue = $('#search').val();
                        d.url = "{{ request()->segment(1) }}";
                        d.branch_filter = $('[data-kt-ecommerce-product-filter="branch"]').val();
                        d.category_filter = $('[data-kt-ecommerce-product-filter="category"]').val();

                        var rawType = $('[data-kt-ecommerce-product-filter="type"]').val();
                        var typeValue = 'all';
                        if (rawType) {
                            try {
                                var parsed = JSON.parse(rawType);
                                typeValue = (Array.isArray(parsed) && parsed.length) ? parsed : 'all';
                            } catch (e) {
                                typeValue = rawType;
                            }
                        }
                        d.type_filter = typeValue;
                    }
                },
                columns: [
                    {
                        data: 'name',
                        name: 'products.name',
                        className: 'p-0 align-top'
                    },
                    {
                        data: 'price',
                        name: 'price',
                        className: 'p-0 align-top text-right'
                    },
                    {
                        data: 'unit_abbreviation',
                        name: 'product_units.abbreviation',
                        className: 'hidden md:table-cell text-right'
                    },
                    {
                        data: 'action',
                        name: 'action',
                        orderable: false,
                        searchable: false,
                        className: 'hidden md:table-cell text-right'
                    },
                ]
            });

            $('#search').on('keyup', function() {
                dataTable.search(this.value).draw();
            });

            // Like the reference, "Muat N Produk Lagi" just reveals the next rows: no "Processing" box, and a second tap
            // while the rows are being fetched is ignored.
            var loadingMoreProducts = false;
            $('#products-load-more button').on('click', function() {
                if (loadingMoreProducts) return;
                loadingMoreProducts = true;
                dataTable.one('draw', function() { loadingMoreProducts = false; });
                dataTable.page.len(dataTable.page.len() + 50).draw();
            });

            $('#products-table').on('click', '.product-detail-row', function(event) {
                if ($(event.target).closest('.editable-price').length) return;
                var detail = $(this).data('product-detail');
                if (detail) window.dispatchEvent(new CustomEvent('product-detail-open', { detail: detail }));
            });

            $('#products-table').on('click', '.product-price-range', function() {
                const detail = $(this).closest('tr').find('.product-detail-row').first().data('product-detail');
                if (detail) window.dispatchEvent(new CustomEvent('product-detail-open', { detail: detail }));
            });

            $('#products-table').on('keydown', '.product-detail-trigger, .product-price-range, .editable-price[role="button"]', function(event) {
                if (event.key !== 'Enter' && event.key !== ' ') return;
                event.preventDefault();
                $(this).trigger('click');
            });
        });

        function reloadDataTable() {
            if (typeof dataTable !== 'undefined') {
                dataTable.ajax.reload(null, false);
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
                        url: `/products/${id}`,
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

            $('#products-table').on('click', '.editable-price', function(event) {
            event.stopPropagation();
            // Only one price editor is open at a time: opening another closes the previous one.
            $('#products-table .price-editor').each(function() { $(this).data('close')(); });
            var $span = $(this);
            var currentValue = $span.data('value');
            var id = $span.data('id');
            var $editor = $('<span class="price-editor inline-flex items-center overflow-hidden rounded-lg bg-emerald-50 ring-1 ring-emerald-500"></span>');
            var $input = $('<input type="text" inputmode="numeric" autocomplete="off" aria-label="Harga baru" class="w-20 md:w-28 bg-transparent px-1.5 py-1 text-right text-sm font-bold text-emerald-900 outline-none">').val(formatPriceInput(currentValue));
            var $save = $('<button type="button" aria-label="Simpan harga" class="flex items-center justify-center bg-emerald-500 px-2 py-1.5 text-white transition-colors hover:bg-emerald-600"><i class="ph-bold ph-check text-xs"></i></button>');
            var $cancel = $('<button type="button" aria-label="Batal ubah harga" class="hidden md:m-1 md:flex h-7 w-7 items-center justify-center rounded-md bg-gray-100 text-gray-500"><i class="ph-bold ph-x text-xs"></i></button>');
            function closeEditor() { $editor.remove(); $span.show(); }
            $editor.data('close', closeEditor);
            function saveEditor() {
                var value = $input.val().replace(/\D/g, '');
                if (value === '') {
                    // Say why nothing happened instead of only refocusing: the cashier would think the button is broken.
                    Swal.fire({ icon: 'warning', title: 'Harga belum diisi', text: 'Isi harga baru, atau tekan X / Esc untuk membatalkan.' })
                        .then(function() { $input.trigger('focus'); });
                    return;
                }
                if (Number(value) !== Number(currentValue)) updatePrice(id, value);
                closeEditor();
            }
            $editor.append($('<span class="pl-2 text-xs font-semibold text-emerald-700">Rp</span>'), $input, $save, $cancel);
            $editor.on('click', function(e) { e.stopPropagation(); });
            // No native text menu (Look Up / Cut / Copy ...) on the price field: the reference has none.
            $input.on('contextmenu', function(e) { e.preventDefault(); });
            $save.on('click', saveEditor);
            $cancel.on('click', closeEditor);
            $input.on('input', function() {
                var el = this;
                var digitsBefore = el.value.slice(0, el.selectionStart).replace(/\D/g, '').length;
                el.value = formatPriceInput(el.value.replace(/\D/g, ''));
                var pos = 0, count = 0;
                while (pos < el.value.length && count < digitsBefore) { if (/\d/.test(el.value.charAt(pos))) count++; pos++; }
                el.setSelectionRange(pos, pos);
            });
            $input.on('keydown', function(e) {
                if (e.key === 'Enter') saveEditor();
                if (e.key === 'Escape') closeEditor();
            });
            $span.hide().after($editor);
            // Like the reference: after the click has finished the field is focused with the caret at the end of the
            // number (nothing selected), so the text cursor is visible straight away.
            window.setTimeout(function() {
                $input.trigger('focus');
                var end = $input.val().length;
                $input[0].setSelectionRange(end, end);
            }, 0);
        });

        function updatePrice(id, price) {
            $.ajax({
                url: `/products/${id}/update-price`,
                // The server drops the fields of a real form PUT, so send POST and let Laravel read _method.
                type: 'POST',
                headers: { Accept: 'application/json' },
                data: {
                    _method: 'PUT',
                    price: price,
                    branch_id: $('[data-kt-ecommerce-product-filter="branch"]').val(),
                    _token: $('meta[name="csrf-token"]').attr('content')
                },
                success: function() {
                    dataTable.ajax.reload(null, false);
                },
                error: function(xhr) {
                    // Say why the price was refused: one fixed text hid expired sessions, branch denials and server errors alike.
                    if (xhr.status === 401 || (xhr.responseURL && xhr.responseURL.includes('/login'))) {
                        window.location.assign(@js(url('/login')));
                        return;
                    }
                    var message = xhr.responseJSON && xhr.responseJSON.message;
                    if (xhr.status === 419) {
                        message = 'Sesi halaman sudah berakhir. Muat ulang halaman, lalu ubah harga lagi.';
                    } else if (xhr.status === 403) {
                        message = 'Akun ini tidak punya akses mengubah harga di cabang yang dipilih.';
                    } else if (!message || xhr.status >= 500) {
                        message = message || 'Tidak bisa memperbarui harga (kode ' + (xhr.status || 'jaringan') + ').';
                    }
                    Swal.fire('Gagal', message, 'error');
                    dataTable.ajax.reload(null, false);
                }
            });
        }

    </script>
@endsection
