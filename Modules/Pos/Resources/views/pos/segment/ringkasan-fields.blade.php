{{-- Diskon Nota, Ongkos Kirim and the totals; shown inside the bottom sheet, or on the page when $summaryOutside. --}}
            <div class="pos-ref-summary">
                <div class="pos-ref-summary__inputs">
                    <div class="pos-ref-money">
                        <span class="pos-ref-money__title" :class="{ 'is-disabled': cart.length === 0 }">Diskon Nota</span>
                        <span class="pos-ref-money__field" :class="{ 'is-disabled': cart.length === 0 }"><span x-text="diskonGlobalType === 'percent' ? '%' : 'Rp'">Rp</span><input type="text" class="form-control" inputmode="numeric" placeholder="0" :disabled="cart.length === 0" :value="diskonGlobal ? formatRupiah(diskonGlobal) : ''" @input="updateDiskonGlobal" @focus="$event.target.select()" aria-label="Diskon nota"></span>
                    </div>
                    <label class="pos-ref-money">
                        <span class="pos-ref-money__title" :class="{ 'is-disabled': cart.length === 0 }">Ongkos Kirim</span>
                        <span class="pos-ref-money__field" :class="{ 'is-disabled': cart.length === 0 }"><span>Rp</span><input type="text" class="form-control" inputmode="numeric" placeholder="0" :disabled="cart.length === 0" :value="ongkirGlobal ? formatRupiah(ongkirGlobal) : ''" @input="updateOngkirGlobal" @focus="$event.target.select()"></span>
                    </label>
                </div>
                <dl class="pos-ref-lines">
                    <div><dt>Subtotal Item (<span x-text="totalProduk"></span>)</dt><dd>Rp <span x-text="formatRupiah(subtotal)"></span></dd></div>
                    <div><dt x-text="'Diskon Transaksi' + (diskonGlobalRupiah > 0 && diskonGlobalType === 'percent' ? ' (' + String(diskonGlobal).replace('.', ',') + '%)' : '')">Diskon Transaksi</dt><dd x-text="diskonGlobalRupiah > 0 ? '-Rp ' + formatRupiah(diskonGlobalRupiah) : 'Rp 0'"></dd></div>
                    <div><dt>Ongkos Kirim</dt><dd x-text="ongkirBersih > 0 ? '+Rp ' + formatRupiah(ongkirBersih) : 'Rp 0'"></dd></div>
                </dl>
            </div>
