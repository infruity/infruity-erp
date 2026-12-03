@extends('layouts.erp-tailwind')
@section('title', isset($data) ? 'Edit Sortir Barang' : 'Sortir Barang')
@section('page-title', 'Sortir Barang')
@section('page-breadcrumb', 'Inventaris / Sortir Barang')
@section('dashboard-fullscreen', '1')

@section('content')
    @php
        $sortirConfig = [
            'branches' => ($branches ?? collect())->map(fn ($branch) => ['id' => $branch->id, 'name' => $branch->name])->values(),
            'transaction' => $data ?? null,
            'details' => $detail ?? [],
            'invoiceNumber' => $invoice_number,
            'today' => now()->format('Y-m-d'),
            'saveUrl' => route('sortir.save-transaction'),
            'productsUrl' => url('/sortir/products'),
            'indexUrl' => route('sortir.index'),
        ];
    @endphp
    @php($viewOnly = ! empty($sortirViewOnly))
    @include('transaction::sortir.segment.styles')
    <div class="sortir-form {{ $viewOnly ? 'is-view-only' : '' }}" x-data="sortirForm(@js($sortirConfig))" @keydown.escape.window="branchOpen = false; confirmModalOpen = false">
        <div class="sortir-canvas">
            <div class="sortir-canvas-head">
                <a href="{{ route('sortir.index') }}" class="sortir-desktop-back" aria-label="Kembali ke daftar sortir">
                    <i class="ph-bold ph-arrow-left" aria-hidden="true"></i>
                    <span>Kembali</span>
                </a>
            </div>
            <section class="sortir-branch-card" aria-label="Cabang sortir"@if($viewOnly) inert @endif>
                <label class="sortir-field-label" id="sortir-branch-label">Cabang @unless($viewOnly)<span class="sortir-required">*</span>@endunless</label>
                <div class="sortir-branch-picker" @click.outside="branchOpen = false" @keydown.escape.stop="branchOpen = false">
                    <button type="button" class="sortir-branch-trigger" @click="branchOpen = !branchOpen" :disabled="branches.length < 2 || saving"
                        aria-labelledby="sortir-branch-label" aria-haspopup="true" :aria-expanded="branchOpen">
                        <span x-text="selectedBranchName || 'Pilih Cabang'"></span>
                        <i x-show="branches.length > 1" class="ph-bold ph-caret-down" :class="branchOpen ? 'is-open' : ''" aria-hidden="true"></i>
                    </button>
                    <div x-show="branchOpen" x-cloak class="sortir-branch-menu" aria-label="Pilihan cabang">
                        <template x-for="branch in branches" :key="branch.id">
                            <button type="button" @click="changeBranch(branch.id)" :class="String(branch.id) === String(branchId) ? 'is-selected' : ''">
                                <span x-text="branch.name"></span><span class="sortir-branch-dot" x-show="String(branch.id) === String(branchId)" aria-hidden="true"></span>
                            </button>
                        </template>
                    </div>
                </div>
                <p class="sortir-error" x-show="!branches.length" x-cloak>Tidak ada cabang yang dapat diakses. Hubungi administrator.</p>
                @if(isset($data) && ! $viewOnly)
                <details class="sortir-metadata">
                    <summary>Detail transaksi <span x-text="invoiceNumber"></span><i class="ph ph-caret-down" aria-hidden="true"></i></summary>
                    <div class="sortir-metadata-fields">
                        <div><label for="sortir-date">Tanggal Transaksi</label><input id="sortir-date" name="date" type="date" x-model="date" @change="markDirty()" required></div>
                        <div><label for="sortir-invoice">Nomor Faktur</label><input id="sortir-invoice" name="invoice_number" type="text" :value="invoiceNumber" readonly></div>
                    </div>
                </details>
                @endif
            </section>
            <section class="sortir-items-card" aria-label="Daftar item sortir">
                <div class="sortir-items-header"><h1>Daftar Item Sortir</h1>@unless($viewOnly)<button type="button" class="sortir-add-button" @click="openAddModal()" :disabled="saving || !branchId">+ Tambah</button>@endunless</div>
                @include('transaction::sortir.segment.cart')
            </section>
        </div>
        @include('transaction::sortir.segment.ringkasan')
        @include('transaction::sortir.segment.modal-product')
        @include('transaction::sortir.segment.modal-confirm')
    </div>
    @include('transaction::sortir.js-create')
@endsection
