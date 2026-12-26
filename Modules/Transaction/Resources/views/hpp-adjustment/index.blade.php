@extends('template.root')
@section('title', 'Penyesuaian HPP')

@section('content')
<style>
    /* Same list as Kasir / POS (see pos/index2.blade.php): same row, avatar, status, search and empty state. */
    .hpp-list-row { display:flex; width:100%; min-width:0; align-items:center; gap:12px; padding:12px 16px; border:0; border-bottom:1px solid #f1f3f5; background:transparent; color:inherit; text-align:left; }
    button.hpp-list-row { cursor:pointer; user-select:none; }
    button.hpp-list-row:hover, button.hpp-list-row:focus-visible { background:#f9fafb; outline:0; }
    /* Detail popup: same sizes as "Detail Transaksi" in Kasir / POS (pos/index2.blade.php). */
    [data-hpp-detail] { padding-inline:16px; }
    [data-hpp-detail] > section { max-width:384px; border-radius:16px; }
    [data-hpp-detail] > section > div:first-child { padding:24px !important; }
    [data-hpp-detail] > section > div:first-child > div:first-child { margin-bottom:24px !important; }
    [data-hpp-detail] h2 { font-size:18px; line-height:28px; color:#1f2937; }
    [data-hpp-detail] button[aria-label^="Tutup detail"] { display:none; } /* closes on backdrop or Esc, as in POS */
    .hpp-swipe { position:relative; flex:none; overflow:hidden; }
    .hpp-swipe .hpp-list-row { position:relative; z-index:1; background:#fff; transition:transform .2s ease-out; }
    .hpp-swipe .hpp-list-row.is-open { transform:translateX(-68px); }
    .hpp-swipe__remove { position:absolute; top:0; right:0; bottom:0; display:flex; width:68px; flex-direction:column; align-items:center; justify-content:center; border:0; background:#ef4444; color:#fff; font-size:16px; }
    .hpp-swipe__remove span { margin-top:2px; font-size:10px; font-weight:700; }
    .erp-workspace button, .erp-workspace input, .erp-workspace span { font-family:"Plus Jakarta Sans", sans-serif; }
    .hpp-list-avatar { display:flex; width:36px; height:36px; flex:none; align-items:center; justify-content:center; border:1px solid #f3f4f6; border-radius:12px; font-size:12px; font-weight:700; line-height:1; }
    .hpp-list-avatar.bg-rose-50, .hpp-list-avatar.bg-pink-100 { background:#fff1f2; }
    .hpp-list-avatar.bg-emerald-50, .hpp-list-avatar.bg-green-50 { background:#ecfdf5; }
    .hpp-list-avatar.bg-amber-50, .hpp-list-avatar.bg-orange-50 { background:#fff7ed; }
    .hpp-list-avatar.bg-yellow-50 { background:#fefce8; }
    .hpp-list-avatar.bg-red-50 { background:#fef2f2; }
    .hpp-list-avatar.bg-purple-50 { background:#faf5ff; }
    .hpp-list-avatar.bg-lime-50 { background:#f7fee7; }
    .hpp-list-avatar.bg-stone-50, .hpp-list-avatar.bg-gray-100 { background:#f3f4f6; }
    .hpp-list-copy { display:flex; min-width:0; flex:1; flex-direction:column; gap:2px; }
    .hpp-list-name { overflow:hidden; color:#111827; font-size:14px; font-weight:600; text-overflow:ellipsis; white-space:nowrap; }
    .hpp-list-sub { color:#6b7280; font-size:12px; font-variant-numeric:tabular-nums; }
    .hpp-list-end { display:flex; flex:none; flex-direction:column; align-items:flex-end; gap:3px; font-variant-numeric:tabular-nums; }
    .hpp-list-status { display:inline-flex; align-items:center; color:#6b7280; font-size:12px; font-weight:700; }
    .hpp-list-value { display:inline-flex; align-items:baseline; gap:2px; color:#111827; font-size:13px; font-weight:700; white-space:nowrap; }
    .hpp-toolbar-search { min-width:0; flex:1; padding:0; }
    .hpp-toolbar-search .erp-mobile-search { box-shadow:none; }
    .hpp-load-more { padding:16px 20px; }
    .hpp-empty { display:flex; min-height:220px; flex-direction:column; align-items:center; justify-content:center; padding:32px; color:#6b7280; text-align:center; }
    .hpp-empty i { margin-bottom:12px; color:#9ca3af; font-size:30px; }
    .hpp-empty strong { color:#374151; font-size:14px; }
    .hpp-empty span { font-size:12px; }
    @media (max-width:767px) {
        .hpp-list-name { font-size:11px; line-height:13px; }
        .hpp-list-sub { font-size:10px; line-height:12px; color:#9ca3af; }
        .hpp-list-value { font-size:11px; line-height:13px; }
        .hpp-list-row { box-sizing:border-box; height:48px; align-items:flex-start; gap:10px; padding:10px 14px; }
        .hpp-list-avatar { width:26px; height:26px; border-radius:8px; font-size:10px; line-height:1; }
        .hpp-list-copy { gap:2px; }
        .hpp-list-end { gap:2px; }
        .hpp-list-status { font-size:10px; line-height:13px; }
        #kt_content:has(.hpp-page) { padding-inline:0 !important; overflow-y:hidden !important; }
        #kt_content:has(.hpp-page) #kt_post { flex:1 1 0%; min-height:0; }
        #kt_content:has(.hpp-page) #kt_content_container { height:100%; min-height:0; }
        .hpp-page .erp-workspace { height:100%; min-height:0; border:0; border-radius:0; }
        .hpp-page .erp-workspace-sticky { position:relative; flex:none; }
        .hpp-page .erp-workspace-content { min-height:0; overflow-y:auto; overscroll-behavior:contain; -webkit-overflow-scrolling:touch; padding-bottom:96px; }
        .hpp-page .erp-workspace-heading { display:none; }
        .hpp-page .erp-workspace-toolbar { position:relative; z-index:25; padding:10px 14px; background:#fff; }
        .hpp-load-more { padding:8px 14px 12px; }
        .hpp-toolbar-search .erp-mobile-search { height:36px; gap:0; padding:0 6px 0 16px; border-color:rgba(229,231,235,.8); }
        .hpp-toolbar-search .erp-mobile-search__icon { margin-right:10px; font-size:16px; }
        .hpp-toolbar-search .erp-mobile-search__input { font-weight:500; }
    }
    @media (max-width:639px) { .erp-workspace-toolbar > .hpp-add { display:none; } }
</style>

<div class="contents hpp-page" x-data="hppAdjustmentPage(@js($adjustments))">
    <x-erp.workspace title="Penyesuaian HPP" subtitle="Koreksi nilai HPP tanpa mengubah qty stok, berlaku mundur 7 hari.">
        <x-slot:toolbar>
            <x-erp.mobile-search class="hpp-toolbar-search erp-mobile-search-shell--always-visible erp-mobile-search-shell--flush">
                <x-slot:input><input x-model.debounce.200ms="search" type="search" class="erp-mobile-search__input" placeholder="Cari..." autocomplete="off" aria-label="Cari penyesuaian HPP"></x-slot:input>
            </x-erp.mobile-search>
            @if ($mayAdjust)
                <a href="{{ route('hpp-adjustment.create') }}" class="erp-action erp-action--primary hpp-add"><i class="ph-bold ph-plus" aria-hidden="true"></i><span>Tambah Penyesuaian</span></a>
            @endif
        </x-slot:toolbar>

        <template x-for="row in visible" :key="row.id">
            {{-- Swipe left on a draft to delete it, as in the POS cart. --}}
            <div class="hpp-swipe"
                x-data="{ startX: 0, startY: 0, swiped: false, open: false,
                    down(e) { if (!row.url) return; const t = e.touches ? e.touches[0] : e; this.startX = t.clientX; this.startY = t.clientY; this.swiped = false; },
                    move(e) { if (!this.startX) return; const t = e.touches ? e.touches[0] : e; const dx = this.startX - t.clientX; const dy = Math.abs(this.startY - t.clientY);
                        if (Math.abs(dx) > 10 || dy > 10) this.swiped = true;
                        if (dx > 35 && dx > dy) this.open = true; else if (dx < -25 && Math.abs(dx) > dy) this.open = false; },
                    up() { this.startX = 0; this.startY = 0; setTimeout(() => { this.swiped = false; }, 300); }
                }"
                @click.outside="open = false">
                <template x-if="row.url">
                    <button type="button" class="hpp-swipe__remove" :tabindex="open ? 0 : -1" aria-label="Hapus draft" @click.stop="open = false; remove(row)">
                        <i class="ph-bold ph-trash" aria-hidden="true"></i><span>Hapus</span>
                    </button>
                </template>
                <button type="button" class="hpp-list-row" :class="{ 'is-open': open }" @click="if (!swiped && !open) detail = row; if (!swiped) open = false;"
                    @touchstart.passive="down($event)" @touchmove.passive="move($event)" @touchend="up()"
                    @mousedown="down($event)" @mousemove="move($event)" @mouseup="up()" @mouseleave="up()">
                    <span class="hpp-list-avatar" :class="row.tone" x-text="row.title.slice(0, 2).toUpperCase()" aria-hidden="true"></span>
                    <span class="hpp-list-copy">
                        <span class="hpp-list-name" x-text="row.title"></span>
                        <span class="hpp-list-sub" x-text="row.date + (row.effective_from ? ' · berlaku ' + row.effective_from.split(',')[0] : '')"></span>
                    </span>
                    <span class="hpp-list-end">
                        <span class="hpp-list-status" x-text="row.status"></span>
                        <span class="hpp-list-value" x-text="rupiah(row.difference)"></span>
                    </span>
                </button>
            </div>
        </template>
        <div class="hpp-load-more" x-show="filtered.length > limit" x-cloak>
            <x-erp.load-more @click="limit += 20">
                <span x-text="'Muat ' + Math.min(20, filtered.length - limit) + ' Penyesuaian Lagi'"></span>
            </x-erp.load-more>
        </div>
        <div x-show="filtered.length === 0" x-cloak class="hpp-empty">
            <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
            <strong x-text="search ? 'Penyesuaian tidak ditemukan' : 'Belum ada penyesuaian HPP'"></strong>
            <span x-text="search ? 'Coba ubah kata kunci pencarian.' : 'Klik tombol + untuk membuat penyesuaian baru.'"></span>
        </div>
    </x-erp.workspace>

    <template x-teleport="body">
        <x-erp.detail-dialog open="detail" close="detail = null" title="Detail Penyesuaian" labelledby="hpp-detail-title" data-hpp-detail>
            <x-slot:subtitle><p class="mt-[4px] truncate text-[12px] font-medium text-[#6b7280]" x-text="detail?.code + ' · ' + detail?.status"></p></x-slot:subtitle>
            <div class="flex flex-col gap-[16px] text-[14px]">
                <template x-for="item in detail?.items || []" :key="item.product">
                    <div class="flex items-center gap-[12px]">
                        <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-package text-[18px]" aria-hidden="true"></i></div>
                        <div class="min-w-0 flex-1">
                            <div class="text-[14px] font-bold leading-snug text-[#1f2937]" x-text="item.product"></div>
                            <div class="mt-[2px] text-[11px] font-medium tabular-nums text-[#6b7280]" x-text="'HPP ' + rupiah(item.old_hpp) + ' → ' + rupiah(item.new_hpp)"></div>
                        </div>
                    </div>
                </template>
                <div class="flex items-center gap-[12px]">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-calendar-blank text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="detail?.date"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]" x-text="'Dibuat oleh ' + (detail?.created_by || '-')"></div>
                    </div>
                </div>
                <div class="flex items-center gap-[12px]" x-show="detail?.effective_from">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-clock-counter-clockwise text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="detail?.effective_from"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]">Berlaku mulai</div>
                    </div>
                </div>
                <div class="flex items-center gap-[12px]">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-wallet text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="rupiah(assetValue('old_hpp'))"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]">Nilai sebelum</div>
                    </div>
                </div>
                <div class="flex items-center gap-[12px]">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-coins text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="rupiah(assetValue('new_hpp'))"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]">Nilai sesudah</div>
                    </div>
                </div>
                <div class="flex items-center gap-[12px]">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-arrows-left-right text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="rupiah(detail?.difference)"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]">Selisih nilai stok saat diterapkan</div>
                    </div>
                </div>
                <div class="flex items-center gap-[12px]" x-show="detail?.sales_difference !== null">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-receipt text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="rupiah(detail?.sales_difference)"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]">Selisih HPP nota terjual</div>
                    </div>
                </div>
                <div class="flex items-center gap-[12px]" x-show="detail?.waste_difference !== null">
                    <div class="flex h-[40px] w-[40px] shrink-0 items-center justify-center rounded-[12px] border border-emerald-200/80 bg-emerald-50 text-[#0b595b]"><i class="ph-duotone ph-trash text-[18px]" aria-hidden="true"></i></div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[14px] font-bold leading-snug tabular-nums text-[#1f2937]" x-text="rupiah(detail?.waste_difference)"></div>
                        <div class="mt-[2px] text-[11px] font-medium text-[#6b7280]">Selisih nilai barang buang</div>
                    </div>
                </div>
            </div>
            <x-slot:actions>
                <div class="w-full px-[24px] py-[20px]" x-show="detail?.url">
                    <button type="button" @click="const row = detail; detail = null; apply(row)" class="flex h-[44px] w-full cursor-pointer items-center justify-center rounded-[12px] border-0 bg-[#0b595b] text-[14px] font-bold text-white hover:bg-[#08484a]">Sesuaikan</button>
                </div>
            </x-slot:actions>
        </x-erp.detail-dialog>
    </template>
</div>
@endsection

@section('script')
<script>
function hppAdjustmentPage(rows) {
    return {
        rows, search: '', detail: null, saving: false, limit: 20,
        init() { this.$watch('search', () => { this.limit = 20; }); },
        assetValue(hpp) { return (this.detail?.items || []).reduce((sum, item) => sum + item.qty * item[hpp], 0); },
        async apply(row) {
            const confirmed = await Swal.fire({ title: 'Sesuaikan HPP?', text: @js('Berlaku dari ' . $windowStart . ' 00:00 sampai sekarang untuk ') + row.items.length + ' produk. HPP, laba nota terjual, dan nilai barang buang ikut berubah, stok opname yang sudah disubmit tidak berubah, dan penyesuaian ini tidak bisa dibatalkan dari halaman ini.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Ya, sesuaikan', cancelButtonText: 'Batal' });
            if (!confirmed.isConfirmed || this.saving) return;
            this.saving = true;
            const response = await fetch(`{{ url('hpp-adjustment') }}/${row.id}`, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify({ draft: false, items: row.items.map(item => ({ product_id: item.product_id, new_hpp: item.new_hpp })) }),
            });
            const body = await response.json().catch(() => ({}));
            if (response.ok) { location.reload(); return; }
            this.saving = false;
            Swal.fire({ icon: 'error', text: body.message || 'Gagal menyesuaikan HPP.' });
        },
        async remove(row) {
            const confirmed = await Swal.fire({ title: 'Hapus draft?', text: row.code + ' · ' + row.title, icon: 'warning', showCancelButton: true, confirmButtonText: 'Ya, hapus', cancelButtonText: 'Batal' });
            if (!confirmed.isConfirmed) return;
            const response = await fetch(`{{ url('hpp-adjustment') }}/${row.id}`, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) { Swal.fire({ icon: 'error', text: body.message || 'Gagal menghapus.' }); return; }
            this.rows = this.rows.filter(item => item.id !== row.id);
        },
        get visible() { return this.filtered.slice(0, this.limit); },
        get filtered() { const q = this.search.trim().toLowerCase(); return this.rows.filter(row => [row.code, ...row.items.map(item => item.product)].join(' ').toLowerCase().includes(q)); },
        rupiah(value) { return (value < 0 ? '-' : '') + 'Rp ' + Math.abs(Number(value || 0)).toLocaleString('id-ID', { maximumFractionDigits: 0 }); },
    };
}
</script>
@endsection
