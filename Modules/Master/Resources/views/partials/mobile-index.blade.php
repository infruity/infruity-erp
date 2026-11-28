@extends('layouts.erp-tailwind')

@section('title', $pageTitle . ' - Master')
@section('page-title', $pageTitle)
@section('page-breadcrumb')
    <span>Master</span><i class="ph ph-caret-right text-[0.55rem]"></i><span>{{ $pageTitle }}</span>
@endsection

@section('content')
@php
    $visibleRecords = $records instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator ? $records->items() : $records;
@endphp
@if ($routeBase === 'customers')
    @include('master::customer.js-create')
@endif
<x-erp.master-list-style />
<div x-data="masterList(@js($visibleRecords), @js($formFields), @js($routeBase), @js($nameField), @js($subtitleFields), @js($pageTitle), @js($pageMode ?? 'ajax'), @js(request('q', '')), @js(in_array($routeBase, ['supplier', 'branch'], true) ? ['province' => route('ajax.province'), 'city' => route('ajax.city'), 'district' => route('ajax.district'), 'village' => route('ajax.village')] : []), @js($routeBase === 'customers' ? ($customerCreateOpen ?? false) : false), @js($routeBase === 'customers' ? route('customers.index') : ''), @js($routeBase === 'customers' ? route('customers.create') : ''), @js($routeBase === 'customers' && isset($editingCustomer)), @js($routeBase === 'customers' && isset($editingCustomer) ? route('customers.edit', $editingCustomer->id) : ''), @js(($pageMode ?? 'ajax') === 'server' && $records instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator ? ['total' => $records->total(), 'nextPage' => $records->hasMorePages() ? $records->currentPage() + 1 : null] : null))"
     x-init="if (new URLSearchParams(location.search).has('create')) openCreate()"
     x-effect="search; visibleCount = 50"
     @mobile-add-toggle.window="openCreate()"
     @popstate.window="syncCustomerCreateUrl()"
     @customer-edit-closed.window="customerEditOpen = false; $nextTick(() => window.initCustomerForms?.(document))"
     class="flex-1 flex flex-col min-h-0 -mx-4 md:mx-0" data-delete-subject="{{ $emptyLabel ?? $pageTitle }}">
    <x-erp.mobile-search class="md:hidden">
        <x-slot:input><input x-ref="mobileSearch" x-model="search" @keydown.enter.prevent="if (mode === 'server') searchServer()" type="search" placeholder="Cari..." :aria-label="'Cari ' + title.toLowerCase()" class="erp-mobile-search__input"></x-slot:input>
        <x-slot:clear><button type="button" x-show="search" x-cloak @click="search = ''; if (mode === 'server') searchServer(); else $refs.mobileSearch.focus()" aria-label="Hapus pencarian" class="erp-mobile-search__clear"><i class="ph-bold ph-x text-xs" aria-hidden="true"></i></button></x-slot:clear>
        <x-slot:filter><div class="erp-mobile-search__filter erp-mobile-search__filter--idle" title="Filter tidak tersedia" aria-hidden="true"><span class="icon-rounded" style="font-size: 20px;">tune</span></div></x-slot:filter>
    </x-erp.mobile-search>
    <div class="erp-surface bg-white rounded-none lg:rounded-2xl lg:shadow-sm lg:border lg:border-gray-100 flex-1 flex flex-col min-h-0 overflow-hidden relative">
        <div class="hidden md:flex gap-3 items-center p-4 border-b border-gray-100">
            <div class="relative flex-1">
                <i class="ph ph-magnifying-glass absolute left-4 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input x-model="search" @keydown.enter.prevent="if (mode === 'server') searchServer()" type="search" :placeholder="'Cari ' + title.toLowerCase() + '...'" class="w-full h-11 rounded-full border border-gray-100 bg-gray-50/50 pl-11 pr-20 text-[13px] outline-none">
                <button x-show="mode === 'server'" type="button" @click="searchServer()" class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-semibold text-[#0b595b]">Cari</button>
                <button x-show="mode !== 'server' && search" x-cloak type="button" @click="search = ''" class="absolute right-4 top-1/2 -translate-y-1/2 w-7 h-7 rounded-full text-gray-400 hover:text-gray-700 hover:bg-gray-100" aria-label="Bersihkan pencarian"><i class="ph ph-x"></i></button>
            </div>
            @if (check_access($routeBase . '.create'))
            <button type="button" @click="openCreate()" class="flex items-center gap-2 bg-[#0b595b] hover:bg-[#0a4e50] text-white rounded-full h-11 px-5 text-[13px] font-semibold shadow-sm"><i class="ph-bold ph-plus"></i> Tambah {{ $singular }}</button>
            @endif
        </div>
        @if (($pageMode ?? 'ajax') === 'server' && $records instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
            <x-erp.list-count :noun="strtolower($pageTitle)" shown="records.length" total="total" reference />
        @else
            <x-erp.list-count :noun="strtolower($pageTitle)" shown="Math.min(visibleCount, filtered.length)" total="filtered.length" reference />
        @endif
        <div class="mobile-list-edge-fade flex-1 overflow-y-auto overscroll-none pb-20 md:pb-0" @scroll.passive="scrolled = true; clearTimeout(scrollTimer); scrollTimer = setTimeout(() => scrolled = false, 700)">
            <template x-for="record in visible" :key="record.id">
                <div class="border-b border-gray-100">
                    <button type="button" @click="detail = record; detailOpen = true" class="w-full flex items-center gap-3 md:gap-4 px-5 py-3.5 md:py-4 hover:bg-gray-50/50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 text-left transition-colors" :aria-label="'Detail ' + label(record)">
                        <span class="w-9 h-9 md:w-10 md:h-10 rounded-xl border flex items-center justify-center shrink-0 font-bold text-sm" :class="avatarClass(record)" x-text="label(record).slice(0, 2).toUpperCase()"></span>
                        <span class="flex-1 min-w-0 max-md:mr-2"><span class="block text-sm font-semibold text-gray-900 truncate" x-text="label(record)"></span>@if (! empty($subtitleFields))<span class="block text-[11px] {{ ! empty($trailingField ?? null) ? 'font-normal' : 'font-medium' }} text-gray-400 mt-0.5 truncate{{ in_array($routeBase, ['branch', 'kurir'], true) ? ' leading-4' : '' }}" x-text="subtitle(record)"></span>@endif</span>
                        @if (!empty($trailingField ?? null))
                            <span class="mr-1 shrink-0 text-right"><span class="block text-[11px] font-bold text-gray-700" x-text="fieldValue(record, @js($trailingField))"></span><span class="block text-[10px] text-gray-400 mt-0.5">Masa Kerja</span></span>
                        @endif
                    </button>
                </div>
            </template>
            <div x-cloak x-show="filtered.length === 0" class="py-12 text-center border-t border-gray-100"><div class="w-14 h-14 rounded-2xl bg-gray-100 flex items-center justify-center mx-auto mb-3"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-[18px] h-[18px] text-gray-400" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg></div><p class="text-sm text-gray-500 font-medium">{{ $emptyLabel ?? $pageTitle }} tidak ditemukan</p><p class="text-xs text-gray-400 mt-1">Coba ubah pencarian atau filter</p></div>
            @if (($pageMode ?? 'ajax') === 'server' && $records instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                <div x-show="nextPage" x-cloak data-load-more class="px-5 py-4"><x-erp.load-more @click="loadMore()" loading="loadingMore">Muat {{ $loadMoreNoun ?? $pageTitle }} Lagi</x-erp.load-more></div>
            @else
                <div x-cloak x-show="visibleCount < filtered.length" data-load-more class="px-5 py-4"><x-erp.load-more @click="visibleCount += 50">Muat <span x-text="Math.min(50, filtered.length - visibleCount)"></span> {{ $loadMoreNoun ?? $pageTitle }} Lagi</x-erp.load-more></div>
            @endif
        </div>
    </div>
    <template x-teleport="body"><div x-show="drawerOpen" x-cloak data-erp-modal class="fixed inset-0 z-[100] flex flex-col justify-end lg:flex-row lg:justify-end" @keydown.escape.window="closeDrawer()"><div class="absolute inset-0 bg-black/70" @click="closeDrawer()"></div><div x-show="drawerOpen" x-transition:enter="transition ease-out duration-300 transform" x-transition:enter-start="translate-y-full lg:translate-y-0 lg:translate-x-full" x-transition:enter-end="translate-y-0 lg:translate-x-0" x-transition:leave="transition ease-in duration-200 transform" x-transition:leave-start="translate-y-0 lg:translate-x-0" x-transition:leave-end="translate-y-full lg:translate-y-0 lg:translate-x-full" class="relative w-full md:max-w-lg lg:max-w-sm mx-auto lg:mx-0 bg-white shadow-2xl flex flex-col max-h-[90dvh] lg:max-h-full lg:h-full rounded-t-3xl lg:rounded-none overflow-hidden border-t border-gray-100"><div class="flex justify-center pt-3 pb-1 lg:hidden"><div class="w-16 h-1.5 bg-gray-300 rounded-full"></div></div><div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between"><div><h3 class="text-[15px] font-bold text-gray-900" x-text="(editing ? 'Edit ' : 'Tambah ') + '{{ $singular }}'"></h3><p class="text-[12px] text-gray-400 mt-0.5" x-text="editing ? @js($formEditSubtitle ?? ('Perbarui data ' . strtolower($singular))) : @js($formCreateSubtitle ?? ('Isi data ' . strtolower($singular) . ' baru'))"></p></div><button type="button" @click="closeDrawer()" class="w-9 h-9 rounded-full bg-gray-100 text-gray-500 flex items-center justify-center" aria-label="Tutup"><i class="ph-bold ph-x"></i></button></div><form @submit.prevent="save()" class="flex-1 min-h-0 flex flex-col"><div class="relative flex-1 min-h-0 flex flex-col bg-gray-50/60" x-data="{ scrollPos: 0, thumbHeight: 0, isScrolling: false, scrollTimeout: null, updateScroll() { const el = this.$refs.scrollArea; if (!el) return; this.thumbHeight = Math.max(el.clientHeight * (el.clientHeight / el.scrollHeight), 30); const maxScrollTop = el.scrollHeight - el.clientHeight; const maxThumbTop = el.clientHeight - this.thumbHeight - 16; this.scrollPos = maxScrollTop <= 0 ? 0 : (el.scrollTop / maxScrollTop) * maxThumbTop; } }" x-init="$nextTick(() => updateScroll())" @resize.window="updateScroll()"><div x-ref="scrollArea" @scroll="updateScroll(); isScrolling = true; clearTimeout(scrollTimeout); scrollTimeout = setTimeout(() => isScrolling = false, 800)" class="flex-1 overflow-y-auto overscroll-none scrollbar-hide {{ $formBodyClass ?? 'px-5 pb-6 pt-5 flex flex-col gap-5' }}"><template x-for="field in fields" :key="field.key"><div x-show="fieldVisible(field)"><label :for="'master-field-' + field.key" class="text-xs font-semibold text-gray-600 mb-1.5 block"><span x-text="field.label"></span><span x-show="fieldRequired(field)" class="text-red-400"> *</span></label><template x-if="field.type === 'region'"><div class="relative" @click.outside="regionOpen[field.key] = false"><button type="button" :id="'master-field-' + field.key" @click="toggleRegionPicker(field.key, $event.currentTarget)" :disabled="field.key === 'city' ? !form.province : field.key === 'district' ? !form.city : field.key === 'village' ? !form.district : false" :aria-expanded="!!regionOpen[field.key]" class="w-full h-11 bg-white border border-gray-200 rounded-xl px-4 flex items-center justify-between text-sm transition-all focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-400" :class="!form[field.key] ? 'text-gray-400' : 'text-gray-900'"><span x-text="regionNames[field.key] || ('Pilih ' + field.label)"></span><i class="ph-bold ph-caret-down text-gray-400 shrink-0 transition-transform" :class="regionOpen[field.key] ? 'rotate-180' : ''"></i></button><div x-show="regionOpen[field.key]" x-cloak x-transition class="absolute z-30 w-full flex flex-col bg-white border border-gray-200 rounded-lg shadow-lg overflow-hidden" :class="regionDirection[field.key] === 'up' ? 'bottom-full mb-1' : 'mt-1'"><div class="relative border-b border-gray-100 shrink-0"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="w-3.5 h-3.5 absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg><input type="text" :aria-label="'Cari ' + field.label" placeholder="Cari..." x-model="regionSearch[field.key]" @input="searchRegionOptions(field.key, $event.target.value)" @keydown.escape.stop="regionOpen[field.key] = false" class="w-full bg-transparent pl-8 pr-3 py-3 text-xs outline-none focus:bg-gray-50 transition-colors"></div><div class="max-h-32 overflow-y-auto overscroll-contain scrollbar-hide"><template x-for="option in regionOptions[field.key]" :key="option.id"><button type="button" @click="selectRegionOption(field.key, option)" role="option" :aria-selected="String(form[field.key]) === String(option.id)" class="w-full flex items-center gap-3 px-3 py-2.5 border-b border-gray-100 text-left hover:bg-gray-50 transition-colors last:border-b-0"><span class="w-4 h-4 rounded-full border-2 border-gray-300 flex items-center justify-center shrink-0 transition-colors" :class="String(form[field.key]) === String(option.id) ? '!border-emerald-500' : ''"><span class="w-2 h-2 rounded-full bg-emerald-500 transition-transform duration-200" :class="String(form[field.key]) === String(option.id) ? 'scale-100' : 'scale-0'"></span></span><span class="text-xs" :class="String(form[field.key]) === String(option.id) ? 'font-bold text-gray-900' : 'font-medium text-gray-700'" x-text="option.name"></span></button></template><div x-show="regionLoaded[field.key] && regionOptions[field.key].length === 0" class="text-center py-4 text-xs text-gray-400">Wilayah tidak ditemukan</div></div></div></div></template><template x-if="field.type === 'select' && field.presentation === 'picker'">
<div class="relative" @click.outside="fieldPickerOpen[field.key] = false" @keydown.escape.stop="fieldPickerOpen[field.key] = false">
    <button type="button" :id="'master-field-' + field.key" @click="fieldPickerOpen[field.key] = !fieldPickerOpen[field.key]; if (fieldPickerOpen[field.key]) fieldPickerSearch[field.key] = ''" :aria-expanded="!!fieldPickerOpen[field.key]" aria-haspopup="listbox" class="w-full h-11 bg-white border border-gray-200 rounded-xl px-4 flex items-center justify-between text-sm text-left transition-all focus:border-emerald-500 focus:ring-1 focus:ring-emerald-500" :class="selectedFieldOption(field) ? 'text-gray-900' : 'text-gray-400'">
        <span class="truncate" x-text="selectedFieldOption(field)?.label || field.placeholder || ('Pilih ' + field.label)"></span>
        <i class="ph-bold ph-caret-down text-gray-400 shrink-0 transition-transform" :class="fieldPickerOpen[field.key] ? 'rotate-180' : ''" aria-hidden="true"></i>
    </button>
    <div x-show="fieldPickerOpen[field.key]" x-cloak x-transition class="absolute z-30 mt-1 w-full overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xl" :class="field.searchable ? '' : 'py-1'">
        <template x-if="field.searchable">
            <label class="relative block border-b border-gray-100">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-gray-400" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                <input type="text" x-model="fieldPickerSearch[field.key]" placeholder="Cari..." :aria-label="'Cari ' + field.label.toLowerCase()" class="w-full border-0 bg-transparent py-3 pl-8 pr-3 text-xs outline-none transition-colors focus:bg-gray-50">
            </label>
        </template>
        <div role="listbox" :aria-label="field.label" class="overflow-y-auto overscroll-none scrollbar-hide" :class="field.searchable ? 'max-h-32' : ''">
            <template x-for="option in filteredFieldOptions(field)" :key="option.value">
                <button type="button" role="option" @click="selectFieldOption(field, option)" :aria-selected="String(form[field.key]) === String(option.value)" class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-gray-50" :class="field.searchable ? 'border-b border-gray-100 last:border-b-0' : ''">
                    <span class="flex h-4 w-4 shrink-0 items-center justify-center rounded-full border-2 transition-colors" :class="String(form[field.key]) === String(option.value) ? 'border-emerald-500' : 'border-gray-300'"><span class="h-2 w-2 rounded-full bg-emerald-500 transition-transform" :class="String(form[field.key]) === String(option.value) ? 'scale-100' : 'scale-0'"></span></span>
                    <span class="text-xs" :class="String(form[field.key]) === String(option.value) ? 'font-bold text-gray-900' : 'font-medium text-gray-700'" x-text="option.label"></span>
                </button>
            </template>
            <p x-show="filteredFieldOptions(field).length === 0" x-cloak class="px-3 py-4 text-center text-xs text-gray-400">Tidak ditemukan</p>
        </div>
    </div>
</div>
</template>
<template x-if="field.type === 'select' && field.presentation !== 'picker'">
<select :id="'master-field-' + field.key" x-model="form[field.key]" :required="fieldRequired(field)" class="w-full h-11 bg-white border border-gray-200 rounded-xl px-4 text-sm outline-none focus:border-emerald-500"><option value="" x-text="field.placeholder || ('Pilih ' + field.label)"></option><template x-for="option in field.options" :key="option.value"><option :value="option.value" x-text="option.label"></option></template></select>
</template><template x-if="field.type === 'textarea'"><textarea :id="'master-field-' + field.key" x-model="form[field.key]" :required="fieldRequired(field)" :placeholder="field.placeholder || ''" rows="3" class="w-full bg-white border border-gray-200 rounded-xl px-4 py-3 text-sm outline-none focus:border-emerald-500"></textarea></template><template x-if="!['select', 'textarea', 'region'].includes(field.type)"><input :id="'master-field-' + field.key" x-model="form[field.key]" :type="field.type || 'text'" :inputmode="field.type === 'tel' ? 'numeric' : null" @keydown="if (field.type === 'tel' && $event.key.length === 1 && !/\d/.test($event.key) && !$event.ctrlKey && !$event.metaKey) $event.preventDefault()" @input="if (field.type === 'tel') form[field.key] = String(form[field.key] ?? '').replace(/\D/g, '')" :required="fieldRequired(field)" :placeholder="field.placeholder || ('Masukkan ' + field.label.toLowerCase())" class="w-full h-11 bg-white border border-gray-200 rounded-xl px-4 text-sm outline-none focus:border-emerald-500"></template></div></template><p x-show="error" x-text="error" role="alert" class="text-xs text-red-600"></p></div><div class="pointer-events-none absolute right-1 top-0 h-full w-1.5 py-2"><div class="w-full rounded-full bg-gray-400/50 transition-opacity duration-300 ease-in-out" :style="`height: ${thumbHeight}px; transform: translateY(${scrollPos}px);`" :class="isScrolling ? 'opacity-100' : 'opacity-0'"></div></div></div><div class="px-5 pt-4 pb-[calc(1rem+env(safe-area-inset-bottom))] border-t border-gray-100 flex items-center gap-3"><button type="button" @click="closeDrawer()" class="flex-1 h-11 rounded-xl border border-gray-200 text-sm font-semibold text-gray-600">Batal</button><button type="submit" :disabled="saving{{ $routeBase === 'supplier' ? ' || formIncomplete' : '' }}" class="flex-1 h-11 rounded-xl bg-[#0b595b] text-white text-sm font-semibold disabled:opacity-50{{ $routeBase === 'supplier' ? ' disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-400 disabled:opacity-100' : '' }}" x-text="saving ? 'Menyimpan...' : (editing ? 'Simpan Perubahan' : 'Tambah {{ $singular }}')"></button></div></form></div></div></template>
    <template x-teleport="body">
        <div x-show="detailOpen" x-cloak data-erp-modal role="dialog" aria-modal="true" aria-label="{{ $detailTitle ?? 'Detail ' . $singular }}" class="fixed inset-0 z-[110] flex items-center justify-center px-4" @keydown.escape.window="detailOpen = false">
            <div x-show="detailOpen" x-transition:enter="transition-opacity duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition-opacity duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0" class="absolute inset-0 bg-black/60" @click="detailOpen = false"></div>
            <div x-show="detailOpen" x-transition:enter="transition-all duration-300" x-transition:enter-start="opacity-0 scale-95 translate-y-4" x-transition:enter-end="opacity-100 scale-100 translate-y-0" x-transition:leave="transition-all duration-200 ease-in" x-transition:leave-start="opacity-100 scale-100 translate-y-0" x-transition:leave-end="opacity-0 scale-95 translate-y-2" class="relative bg-white w-full max-w-sm max-h-[calc(100dvh-2rem)] rounded-2xl shadow-xl overflow-hidden flex flex-col">
                <div class="flex shrink-0 items-center justify-between px-6 pt-6 pb-4"><h3 class="text-lg font-bold text-gray-800">{{ $detailTitle ?? 'Detail ' . $singular }}</h3><button type="button" @click="detailOpen = false" class="w-8 h-8 rounded-full bg-gray-100 text-gray-500 flex items-center justify-center" aria-label="Tutup"><i class="ph-bold ph-x"></i></button></div>
                <template x-if="detail">
                    @if ($routeBase === 'supplier')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-storefront text-lg"></i></div><div><div class="font-bold text-gray-800" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Pemasok</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-user text-lg"></i></div><div><div class="font-bold text-gray-800" x-text="detail.pic_name || '-'"></div><div class="text-[11px] text-gray-400 font-medium">Kontak PIC</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-phone text-lg"></i></div>
                                <div class="min-w-0">
                                    <a :href="detail.pic_whatsapp ? 'https://wa.me/' + String(detail.pic_whatsapp).replace(/\D/g, '').replace(/^0/, '62') : '#'" :target="detail.pic_whatsapp ? '_blank' : '_self'" rel="noopener noreferrer"
                                        :class="detail.pic_whatsapp ? 'text-emerald-600 hover:text-emerald-700 border-b border-dashed border-emerald-400 hover:border-emerald-600 cursor-pointer' : 'text-gray-800 border-none pointer-events-none'"
                                        class="text-sm font-bold pb-0.5 inline-flex items-center gap-1.5 transition-colors"><span x-text="detail.pic_whatsapp || '-'"></span><i x-show="detail.pic_whatsapp" class="ph-bold ph-arrow-up-right text-xs"></i></a>
                                    <div class="text-[11px] text-gray-400 font-medium" x-text="detail.pic_whatsapp ? 'Nomor WhatsApp (Klik untuk Chat)' : 'Nomor WhatsApp'"></div>
                                </div>
                            </div>
                            <div x-show="detail.address && detail.address.trim() !== '' && detail.address !== '-'" class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-map-pin text-lg"></i></div>
                                <div class="min-w-0">
                                    <a :href="'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(detail.address || '')" target="_blank" rel="noopener noreferrer"
                                        class="text-sm font-bold text-blue-600 hover:text-blue-700 border-b border-dashed border-blue-400 hover:border-blue-600 pb-0.5 inline-flex items-center gap-1.5 transition-colors truncate max-w-full cursor-pointer"><span class="truncate" x-text="detail.address"></span><i class="ph-bold ph-arrow-up-right text-xs shrink-0"></i></a>
                                    <div class="text-[11px] text-gray-400 font-medium">Alamat Pemasok (Klik untuk Buka Google Maps)</div>
                                </div>
                            </div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @elseif ($routeBase === 'customers')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-4 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-user text-lg"></i></div><div><div class="font-bold text-gray-800" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Pelanggan</div></div></div>
                            <div x-show="ageLabel(detail.birth_of_date)" class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-calendar-blank text-lg"></i></div><div><div class="font-bold text-gray-800" x-text="ageLabel(detail.birth_of_date)"></div><div class="text-[11px] text-gray-400 font-medium">Usia Pelanggan</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-phone text-lg"></i></div>
                                <div class="min-w-0">
                                    <a :href="detail.whatsapp ? 'https://wa.me/' + String(detail.whatsapp).replace(/\D/g, '').replace(/^0/, '62') : '#'" :target="detail.whatsapp ? '_blank' : '_self'" rel="noopener noreferrer"
                                        :class="detail.whatsapp ? 'text-emerald-600 hover:text-emerald-700 border-b border-dashed border-emerald-400 hover:border-emerald-600 cursor-pointer' : 'text-gray-700 cursor-default'"
                                        class="text-sm font-bold pb-0.5 inline-flex items-center gap-1.5 transition-colors"><span x-text="detail.whatsapp || '-'"></span><i x-show="detail.whatsapp" class="ph-bold ph-arrow-up-right text-xs"></i></a>
                                    <div class="text-[11px] text-gray-400 font-medium" x-text="detail.whatsapp ? 'Nomor WhatsApp (Klik untuk Chat)' : 'Nomor WhatsApp'"></div>
                                </div>
                            </div>
                            <div x-show="detail.address || detail.city_name" class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-map-pin text-lg"></i></div>
                                <div class="min-w-0">
                                    <a :href="'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(detail.address || detail.city_name || '')" target="_blank" rel="noopener noreferrer"
                                        class="text-sm font-bold text-blue-600 hover:text-blue-700 border-b border-dashed border-blue-400 hover:border-blue-600 pb-0.5 inline-flex items-center gap-1.5 transition-colors truncate max-w-full cursor-pointer"><span class="truncate" x-text="detail.address || detail.city_name"></span><i class="ph-bold ph-arrow-up-right text-xs shrink-0"></i></a>
                                    <div class="text-[11px] text-gray-400 font-medium">Lokasi Domisili (Klik untuk Buka Google Maps)</div>
                                </div>
                            </div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @elseif ($routeBase === 'branch')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-storefront text-lg"></i></div><div class="min-w-0 flex-1"><div class="font-bold text-gray-800 break-words" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Lengkap Cabang</div></div></div>
                            <div x-show="detail.address && detail.address.trim() !== '' && detail.address !== '-'" class="flex gap-3 items-start"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-map-pin text-lg"></i></div>
                                <div class="min-w-0 flex-1">
                                    <template x-if="detail.map_link && detail.map_link.trim() !== ''">
                                        <div>
                                            <a :href="detail.map_link" target="_blank" rel="noopener noreferrer" class="text-sm font-bold text-blue-600 hover:text-blue-700 border-b border-dashed border-blue-400 hover:border-blue-600 pb-0.5 inline-flex max-w-full items-center gap-1 transition-colors cursor-pointer"><span class="truncate" x-text="detail.address"></span><i class="ph-bold ph-arrow-up-right text-xs shrink-0"></i></a>
                                            <div class="text-[11px] text-gray-400 font-medium mt-0.5">Alamat Cabang (Klik untuk Buka Google Maps)</div>
                                        </div>
                                    </template>
                                    <template x-if="!detail.map_link || detail.map_link.trim() === ''">
                                        <div><div class="text-sm font-bold text-gray-800 leading-snug break-words" x-text="detail.address"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5">Alamat Cabang</div></div>
                                    </template>
                                </div>
                            </div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @elseif ($routeBase === 'position')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-briefcase text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Jabatan</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @elseif ($routeBase === 'staff')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-user text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Karyawan</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-briefcase text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="detail.position_label || '-'"></div><div class="text-[11px] text-gray-400 font-medium">Jabatan</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-calendar-star text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="detail.date_in ? formatDetailDate(detail.date_in).replace(/,.*$/, '') : '-'"></div><div class="text-[11px] text-gray-400 font-medium">Tanggal Masuk</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-timer text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="detail.tenure_label || '-'"></div><div class="text-[11px] text-gray-400 font-medium">Masa Kerja</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-storefront text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="detail.branch_label || '-'"></div><div class="text-[11px] text-gray-400 font-medium">Cabang</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @elseif ($routeBase === 'payment-method')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-wallet text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Metode</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @elseif ($routeBase === 'kurir')
                        <div class="min-h-0 overflow-y-auto px-6 pb-8 pt-4 flex flex-col gap-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-truck text-lg"></i></div><div class="min-w-0"><div class="font-bold text-gray-800 break-words" x-text="label(detail)"></div><div class="text-[11px] text-gray-400 font-medium">Nama Kurir</div></div></div>
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 text-[#0b595b] border border-emerald-200/80 flex items-center justify-center shrink-0 shadow-2xs"><i class="ph-duotone ph-clock text-lg"></i></div>
                                <div class="min-w-0"><div class="text-xs font-bold text-gray-800 leading-snug" x-text="detail.updated_by_name || 'Administrator'"></div><div class="text-[11px] text-gray-400 font-medium mt-0.5" x-text="'Memperbarui pada ' + formatDetailDate(detail.updated_at || detail.created_at)"></div></div>
                            </div>
                        </div>
                    @else
                        <div class="min-h-0 overflow-y-auto px-6 pb-6 space-y-5 text-sm break-words">
                            <div class="flex gap-3 items-center"><div class="w-10 h-10 rounded-xl bg-emerald-50 border border-emerald-100 text-emerald-700 flex items-center justify-center shrink-0"><i class="ph ph-storefront text-xl"></i></div><div><div class="font-bold text-gray-800" x-text="label(detail)"></div><div class="text-[11px] text-gray-400" x-text="fields.find(field => field.key === nameKey)?.label || 'Nama'"></div></div></div>
                            <template x-for="field in fields.filter(field => field.key !== nameKey)" :key="field.key">
                                <div x-show="fieldValue(detail, field.key)" class="flex gap-3 items-center">
                                    <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0"><i class="ph text-lg" :class="detailIcon(field.key)"></i></div>
                                    <div class="min-w-0 flex-1">
                                        <template x-if="fieldHref(field, fieldValue(detail, field.key))"><a :href="fieldHref(field, fieldValue(detail, field.key))" target="_blank" rel="noopener noreferrer" class="block font-semibold text-emerald-700 break-words hover:underline" x-text="displayField(field, fieldValue(detail, field.key), detail)"></a></template>
                                        <template x-if="!fieldHref(field, fieldValue(detail, field.key))"><div class="font-semibold text-gray-700 break-words" x-text="displayField(field, fieldValue(detail, field.key), detail)"></div></template>
                                        <div class="text-[11px] text-gray-400" x-text="field.label"></div>
                                    </div>
                                </div>
                            </template>
                            <div x-show="detail.updated_at" class="flex gap-3 items-center">
                                <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0"><i class="ph ph-clock text-lg"></i></div>
                                <div><div class="font-semibold text-gray-700" x-text="detail.updated_by_name || 'Terakhir diperbarui'"></div><div class="text-[11px] text-gray-400" x-text="formatUpdatedAt(detail.updated_at)"></div></div>
                            </div>
                        </div>
                    @endif
                </template>
                <div class="flex shrink-0 border-t border-gray-100">
                    @if (check_access($routeBase . '.edit'))
                        <button type="button" @click="editDetail()" class="flex flex-1 items-center justify-center gap-2 py-4 text-sm font-semibold text-[#0b595b] transition-colors hover:bg-emerald-50"><i class="ph-bold ph-pencil-simple"></i> Edit</button>
                    @endif
                    @if (check_access($routeBase . '.destroy'))
                        <div class="w-px bg-gray-100"></div><button type="button" @click="deleteDetail()" class="flex flex-1 items-center justify-center gap-2 py-4 text-sm font-semibold text-red-500 transition-colors hover:bg-red-50"><i class="ph-bold ph-trash"></i> Hapus</button>
                    @endif
                    @unless (check_access($routeBase . '.edit') || check_access($routeBase . '.destroy'))
                        <button type="button" @click="detailOpen = false" class="flex w-full items-center justify-center py-4 text-sm font-semibold text-gray-600">Tutup</button>
                    @endunless
                </div>
            </div>
        </div>
    </template>
    @if ($routeBase === 'customers' && (isset($editingCustomer) || check_access('customers.edit')))
        {{-- Filled by setCustomerEditHtml(), never by x-html: x-html starts the injected form inside its own effect, so every
             value the form's components read (the picked birth date) made it re-render the form from scratch. On
             /customers/{id}/edit the server renders that customer's form here, and the next one opened replaces it. --}}
        <div x-ref="customerEditHost">@if (isset($editingCustomer))@include('master::customer.edit-overlay', ['data' => $editingCustomer])@endif</div>
        <div x-show="customerEditLoading && customerEditOpen" x-cloak data-erp-modal role="dialog" aria-modal="true" aria-label="Memuat edit pelanggan" class="fixed inset-0 z-[120] flex flex-col justify-end lg:flex-row lg:justify-end">
            <div class="absolute inset-0 bg-black/70"></div>
            <div class="relative z-10 w-full md:max-w-lg lg:max-w-sm mx-auto lg:mx-0 bg-white shadow-2xl flex items-center justify-center min-h-40 rounded-t-3xl lg:rounded-none"><span class="text-sm font-medium text-gray-500">Memuat data pelanggan...</span></div>
        </div>
    @endif
    @if ($routeBase === 'staff' && check_access('staff.create'))
        @include('master::staff.create-overlay')
    @endif
    @if ($routeBase === 'staff' && check_access('staff.edit'))
        @include('master::staff.edit-overlay', [
            'data' => $editingStaff ?? null,
            'initialOpen' => $initialEditOpen ?? false,
            'returnUrl' => $initialEditReturnUrl ?? route('staff.index'),
        ])
    @endif
    @if ($routeBase === 'customers' && check_access('customers.create'))
        <template x-if="!customerEditOpen">
            @include('master::customer.create-overlay')
        </template>
    @endif
</div>
@endsection

@push('scripts')
<script>
function masterList(records, fields, routeBase, nameKey, subtitleFields, title, mode, initialSearch = '', regionEndpoints = {}, initialCreateOpen = false, createIndexUrl = '', createPageUrl = '', initialEditOpen = false, initialEditUrl = '', pagination = null) {
    return {
        records, fields, routeBase, nameKey, subtitleFields, title, mode, regionEndpoints, createIndexUrl, createPageUrl,
        search: initialSearch, visibleCount: 50, scrolled: false, scrollTimer: null,
        total: pagination?.total ?? records.length, nextPage: pagination?.nextPage ?? null, loadingMore: false,
        drawerOpen: false, editing: null, detail: null, detailOpen: false, saving: false, error: '', form: {}, fieldPickerOpen: {}, fieldPickerSearch: {},
        customerCreateOpen: initialCreateOpen,
        createReturnUrl: initialCreateOpen ? createIndexUrl : `${window.location.pathname}${window.location.search}`,
        customerEditOpen: initialEditOpen,
        customerEditPageUrl: initialEditUrl,
        customerEditReturnUrl: initialEditOpen ? createIndexUrl : `${window.location.pathname}${window.location.search}`,
        customerEditLoading: false, customerEditRequestId: 0,
        regionNames: {}, regionSearch: {}, regionOptions: {}, regionOpen: {}, regionDirection: {}, regionLoaded: {}, regionRequestId: {},
        get filtered() { if (this.mode === 'server') return this.records; const q = this.search.trim().toLocaleLowerCase('id'); return this.records.filter(record => Object.values(record).some(value => String(value ?? '').toLocaleLowerCase('id').includes(q))); },
        get visible() { return this.mode === 'server' ? this.filtered : this.filtered.slice(0, this.visibleCount); },
        label(record) { return String(record[this.nameKey] || record.name || ''); },
        avatarClass(record) { return ErpTone.className(this.label(record)); },
        subtitle(record) { if (this.routeBase === 'branch') return record.address || 'Alamat belum diinput'; return this.subtitleFields.map(key => { const value = key.split('.').reduce((v, part) => v?.[part], record); const option = (this.fields.find(field => field.key === key)?.options || []).find(item => String(item.value) === String(value)); return option ? option.label : value; }).filter(Boolean).join(' • ') || (this.subtitleFields.length ? '' : (record.code || '')); },
        fieldVisible(field) { return !field.visibleWhen || String(this.form[field.visibleWhen.key]) === String(field.visibleWhen.value); },
        fieldRequired(field) { return !!field.required || (!!field.requiredWhen && String(this.form[field.requiredWhen.key]) === String(field.requiredWhen.value)); },
        resetFieldPickerState() { this.fieldPickerOpen = {}; this.fieldPickerSearch = {}; },
        selectedFieldOption(field) { return (field.options || []).find(option => String(option.value) === String(this.form[field.key] ?? '')); },
        filteredFieldOptions(field) {
            const query = String(this.fieldPickerSearch[field.key] || '').trim().toLocaleLowerCase('id');
            return (field.options || []).filter(option => !query || String(option.label).toLocaleLowerCase('id').includes(query));
        },
        selectFieldOption(field, option) {
            this.form[field.key] = option.value;
            this.fieldPickerOpen[field.key] = false;
            this.fieldPickerSearch[field.key] = '';
            this.error = '';
        },
        get formIncomplete() { return this.fields.some(field => this.fieldVisible(field) && this.fieldRequired(field) && (this.form[field.key] === null || this.form[field.key] === undefined || String(this.form[field.key]).trim() === '')); },
        validateRequiredPickers() {
            const field = this.fields.find(item => item.presentation === 'picker' && this.fieldRequired(item) && (this.form[item.key] === null || this.form[item.key] === undefined || String(this.form[item.key]).trim() === ''));
            if (!field) return true;
            this.fieldPickerOpen[field.key] = true;
            this.error = `${field.label} wajib dipilih.`;
            return false;
        },
        fieldValue(record, key) { return key.split('.').reduce((value, part) => value?.[part], record); },
        displayField(field, value, record = {}) {
            if (field.type === 'select') return field.options?.find(option => String(option.value) === String(value))?.label || value;
            if (field.type === 'region') return record[`${field.key}_name`] || value;
            return value;
        },
        regionParent(key) { return ({ city: 'province', district: 'city', village: 'district' })[key] || ''; },
        regionChildren(key) { return ({ province: ['city', 'district', 'village'], city: ['district', 'village'], district: ['village'] })[key] || []; },
        resetRegionPickerState(record = null) {
            const keys = ['province', 'city', 'district', 'village'];
            this.regionNames = Object.fromEntries(keys.map(key => [key, record?.[`${key}_name`] || '']));
            this.regionSearch = Object.fromEntries(keys.map(key => [key, '']));
            this.regionOptions = Object.fromEntries(keys.map(key => [key, []]));
            this.regionOpen = Object.fromEntries(keys.map(key => [key, false]));
            this.regionDirection = Object.fromEntries(keys.map(key => [key, 'down']));
            this.regionLoaded = Object.fromEntries(keys.map(key => [key, false]));
            this.regionRequestId = Object.fromEntries(keys.map(key => [key, (this.regionRequestId[key] || 0) + 1]));
        },
        resetRegionDescendants(key) {
            for (const child of this.regionChildren(key)) {
                this.form[child] = '';
                this.regionNames[child] = '';
                this.regionSearch[child] = '';
                this.regionOptions[child] = [];
                this.regionLoaded[child] = false;
                this.regionOpen[child] = false;
                this.regionRequestId[child] = (this.regionRequestId[child] || 0) + 1;
            }
        },
        toggleRegionPicker(key, trigger) {
            const parent = this.regionParent(key);
            if (parent && !this.form[parent]) return;
            this.regionOpen[key] = !this.regionOpen[key];
            if (!this.regionOpen[key]) return;
            this.regionSearch[key] = '';
            const rect = trigger.getBoundingClientRect();
            this.regionDirection[key] = window.innerHeight - rect.bottom < 250 && rect.top > 250 ? 'up' : 'down';
            this.searchRegionOptions(key, '');
        },
        async searchRegionOptions(key, query = '') {
            const endpoint = this.regionEndpoints[key];
            const parent = this.regionParent(key);
            const parentId = parent ? this.form[parent] : '';
            if (!endpoint || (parent && !parentId)) return;
            this.regionSearch[key] = query;
            this.regionOpen[key] = true;
            const requestId = (this.regionRequestId[key] || 0) + 1;
            this.regionRequestId[key] = requestId;
            this.regionLoaded[key] = false;
            const params = new URLSearchParams({ search: query.trim() });
            if (key === 'city') params.set('province_id', parentId);
            if (key === 'district') params.set('city_id', parentId);
            if (key === 'village') params.set('district_id', parentId);
            try {
                const response = await fetch(`${endpoint}?${params}`, { headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('Gagal memuat wilayah.');
                const rows = await response.json();
                if (requestId !== this.regionRequestId[key] || query !== this.regionSearch[key] || parentId !== (parent ? this.form[parent] : '')) return;
                this.regionOptions[key] = rows;
                this.regionLoaded[key] = true;
            } catch (error) {
                if (requestId !== this.regionRequestId[key]) return;
                this.regionOptions[key] = [];
                this.regionLoaded[key] = true;
                this.error = error.message || 'Gagal memuat wilayah.';
            }
        },
        selectRegionOption(key, option) {
            this.form[key] = option.id;
            this.regionNames[key] = option.name;
            this.regionOpen[key] = false;
            this.regionSearch[key] = '';
            this.error = '';
            this.resetRegionDescendants(key);
        },
        detailIcon(key) {
            if (['pic_whatsapp', 'whatsapp', 'contact', 'phone'].includes(key)) return 'ph-phone';
            if (key === 'address') return 'ph-map-pin';
            if (key === 'email') return 'ph-envelope';
            if (key === 'description') return 'ph-note';
            return 'ph-info';
        },
        ageLabel(value) {
            if (!value) return '';
            const born = new Date(String(value).replace(' ', 'T'));
            if (Number.isNaN(born.getTime())) return '';
            const now = new Date();
            let age = now.getFullYear() - born.getFullYear();
            if (now.getMonth() < born.getMonth() || (now.getMonth() === born.getMonth() && now.getDate() < born.getDate())) age--;
            return age > 0 ? age + ' Tahun' : '';
        },
        formatDetailDate(value) {
            const date = value ? new Date(String(value).replace(' ', 'T')) : new Date();
            if (Number.isNaN(date.getTime())) return '-';
            const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
            const pad = number => String(number).padStart(2, '0');
            return `${pad(date.getDate())} ${months[date.getMonth()]} ${date.getFullYear()}, ${pad(date.getHours())}:${pad(date.getMinutes())}`;
        },
        formatUpdatedAt(value) {
            const date = new Date(String(value).replace(' ', 'T'));
            return Number.isNaN(date.getTime()) ? '' : 'Memperbarui pada ' + new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(date);
        },
        fieldHref(field, value) {
            if (!value) return '';
            if (['pic_whatsapp', 'whatsapp', 'contact', 'phone'].includes(field.key)) return 'https://wa.me/' + String(value).replace(/\D/g, '').replace(/^0/, '62');
            if (field.key === 'address') return 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(value);
            if (field.key === 'email') return 'mailto:' + value;
            return '';
        },
        editDetail() { const record = this.detail; this.detailOpen = false; if (record) this.openEdit(record); },
        deleteDetail() { const record = this.detail; this.detailOpen = false; if (record) this.confirmDelete(record); },
        async loadMore() {
            if (this.mode !== 'server' || !this.nextPage || this.loadingMore) return;
            this.loadingMore = true;
            try {
                const params = new URLSearchParams({ page: this.nextPage });
                const query = new URLSearchParams(window.location.search).get('q');
                if (query) params.set('q', query);
                const response = await fetch(`/${this.routeBase}?${params}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                const page = await response.json();
                const known = new Set(this.records.map(record => String(record.id)));
                this.records = this.records.concat((page.data || []).filter(record => !known.has(String(record.id))));
                this.total = page.total ?? this.total;
                this.nextPage = page.next_page ?? null;
            } catch (error) {
                window.Swal?.fire?.('Gagal', `Data ${this.title.toLowerCase()} tidak dapat dimuat. Coba lagi.`, 'error');
            } finally {
                this.loadingMore = false;
            }
        },
        searchServer() { const query = this.search.trim(); window.location.href = query ? `/${this.routeBase}?q=${encodeURIComponent(query)}` : `/${this.routeBase}`; },
        openCreate() {
            if (this.routeBase === 'staff') {
                window.dispatchEvent(new CustomEvent('staff-create-open'));
                return;
            }
            if (this.routeBase === 'customers') {
                if (!this.customerCreateOpen) this.createReturnUrl = `${window.location.pathname}${window.location.search}`;
                if (window.location.pathname !== new URL(this.createPageUrl, window.location.origin).pathname) {
                    window.history.pushState({}, '', this.createPageUrl);
                }
                this.customerCreateOpen = true;
                this.error = '';
                return;
            }
            if (this.mode !== 'ajax') { window.location.href = `/${this.routeBase}/create`; return; }
            this.editing = null;
            this.form = Object.fromEntries(this.fields.map(field => [field.key, field.default ?? '']));
            this.resetFieldPickerState();
            this.resetRegionPickerState();
            this.error = '';
            this.drawerOpen = true;
        },
        closeCustomerCreate() {
            this.customerCreateOpen = false;
            if (this.routeBase === 'customers' && window.location.pathname === new URL(this.createPageUrl, window.location.origin).pathname) {
                window.history.replaceState({}, '', this.createReturnUrl || this.createIndexUrl);
            }
        },
        closeDrawer() {
            this.drawerOpen = false;
            this.resetFieldPickerState();
            if (this.routeBase !== 'branch') return;
            const url = new URL(window.location.href);
            if (!url.searchParams.has('create')) return;
            url.searchParams.delete('create');
            window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
        },
        syncCustomerCreateUrl() {
            if (this.routeBase !== 'customers') return;
            const currentPath = window.location.pathname;
            const createPath = new URL(this.createPageUrl, window.location.origin).pathname;
            this.customerCreateOpen = currentPath === createPath;
            if (!this.customerCreateOpen) this.createReturnUrl = `${currentPath}${window.location.search}`;

            const editPath = this.customerEditPageUrl ? new URL(this.customerEditPageUrl, window.location.origin).pathname : '';
            this.customerEditOpen = !!editPath && currentPath === editPath;
            if (!this.customerEditOpen) {
                if (this.customerEditLoading) {
                    this.customerEditRequestId++;
                    this.customerEditLoading = false;
                }
                this.$nextTick(() => window.initCustomerForms?.(document));
            }
        },
        openEdit(record) {
            if (this.routeBase === 'staff') {
                window.dispatchEvent(new CustomEvent('staff-edit-open', { detail: record }));
                return;
            }
            if (this.routeBase === 'customers') { this.openCustomerEdit(record); return; }
            if (this.mode !== 'ajax') { window.location.href = `/${this.routeBase}/${record.id}/edit`; return; }
            this.editing = record.id;
            this.form = Object.fromEntries(this.fields.map(field => [field.key, record[field.key] ?? '']));
            this.resetFieldPickerState();
            this.resetRegionPickerState(record);
            this.error = '';
            this.drawerOpen = true;
        },
        // Replacing the host's content also removes the previous form; Alpine starts the new one outside any effect.
        setCustomerEditHtml(html) {
            this.$refs.customerEditHost.innerHTML = html;
        },
        async openCustomerEdit(record) {
            const baseUrl = this.createIndexUrl.replace(/\/$/, '');
            const editUrl = `${baseUrl}/${encodeURIComponent(record.id)}/edit`;
            const editPath = new URL(editUrl, window.location.origin).pathname;
            this.customerEditReturnUrl = `${window.location.pathname}${window.location.search}`;
            this.customerEditPageUrl = editUrl;
            this.setCustomerEditHtml('');
            this.customerEditOpen = true;
            this.customerEditLoading = true;
            const requestId = ++this.customerEditRequestId;
            window.history.pushState({ customerEditReturn: this.customerEditReturnUrl }, '', editUrl);

            try {
                const response = await fetch(`${editUrl}?overlay=1`, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok || response.redirected) throw new Error('Form edit pelanggan gagal dimuat.');
                const html = await response.text();
                if (requestId !== this.customerEditRequestId || window.location.pathname !== editPath) return;
                this.setCustomerEditHtml(html);
                this.$nextTick(() => window.initCustomerForms?.(document));
            } catch (error) {
                if (requestId !== this.customerEditRequestId) return;
                this.customerEditOpen = false;
                window.history.replaceState({}, '', this.customerEditReturnUrl || this.createIndexUrl);
                if (window.Swal?.fire) window.Swal.fire({ icon: 'error', title: 'Gagal', text: error.message });
            } finally {
                if (requestId === this.customerEditRequestId) this.customerEditLoading = false;
            }
        },
        async save() {
            if (this.saving || !this.validateRequiredPickers()) return;
            const payload = { ...this.form };
            if (this.routeBase === 'kurir' && payload.type === 'internal') {
                const staff = this.selectedFieldOption(this.fields.find(field => field.key === 'staff_id'));
                if (!staff) {
                    this.fieldPickerOpen.staff_id = true;
                    this.error = 'Pilih Karyawan wajib dipilih.';
                    return;
                }
                payload.name = staff.label;
            }
            this.saving = true;
            this.error = '';
            try {
                const url = this.editing ? `/${this.routeBase}/${this.editing}` : `/${this.routeBase}`;
                const response = await fetch(url, { method: this.editing ? 'PUT' : 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, body: JSON.stringify(payload) });
                const data = await response.json();
                if (!response.ok || data.success === false) throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'Gagal menyimpan data.');
                window.location.reload();
            } catch (error) {
                this.error = error.message;
                this.saving = false;
            }
        },
        async confirmDelete(record) { if (!await ErpDialog.confirmDelete({ what: title, subject: this.$root?.dataset?.deleteSubject || title, name: this.label(record) })) return; try { const response = await fetch(`/${this.routeBase}/${record.id}`, { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } }); const data = await response.json(); if (!response.ok || data.success === false) throw new Error(data.message || 'Gagal menghapus data.'); window.location.reload(); } catch (error) { Swal.fire({ icon: 'error', title: 'Gagal', text: error.message }); } },
    };
}
</script>
@endpush
