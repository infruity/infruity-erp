@extends('template.root')
@section('title', 'Tambah Penyesuaian HPP')

@section('content')
<link rel="stylesheet" href="{{ asset('assets/css/pos-form.css') }}?v={{ filemtime(public_path('assets/css/pos-form.css')) }}">

<style>
    /* The item list is the only card here, so it is rounded on all sides and fills the page, also on a short phone. */
    .hpp-form.pos-form--reference.pos-form--kasir > .pos-card--list { border-radius:16px; }
    @media (max-width:767.98px) and (max-height:780px) {
        .hpp-form.pos-form--reference.pos-form--kasir > .pos-card--list { flex:1 1 0; min-height:0; }
        .hpp-form.pos-form--reference.pos-form--kasir > .pos-card--list > .pos-card__body--list { flex:1 1 0; height:auto; }
    }
    /* Add page: Buah & Olahan (POS) without the category tabs. */
    .hpp-add-page .pos-ref-body { padding-top:16px; }
    .hpp-add-page .pos-ref-grid { align-items:end; } /* fields stay level when a label wraps on a narrow phone */
    .hpp-add-page .pos-ref-actions-bar { flex-wrap:wrap; }
    .hpp-window-note { flex:none; margin:0; padding:10px 16px; border-bottom:1px solid #fde68a; background:#fffbeb; color:#92400e; font-size:12px; line-height:17px; }
    .hpp-add-page__error { flex:1 0 100%; margin:0; color:#dc2626; font-size:12px; }
</style>

{{-- Same layout as Tambah Transaksi (POS), without the fields card: item list and footer. --}}
<div class="w-100 flex-lg-row-auto" x-data="hppAdjustmentForm(@js($products), @js($items))">
    <div class="pos-form pos-form--reference pos-form--kasir hpp-form">
        <section class="pos-card pos-card--list" aria-labelledby="hpp-items-title">
            <div class="pos-card__head">
                <h2 id="hpp-items-title">Daftar Produk</h2>
                <button type="button" class="pos-add" @click="openItem()">+ Tambah</button>
            </div>
            <p class="hpp-window-note">Berlaku dari <strong>{{ $windowStart }} 00:00</strong> sampai sekarang. HPP, laba nota yang sudah terjual, dan nilai barang buang dalam masa itu ikut berubah, stok opname yang sudah disubmit tidak berubah, dan penyesuaian yang sudah diterapkan tidak bisa dibatalkan dari halaman ini.</p>
            <div class="pos-card__body pos-card__body--list">
                <div class="pos-cart">
                    <template x-if="items.length === 0">
                        <div class="pos-cart-empty"><p>Belum ada produk didaftar penyesuaian</p><span>Klik tombol <strong>+ Tambah</strong> untuk melakukan input</span></div>
                    </template>
                    {{-- Same row and swipe-to-delete as the POS cart (pos/segment/cart.blade.php). --}}
                    <div>
                        <template x-for="(item, index) in items" :key="item.product_id">
                            <div class="pos-cart-swipe"
                                x-data="{ startX: 0, startY: 0, swiped: false, open: false,
                                    down(e) { const t = e.touches ? e.touches[0] : e; this.startX = t.clientX; this.startY = t.clientY; this.swiped = false; },
                                    move(e) { if (!this.startX) return; const t = e.touches ? e.touches[0] : e; const dx = this.startX - t.clientX; const dy = Math.abs(this.startY - t.clientY);
                                        if (Math.abs(dx) > 10 || dy > 10) this.swiped = true;
                                        if (dx > 35 && dx > dy) this.open = true; else if (dx < -25 && Math.abs(dx) > dy) this.open = false; },
                                    up() { this.startX = 0; this.startY = 0; setTimeout(() => { this.swiped = false; }, 300); },
                                    activate(index) { if (this.swiped) return; if (this.open) { this.open = false; return; } openItem(index); }
                                }"
                                @click.outside="open = false">
                                <button type="button" class="pos-cart-swipe__remove" aria-label="Hapus produk" title="Hapus Produk" @click.stop="open = false; removeItem(item)">
                                    <i class="ph-bold ph-trash" aria-hidden="true"></i><span>Hapus</span>
                                </button>
                                <div class="pos-cart-row" :class="{ 'is-open': open }" role="button" tabindex="0"
                                    @click="activate(index)"
                                    @keydown.enter.self="$el.click()"
                                    @touchstart.passive="down($event)" @touchmove.passive="move($event)" @touchend="up()"
                                    @mousedown="down($event)" @mousemove="if (startX) move($event)" @mouseup="up()" @mouseleave="up()">
                                    <span class="pos-cart-top"><span class="pos-cart-name"><strong x-text="item.name"></strong></span></span>
                                    <span class="pos-cart-bottom"><span x-text="'HPP ' + decimal(item.hpp) + ' → ' + decimal(item.new_hpp)"></span><span class="pos-cart-total" x-text="rupiah(difference(item))"></span></span>
                                    <span class="pos-cart-discount"><span x-text="'Stok ' + number(item.qty) + ' ' + item.unit"></span></span>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </section>

        <div class="pos-ref-root pos-ref-root--flat">
            <div class="pos-form-footer pos-ref-footer">
                <div class="pos-form-footer__inner">
                    <p x-show="error && !adding" x-cloak x-text="error" role="alert" class="m-0 px-1 text-xs text-red-600"></p>
                    <div class="pos-ref-actions">
                        <a href="{{ route('hpp-adjustment.index') }}" class="pos-ref-icon" aria-label="Kembali ke daftar penyesuaian HPP" title="Kembali"><i class="ph-bold ph-arrow-left" aria-hidden="true"></i></a>
                        <button type="button" class="pos-ref-icon" @click="save(true)" :disabled="saving || items.length === 0" aria-label="Simpan sebagai draf" title="Simpan draf"><i class="ph-bold ph-bookmark-simple" aria-hidden="true"></i></button>
                        <div class="pos-ref-pay">
                            <button type="button" class="pos-ref-pay__btn" @click="save()" :disabled="saving || items.length === 0" x-text="saving ? 'Menyimpan...' : 'Sesuaikan'"></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Same page as "Tambah Buah & Olahan" (pos/segment/modal-product.blade.php). --}}
    <section class="pos-add-page hpp-add-page" role="region" aria-labelledby="hpp-add-title" x-show="adding" x-cloak @keydown.escape.window="closeAdd()">
        <div class="pos-add-page__content pos-sheet--ref">
            <form class="modal-content m-0" @submit.prevent="addItem()">
                <div class="erp-sheet-body pos-ref-body">
                    <section class="pos-ref-panel">
                        <header class="pos-ref-panel__head"><h3 id="hpp-add-title" x-text="editIndex === null ? 'Tambah Produk' : 'Edit Produk'">Tambah Produk</h3><p>Pilih produk dan tentukan HPP yang disesuaikan</p></header>
                        <span class="pos-ref-cell__label pos-ref-required">PILIH PRODUK</span>
                        <div class="pos-ref-listbox">
                            <div class="pos-ref-search">
                                <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                                <input type="search" x-model="keyword" @keydown.enter.prevent placeholder="Cari nama produk..." autocomplete="off" aria-label="Cari produk">
                            </div>
                            <ul class="pos-ref-products" role="listbox" aria-label="Daftar produk" x-ref="products">
                                <li class="pos-ref-products__state" x-show="matches.length === 0">Produk tidak ditemukan</li>
                                <template x-for="product in matches" :key="product.id">
                                    <li>
                                        <button type="button" role="option" class="pos-ref-product" :aria-selected="draft?.product_id === product.id" :disabled="!adjustable(product)"
                                            :class="{ 'is-selected': draft?.product_id === product.id, 'is-empty': !adjustable(product) }" @click="pick(product)">
                                            <span class="pos-ref-product__main">
                                                <strong x-text="product.name"></strong>
                                                <small x-text="'HPP Rp ' + decimal(product.hpp) + ' / ' + product.unit"></small>
                                            </span>
                                            <span class="pos-ref-product__stock" x-text="number(product.qty) + ' ' + product.unit"></span>
                                        </button>
                                    </li>
                                </template>
                            </ul>
                        </div>

                        <div class="pos-ref-grid">
                            <label class="pos-ref-cell">
                                <span class="pos-ref-cell__label">TOTAL ASET SEKARANG</span>
                                <span class="pos-ref-cell__field is-readonly"><span>Rp</span><input type="text" :value="draft ? amount(Math.max(0, draft.qty) * draft.hpp) : ''" placeholder="0" readonly></span>
                            </label>
                            <label class="pos-ref-cell">
                                <span class="pos-ref-cell__label">TOTAL ASET DISESUAIKAN</span>
                                <span class="pos-ref-cell__field is-readonly"><span>Rp</span><input type="text" :value="draft && newHpp !== '' ? amount(Math.max(0, draft.qty) * newHppValue) : ''" placeholder="0" readonly></span>
                            </label>
                            <label class="pos-ref-cell">
                                <span class="pos-ref-cell__label">HPP SEKARANG <small x-text="'/' + (draft?.unit || '-')"></small></span>
                                <span class="pos-ref-cell__field is-readonly"><span>Rp</span><input type="text" :value="draft ? decimal(draft.hpp) : ''" placeholder="0" readonly></span>
                            </label>
                            <label class="pos-ref-cell">
                                <span class="pos-ref-cell__label pos-ref-required">HPP DISESUAIKAN <small x-text="'/' + (draft?.unit || '-')"></small></span>
                                <span class="pos-ref-cell__field"><span>Rp</span><input type="text" inputmode="decimal" :value="newHpp" @input="newHpp = formatInput($event.target.value); $event.target.value = newHpp; error = ''" :disabled="!draft" placeholder="0" autocomplete="off"></span>
                            </label>
                            <label class="pos-ref-cell">
                                <span class="pos-ref-cell__label">SELISIH NILAI</span>
                                <span class="pos-ref-cell__field is-readonly"><span>Rp</span><input type="text" :value="draft && newHpp !== '' ? amount(difference({ ...draft, new_hpp: newHppValue })) : ''" placeholder="0" readonly></span>
                            </label>
                            <label class="pos-ref-cell">
                                <span class="pos-ref-cell__label">SALDO STOK <small x-text="'(' + (draft?.unit || '-') + ')'"></small></span>
                                <span class="pos-ref-cell__field is-readonly"><input type="text" :value="draft ? number(draft.qty) : ''" placeholder="0" readonly></span>
                            </label>
                        </div>
                    </section>
                </div>
                <div class="erp-sheet-footer pos-ref-actions-bar">
                    <p class="hpp-add-page__error" x-show="error" x-text="error" role="alert"></p>
                    <button type="button" class="pos-ref-back" @click="closeAdd()">Kembali</button>
                    <button type="submit" class="pos-ref-add" :disabled="!draft" x-text="editIndex === null ? 'Tambah' : 'Simpan'">Tambah</button>
                </div>
            </form>
        </div>
    </section>
</div>
@endsection

@section('script')
<script>
function hppAdjustmentForm(products, items) {
    return {
        products, items, adding: false, editIndex: null, draft: null, newHpp: '', keyword: '', saving: false, error: '',
        // The header arrow closes the add page first, as in POS (see components/erp/topbar.blade.php).
        init() { window.closePosAddPage = () => this.closeAdd(); },
        /** Stock on hand, or notes in the window whose cost would change. */
        adjustable(product) { return product.qty > 0 || product.used; },
        /** Products not on the list yet, those with stock first (same order as POS). */
        get matches() {
            const q = this.keyword.trim().toLowerCase();
            const listed = this.items.filter((_, index) => index !== this.editIndex).map(item => item.product_id);
            return this.products.filter(p => p.name.toLowerCase().includes(q) && !listed.includes(p.id))
                .sort((a, b) => (this.adjustable(a) ? 0 : 1) - (this.adjustable(b) ? 0 : 1) || a.name.localeCompare(b.name, 'id', { sensitivity: 'base' }))
                .slice(0, 50);
        },
        get newHppValue() { return Number(this.newHpp.replaceAll('.', '').replace(',', '.')); },
        /** Typed amount with Indonesian separators: 10600,5 becomes 10.600,5. */
        formatInput(value) {
            const [whole, ...rest] = String(value).replace(/[^\d,]/g, '').split(',');
            const grouped = whole.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+$)/g, '.');
            return rest.length ? (grouped || '0') + ',' + rest.join('').slice(0, 6) : grouped;
        },
        amount(value) { return this.rupiah(value).replace('Rp ', ''); },
        decimal(value) { return Number(value || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 }); },
        number(value) { return Number(value || 0).toLocaleString('id-ID', { maximumFractionDigits: 3 }); },
        rupiah(value) { return (value < 0 ? '-' : '') + 'Rp ' + Math.abs(Number(value || 0)).toLocaleString('id-ID', { maximumFractionDigits: 0 }); },
        difference(item) { return Math.max(0, item.qty) * (item.new_hpp - item.hpp); },
        resetAdd() { this.draft = null; this.newHpp = ''; this.keyword = ''; this.error = ''; this.$nextTick(() => { this.$refs.products.scrollTop = 0; }); },
        openItem(index = null) {
            this.resetAdd();
            this.editIndex = index; this.adding = true;
            if (index === null) return;
            this.draft = { ...this.items[index] };
            this.newHpp = this.formatInput(String(this.draft.new_hpp).replace('.', ','));
            this.$nextTick(() => this.$refs.products.querySelector('.is-selected')?.scrollIntoView({ block: 'nearest' }));
        },
        closeAdd() {
            if (!this.adding) return false;
            this.adding = false; this.editIndex = null; this.resetAdd();
            return true;
        },
        async pick(product) {
            if (this.draft?.product_id === product.id) return;
            this.error = ''; this.newHpp = '';
            const { id, ...figures } = product;
            this.draft = { product_id: id, ...figures };
            // The list dates from when the page opened; the saldo may have moved since.
            const response = await fetch(`{{ url('hpp-adjustment/product') }}/${id}`, { headers: { Accept: 'application/json' } }).catch(() => null);
            const body = await response?.json().catch(() => ({})) ?? {};
            if (this.draft?.product_id !== id) return;
            if (!response?.ok) { this.draft = null; this.error = body.message || 'Gagal memuat data produk.'; return; }
            product.qty = this.draft.qty = body.qty;
            product.hpp = this.draft.hpp = body.hpp;
            product.used = this.draft.used = body.used;
        },
        addItem() {
            if (!this.draft) { this.error = 'Pilih produk dulu.'; return; }
            if (!this.adjustable(this.draft)) { this.error = 'Tidak ada stok, penjualan, pemakaian, maupun barang buang dalam 7 hari terakhir.'; return; }
            if (!(this.newHppValue > 0)) { this.error = 'Isi HPP disesuaikan dengan angka lebih dari 0.'; return; }
            const item = { ...this.draft, new_hpp: this.newHppValue };
            if (this.editIndex !== null) { this.items.splice(this.editIndex, 1, item); this.closeAdd(); return; }
            this.items.push(item);
            this.resetAdd(); // stays open for the next product, as in POS
        },
        removeItem(item) {
            Swal.fire({ title: 'Hapus produk?', text: item.name, icon: 'warning', showCancelButton: true, confirmButtonText: 'Ya, hapus', cancelButtonText: 'Batal' })
                .then(result => { if (result.isConfirmed) this.items = this.items.filter(row => row.product_id !== item.product_id); });
        },
        /** draft: keep the list without changing any HPP. */
        async save(draft = false) {
            const confirmed = draft ? { isConfirmed: true } : await Swal.fire({ title: 'Sesuaikan HPP?', text: @js('Berlaku dari ' . $windowStart . ' 00:00 sampai sekarang untuk ') + this.items.length + ' produk. HPP, laba nota terjual, dan nilai barang buang ikut berubah, stok opname yang sudah disubmit tidak berubah, dan penyesuaian ini tidak bisa dibatalkan dari halaman ini.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Ya, sesuaikan', cancelButtonText: 'Batal' });
            if (!confirmed.isConfirmed || this.saving) return;
            this.saving = true; this.error = '';
            const response = await fetch(@js($draft ? route('hpp-adjustment.update', $draft->id) : route('hpp-adjustment.store')), {
                method: '{{ $draft ? 'PUT' : 'POST' }}',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify({ draft, items: this.items.map(i => ({ product_id: i.product_id, new_hpp: i.new_hpp })) }),
            });
            const body = await response.json().catch(() => ({}));
            if (response.ok) { location.href = @js(route('hpp-adjustment.index')); return; }
            this.saving = false;
            this.error = body.message || 'Gagal menyesuaikan HPP.';
        },
    };
}
</script>
@endsection
