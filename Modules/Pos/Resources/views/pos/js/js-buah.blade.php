<script>
    (function() {
        const originalStringify = JSON.stringify;
        JSON.stringify = function(value, replacer, space) {
            try {
                return originalStringify(value, replacer, space);
            } catch (e) {
                if (e.message && e.message.includes('circular')) {
                    const customReplacer = function(key, val) {
                        if (val && typeof val === 'object') {
                            if (val.nodeType === 1 || val.jquery || (val.constructor && val.constructor.name === 'HTMLSelectElement')) {
                                return undefined;
                            }
                        }
                        return typeof replacer === 'function' ? replacer(key, val) : val;
                    };
                    return originalStringify(value, customReplacer, space);
                }
                throw e;
            }
        };
    })();

    function getCircularReplacer() {
        const seen = new WeakSet();
        return (key, value) => {
            if (value && (
                value instanceof HTMLElement || 
                value.nodeType === 1 || 
                (window.jQuery && value instanceof window.jQuery) || 
                value.jquery || 
                (value.constructor && value.constructor.name && value.constructor.name.includes('HTML'))
            )) {
                return undefined;
            }
            if (typeof value === "object" && value !== null) {
                if (seen.has(value)) {
                    return undefined;
                }
                seen.add(value);
            }
            return value;
        };
    }
    
    function posSwitchAddTab(target, from) {
        const app = Alpine.$data(document.querySelector('[x-data="posApp()"]'));
        const closers = {buah: 'closeAddModal', parcel: 'closeParcelModal', jus: 'closeJusModal'};
        const openers = {buah: 'openAddModal', parcel: 'openParcelModal', jus: 'openJusModal'};
        if (!app || target === from || !closers[from] || !openers[target]) return;
        if (document.querySelector('.pos-add-page')) {
            app.switchAddPageTab(target);
            return;
        }
        app[closers[from]]();
        setTimeout(() => app[openers[target]](), 350);
    }
    window.posSwitchAddTab = posSwitchAddTab;
    window.closePosAddPage = function() {
        const root = document.querySelector('[x-data="posApp()"]');
        if (!root || !window.Alpine) return false;
        return window.Alpine.$data(root).closeAddPage();
    };

    function posApp() {
        return {
            products: [],
            cart: [],
            parcel: [],
            jus: [],

            // edit product
            editModal: false,
            editItem: null,
            editPrice: 0,
            editQty: 1,
            editTotal: 0,
            editDiscount: 0,
            editDiscountPercent: 0,
            editDiscountNominal: 0,
            editDiscountType: 'amount',
            editDiscountMode: 'nominal', // atau 'percent'
            editTotalFormatted: '',
            editProductName: '',
            editProductUnit: '',
            editTitle: 'Edit Product',
            minimalPurchase: 0,
            voucher: 0,
            isShowGiftButton: false,
            diskonGlobal: 0,
            diskonGlobalType: 'amount',
            ongkirGlobal: 0,
            diskonOngkir: 0,
            diskonOngkirType: 'amount',
            currentInvoiceNumber: '',
            autoSaveTimeout: null,
            isAutoSaving: false,
            autoSaveQueued: false,
            originalStatus: 'temp',
            isEditing: false,

            // Add Product
            showAddModal: false,
            showAddPage: false,
            addEditRef: null, // {type:'product'|'jus', key} while the add page edits an existing cart item
            activeAddCategory: 'buah',
            // Reference "tambah item" list (only rendered when the form passes reference => true)
            productSearch: '',
            productList: [],
            productListState: 'idle',
            productListGuard: null,
            showGiftModal: false,
            showParcelModal: false,
            showJusModal: false,
            addProduct: {
                id: null,
                name: '',
                unit: '',
                price: 0,
                hpp: 0,
                discount: 0,
                discountNominal: 0,
                discountPercent: 0,
                qty: ''
            },

            addParcel: {
                id: null,
                name: '',
                harga: 0,
                qty: 1
            },

            // Animation states
            badgeAnimation: false,
            priceAnimation: false,

            init() {
                const self = this; // simpan konteks Alpine
                window.mainCartInstance = this;
                
                $('#addModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.resetAddForm();
                });
                $('#editModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.resetAddForm();
                });
                $('#jusModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.closeJusModal();
                });
                $('#editJusModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.closeEditJusModal();
                });
                $('#parcelModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.closeParcelModal();
                });
                $('#parcelEditModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.closeParcelEditModal();
                });
                $('#giftModal').on('hidden.bs.modal', function () {
                    if (window.mainCartInstance) window.mainCartInstance.closeGiftModal();
                });
                
                this.currentInvoiceNumber = document.querySelector('input[name="invoice_number"]')?.value || '';

                $('#customer_id').on('select2:select', function(e) {
                    const data = e.params.data;
                    self.setMinimalPurchase(data.minimalPurchase || 0);
                    self.setVoucher(data.voucher || 0);
                    self.setDiscountGlobal(data.discount || 0);
                });

                const data = @json($data ?? null);
                const detail = @json($detail ?? null);
                if (data && !this._loaded) {
                    this.isEditing = true;
                    this.originalStatus = data.status || 'temp';
                    this.loadExistingData(data, detail);
                    this._loaded = true;
                }
                const currentRouteIsOrderBook = {{ Route::currentRouteNamed('order-book.order') ? 'true' : 'false' }};
                if (currentRouteIsOrderBook && !this._loaded) {
                    const data = @json($data ?? null);
                    const detail = @json($detail ?? null);
                    this.isEditing = true;
                    this.originalStatus = data.status || 'temp';
                    this.loadExistingOrderBook(data, detail);
                    this._loaded = true;
                }

                // Add watchers for auto-save
                this.$watch('cart', () => this.autoSaveDraft());
                this.$watch('parcel', () => this.autoSaveDraft());
                this.$watch('jus', () => this.autoSaveDraft());
                this.$watch('diskonGlobal', () => this.autoSaveDraft());
                this.$watch('diskonGlobalType', () => this.autoSaveDraft());
                this.$watch('ongkirGlobal', () => this.autoSaveDraft());
                this.$watch('diskonOngkir', () => this.autoSaveDraft());
                this.$watch('diskonOngkirType', () => this.autoSaveDraft());
                this.$watch('customer_id', () => this.autoSaveDraft());

                // Reset modals when hidden (e.g., clicked outside)
                $('#jusModal').on('hidden.bs.modal', () => {
                    this.closeJusModal();
                });
                $('#jusEditModal').on('hidden.bs.modal', () => {
                    this.closeEditJusModal();
                });
                $('#productModal').on('hidden.bs.modal', () => {
                    this.closeAddModal();
                });
                $('#productEditModal').on('hidden.bs.modal', () => {
                    this.closeEditModal();
                });
                $('#parcelModal').on('hidden.bs.modal', () => {
                    if (typeof this.closeParcelModal === 'function') this.closeParcelModal();
                });
                $('#parcelEditModal').on('hidden.bs.modal', () => {
                    if (typeof this.closeEditParcelModal === 'function') this.closeEditParcelModal();
                });

                // Add listeners for Select2 changes
                ['#branch_id', '#branch_process_id', '#customer_id', '#courier_id', '#address_id'].forEach(selector => {
                    $(selector).on('change', () => this.autoSaveDraft());
                });

                // Add listener for date and invoice (though invoice is read-only)
                $('input[name="date"], textarea[name="note"], input[name="ongkir_date"], input[name="ongkir_time"]').on(
                    'change input', () => this.autoSaveDraft());

                const defaultDate = document.querySelector('input[name="date"][data-follows-today]');
                setInterval(() => this.followToday(defaultDate), 60000);
                document.addEventListener('visibilitychange', () => this.followToday(defaultDate));
            },

            // A till left open past midnight: a Tanggal Transaksi nobody picked follows the day.
            followToday(input, now) {
                if (!input || input.value !== input.defaultValue) return;
                const today = now || new Date();
                const pad = number => String(number).padStart(2, '0');
                input.value = input.defaultValue = `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`;
            },

            setMinimalPurchase(value) {
                this.minimalPurchase = value;
                // console.log('Minimal Purchase set to:', this.minimalPurchase);
            },

            setVoucher(value) {
                this.voucher = value;
                // console.log('Voucher set to:', this.voucher);
            },

            setDiscountGlobal(value) {
                this.diskonGlobal = value;
                // console.log('Discount Global set to:', this.diskonGlobal);
            },

            // A parcel added with only a budget has no composition yet; it is marked in the list and blocks payment.
            parcelNeedsComposition(item) {
                if (!item || item.typeProduct !== 'parcel') return false;
                const entry = this.parcel.find(p => p.id === item.id);
                return !(entry && Array.isArray(entry.data) && entry.data.length > 0);
            },
            hasIncompleteParcel() {
                return this.cart.some(item => this.parcelNeedsComposition(item));
            },
            calculateUsedStock(productId, currentParcelItems = null, currentParcelQty = 1) {
                let used = 0;
                const mainApp = window.mainCartInstance || this;
                
                let targetStockId = window.productStockMap?.[productId] || productId;

                if (mainApp.cart) {
                    mainApp.cart.forEach(c => {
                        let currentStockId = window.productStockMap?.[c.id] || c.id;
                        if (currentStockId == targetStockId && c.typeProduct !== 'parcel' && c.typeProduct !== 'jus' && c.type !== 'jus' && c.status !== 'receipt') {
                            used += Number(c.qty || 0);
                        }

                        if (c.data && c.data.products && c.data.products.length > 0) {
                            c.data.products.forEach((pId, idx) => {
                                if (pId) {
                                    let ingStockId = window.productStockMap?.[pId] || pId;
                                    if (ingStockId == targetStockId) {
                                        let rawQty = c.data.productsQty && c.data.productsQty[idx] ? String(c.data.productsQty[idx]).replace(',', '.') : "0";
                                        const qty = Number(rawQty) || 0;
                                        used += qty * (Number(c.qty) || 1);
                                    }
                                }
                            });
                        } else if (c.product_receipt && c.product_receipt.length > 0 && (c.typeProduct === 'jus' || c.type === 'jus' || c.status === 'receipt')) {
                            // If they added Jus directly from the product list
                            c.product_receipt.forEach((receipt) => {
                                let ingId = receipt.ingredients ? receipt.ingredients.id : (receipt.product_receipt_id || receipt.product_id);
                                if (ingId) {
                                    let ingStockId = window.productStockMap?.[ingId] || ingId;
                                    if (ingStockId == targetStockId) {
                                        let rawQty = receipt.quantity ? String(receipt.quantity).replace(',', '.') : "0";
                                        const qty = Number(rawQty) || 0;
                                        used += qty * (Number(c.qty) || 1);
                                    }
                                }
                            });
                        }
                    });
                }
                
                if (mainApp.parcel) {
                    mainApp.parcel.forEach(p => {
                        if (p.data && Array.isArray(p.data)) {
                            used += p.data.filter(ing => {
                                let currentStockId = window.productStockMap?.[ing.id || ing.product] || (ing.id || ing.product);
                                return currentStockId == targetStockId;
                            }).reduce((sum, ing) => sum + (Number(ing.qty) * Number(p.qty)), 0);
                        }
                    });
                }
                
                if (currentParcelItems && Array.isArray(currentParcelItems)) {
                    used += currentParcelItems.filter(p => {
                        let currentStockId = window.productStockMap?.[p.id || p.product] || (p.id || p.product);
                        return currentStockId == targetStockId;
                    }).reduce((sum, p) => sum + (Number(p.qty) * Number(currentParcelQty)), 0);
                }



                return used;
            },

            formatRupiah(value) {
                return new Intl.NumberFormat('id-ID', {
                    style: 'currency',
                    currency: 'IDR',
                    minimumFractionDigits: 0
                }).format(value);
            },


            get formattedPrice() {
                return this.formatRupiah(this.modalTotalPrice);
            },

            set formattedPrice(val) {
                const raw = val.replace(/\./g, '').replace(/[^0-9]/g, '');
                this.modalTotalPrice = Number(raw || 0);
                this.updateQtyFromTotal();
            },

            submitTransaction(doneCallback) {
                if (!this.cart.length) {
                    alert('Keranjang masih kosong!');
                    return;
                }

                const customerId = document.getElementById('customer_id').value;
                // if (!customerId) {
                //     alert('Silakan pilih customer terlebih dahulu.');
                //     return;
                // }

                const payload = {
                    customer_id: customerId,
                    items: this.cart.map(item => ({
                        product_id: item.id,
                        qty: item.qty,
                        price: item.price,
                        hpp: item.hpp,
                        discount: item.discount,
                        total_input: item.total_input
                    }))
                };
                fetch('/pos/submitTransaction', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute(
                                'content')
                        },
                        body: JSON.stringify(payload)
                    })
                    .then(res => res.json())
                    .then(async res => {
                        const json = await res.json().catch(() => ({}));

                        // 🔥 Jika error (422, 500, dll)
                        if (!res.ok) {

                            // Jika VALIDASI ERROR
                            if (json.errors) {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Validasi gagal',
                                    html: Object.values(json.errors)
                                        .map(msg => `<div>${msg}</div>`)
                                        .join('')
                                });
                                if (typeof doneCallback === 'function') doneCallback();
                            } else {
                                // Error lain
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Gagal',
                                    text: json.message || 'Terjadi kesalahan',
                                });
                                if (typeof doneCallback === 'function') doneCallback();
                            }

                            throw new Error("Request Failed");
                        }

                        // 🔥 SUCCESS → langsung redirect
                        Swal.fire({
                            icon: 'success',
                            title: 'Berhasil',
                            text: 'Data berhasil disimpan.'
                        });
                        this.cart = []; // Kosongkan keranjang
                        document.getElementById('customer_id').value = '';
                        $('#customer_id').val(null).trigger('change');
                        window.location.href = '/pos/show/' + data.id;

                        if (typeof doneCallback === 'function') doneCallback();
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire({
                            icon: 'error',
                            title: 'Gagal',
                            text: err || 'Terjadi kesalahan saat menyimpan data.'
                        });
                    });
            },

            // Edit Buah & Olahan / Edit Jus on the reference add page: the same page as Tambah, prefilled, tabs locked, "Simpan".
            editAddPageDiscountInput(item) {
                const percent = Number(item.discountPercent || 0);
                if (percent > 0) return percent;
                const qty = parseFloat(item.qty) || 0;
                const discount = Number(item.discount || 0);
                return qty >= 1 ? Math.round(discount / qty) : discount;
            },
            fillAddProductFromItem(item, stockAvailable) {
                const total = (item.total_input !== undefined && item.total_input !== null)
                    ? Number(item.total_input) : ((item.qty * item.price) - Number(item.discount || 0));
                this.addProduct = {
                    id: item.id,
                    name: item.name,
                    unit: item.unit,
                    price: item.price,
                    hpp: item.hpp || 0,
                    discount: Number(item.discount || 0),
                    discountNominal: this.editAddPageDiscountInput(item),
                    discountPercent: Number(item.discountPercent || 0),
                    discountType: Number(item.discountPercent || 0) > 0 ? 'percent' : 'amount',
                    qty: item.qty,
                    total: total,
                    formattedAddTotalInput: this.formatRupiah(total),
                    stock_available: stockAvailable,
                    original_stock: item.original_stock,
                    parent_id: item.parent_id,
                };
            },
            async openEditProductPage(item) {
                this.addEditRef = {type: 'product', key: item.key};
                const used = this.calculateUsedStock(item.id) - (parseFloat(item.qty) || 0);
                this.fillAddProductFromItem(item, (item.original_stock ?? 0) - used);
                this.showAddPage = true;
                this.activeAddCategory = 'buah';
                // Items loaded from a saved draft carry no stock figure: fetch the live stock so the check below is not run against 0.
                if (item.original_stock === undefined || item.original_stock === null) {
                    try {
                        const query = PosAddItem.listQuery({term: item.name, branch: $('#branch_id').val()});
                        const response = await fetch('/ajax/listProduct?' + new URLSearchParams(query), {headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
                        const rows = response.ok ? await response.json() : [];
                        const row = rows.find(r => String(r.id) === String(item.id));
                        if (row && this.addEditRef && this.addEditRef.key === item.key) {
                            const stock = parseFloat(row.get_stock?.stock_available ?? 0) || 0;
                            window.productStockMap = window.productStockMap || {};
                            window.productStockMap[row.id] = row.parent_product ? row.parent_product.parent_id : row.id;
                            this.addProduct.original_stock = stock;
                            this.addProduct.stock_available = stock - (this.calculateUsedStock(item.id) - (parseFloat(item.qty) || 0));
                            if (this.addProduct.parent_id === undefined || this.addProduct.parent_id === null) this.addProduct.parent_id = window.productStockMap[row.id];
                        }
                    } catch (error) { /* the check then falls back to what the page knows */ }
                }
                this.productSearch = '';
                this.loadProductList();
            },
            async openEditJusPage(item) {
                this.addEditRef = {type: 'jus', key: item.id};
                this.openJusModal();
                const jusRow = this.jus.find(j => j.id === item.id);
                const productId = jusRow?.productId ?? String(item.id).replace(/^jus(\d+)_.*$/, '$1');
                let data = null;
                try {
                    const query = new URLSearchParams({term: item.name, jenis: 'receipt', branch: $('#branch_id').val() || '', limit: 20});
                    const response = await fetch('/ajax/listProduct?' + query, {headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
                    const rows = response.ok ? await response.json() : [];
                    const row = rows.find(r => String(r.id) === String(productId));
                    if (row) {
                        window.productStockMap = window.productStockMap || {};
                        window.productStockMap[row.id] = row.parent_product ? row.parent_product.parent_id : row.id;
                        data = {
                            id: row.id, text: row.name, unit: row.unit, price: row.price, hpp: row.hpp,
                            receipt: row.product_receipt,
                            stock_available: (row.get_stock?.stock_available ?? 0),
                            original_stock: row.get_stock?.stock_available ?? 0,
                            parent_id: row.parent_product ? row.parent_product.parent_id : row.id,
                        };
                    }
                } catch (error) { /* falls back to the saved item below */ }
                setTimeout(() => {
                    if (data) {
                        const $select = $('#select_jus');
                        const option = new Option(data.text, data.id, true, true);
                        $(option).data('data', data);
                        $select.empty().append(option);
                        $select.trigger('change');
                        $select.trigger({type: 'select2:select', params: {data}});
                    } else {
                        this.fillAddProductFromItem(item, item.original_stock ?? 0);
                    }
                    // Saved quantities win over the recipe defaults.
                    const saved = item.data || {};
                    // Match each saved ingredient to a recipe line by id first (the order of a reloaded draft may differ); what is left over
                    // takes the remaining lines in order and is a swapped ingredient, brought back as saved instead of the default recipe.
                    const lines = $('#receiptContainer .pos-ref-jus-line').toArray().map(el => $(el));
                    const taken = new Set();
                    const savedIds = saved.products || [];
                    const lineFor = {};
                    savedIds.forEach((pid, i) => {
                        const j = lines.findIndex((l, idx) => !taken.has(idx) && String(l.attr('data-orig-id')) === String(pid));
                        if (j > -1) { taken.add(j); lineFor[i] = {$line: lines[j], swapped: false}; }
                    });
                    savedIds.forEach((pid, i) => {
                        if (lineFor[i]) return;
                        const j = lines.findIndex((l, idx) => !taken.has(idx));
                        if (j > -1) { taken.add(j); lineFor[i] = {$line: lines[j], swapped: true}; }
                    });
                    savedIds.forEach((pid, i) => {
                        const hit = lineFor[i];
                        if (!hit) return;
                        const $line = hit.$line;
                        const $qty = $line.find("input[name='receipt_qty[]']");
                        // The saved quantity first, so the cost is worked out from it.
                        if (saved.productsQty && saved.productsQty[i] !== undefined) $qty.val(saved.productsQty[i]).trigger('input');
                        if (!hit.swapped) return;
                        const name = (saved.productsText || [])[i] || 'Bahan';
                        const $sel = $line.find("select[name='receipt_product_id[]']");
                        const option = new Option(name, pid, true, true);
                        $(option).attr('data-original-stock', (saved.productsOriginalStock || [])[i] ?? 0);
                        $sel.empty().append(option).trigger('change');
                        window.productStockMap = window.productStockMap || {};
                        window.productStockMap[pid] = pid;
                        $line.addClass('is-swapped');
                        let unit = (saved.productsUnit || [])[i] || '';
                        let cost = Number((saved.productsCost || [])[i]) || 0;
                        this.paintJusLine($line, name, unit, cost);
                        if (!unit || !cost) {
                            // A draft loaded from the server does not carry the unit and price of a swapped ingredient: look them up.
                            fetch('/ajax/listProduct?limit=20&branch=' + encodeURIComponent($('#branch_id').val() || '') + '&term=' + encodeURIComponent(name), {headers: {Accept: 'application/json'}})
                                .then(r => r.json())
                                .then(rows => {
                                    const found = (rows || []).find(r => String(r.id) === String(pid));
                                    if (!found) return;
                                    this.paintJusLine($line, name, (found.unit && (found.unit.abbreviation || found.unit.name)) || unit, Math.round(Number(found.hpp || found.price || 0)));
                                })
                                .catch(() => {});
                        }
                    });
                    const total = (item.total_input !== undefined && item.total_input !== null) ? Number(item.total_input) : (item.qty * item.price);
                    this.addProduct.qty = item.qty;
                    this.addProduct.discount = Number(item.discount || 0);
                    this.addProduct.discountPercent = Number(item.discountPercent || 0);
                    this.addProduct.discountType = this.addProduct.discountPercent > 0 ? 'percent' : 'amount';
                    this.addProduct.discountNominal = this.editAddPageDiscountInput(item);
                    this.addProduct.total = total;
                    this.addProduct.formattedAddTotalInput = this.formatRupiah(total);
                }, 150);
            },

            // Edit Product Section
            openEditModal(item) {
                if (this.isReferenceAddPage()) { this.openEditProductPage(item); return; }
                console.log('Opening edit modal for item:', item);
                this.editItem = {
                    ...item
                }; // salin data item
                this.editProduct = item;
                this.editProductName = item.name;
                this.editProductUnit = item.unit;
                this.editTitle = item.name;
                this.editPrice = item.price;
                this.editQty = item.qty;
                this.editTotal = (item.total_input !== undefined && item.total_input !== null) ? item.total_input : (item.qty * item.price);
                this.editTotalFormatted = this.formatRupiah(this.editTotal);

                this.editDiscount = item.discount || 0;
                this.editDiscountPercent = item.discountPercent || 0;
                this.editDiscountType = this.editDiscountPercent > 0 ? 'percent' : 'amount';
                if (this.editDiscountPercent > 0) {
                    this.editDiscountNominal = this.editDiscountPercent;
                } else {
                    this.editDiscountNominal = this.editDiscount;
                }

                this.editModal = true;

                setTimeout(() => {
                    const modal = new bootstrap.Modal(document.getElementById('editModal'));
                    modal.show();
                }, 0);
            },

            updateEditTotalFormatted(e) {
                const raw = e.target.value.replace(/[^\d]/g, '');
                this.editTotal = Number(raw || 0);
                this.editTotalFormatted = this.formatRupiah(this.editTotal);
                this.updateQtyFromEditTotal(); // Sesuaikan qty berdasarkan harga
            },

            updateQtyFromEditTotalFormatted(e) {
                let raw = e.target.value.replace(/\./g, '').replace(/[^0-9]/g, '');
                let inputTotal = parseFloat(raw || 0);
                const price = parseFloat(this.editPrice || 1);
                
                let input = parseFloat(this.editDiscountNominal || 0);
                let isPercent = this.editDiscountType === 'percent';
                let qty;
                let totalDiscount;
                if (isPercent) {
                    let discountedPrice = price * (1 - input / 100);
                    if (discountedPrice === 0) {
                        qty = parseFloat(this.editQty || 1);
                        totalDiscount = qty * price;
                        inputTotal = 0;
                        e.target.value = this.formatRupiah(0);
                    } else {
                        qty = inputTotal / discountedPrice;
                        totalDiscount = qty * price * (input / 100);
                    }
                } else {
                    let qty_A = (inputTotal + input) / price;
                    let qty_B = (price - input > 0) ? (inputTotal / (price - input)) : (inputTotal === 0 ? 1 : -1);
                    if (qty_A < 1) {
                        qty = qty_A;
                        totalDiscount = input;
                    } else if (qty_B >= 1) {
                        qty = qty_B;
                        totalDiscount = qty * input;
                    } else {
                        qty = qty_A;
                        totalDiscount = input;
                    }
                }
                
                this.editQty = parseFloat(qty.toFixed(2));
                this.editTotal = inputTotal;
                this.editDiscount = totalDiscount;
                this.editTotalFormatted = this.formatRupiah(inputTotal);
            },

            updateQtyFromEditTotal() {
                let price = parseFloat(this.editPrice || 1);
                let qty = (parseFloat(this.editTotal || 0) + parseFloat(this.editDiscount || 0)) / price;

                if (qty > 0) {
                    this.editQty = parseFloat(qty.toFixed(2));
                }
            },

            updateTotalFromEditQty() {
                let qty = parseFloat(this.editQty || 0);
                let price = parseFloat(this.editPrice || 0);
                let input = parseFloat(this.editDiscountNominal || 0);
                let isPercent = this.editDiscountType === 'percent';
                if (isPercent && input > 100) {
                    input = 100;
                    this.editDiscountNominal = input;
                }
                if (!isPercent) {
                    let maxDiscount = qty < 1 ? (qty * price) : price;
                    if (input > maxDiscount) {
                        input = maxDiscount;
                        this.editDiscountNominal = input;
                    }
                }
                
                let totalDiscount = isPercent ? (qty * price * (input / 100)) : (qty < 1 ? input : (qty * input));
                this.editDiscount = totalDiscount;
                
                this.editTotal = parseFloat((qty * price - totalDiscount).toFixed(2));
                this.editTotalFormatted = this.formatRupiah(this.editTotal);
            },
            calculateEditDiscountAmount() {
                const val = parseFloat(this.editDiscountNominal || 0);
                let qty = parseFloat(this.editQty || 0);
                // console.log('Discount:', val);
                if (this.editDiscountType === 'percent') {
                    let originalPrice = parseFloat(this.editPrice || 0);
                    let subtotal = qty * originalPrice;
                    return parseFloat(((subtotal || 0) * val / 100).toFixed(2)); // persen
                } else {
                    return qty < 1 ? val : (val * qty); // nominal
                }
            },
            // Update otomatis qty berdasarkan total
            updateEditQtyFromTotal() {
                this.updateQtyFromEditTotal();
            },

            // Update total otomatis berdasarkan qty
            updateEditTotalFromQty() {
                this.updateTotalFromEditQty();
            },

            updateEditDiscountValue(e) {
                let raw = e.target.value.replace(/\./g, '').replace(/[^0-9]/g, '');
                let input = parseFloat(raw || 0);
                this.editDiscountType = this.typedDiscountUnit(input);
                const qty = parseFloat(this.editQty || 0);
                const price = parseFloat(this.editPrice || 0);
                let isPercent = this.editDiscountType === 'percent';
                if (isPercent) {
                    input = Math.min(input, 100);
                } else {
                    let maxDiscount = qty < 1 ? (qty * price) : price;
                    if (input > maxDiscount) {
                        input = maxDiscount;
                    }
                }
                
                e.target.value = this.formatRupiah(input);
                this.editDiscountNominal = input;
                
                let totalDiscount = isPercent ? (qty * price * (input / 100)) : (qty < 1 ? input : (qty * input));
                let totalAfterDiscount = (qty * price) - totalDiscount;
                
                this.editDiscount = totalDiscount;
                this.editDiscountPercent = isPercent ? input : 0;
                
                this.editTotal = totalAfterDiscount;
                this.editTotalFormatted = this.formatRupiah(totalAfterDiscount);
            },

            updateEditDiscount() {
                let qty = parseFloat(this.editQty || 0);
                let price = parseFloat(this.editPrice || 0);
                let input = parseFloat(this.editDiscountNominal || 0);
                let isPercent = this.editDiscountType === 'percent';
                if (isPercent && input > 100) {
                    input = 100;
                    this.editDiscountNominal = input;
                }
                if (!isPercent) {
                    let maxDiscount = qty < 1 ? (qty * price) : price;
                    if (input > maxDiscount) {
                        input = maxDiscount;
                        this.editDiscountNominal = input;
                    }
                }

                let totalDiscount = isPercent ? (qty * price * (input / 100)) : (qty < 1 ? input : (qty * input));
                this.editDiscountPercent = isPercent ? input : 0;
                this.editDiscount = totalDiscount;
                
                this.editTotal = parseFloat(((qty * price) - totalDiscount).toFixed(2));
                this.editTotalFormatted = this.formatRupiah(this.editTotal);
            },

            saveEditToCart() {
                if (this.editQty <= 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Kuantitas tidak valid',
                        text: 'Jumlah produk harus lebih dari 0.',
                    });
                    return;
                }
                
                const usedByOthers = this.calculateUsedStock(this.editItem.id) - (this.editItem.qty || 0);
                const availableForEdit = (this.editItem.original_stock ?? 0) - usedByOthers;

                if (this.editItem.original_stock !== undefined && parseFloat(this.editQty) > availableForEdit + 0.000001 && this.editItem.typeProduct === 'product') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Stok tidak mencukupi',
                        text: 'Sisa stok tersedia hanya ' + availableForEdit + '.',
                    });
                    return;
                }

                const idx = this.cart.findIndex(i => i.key === this.editItem.key);
                if (idx !== -1) {
                    const disc = this.calculateEditDiscountAmount();
                    this.cart[idx].qty = this.editQty;
                    this.cart[idx].total_input = this.editTotal;
                    this.cart[idx].discount = disc;
                    this.cart[idx].discountPercent = this.editDiscountPercent;
                }
                this.closeEditModal();
            },

            deleteFromCart() {
                if (!this.editItem) return;

                const index = this.cart.findIndex(item => item.id === this.editItem.id);
                if (index !== -1) {
                    this.cart.splice(index, 1);

                    const jusIndex = this.jus.findIndex(item => item.id === this.editItem.id);
                    if(jusIndex !== -1) {
                        this.jus.splice(jusIndex, 1);
                    }

                    const parcelIndex = this.parcel.findIndex(item => item.id === this.editItem.id);
                    if(parcelIndex !== -1) {
                        this.parcel.splice(parcelIndex, 1);
                    }

                    this.closeEditModal();
                    if(typeof this.closeEditJusModal === 'function') {
                        this.closeEditJusModal();
                    }
                }
            },

            // End edit modal section

            closeEditModal() {
                this.editModal = false;
                const modalEl = document.getElementById('editModal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                
                this.editItem = null;
                this.editPrice = 0;
                this.editQty = 1;
                this.editTotal = 0;
                this.editDiscount = 0;
                this.editDiscountPercent = 0;
                this.editDiscountNominal = 0;
                this.editTotalFormatted = '';
                this.editProductName = '';
                this.editProductUnit = '';
            },

            openEditJusModal(item) {
                if (this.isReferenceAddPage()) { this.openEditJusPage(item); return; }
                console.log('Opening edit jus modal for item:', item);
                this.editItem = { ...item };
                this.editProduct = item;
                this.editProductName = item.name;
                this.editProductUnit = item.unit;
                this.editTitle = item.name;
                this.editPrice = item.price;
                this.editQty = item.qty;
                this.editTotal = (item.total_input !== undefined && item.total_input !== null) ? item.total_input : (item.qty * item.price);
                this.editTotalFormatted = this.formatRupiah(this.editTotal);
                
                this.editDiscount = item.discount || 0;
                this.editDiscountPercent = item.discountPercent || 0;
                this.editDiscountType = this.editDiscountPercent > 0 ? 'percent' : 'amount';
                if (this.editDiscountPercent > 0) {
                    this.editDiscountNominal = this.editDiscountPercent;
                } else {
                    this.editDiscountNominal = this.editDiscount;
                }
                
                this.editJusModal = true;

                const container = $('#receiptEditContainer');
                container.empty();

                if (item.data && item.data.products && item.data.products.length > 0) {
                    item.data.products.forEach((prodId, idx) => {
                        let qty = item.data.productsQty[idx] || 1;
                        let originalStock = item.data.productsOriginalStock ? (item.data.productsOriginalStock[idx] || 0) : 0;
                        let row = `
                        <div class="row receipt-row mb-2">
                            <div class="col-9 mb-3">
                                <label class="form-label">Nama Produk</label>
                                <select name="receipt_edit_product_id[]" class="form-select receipt-edit-select" data-selected-id="${prodId}" data-original-stock="${originalStock}">
                                </select>
                            </div>
                            <div class="col-3 mb-3">
                                <label class="form-label">Qty</label>
                                <input type="number" name="receipt_edit_qty[]" class="form-control" value="${qty}">
                            </div>
                        </div>
                        <div class="row receipt-row mb-2">
                            <div class="col-12 mb-3 text-center text-muted">
                                <em>Quantity akan dihitung otomatis berdasarkan Jumlah yang akan dibeli</em>
                            </div>
                        </div>`;
                        container.append(row);
                    });
                } else {
                    let row = `
                        <div class="row receipt-row mb-2">
                            <div class="col-12 mb-3 text-center text-muted">
                                <em>Tidak ada bahan</em>
                            </div>
                        </div>`;
                    container.append(row);
                }

                container.find('.receipt-edit-select').each(function(idx) {
                    const selectedId = $(this).data('selected-id');
                    
                    $(this).select2({
                        placeholder: 'Pilih Produk',
                        dropdownParent: $('#editJusModal'),
                        ajax: {
                            url: '/ajax/listProduct',
                            dataType: 'json',
                            delay: 250,
                            data: function(params) {
                                return {
                                    term: params.term || '',
                                    branch: $('#branch_id').val(),
                                    limit: 10
                                };
                            },
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data
                                        .filter(item => item.name != null)
                                        .map(item => {
                                            let qtyInCart = 0;
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                            let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                            return {
                                                id: item.id,
                                                text: item.name || '',
                                                unit: item.unit,
                                                price: item.price,
                                                hpp: item.hpp,
                                                receipt: item.product_receipt,
                                                stock_available: stock_available,
                                                original_stock: item.get_stock?.stock_available ?? 0,
                                                parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                            };
                                        })
                                };
                            }
                        }
                    });

                    if (selectedId) {
                        const originalStockVal = parseFloat($(this).attr('data-original-stock')) || 0;
                        let selectedText = "Bahan " + selectedId;
                        if (item.data && item.data.productsText && item.data.productsText[idx]) {
                            selectedText = item.data.productsText[idx];
                        }
                        let option = new Option(selectedText, selectedId, true, true);
                        $(option).attr('data-original-stock', originalStockVal);
                        $(this).append(option).trigger('change');
                    }
                });

                setTimeout(() => {
                    const modal = new bootstrap.Modal(document.getElementById('editJusModal'));
                    modal.show();
                }, 0);
            },

            closeEditJusModal() {
                this.editJusModal = false;
                const modalEl = document.getElementById('editJusModal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                
                this.editItem = null;
                this.editPrice = 0;
                this.editQty = 1;
                this.editTotal = 0;
                this.editDiscount = 0;
                this.editDiscountPercent = 0;
                this.editDiscountNominal = 0;
                this.editTotalFormatted = '';
                this.editProductName = '';
                this.editProductUnit = '';
                
                const container = $('#receiptEditContainer');
                container.empty();
            },

            saveEditJusToCart() {
                const idx = this.cart.findIndex(i => i.key === this.editItem.key);
                if (idx !== -1) {
                    if (this.editQty <= 0) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Kuantitas tidak valid',
                            text: 'Jumlah produk harus lebih dari 0.',
                        });
                        return;
                    }
                    const disc = this.calculateEditDiscountAmount();
                    this.cart[idx].qty = this.editQty;
                    this.cart[idx].total_input = this.editTotal;
                    this.cart[idx].discount = disc;
                    this.cart[idx].discountPercent = this.editDiscountPercent;

                    // Gunakan this.value (native DOM) bukan $(this).val() untuk
                    // menghindari Select2's $.fn.val override yang memanggil toLowerCase()
                    let receiptProducts = $('select[name="receipt_edit_product_id[]"]')
                        .map(function() { return this.value; }).get();
                    let receiptProductsQty = $('input[name="receipt_edit_qty[]"]')
                        .map(function() { return this.value; })
                        .get();

                    if (receiptProductsQty.some(qty => parseFloat(qty) <= 0)) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Kuantitas tidak valid',
                            text: 'Quantity product (bahan) harus lebih dari 0.',
                        });
                        return;
                    }
                    
                    let stockErrors = [];
                    $('select[name="receipt_edit_product_id[]"]').each((index, el) => {
                        let select2Data = $(el).select2('data');
                        if (select2Data && select2Data.length > 0 && select2Data[0].original_stock !== undefined && select2Data[0].original_stock !== null) {
                            var originalStock = parseFloat(select2Data[0].original_stock) || 0;
                        } else {
                            var originalStock = parseFloat($(el).find('option:selected').attr('data-original-stock')) || parseFloat($(el).attr('data-original-stock')) || 0;
                        }
                        
                        if (select2Data && select2Data.length > 0 && select2Data[0].id) {
                            let productId = select2Data[0].id;
                            let productName = select2Data[0].text;
                            
                            // Gunakan native .value pada input qty
                            let qtyNeed = parseFloat($('input[name="receipt_edit_qty[]"]').eq(index)[0].value) || 0;
                            let totalQtyNeed = qtyNeed * (parseFloat(this.editQty) || 1);
                            let totalUsed = this.calculateUsedStock(productId);
                            
                            // Kurangi qty yang sudah dipakai item ini (karena sedang diedit)
                            let oldUsed = 0;
                            if (this.editItem && this.editItem.data && this.editItem.data.products) {
                                // gunakan == (loose) agar int 5 cocok dengan string "5"
                                let pIdx = this.editItem.data.products.findIndex(p => p == productId);
                                if (pIdx !== -1) {
                                    let oldQtyPerUnit = parseFloat(this.editItem.data.productsQty[pIdx]) || 0;
                                    oldUsed = oldQtyPerUnit * (parseFloat(this.editItem.qty) || 0);
                                }
                            }
                            totalUsed -= oldUsed;

                            if ((totalUsed + totalQtyNeed) > originalStock + 0.000001) {
                                stockErrors.push(`- ${productName} (Sisa stok: ${Math.round((originalStock - totalUsed) * 100) / 100})`);
                            }
                        }
                    });

                    if (stockErrors.length > 0) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Stok bahan tidak mencukupi',
                            text: 'Beberapa bahan tidak cukup stoknya:\n' + stockErrors.join('\n'),
                        });
                        return;
                    }

                    // Gunakan native .text pada option untuk menghindari Select2 override
                    let receiptProductsText = $('select[name="receipt_edit_product_id[]"] option:selected')
                        .map(function() { return this.text; }).get();

                    let receiptProductsOriginalStock = [];
                    $('select[name="receipt_edit_product_id[]"]').each((index, el) => {
                        let select2Data = $(el).select2('data');
                        if (select2Data && select2Data.length > 0 && select2Data[0].original_stock !== undefined && select2Data[0].original_stock !== null) {
                            receiptProductsOriginalStock.push(parseFloat(select2Data[0].original_stock) || 0);
                        } else {
                            receiptProductsOriginalStock.push(parseFloat($(el).find('option:selected').attr('data-original-stock')) || parseFloat($(el).attr('data-original-stock')) || 0);
                        }
                    });

                    this.cart[idx].data = {
                        products: receiptProducts,
                        productsQty: receiptProductsQty,
                        productsText: receiptProductsText,
                        productsOriginalStock: receiptProductsOriginalStock
                    };

                    let jusIdx = this.jus.findIndex(i => i.id === this.editItem.id);
                    if (jusIdx !== -1) {
                        this.jus[jusIdx].qty = this.editQty;
                        this.jus[jusIdx].total_input = this.editTotal;
                        this.jus[jusIdx].discount = disc;
                        this.jus[jusIdx].discountPercent = this.editDiscountPercent;
                        this.jus[jusIdx].product_receipt_id = [...receiptProducts];
                        this.jus[jusIdx].product_receipt_qty = [...receiptProductsQty];
                    }
                }
                this.closeEditJusModal();
            },

            // Searchable picker for the sheets that list products from /ajax/listProduct. The select2 above stays the
            // source of truth: the picker returns the same data object, so the select2:select handlers and the stock rules apply.
            attachListProductPicker({ selector, title, params, zeroLabel, searchPlaceholder, triggerPlaceholder, productRows, onlyJus }) {
                const mapItem = item => {
                    // Jus sheet: only juice products (category Jus & Smoothie, or named Jus), not salad / rujak / buah potong.
                    if (onlyJus && !(/jus|smoothie/i.test(item.category?.name || '') || /^jus\b/i.test(item.name || ''))) return null;
                    window.productStockMap = window.productStockMap || {};
                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                    let qtyInCart = 0;
                    if (typeof this.calculateUsedStock === 'function') {
                        qtyInCart = this.calculateUsedStock(item.id);
                    } else {
                        const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                        if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                            qtyInCart = mainApp.calculateUsedStock(item.id);
                        }
                    }
                    const stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                    const unitLabel = item.unit && (item.unit.abbreviation || item.unit.name || item.unit) || '';
                    // A service has no stock limit (Product::SERVICE_STOCK).
                    const unlimited = stock_available > 900000000;
                    const stockRounded = unlimited ? '∞' : String(Math.round(stock_available * 100) / 100).replace('.', ',');
                    return {
                        id: item.id,
                        text: item.name,
                        meta: productRows
                            ? 'Rp ' + Number(item.price || 0).toLocaleString('id-ID') + (unitLabel ? ' / ' + unitLabel : '')
                            : (unlimited ? 'Jasa' : (stock_available > 0 ? 'Stok: ' + stock_available : zeroLabel)),
                        aside: productRows ? ((stock_available > 0 ? stockRounded : '0') + (unitLabel ? ' ' + unitLabel : '')) : undefined,
                        data: {
                            id: item.id,
                            text: item.name,
                            unit: item.unit,
                            price: item.price,
                            hpp: item.hpp,
                            receipt: item.product_receipt,
                            stock_available: stock_available,
                            original_stock: item.get_stock?.stock_available ?? 0,
                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                        }
                    };
                };
                ErpPicker.attach(selector, {
                    title: title,
                    placeholder: searchPlaceholder || 'Cari nama produk...',
                    placeholderTrigger: triggerPlaceholder || 'Pilih produk',
                    emptyText: productRows ? 'Produk jus tidak ditemukan' : 'Produk tidak ditemukan',
                    variant: productRows ? 'product' : undefined,
                    inlineSearch: productRows ? true : undefined,
                    maxHeight: productRows ? 288 : undefined,
                    url: '/ajax/listProduct',
                    searchParam: 'term',
                    params: params,
                    map: mapItem
                });
            },

            // Add Product Section
            isReferenceAddPage() {
                return !!document.querySelector('.pos-add-page');
            },
            switchAddPageTab(target) {
                const openers = {buah: 'openAddModal', parcel: 'openParcelModal', jus: 'openJusModal'};
                if (!this.isReferenceAddPage() || !openers[target] || target === this.activeAddCategory) return;
                this.activeAddCategory = target;
                this.showAddPage = true;
                this[openers[target]]();
            },
            closeAddPage() {
                if (!this.showAddPage) return false;
                const closers = {buah: 'closeAddModal', parcel: 'closeParcelModal', jus: 'closeJusModal'};
                const close = closers[this.activeAddCategory];
                if (!close) return false;
                this[close]();
                return true;
            },
            openAddModal() {
                if (this.isReferenceAddPage()) {
                    // A fresh "+ Tambah": no product, quantity, discount or search left over from the last item.
                    if (!this.showAddPage) this.resetAddForm();
                    this.showAddPage = true;
                    this.activeAddCategory = 'buah';
                    this.productSearch = '';
                    this.loadProductList();
                    return;
                }
                this.showAddModal = true;
                setTimeout(() => {
                    const modal = new bootstrap.Modal(document.getElementById('addModal'));
                    modal.show();

                    // Reference view: a searchable list replaces the select2 dropdown.
                    if (document.getElementById('pos-product-list')) {
                        this.productSearch = '';
                        this.loadProductList();
                        return;
                    }

                    // Init select2
                    $('#select_product').select2({
                        placeholder: 'Pilih produk',
                        dropdownParent: $('#addModal'),
                        ajax: {
                            url: '/ajax/listProduct', // ganti sesuai route
                            dataType: 'json',
                            delay: 250,
                            data: function(params) {
                                return {
                                    term: params.term,
                                    branch: $('#branch_id').val(),
                                    status: 'aktif', // contoh nilai statis
                                    sellable: 1,
                                    limit: 10 // contoh parameter tambahan
                                };
                            },
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data.map(item => {
                                        let qtyInCart = 0;
                                        if (typeof this.calculateUsedStock === 'function') {
                                            qtyInCart = this.calculateUsedStock(item.id);
                                        } else {
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                        }
                                        let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                        return {
                                            id: item.id,
                                            text: item.name,
                                            unit: item.unit,
                                            price: item.price,
                                            hpp: item.hpp,
                                            receipt: item.product_receipt,
                                            stock_available: stock_available,
                                            original_stock: item.get_stock?.stock_available ?? 0,
                                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                        };
                                    })
                                };
                            }
                        },
                        templateResult: data => {
                            if (data.loading) return data.text;
                            const stock = data.stock_available ?? 0;
                            const disabled = stock <= 0;
                            const $el = $(`<span class="${disabled ? 'text-muted' : ''}">${data.text} <span class="badge badge-light-${stock > 0 ? 'success' : 'danger'} ms-2">Stok: ${Math.round(stock * 100) / 100}</span></span>`);
                            if (disabled) {
                                $el.css('cursor', 'not-allowed');
                            }
                            return $el;
                        },
                        templateSelection: data => {
                            const stock = data.stock_available ?? 0;
                            if (stock <= 0) return $(`<span class="text-muted">${data.text} (Stok habis)</span>`);
                            return data.text;
                        }
                    }).on('select2:select', (e) => {
                        const data = e.params.data;
                        const stock = data.stock_available ?? 0;
                        if (stock <= 0) {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Stok tidak mencukupi',
                                text: 'Produk ' + data.text + ' tidak memiliki stok yang cukup.',
                            });
                            $('#select_product').val(null).trigger('change');
                            return;
                        }
                        this.applyPickedProduct(data);
                    });
                    this.attachListProductPicker({
                        selector: '#select_product',
                        title: 'Pilih Buah',
                        zeroLabel: 'Stok habis',
                        params: () => ({ branch: $('#branch_id').val(), status: 'aktif', limit: 10, sellable: 1 })
                    });
                }, 0);
            },
            applyPickedProduct(data) {
                this.addProduct.id = data.id;
                this.addProduct.name = data.text;
                this.addProduct.unit = data.unit.abbreviation;
                this.addProduct.price = data.price;
                this.addProduct.hpp = data.hpp ?? 0;
                this.addProduct.stock_available = data.stock_available ?? 0;
                this.addProduct.original_stock = data.original_stock ?? 0;
                this.addProduct.parent_id = data.parent_id ?? data.id;
                if (!(parseFloat(this.addProduct.qty) > 0)) this.addProduct.qty = 1;
                subtotal = this.addProduct.qty * this.addProduct.price;
                // skip formatRupiah undefined, let updateAddTotalFromQty handle it
                this.updateAddTotalFromQty();
            },
            rowStock(row) {
                return PosAddItem.availableStock(row, typeof this.calculateUsedStock === 'function' ? this.calculateUsedStock(row.id) : 0);
            },
            async loadProductList() {
                this.productListGuard = this.productListGuard || PosAddItem.createRequestGuard();
                const ticket = this.productListGuard.next();
                this.productListState = 'loading';
                try {
                    const query = {...PosAddItem.listQuery({term: this.productSearch, branch: $('#branch_id').val()}), sellable: 1};
                    const response = await fetch('/ajax/listProduct?' + new URLSearchParams(query), {headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    const data = await response.json();
                    if (!this.productListGuard.isCurrent(ticket)) return; // a newer search is already running
                    window.productStockMap = window.productStockMap || {};
                    data.forEach(item => {
                        window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                    });
                    this.productList = data.map(PosAddItem.mapProductRow).sort((a, b) => {
                        const aHas = this.rowStock(a) > 0 ? 0 : 1;
                        const bHas = this.rowStock(b) > 0 ? 0 : 1;
                        return aHas - bHas || String(a.text).localeCompare(String(b.text), 'id', {sensitivity: 'base'});
                    });
                    this.productListState = 'ready';
                } catch (error) {
                    if (!this.productListGuard.isCurrent(ticket)) return;
                    this.productList = [];
                    this.productListState = 'error';
                }
            },
            pickProduct(row) {
                const stock = this.rowStock(row);
                if (stock <= 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Stok tidak mencukupi',
                        text: 'Produk ' + row.text + ' tidak memiliki stok yang cukup.',
                    });
                    return;
                }
                this.applyPickedProduct({...row, stock_available: stock});
            },
            closeAddModal() {
                this.addEditRef = null;
                const referenceAddPage = this.isReferenceAddPage();
                this.showAddModal = false;
                if (referenceAddPage) {
                    this.showAddPage = false;
                    this.activeAddCategory = 'buah';
                }
                this.productSearch = '';
                const modal = referenceAddPage ? null : bootstrap.Modal.getInstance(document.getElementById('addModal'));
                if (modal) modal.hide();
                
                this.addProduct = {
                    id: null,
                    name: '',
                    unit: '',
                    price: 0,
                    hpp: 0,
                    discount: 0,
                    discountNominal: 0,
                    discountPercent: 0,
                    qty: '',
                    formattedAddTotalInput: this.formatRupiah(0)
                };
                $('#select_product').val(null).trigger('change');
            },
            updateAddTotalFromQty() {
                // The field starts empty (placeholder 0); typing 1 must give 1, never 01.
                const rawQty = String(this.addProduct.qty ?? '');
                if (/^0\d/.test(rawQty)) this.addProduct.qty = rawQty.replace(/^0+(?=\d)/, '');
                const qty = parseFloat(this.addProduct.qty) || 0;
                const price = parseFloat(this.addProduct.price) || 0;
                let input = parseFloat(this.addProduct.discountNominal || 0);
                let isPercent = this.addProduct.discountType === 'percent';
                if (isPercent && input > 100) {
                    input = 100;
                    this.addProduct.discountNominal = input;
                }
                if (!isPercent) {
                    let maxDiscount = qty < 1 ? (qty * price) : price;
                    if (input > maxDiscount) {
                        input = maxDiscount;
                        this.addProduct.discountNominal = input;
                    }
                }
                
                let totalDiscount = isPercent ? (qty * price * (input / 100)) : (qty < 1 ? input : (qty * input));
                let totalAfterDiscount = (qty * price) - totalDiscount;
                
                this.addProduct.discount = totalDiscount;
                this.addProduct.total = totalAfterDiscount;
                this.addProduct.formattedAddTotalInput = this.formatRupiah(totalAfterDiscount);
            },
            updateQtyFromAddTotal(e) {
                let raw = e.target.value.replace(/\./g, '').replace(/[^0-9]/g, '');
                let inputTotal = parseFloat(raw || 0);
                const price = parseFloat(this.addProduct.price || 1);
                
                let input = parseFloat(this.addProduct.discountNominal || 0);
                let isPercent = this.addProduct.discountType === 'percent';
                
                let qty;
                let totalDiscount;
                if (isPercent) {
                    let discountedPrice = price * (1 - input / 100);
                    if (discountedPrice === 0) {
                        qty = parseFloat(this.addProduct.qty || 1);
                        totalDiscount = qty * price;
                        inputTotal = 0;
                        e.target.value = this.formatRupiah(0);
                    } else {
                        qty = inputTotal / discountedPrice;
                        totalDiscount = qty * price * (input / 100);
                    }
                } else {
                    let qty_A = (inputTotal + input) / price;
                    let qty_B = (price - input > 0) ? (inputTotal / (price - input)) : (inputTotal === 0 ? 1 : -1);
                    if (qty_A < 1) {
                        qty = qty_A;
                        totalDiscount = input;
                    } else if (qty_B >= 1) {
                        qty = qty_B;
                        totalDiscount = qty * input;
                    } else {
                        qty = qty_A;
                        totalDiscount = input;
                    }
                }
                
                this.addProduct.qty = parseFloat(qty.toFixed(2));
                this.addProduct.total = inputTotal;
                this.addProduct.discount = totalDiscount;
                this.addProduct.formattedAddTotalInput = this.formatRupiah(inputTotal);
            },

            updateDiscountValue(e) {
                let raw = e.target.value.replace(/\./g, '').replace(/[^0-9]/g, '');
                let input = parseFloat(raw || 0);
                this.addProduct.discountType = this.typedDiscountUnit(input);
                const qty = parseFloat(this.addProduct.qty || 0);
                const price = parseFloat(this.addProduct.price || 0);
                let isPercent = this.addProduct.discountType === 'percent';
                if (isPercent) {
                    input = Math.min(input, 100);
                } else {
                    let maxDiscount = qty < 1 ? (qty * price) : price;
                    if (input > maxDiscount) {
                        input = maxDiscount;
                    }
                }
                
                e.target.value = this.formatRupiah(input);
                this.addProduct.discountNominal = input;
                
                let totalDiscount = isPercent ? (qty * price * (input / 100)) : (qty < 1 ? input : (qty * input));
                let totalAfterDiscount = (qty * price) - totalDiscount;
                
                this.addProduct.discount = totalDiscount;
                this.addProduct.discountPercent = isPercent ? input : 0;
                
                this.addProduct.total = totalAfterDiscount;
                this.addProduct.formattedAddTotalInput = this.formatRupiah(totalAfterDiscount);
            },
            formatRupiah(angka) {
                return angka.toLocaleString('id-ID');
            },
            get formattedAddPrice() {
                return this.formatRupiah(this.addProduct.price);
            },
            set formattedAddPrice(val) {
                const raw = val.replace(/\./g, '').replace(/[^0-9]/g, '');
                this.addProduct.price = Number(raw || 0);
                this.updateAddTotalFromQty();
            },
            get formattedAddTotal() {
                return this.formatRupiah(this.addProduct.qty * this.addProduct.price);
            },
            saveAddToCart() {
                if (!this.addProduct.id) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Produk belum dipilih',
                        text: 'Silakan pilih produk terlebih dahulu.',
                    });
                    return;
                }
                if (this.addProduct.price === null || this.addProduct.price === '') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Harga produk belum diisi',
                        text: 'Silakan isi harga produk terlebih dahulu.',
                    });
                    return;
                }
                if (this.addProduct.qty <= 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Kuantitas tidak valid',
                        text: 'Jumlah produk harus lebih dari 0.',
                    });
                    return;
                }
                
                let currentStock = parseFloat(this.addProduct.stock_available) || 0;
                if (parseFloat(this.addProduct.qty) > currentStock + 0.000001) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Stok tidak mencukupi',
                        text: 'Stok tersedia hanya ' + currentStock + ', sedangkan kuantitas yang diminta adalah ' + this.addProduct.qty + '.',
                    });
                    return;
                }

                // const isExist = this.cart.some(item => item.id === this.addProduct.id);
                // if (isExist) {
                //     Swal.fire({
                //         icon: 'warning',
                //         title: 'Produk sudah ditambahkan',
                //         text: 'Produk ini sudah ada di keranjang.',
                //     });
                //     return;
                // }

                const discount = Number(this.addProduct.discount || 0);
                const total_input = this.addProduct.total;
                if (this.addEditRef && this.addEditRef.type === 'product') {
                    const editIdx = this.cart.findIndex(i => i.key === this.addEditRef.key);
                    if (editIdx !== -1) {
                        Object.assign(this.cart[editIdx], {
                            id: this.addProduct.id,
                            name: this.addProduct.name,
                            price: this.addProduct.price,
                            hpp: this.addProduct.hpp,
                            qty: this.addProduct.qty,
                            unit: this.addProduct.unit,
                            discount: discount,
                            discountPercent: this.addProduct.discountPercent,
                            total_input: total_input,
                            original_stock: this.addProduct.original_stock,
                            parent_id: this.addProduct.parent_id,
                        });
                    }
                    this.closeAddModal();
                    return;
                }
                const key = Date.now() + Math.floor(Math.random() * 1000);

                this.cart.push({
                    key: key,
                    id: this.addProduct.id,
                    name: this.addProduct.name,
                    price: this.addProduct.price,
                    hpp: this.addProduct.hpp,
                    qty: this.addProduct.qty,
                    unit: this.addProduct.unit,
                    discount: discount,
                    discountPercent: this.addProduct.discountPercent,
                    total_input: total_input,
                    typeProduct: 'product',
                    original_stock: this.addProduct.original_stock,
                    parent_id: this.addProduct.parent_id,
                });

                // console.log('cart', this.cart);
                this.resetAddForm();
                if (this.isReferenceAddPage()) {
                    this.productSearch = '';
                    this.loadProductList();
                }
            },

            resetAddForm() {
                this.addProduct = {
                    id: null,
                    name: '',
                    unit: '',
                    price: 0,
                    hpp: 0,
                    discount: 0,
                    discountNominal: 0,
                    discountPercent: 0,
                    qty: '',
                    formattedAddTotalInput: this.formatRupiah(0)
                };
                // Reset Select2 input juga
                $('#select_product').val(null).trigger('change');
            },
            // End Add Product Section

            // Total
            totalProduk() {
                // return this.cart.reduce((sum, item) => sum + Number(item.qty), 0);
                return this.cart.length;
            },


            showCartModal: false, // di dalam return {...}
            openCartModal() {
                this.showCartModal = true;
                setTimeout(() => {
                    const modal = new bootstrap.Modal(document.getElementById('cartModal'));
                    modal.show();
                }, 0);
            },

            closeCartModal() {
                this.showCartModal = false;
                const modalEl = document.getElementById('cartModal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
            },

            // Update quantity item di cart
            updateCartItemQty(itemId, newQty) {
                if (newQty < 0.01) return; // Minimal qty 0.01

                const item = this.cart.find(i => i.id === itemId);
                if (item) {
                    const oldQty = item.qty;
                    let targetQty = parseFloat(newQty);

                    let usedOther = this.calculateUsedStock(item.id) - oldQty;
                    let maxAllowed = (parseFloat(item.original_stock) || 0) - usedOther;
                    
                    if (targetQty > maxAllowed) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Stok tidak mencukupi',
                            text: 'Sisa stok tersedia hanya ' + maxAllowed + '.',
                        });
                        targetQty = maxAllowed;
                        if (targetQty < 0.01) return; // Prevent setting to 0
                    }
                    item.qty = targetQty;

                    // Recalculate total_input proportionally
                    if (item.total_input && oldQty > 0) {
                        const originalTotal = item.total_input + item.discount;
                        const pricePerUnit = originalTotal / oldQty;
                        const discountPerUnit = item.discount / oldQty;
                        
                        item.discount = discountPerUnit * item.qty;
                        item.total_input = (pricePerUnit * item.qty) - item.discount;
                    } else {
                        item.total_input = item.price * item.qty;
                    }
                }
            },

            // Update discount item di cart
            updateCartItemDiscount(itemId, newDiscount) {
                const item = this.cart.find(i => i.id === itemId);
                if (item) {
                    item.discount = parseFloat(newDiscount) || 0;
                }
            },

            // Increment quantity
            incrementQty(itemId) {
                const item = this.cart.find(i => i.id === itemId);
                if (item) {
                    this.updateCartItemQty(itemId, item.qty + 1);
                }
            },

            // Decrement quantity
            decrementQty(itemId) {
                const item = this.cart.find(i => i.id === itemId);
                if (item && item.qty > 0.01) {
                    this.updateCartItemQty(itemId, Math.max(0.01, item.qty - 1));
                }
            },

            // Method untuk menghitung total quantity (jumlah items)
            getTotalQuantity() {
                return this.cart.reduce((total, item) => total + parseFloat(item.qty || 0), 0);
            },

            // Method untuk menghitung total price
            getTotalPrice() {
                return this.cart.reduce((sum, item) => {
                    const itemTotal = item.total_input !== undefined ? item.total_input : ((item.price * item.qty) - (item.discount || 0));
                    return sum + Math.max(0, itemTotal); // Pastikan tidak minus
                }, 0);
            },

            // Method untuk rincian total
            sanitizeNumber(value) {
                if (value == null) return null;

                if (typeof value === "string") {
                    return parseFloat(value.replace(/[^\d]/g, "")) || 0;
                }

                if (typeof value === "number") {
                    return value;
                }

                return 0; // fallback kalau tipenya aneh
            },

            get subtotal() {
                return this.cart.reduce((sum, item) => {
                    // Membersihkan total_input dari karakter non-angka
                    const cleanTotalInput = this.sanitizeNumber(item.total_input);

                    const total = (cleanTotalInput || (item.price * item.qty) - (item.discount || 0));
                    return sum + total;
                }, 0);
            },
            get diskonGlobalRupiah() {
                return this.diskonGlobalType === 'percent' ? this.subtotal * this.diskonGlobal / 100 : this.diskonGlobal;
            },
            get ongkirBersih() {
                const potongan = this.diskonOngkirType === 'percent' ? this.ongkirGlobal * this.diskonOngkir / 100 : this.diskonOngkir;
                return Math.max(0, this.ongkirGlobal - potongan);
            },
            get totalHargaKeseluruhan() {
                const totalSetelahDiskon = this.subtotal - this.diskonGlobalRupiah;
                const totalOngkir = this.ongkirBersih;

                this.checkGiftButton(totalSetelahDiskon);
                // Ongkir harus selalu ditambahkan
                // Whole rupiah, as the server saves it.
                return Math.round(Math.round(Math.max(totalSetelahDiskon + totalOngkir, 0) * 100) / 100);
            },
            // The typed number picks the unit: 100 or less is a percentage, above that rupiah. It is applied while
            // typing only, so a reopened draft keeps the unit it was saved with.
            typedDiscountUnit(value) {
                return value > 0 && value <= 100 ? 'percent' : 'amount';
            },
            updateDiskonGlobal(e) {
                let cursor = e.target.selectionStart;
                let oldLength = e.target.value.length;
                let val = parseFloat(e.target.value.replace(/[^\d]/g, '')) || 0;
                this.diskonGlobalType = this.typedDiscountUnit(val);
                
                val = Math.min(val, this.diskonGlobalType === 'percent' ? 100 : this.subtotal);
                
                e.target.value = this.formatRupiah(val);
                this.diskonGlobal = val;
                this.$nextTick(() => {
                    let newLength = e.target.value.length;
                    cursor = cursor + (newLength - oldLength);
                    e.target.setSelectionRange(cursor, cursor);
                });
            },
            updateOngkirGlobal(e) {
                let cursor = e.target.selectionStart;
                let oldLength = e.target.value.length;
                let val = parseFloat(e.target.value.replace(/[^\d]/g, '')) || 0;
                this.ongkirGlobal = val;
                
                // If ongkir changes, check if diskonOngkir > ongkirGlobal
                if (this.diskonOngkirType !== 'percent' && this.diskonOngkir > this.ongkirGlobal) {
                    this.diskonOngkir = this.ongkirGlobal;
                }
                
                e.target.value = this.formatRupiah(val);
                this.$nextTick(() => {
                    let newLength = e.target.value.length;
                    cursor = cursor + (newLength - oldLength);
                    e.target.setSelectionRange(cursor, cursor);
                });
            },
            updateDiskonOngkir(e) {
                let cursor = e.target.selectionStart;
                let oldLength = e.target.value.length;
                let val = parseFloat(e.target.value.replace(/[^\d]/g, '')) || 0;
                this.diskonOngkirType = this.typedDiscountUnit(val);
                
                val = Math.min(val, this.diskonOngkirType === 'percent' ? 100 : this.ongkirGlobal);
                
                e.target.value = this.formatRupiah(val);
                this.diskonOngkir = val;
                this.$nextTick(() => {
                    let newLength = e.target.value.length;
                    cursor = cursor + (newLength - oldLength);
                    e.target.setSelectionRange(cursor, cursor);
                });
            },
            formatRupiah(number) {
                number = this.sanitizeNumber(number) || 0;
                return number.toLocaleString("id-ID");
            },

            // Action save Transaction
            saveTransaction(doneCallback) {
                if (this.cart.length === 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Keranjang kosong',
                        text: 'Silakan tambahkan produk terlebih dahulu!',
                    });
                    if (typeof doneCallback === 'function') doneCallback();
                    return;
                }

                if (this.autoSaveTimeout) {
                    clearTimeout(this.autoSaveTimeout);
                    this.autoSaveTimeout = null;
                }
                this.autoSaveQueued = false;

                const customerId = document.querySelector('select[name="customer_id"]').value;
                const transactionDate = document.querySelector('input[name="date"]').value;
                const invoiceNumber = this.currentInvoiceNumber || document.querySelector('input[name="invoice_number"]').value;
                const ongkirDate = document.querySelector('input[name="ongkir_date"]').value;
                const ongkirTime = document.querySelector('input[name="ongkir_time"]').value;
                const note = document.querySelector('textarea[name="note"]').value;
                const courierId = document.querySelector('select[name="courier_id"]').value;
                const branchId = document.querySelector('select[name="branch_id"]').value;
                const branchProcessId = document.querySelector('select[name="branch_process_id"]').value;
                // const ongkirAddress = document.querySelector('textarea[name="ongkir_address"]').value;
                const ongkirAddress = document.querySelector('select[name="ongkir_address"]').value;

                if (this.ongkirGlobal > 0 && (courierId == null || courierId == '')) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Kurir belum dipilih',
                        text: 'Anda memasukkan biaya ongkir, tetapi tidak memilih kurir!',
                    });
                    if (typeof doneCallback === 'function') doneCallback();
                    return;
                }


                const data = {
                    customer_id: customerId,
                    date: transactionDate,
                    invoice_number: invoiceNumber,
                    items: this.cart,
                    parcel: this.parcel,
                    jus: this.jus,
                    subtotal: this.subtotal,
                    discount: this.diskonGlobal,
                    discount_type: this.diskonGlobalType,
                    ongkir: this.ongkirGlobal,
                    discount_ongkir: this.diskonOngkir,
                    discount_ongkir_type: this.diskonOngkirType,
                    ongkir_date: ongkirDate,
                    ongkir_time: ongkirTime,
                    total: this.totalHargaKeseluruhan,
                    status: 'draft',
                    note: note,
                    courier_id: courierId,
                    courier_type: document.querySelector('select[name="courier_type"]')?.value || null,
                    ongkir_address: ongkirAddress,
                    branch_id: branchId,
                    branch_process_id: branchProcessId,
                };

                // Simulasi kirim ke server
                const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
                fetch('/pos/save-transaction', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify(data, getCircularReplacer()),
                    })
                    .then(async (res) => {
                        const text = await res.text();
                        let json = {};
                        try {
                            json = text ? JSON.parse(text) : {};
                        } catch (e) {
                            json = {
                                message: 'Response server tidak valid. Periksa kemungkinan debug/dd di backend.'
                            };
                        }

                        if (!res.ok) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: json.message ?? 'Gagal menyimpan transaksi.',
                            });

                            if (typeof doneCallback === 'function') doneCallback();
                            return;
                        }

                        if (json.success === false) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: json.message ?? 'Gagal menyimpan transaksi.',
                            });

                            if (typeof doneCallback === 'function') doneCallback();
                            return;
                        }

                        if (typeof doneCallback === 'function') doneCallback();
                        redirectToHome();
                    })
                    .catch(err => {
                        Swal.fire({
                            icon: 'error',
                            title: 'Gagal',
                            text: 'Gagal menyimpan transaksi.',
                        });
                        console.error(err);
                        if (typeof doneCallback === 'function') doneCallback();
                    });
            },

            autoSaveDraft() {
                if (this.isEditing && this.originalStatus !== 'temp') {
                    return;
                }

                if (this.cart.length === 0 && this.parcel.length === 0 && this.jus.length === 0) {
                    return;
                }

                // Clear previous timeout
                if (this.autoSaveTimeout) {
                    clearTimeout(this.autoSaveTimeout);
                }

                // Debounce auto-save
                this.autoSaveTimeout = setTimeout(() => {
                    if (this.isAutoSaving) {
                        this.autoSaveQueued = true;
                        return;
                    }

                    this.isAutoSaving = true;
                    this.autoSaveQueued = false;
                    console.log('Auto-saving draft...');
                    const customerId = document.querySelector('select[name="customer_id"]').value;
                    const transactionDate = document.querySelector('input[name="date"]').value;
                    const invoiceInput = document.querySelector('input[name="invoice_number"]');
                    const invoiceNumber = this.currentInvoiceNumber || invoiceInput?.value || '';
                    const ongkirDate = document.querySelector('input[name="ongkir_date"]').value;
                    const ongkirTime = document.querySelector('input[name="ongkir_time"]').value;
                    const note = document.querySelector('textarea[name="note"]').value;
                    const courierId = document.querySelector('select[name="courier_id"]').value;
                    const branchId = document.querySelector('select[name="branch_id"]').value;
                    const branchProcessId = document.querySelector('select[name="branch_process_id"]').value;
                    const ongkirAddress = document.querySelector('select[name="ongkir_address"]').value;

                    const data = {
                        customer_id: customerId,
                        date: transactionDate,
                        invoice_number: invoiceNumber,
                        items: this.cart,
                        parcel: this.parcel,
                        jus: this.jus,
                        subtotal: this.subtotal,
                        discount: this.diskonGlobal,
                        discount_type: this.diskonGlobalType,
                        ongkir: this.ongkirGlobal,
                        discount_ongkir: this.diskonOngkir,
                        discount_ongkir_type: this.diskonOngkirType,
                        ongkir_date: ongkirDate,
                        ongkir_time: ongkirTime,
                        total: this.totalHargaKeseluruhan,
                        status: this.isEditing && this.originalStatus !== 'temp' ? this.originalStatus : 'temp',
                        note: note,
                        courier_id: courierId,
                        courier_type: document.querySelector('input[name="courier_type"]')?.value || null,
                        ongkir_address: ongkirAddress,
                        branch_id: branchId,
                        branch_process_id: branchProcessId,
                    };
                        fetch('/pos/save-transaction', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                            },
                            body: JSON.stringify(data, getCircularReplacer()),
                        })
                        .then(async res => {
                            const json = await res.json().catch(() => ({}));

                            if (res.ok && json.success) {
                                if (json.invoice_number) {
                                    this.currentInvoiceNumber = json.invoice_number;
                                    if (invoiceInput) {
                                        invoiceInput.value = json.invoice_number;
                                    }
                                }
                                console.log('Draft saved successfully');
                                return;
                            }

                            throw new Error(json.message || 'Auto-save failed');
                        })
                        .catch(err => {
                            console.error('Auto-save failed:', err);
                        })
                        .finally(() => {
                            this.isAutoSaving = false;

                            if (this.autoSaveQueued) {
                                this.autoSaveQueued = false;
                                this.autoSaveDraft();
                            }
                        });
                }, 2000); // 2 second delay
            },
            // Save Order Book
            saveToOrderBook() {
                if (this.cart.length === 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Keranjang kosong',
                        text: 'Silakan tambahkan produk terlebih dahulu!',
                    });
                    return;
                }

                if (this.autoSaveTimeout) {
                    clearTimeout(this.autoSaveTimeout);
                    this.autoSaveTimeout = null;
                }
                this.autoSaveQueued = false;

                const customerId = document.querySelector('select[name="customer_id"]').value;
                const transactionDate = document.querySelector('input[name="date"]').value;
                const invoiceNumber = this.currentInvoiceNumber || document.querySelector('input[name="invoice_number"]').value;
                const ongkirDate = document.querySelector('input[name="ongkir_date"]').value;
                const ongkirTime = document.querySelector('input[name="ongkir_time"]').value;
                const note = document.querySelector('textarea[name="note"]').value;
                const courierId = document.querySelector('select[name="courier_id"]').value;
                const branchId = document.querySelector('select[name="branch_id"]').value;
                const branchProsesId = document.querySelector('select[name="branch_process_id"]').value;
                // const ongkirAddress = document.querySelector('textarea[name="ongkir_address"]').value;
                const ongkirAddress = document.querySelector('select[name="ongkir_address"]').value;

                if (this.ongkirGlobal > 0 && (courierId == null || courierId == '')) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Kurir belum dipilih',
                        text: 'Anda memasukkan biaya ongkir, tetapi tidak memilih kurir!',
                    });
                    if (typeof doneCallback === 'function') doneCallback();
                    return;
                }


                const data = {
                    customer_id: customerId,
                    date: transactionDate,
                    invoice_number: invoiceNumber,
                    items: this.cart,
                    parcel: this.parcel,
                    jus: this.jus,
                    subtotal: this.subtotal,
                    discount: this.diskonGlobal,
                    discount_type: this.diskonGlobalType,
                    ongkir: this.ongkirGlobal,
                    discount_ongkir: this.diskonOngkir,
                    discount_ongkir_type: this.diskonOngkirType,
                    ongkir_date: ongkirDate,
                    ongkir_time: ongkirTime,
                    total: this.totalHargaKeseluruhan,
                    process_status: 'pending',
                    note: note,
                    courier_id: courierId,
                    courier_type: document.querySelector('input[name="courier_type"]')?.value || null,
                    ongkir_address: ongkirAddress,
                    branch_id: branchId,
                    branch_process_id: branchProsesId,
                };

                // Simulasi kirim ke server
                const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
                fetch('/pos/save-transaction', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify(data, getCircularReplacer()),
                    })
                    .then(async (res) => {
                        const text = await res.text();
                        let json = {};
                        try {
                            json = text ? JSON.parse(text) : {};
                        } catch (e) {
                            json = {
                                message: 'Response server tidak valid. Periksa kemungkinan debug/dd di backend.'
                            };
                        }

                        // Jika server mengembalikan error (HTTP bukan 200)
                        if (!res.ok) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: json.message ?? 'Gagal menyimpan transaksi.',
                            });

                            if (typeof doneCallback === 'function') doneCallback();
                            return; // ⛔ STOP — jangan redirect
                        }

                        // Jika JSON success = false
                        if (json.success === false) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: json.message ?? 'Gagal menyimpan transaksi.',
                            });

                            if (typeof doneCallback === 'function') doneCallback();
                            return; // ⛔ STOP redirect
                        }

                        // Jika sukses → baru redirect
                        if (typeof doneCallback === 'function') doneCallback();
                        redirectToPayment(json.transaksi_id);
                    })

                    .catch(err => {
                        Swal.fire({
                            icon: 'error',
                            title: 'Gagal',
                            text: 'Gagal menyimpan transaksi.',
                        });
                        console.error(err);
                        if (typeof doneCallback === 'function') doneCallback();
                    });
            },
            // Pembayaran
            goToPayment(doneCallback) {
                if (this.cart.length === 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Keranjang kosong',
                        text: 'Silakan tambahkan produk terlebih dahulu!',
                    });
                    if (typeof doneCallback === 'function') doneCallback();
                    return;
                }
                const customerId = document.querySelector('select[name="customer_id"]').value;
                const transactionDate = document.querySelector('input[name="date"]').value;
                const invoiceNumber = document.querySelector('input[name="invoice_number"]').value;
                const ongkirDate = document.querySelector('input[name="ongkir_date"]').value;
                const ongkirTime = document.querySelector('input[name="ongkir_time"]').value;
                const note = document.querySelector('textarea[name="note"]').value;
                const courierId = document.querySelector('select[name="courier_id"]').value;
                const branchId = document.querySelector('select[name="branch_id"]').value;
                const branchProsesId = document.querySelector('select[name="branch_process_id"]').value;
                // const ongkirAddress = document.querySelector('textarea[name="ongkir_address"]').value;
                const ongkirAddress = document.querySelector('select[name="ongkir_address"]').value;
                console.table(this.ongkirGlobal, courierId);

                const data = {
                    customer_id: customerId,
                    date: transactionDate,
                    invoice_number: invoiceNumber,
                    items: this.cart,
                    parcel: this.parcel,
                    jus: this.jus,
                    subtotal: this.subtotal,
                    discount: this.diskonGlobal,
                    discount_type: this.diskonGlobalType,
                    ongkir: this.ongkirGlobal,
                    discount_ongkir: this.diskonOngkir,
                    discount_ongkir_type: this.diskonOngkirType,
                    ongkir_date: ongkirDate,
                    ongkir_time: ongkirTime,
                    total: this.totalHargaKeseluruhan,
                    status: 'draft',
                    note: note,
                    courier_id: courierId,
                    ongkir_address: ongkirAddress,
                    branch_id: branchId,
                    branch_process_id: branchProsesId,
                };

                // Simulasi kirim ke server
                const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
                fetch('/pos/save-transaction', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify(data, getCircularReplacer()),
                    })
                    .then(async (res) => {
                        const text = await res.text();
                        let json = {};
                        try {
                            json = text ? JSON.parse(text) : {};
                        } catch (e) {
                            json = {
                                message: 'Response server tidak valid. Periksa kemungkinan debug/dd di backend.'
                            };
                        }

                        // Jika server mengembalikan error (HTTP bukan 200)
                        if (!res.ok) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: json.message ?? 'Gagal menyimpan transaksi.',
                            });

                            if (typeof doneCallback === 'function') doneCallback();
                            return; // ⛔ STOP — jangan redirect
                        }

                        // Jika JSON success = false
                        if (json.success === false) {
                            Swal.fire({
                                icon: 'error',
                                title: 'Gagal',
                                text: json.message ?? 'Gagal menyimpan transaksi.',
                            });

                            if (typeof doneCallback === 'function') doneCallback();
                            return; // ⛔ STOP redirect
                        }

                        // Jika sukses → baru redirect
                        if (typeof doneCallback === 'function') doneCallback();
                        redirectToPayment(json.transaksi_id);
                    })
                    .catch(err => {
                        Swal.fire({
                            icon: 'error',
                            title: 'Gagal',
                            text: 'Gagal menyimpan transaksi.',
                        });
                        console.error(err);
                        if (typeof doneCallback === 'function') doneCallback();
                    });
            },

            resetPOS() {
                this.cart = [];
                this.diskonGlobal = 0;
                this.diskonGlobalType = 'amount';
                this.ongkirGlobal = 0;
                this.diskonOngkir = 0;
                this.diskonOngkirType = 'amount';
                this.subtotal = 0;
                this.totalHargaKeseluruhan = 0;
            },

            addCustomer() {
                // This page makes modals static; the customer sheet closes on a tap outside (and Esc).
                const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('customerModal'), { backdrop: true, keyboard: true });
                modal.show();
            },

            saveCustomer() {
                const modal = bootstrap.Modal.getInstance(document.getElementById('customerModal'));
                const name = document.querySelector('[x-model="customerName"]').value;
                const phone = document.querySelector('[x-model="customerPhone"]').value;
                const address = document.querySelector('[x-model="customerAddress"]').value;

                if (!name || !phone) {
                    Swal.fire('Lengkapi data', 'Nama dan nomor telepon wajib diisi.', 'warning');
                    return;
                }

                fetch('/pos/customers', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({
                            name,
                            phone,
                            address
                        })
                    })
                    .then(res => res.json())
                    .then(res => {
                        if (res.success) {
                            modal.hide();
                            console.log(res);

                            const c = res.customer;

                            // Buat <option> baru dengan atribut tambahan
                            const option = new Option(c.name, c.id, true, true);
                            $(option).attr({
                                'data-name': c.name,
                                'data-address': c.address,
                                'data-whatsapp': c.phone,
                                'data-tier_id': c.tier_id || '',
                                'data-tier_name': c.tier_name || '-',
                                'data-tier_style': c.tier_style || 'badge-light-secondary'
                            });

                            // Tambahkan ke select2
                            $('#customer_id').append(option).trigger('change');
                            $('#ongkir_address').text(c.address);

                            document.querySelector('[x-model="customerName"]').value = '';
                            document.querySelector('[x-model="customerPhone"]').value = '';
                            document.querySelector('[x-model="customerAddress"]').value = '';

                            // Swal.fire('Berhasil', 'Customer berhasil ditambahkan.', 'success');
                        } else {
                            Swal.fire('Gagal', res.message ?? 'Gagal menyimpan customer.', 'error');
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire('Error', 'Terjadi kesalahan saat menyimpan.', 'error');
                    });
            },

            // Gift Modal
            openGiftModal() {
                this.showGiftModal = true;
                setTimeout(() => {
                    const modal = new bootstrap.Modal(document.getElementById('giftModal'));
                    modal.show();

                    // Init select2
                    $('#select_gift').select2({
                        placeholder: 'Pilih produk',
                        language: {
                            errorLoading: function() {
                                return "Tidak ada Hadiah yang tersedia.";
                            }
                        },
                        dropdownParent: $('#giftModal'),
                        ajax: {
                            // url: '/tier/get-gift/' + $('#tier_id').val(), // ganti sesuai route
                            url: '/ajax/listProduct', // ganti sesuai route
                            dataType: 'json',
                            delay: 250,
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data.map(item => {
                                        let qtyInCart = 0;
                                        if (typeof this.calculateUsedStock === 'function') {
                                            qtyInCart = this.calculateUsedStock(item.id);
                                        } else {
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                        }
                                        let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                        return {
                                            id: item.id,
                                            text: item.name,
                                            unit: item.unit,
                                            price: item.price,
                                            hpp: item.hpp,
                                            receipt: item.product_receipt,
                                            stock_available: stock_available,
                                            original_stock: item.get_stock?.stock_available ?? 0,
                                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                        };
                                    })
                                };
                            }
                        }
                    }).on('select2:select', (e) => {
                        const data = e.params.data;
                        this.addProduct.id = data.id;
                        this.addProduct.name = data.text;
                        this.addProduct.unit = data.unit.abbreviation;
                        this.addProduct.price = data.price;
                        this.addProduct.hpp = data.hpp ?? 0;
                        subtotal = this.addProduct.qty * this.addProduct.price;
                        this.addProduct.formattedAddTotalInput = this.formatRupiah(this.addProduct
                            .total);
                        this.updateAddTotalFromQty();
                    });
                    this.attachListProductPicker({
                        selector: '#select_gift',
                        title: 'Pilih Hadiah',
                        zeroLabel: 'Stok habis',
                        params: () => ({})
                    });
                }, 0);
            },
            closeGiftModal() {
                this.showGiftModal = false;
                const modal = bootstrap.Modal.getInstance(document.getElementById('giftModal'));
                if (modal) modal.hide();
            },
            saveGiftToCart() {
                if (!this.addProduct.id) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Produk belum dipilih',
                        text: 'Silakan pilih produk terlebih dahulu.',
                    });
                    return;
                }

                const isExist = this.cart.some(item => item.id === this.addProduct.id);
                if (isExist) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Produk sudah ditambahkan',
                        text: 'Produk ini sudah ada di keranjang.',
                    });
                    return;
                }

                const discount = Number(this.addProduct.discount || 0);
                const total_input = this.addProduct.total;

                this.cart.push({
                    id: this.addProduct.id,
                    name: this.addProduct.name,
                    price: 0,
                    hpp: this.addProduct.hpp,
                    qty: this.addProduct.qty,
                    unit: this.addProduct.unit,
                    discount: discount,
                    discountPercent: this.addProduct.discountPercent,
                    total_input: 0,
                    typeProduct: 'gift', // Tambahkan tipe produk
                });

                // console.log('cart', this.cart);
                this.resetAddForm();
            },

            checkGiftButton(total) {
                // console.log('minimalPurchase', this.minimalPurchase, 'total', total);
                const customerId = document.getElementById('customer_id').value;
                if (total > this.minimalPurchase && customerId != 0) {
                    this.isShowGiftButton = true;
                } else {
                    this.isShowGiftButton = false;
                }
            },

            // Parcel Modal
            openParcelModal() {
                const referenceAddPage = this.isReferenceAddPage();
                if (referenceAddPage) {
                    this.showAddPage = true;
                    this.activeAddCategory = 'parcel';
                } else {
                    this.showParcelModal = true;
                }
                setTimeout(() => {
                    const jasaEl = document.getElementById('parcel_edit_jasa');
                    if (jasaEl) jasaEl.value = 0;

                    const kemasanEl = document.getElementById('kemasan_edit_price');
                    if (kemasanEl) kemasanEl.value = 0;
                    if (!referenceAddPage) {
                        const modal = new bootstrap.Modal(document.getElementById('parcelModal'));
                        modal.show();
                    }
                    if ($('#select_kemasan').hasClass('select2-hidden-accessible')) return;

                    // Init select2
                    $('#select_kemasan').select2({
                        placeholder: 'Pilih kemasan',
                        language: {
                            errorLoading: function() {
                                return "Belum ada kemasan yang dibuat.";
                            }
                        },
                        dropdownParent: $('#parcelModal'),
                        ajax: {
                            url: '/ajax/listProduct', // ganti sesuai route
                            dataType: 'json',
                            delay: 250,
                            data: function(params) {
                                return {
                                    term: params.term, // term dari select2 untuk pencarian
                                    branch: $('#branch_id').val(),
                                    type: 'kemasan', // contoh ambil dari input lain
                                    status: 'aktif', // contoh nilai statis
                                    limit: 10 // contoh parameter tambahan
                                };
                            },
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data.map(item => {
                                        let qtyInCart = 0;
                                        if (typeof this.calculateUsedStock === 'function') {
                                            qtyInCart = this.calculateUsedStock(item.id);
                                        } else {
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                        }
                                        let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                        return {
                                            id: item.id,
                                            text: item.name,
                                            unit: item.unit,
                                            price: item.price,
                                            hpp: item.hpp,
                                            receipt: item.product_receipt,
                                            stock_available: stock_available,
                                            original_stock: item.get_stock?.stock_available ?? 0,
                                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                        };
                                    })
                                };
                            }
                        },
                        templateResult: data => {
                            if (data.loading) return data.text;
                            const stock = data.stock_available ?? 0;
                            const disabled = stock <= 0;
                            const $el = $(`<span class="${disabled ? 'text-muted' : ''}">${data.text} <span class="badge badge-light-${stock > 0 ? 'success' : 'danger'} ms-2">Stok: ${Math.round(stock * 100) / 100}</span></span>`);
                            if (disabled) {
                                $el.css('cursor', 'not-allowed');
                            }
                            return $el;
                        },
                        templateSelection: data => {
                            const stock = data.stock_available ?? 0;
                            if (stock <= 0 && data.id) return $(`<span class="text-muted">${data.text} (Stok habis)</span>`);
                            return data.text;
                        }
                    }).on('select2:select', (e) => {
                        const data = e.params.data;
                        const stock = data.stock_available ?? 0;
                        if (stock <= 0) {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Stok tidak mencukupi',
                                text: 'Kemasan ' + data.text + ' tidak memiliki stok yang cukup.',
                            });
                            $('#select_kemasan').val(null).trigger('change');
                            return;
                        }
                        $('#kemasan_price').val(data.price.toLocaleString());
                        this.updateAddTotalFromQty();
                    });
                }, 0);
            },
            closeParcelModal() {
                const referenceAddPage = this.isReferenceAddPage();
                this.showParcelModal = false;
                if (referenceAddPage) {
                    this.showAddPage = false;
                    this.activeAddCategory = 'buah';
                }
                const modal = referenceAddPage ? null : bootstrap.Modal.getInstance(document.getElementById('parcelModal'));
                if (modal) modal.hide();
                
                // Alpine 3 has no node.__x: read the component state through Alpine.$data.
                const parcelNode = document.getElementById('parcelModal');
                if (parcelNode && window.Alpine) {
                    const instance = Alpine.$data(parcelNode);
                    if (instance && typeof instance.resetForm === 'function') instance.resetForm();
                }
                
                const budgetInput = document.getElementById('parcel_budget');
                const quantityInput = document.getElementById('parcel_qty');
                const serviceFeeInput = document.getElementById('parcel_jasa');
                if (budgetInput) budgetInput.value = '';
                if (quantityInput) quantityInput.value = 1;
                if (serviceFeeInput) serviceFeeInput.value = '';
                $('#select_kemasan').val(null).trigger('change');
            },

            closeParcelEditModal() {
                this.showParcelEditModal = false;
                const modal = bootstrap.Modal.getInstance(document.getElementById('parcelEditModal'));
                if (modal) modal.hide();
                
                let parcelFormNodes = document.querySelectorAll('[x-data="parcelForm()"]');
                parcelFormNodes.forEach(node => {
                    if (node.id === 'parcelEditModal' && node.__x) {
                        let instance = node.__x.$data;
                        instance.parcels = [];
                        instance.totalAll = 0;
                        instance.qtyParcel = 1;
                        instance.budgetParcel = '';
                    }
                });
                
                document.getElementById('parcel_edit_budget').value = '';
                document.getElementById('parcel_edit_qty').value = 1;
                document.getElementById('parcel_edit_jasa').value = '';
                $('#select_edit_kemasan').val(null).trigger('change');
            },

            saveParcelToCart(index) {
                let item = this.parcels[index];
                // console.log('Saving parcel to cart:', item);
                if (!item.product) {
                    alert('Pilih parcel terlebih dahulu');
                    return;
                }

                // Akses posApp dari luar
                let posAppInstance = document.querySelector('[x-ref=posApp]').__x.$data;

                posAppInstance.cart.push({
                    id: item.product,
                    name: item.name,
                    qty: item.qty,
                    budget: item.price
                });

                this.removeParcel(index);
            },

            // Edit Parcel on the reference add page (same form as Tambah Parcel, button "Simpan").
            openEditParcelPage(item) {
                const selectedParcel = this.parcel.find(i => i.id === item.id) || null;
                const parcelData = Array.isArray(selectedParcel?.data) ? selectedParcel.data : [];
                this.editItem = {...item};
                this.openParcelModal();
                setTimeout(() => {
                    const node = document.getElementById('parcelModal');
                    const form = node && window.Alpine ? Alpine.$data(node) : null;
                    if (!form) return;
                    form.resetForm();
                    form.editId = item.id;
                    form.setParcelId(item.id);
                    parcelData.forEach(row => {
                        form.setParcel({
                            product: row.product,
                            name: row.name,
                            unit: row.unit?.abbreviation ?? row.unit?.name ?? row.unit ?? '',
                            displayName: row.displayName ?? '',
                            priceAwal: row.priceAwal ?? row.price,
                            qty: row.qty || 1,
                            price: row.price,
                            priceFormatted: this.formatRupiah(row.price),
                            hpp: row.hpp || 0,
                            original_stock: row.original_stock || 0,
                            stock_available: row.stock_available || 0
                        });
                    });
                    $('#parcel_budget').val(this.formatRupiah(selectedParcel?.budget ?? item.price ?? 0));
                    $('#parcel_qty').val(selectedParcel?.qty ?? item.qty ?? 1);
                    const editFee = selectedParcel?.fee ?? item.fee ?? 0;
                    $('#parcel_jasa').val(editFee ? this.formatRupiah(editFee) : '');
                    $('#kemasan_price').val(selectedParcel?.kemasanPrice ?? item.kemasanPrice ?? 0);
                    const kemasanId = selectedParcel?.kemasanId ?? item.kemasanId ?? null;
                    const kemasanName = selectedParcel?.kemasan ?? selectedParcel?.kemasanName ?? item.kemasanName ?? null;
                    if (kemasanId) {
                        $('#select_kemasan').empty().append(new Option(kemasanName, kemasanId, true, true));
                        form.kemasanName = (typeof defaultKemasanName !== 'undefined' && kemasanName === defaultKemasanName) ? '' : (kemasanName || '');
                    }
                    form.updateTotal();
                }, 80);
            },

            openEditParcelModal(item) {
                if (this.isReferenceAddPage()) { this.openEditParcelPage(item); return; }
                console.log('Opening edit parcel for item:', item);
                this.editItem = {
                    ...item
                }; // salin data item
                const selectedParcel = this.parcel.find(i => i.id === this.editItem.id) || null;
                const parcelData = Array.isArray(selectedParcel?.data) ? selectedParcel.data : [];
                console.log('parcel Data', parcelData, 'item', item, 'selectedParcel', selectedParcel);
                let modalEl = document.getElementById('parcelEditModal');

                const jasaEl = document.getElementById('parcel_jasa');
                if (jasaEl) jasaEl.value = 0;
                const kemasanEl = document.getElementById('kemasan_price');
                if (kemasanEl) kemasanEl.value = 0;

                let parcelFormInstance = Alpine.$data(modalEl);

                Alpine.nextTick(() => {
                    // ambil instance alpine di modal
                    // let parcelFormInstance = Alpine.$data(modalEl);
                    parcelFormInstance.resetParcel();
                    parcelData.forEach((item, index) => {
                        const parcelItem = {
                            product: item.product,
                            name: item.name,
                            unit: item.unit?.abbreviation ?? item.unit?.name ?? item.unit ?? '',
                            displayName: item.displayName ?? '',
                            priceAwal: item.priceAwal ?? item.price,
                            qty: item.qty || 1,
                            price: item.price,
                            priceFormatted: this.formatRupiah(item.price),
                            hpp: item.hpp || 0,
                            original_stock: item.original_stock || 0,
                            stock_available: item.stock_available || 0
                        };

                        // push ke Alpine
                        parcelFormInstance.setParcel(parcelItem);
                    });
                    parcelFormInstance.setParcelId(item.id);
                    setTimeout(() => {
                        parcelFormInstance.initSelect2();
                    }, 50);
                });

                const parcelQty = selectedParcel?.qty ?? item.qty ?? 1;
                const parcelBudget = selectedParcel?.budget ?? item.price ?? 0;
                const parcelFee = selectedParcel?.fee ?? item.fee ?? 0;
                const kemasanPrice = selectedParcel?.kemasanPrice ?? item.kemasanPrice ?? 0;
                const kemasanId = selectedParcel?.kemasanId ?? item.kemasanId ?? null;
                const kemasanName = selectedParcel?.kemasan ?? selectedParcel?.kemasanName ?? item.kemasanName ?? null;

                $('#parcel_edit_qty').val(parcelQty);
                $('#parcel_edit_budget').val(this.formatRupiah(parcelBudget || 0));
                $('#parcel_edit_jasa').val(this.formatRupiah(parcelFee || 0));
                $('#kemasan_edit_price').val(kemasanPrice || 0);
                $('#select_edit_kemasan').select2({
                    placeholder: 'Pilih kemasan',
                    language: {
                        errorLoading: function() {
                            return "Belum ada kemasan yang dibuat.";
                        }
                    },
                    dropdownParent: $('#parcelEditModal'),
                    ajax: {
                        url: '/ajax/listProduct', // ganti sesuai route
                        dataType: 'json',
                        delay: 250,
                        data: function(params) {
                            return {
                                term: params.term, // term dari select2 untuk pencarian
                                branch: $('#branch_id').val(),
                                type: 'kemasan', // contoh ambil dari input lain
                                status: 'aktif', // contoh nilai statis
                                limit: 10 // contoh parameter tambahan
                            };
                        },
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data.map(item => {
                                        let qtyInCart = 0;
                                        if (typeof this.calculateUsedStock === 'function') {
                                            qtyInCart = this.calculateUsedStock(item.id);
                                        } else {
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                        }
                                        let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                        return {
                                            id: item.id,
                                            text: item.name,
                                            unit: item.unit,
                                            price: item.price,
                                            hpp: item.hpp,
                                            receipt: item.product_receipt,
                                            stock_available: stock_available,
                                            original_stock: item.get_stock?.stock_available ?? 0,
                                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                        };
                                    })
                                };
                            }
                    },
                    templateResult: data => {
                        if (data.loading) return data.text;
                        const stock = data.stock_available ?? 0;
                        const disabled = stock <= 0;
                        const $el = $(`<span class="${disabled ? 'text-muted' : ''}"><strong>${data.text}</strong> <span class="badge bg-${stock > 0 ? 'success' : 'danger'}">Sisa: ${Math.round(stock * 100) / 100}</span></span>`);
                        if (disabled) {
                            $el.css('cursor', 'not-allowed');
                        }
                        return $el;
                    },
                    templateSelection: data => {
                        const stock = data.stock_available ?? 0;
                        if (stock <= 0 && data.id) return $(`<span class="text-muted">${data.text} (Stok habis)</span>`);
                        return data.text;
                    }
                }).on('select2:select', (e) => {
                    const data = e.params.data;
                    const stock = data.stock_available ?? 0;
                    if (stock <= 0) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Stok tidak mencukupi',
                            text: 'Kemasan ' + data.text + ' tidak memiliki stok yang cukup.',
                        });
                        $('#select_edit_kemasan').val(null).trigger('change');
                        return;
                    }
                    $('#kemasan_edit_price').val(data.price.toLocaleString());
                    this.updateAddTotalFromQty();
                });
                if (kemasanId) {
                    let option = new Option(kemasanName, kemasanId, true, true);
                    $('#select_edit_kemasan')
                        .append(option)
                        .trigger('change');
                }
                this.editModal = true;

                setTimeout(() => {
                    const modal = new bootstrap.Modal(document.getElementById('parcelEditModal'));
                    modal.show();
                }, 0);
            },

            // For Edit

            formatShortNumber(num) {
                num = parseInt(num.toString().replace(/\./g, '')) || 0; // hapus titik & jadi integer

                if (num >= 1_000_000_000) {
                    return (num / 1_000_000_000).toFixed(1).replace(/\.0$/, '') + 'B';
                } else if (num >= 1_000_000) {
                    return (num / 1_000_000).toFixed(1).replace(/\.0$/, '') + 'M';
                } else if (num >= 1_000) {
                    return (num / 1_000).toFixed(1).replace(/\.0$/, '') + 'K';
                }
                return num.toString();
            },

            loadExistingData(transactionData, detail) {
                this.cart = [];
                this.parcel = [];
                this.jus = [];

                // A production is not linked to its line. Stock is used up by the first lines of a juice, so the
                // productions belong to its last lines.
                const byId = (a, b) => a.id - b.id;
                const unmatched = [...(transactionData.productions || [])].sort(byId);
                const productionOfLine = new Map();
                detail.filter(line => line.type == 'jus').sort(byId).reverse().forEach(line => {
                    const index = unmatched.map(p => p.product_id).lastIndexOf(line.product_id);
                    if (index !== -1) productionOfLine.set(line, unmatched.splice(index, 1)[0]);
                });

                // Load existing cart items
                detail.map(item => {
                    let id = item.product_id;
                    const key = Date.now() + Math.floor(Math.random() * 1000);
                    if (item.type == 'parcel') {
                        id = 'parcel' + item.product_id + this.formatShortNumber(item.price) + '_' + key;
                    } else if (item.type == 'jus') {
                        id = 'jus' + item.product_id + '_' + key;
                    }
                    let productName = item.type == 'parcel' ? item.product.description : item.product.name;
                    let total = this.sanitizeNumber(Number(item.subtotal || 0));
                    const obj = {
                        key: key,
                        id: id,
                        name: productName,
                        price: this.sanitizeNumber(Number(item.price || 0)), // pastikan number dulu
                        hpp: parseFloat(item.hpp || 0),
                        qty: this.sanitizeNumber(Number(item.quantity)),
                        unit: item.product.unit?.abbreviation ?? '',
                        discount: this.sanitizeNumber(Number(item.discount || 0)),
                        discountPercent: item.discountPercent || 0,
                        fee: item.product.fee || 0,
                        kemasanId: item.parcel ? item.parcel.id : null,
                        kemasanName: item.parcel ? item.parcel.name : null,
                        kemasanPrice: item.parcel ? item.parcel.price : null,
                        total_input: total,
                        typeProduct: item.type || 'product',
                    };
                    this.cart.push(obj);

                    if (item.type == 'parcel') {
                        let percelDatas = [];
                        const branchId = transactionData.branch_id ?? transactionData.branch?.id ?? $('#branch_id').val();
                        const parentParcelQty = this.sanitizeNumber(Number(item.quantity || 1)) || 1;
                        const parcelDetails = Array.isArray(item.product?.production_parcel_details) ? item.product.production_parcel_details : [];

                        parcelDetails.forEach(detailItem => {
                            const totalQty = this.sanitizeNumber(Number(detailItem.quantity || 0));
                            const qtyPerParcel = parentParcelQty > 0 ? totalQty / parentParcelQty : totalQty;
                            const branchPrice = detailItem.product?.product_branches?.find(branchProduct =>
                                String(branchProduct.branch_id) === String(branchId)
                            )?.price;
                            const fallbackBasePrice = this.sanitizeNumber(Number(branchPrice ?? detailItem.product?.price ?? 0));
                            const normalizedQty = qtyPerParcel > 0 ? qtyPerParcel : 1;
                            const storedBasePrice = this.sanitizeNumber(Number(detailItem.price_awal || 0));
                            const storedLinePrice = this.sanitizeNumber(Number(detailItem.price || 0));
                            const basePrice = storedBasePrice > 0
                                ? storedBasePrice
                                : (storedLinePrice > 0 && normalizedQty > 0
                                    ? storedLinePrice / normalizedQty
                                    : fallbackBasePrice);
                            const linePrice = storedLinePrice > 0 ? storedLinePrice : (basePrice * normalizedQty);

                            const parcelData = {
                                product: detailItem.product_id,
                                name: detailItem.product?.name ?? 'unknown',
                                unit: detailItem.product?.unit?.abbreviation ?? detailItem.product?.unit?.name ?? '',
                                displayName: detailItem.product?.name && (detailItem.product?.unit?.abbreviation ?? detailItem.product?.unit?.name)
                                    ? `${detailItem.product.name} (${detailItem.product.unit?.abbreviation ?? detailItem.product.unit?.name})`
                                    : (detailItem.product?.name ?? 'unknown'),
                                priceAwal: basePrice,
                                hpp: parseFloat(detailItem.product?.hpp ?? 0),
                                price: linePrice,
                                priceFormatted: this.formatRupiah(linePrice),
                                qty: qtyPerParcel,
                                original_stock: parseFloat(detailItem.product?.get_stock?.stock_available ?? 0),
                                stock_available: parseFloat(detailItem.product?.get_stock?.stock_available ?? 0),
                            };
                            percelDatas.push(parcelData);
                        });

                        const parcels = {
                            id: id,
                            budget: parseInt(item.price, 10),
                            qty: item.quantity,
                            // A parcel whose basket is one of its ingredients has no separate packaging.
                            kemasan: item.parcel?.name ?? '',
                            kemasanId: item.parcel?.id ?? null,
                            kemasanPrice: item.parcel?.price ?? 0,
                            hpp: parseFloat(item.hpp || 0),
                            fee: parseInt(item.product.fee, 10) || 0,
                            data: percelDatas,
                            type: 'parcel',
                        };

                        this.parcel.push(parcels);
                    }

                    if (item.type == 'jus') {
                        let prod = productionOfLine.get(item);
                        let receiptProducts = [];
                        let receiptProductsQty = [];
                        let receiptProductsText = [];
                        let receiptProductsOriginalStock = [];

                        if (prod) {
                            // Ambil bahan dari production detail jika ada record produksi
                            let details = prod.production_details || prod.productionDetails;
                            if (details) {
                                details.forEach(d => {
                                    receiptProducts.push(d.product_id);
                                    // Per glass made: the glasses taken from stock used no ingredients.
                                    let qtyPerUnit = d.quantity / (prod.quantity > 0 ? prod.quantity : 1);
                                    receiptProductsQty.push(qtyPerUnit);
                                    receiptProductsText.push(d.products ? d.products.name : ('Bahan ' + d.product_id));
                                    receiptProductsOriginalStock.push(d.products && d.products.get_stock ? (parseFloat(d.products.get_stock.stock_available) || 0) : 0);
                                });
                            }
                        }

                        // Fallback: jika tidak ada production (stok cukup, tidak perlu produksi),
                        // gunakan resep dari product_receipt yang sudah di-eager-load di controller.
                        if (receiptProducts.length === 0 && item.product && item.product.product_receipt && item.product.product_receipt.length > 0) {
                            item.product.product_receipt.forEach(r => {
                                if (r.ingredients) {
                                    receiptProducts.push(r.ingredients.id);
                                    receiptProductsQty.push(parseFloat(r.quantity) || 1);
                                    receiptProductsText.push(r.ingredients.name || ('Bahan ' + r.ingredients.id));
                                    receiptProductsOriginalStock.push(r.ingredients.get_stock ? (parseFloat(r.ingredients.get_stock.stock_available) || 0) : 0);
                                }
                            });
                        }

                        const cartIdx = this.cart.findIndex(c => c.key === key);
                        if (cartIdx !== -1) {
                            this.cart[cartIdx].data = {
                                products: receiptProducts,
                                productsQty: receiptProductsQty,
                                productsText: receiptProductsText,
                                productsOriginalStock: receiptProductsOriginalStock
                            };
                        }

                        this.jus.push({
                            id: id,
                            productId: item.product_id,
                            price: obj.price,
                            hpp: obj.hpp,
                            qty: obj.qty,
                            unit: obj.unit,
                            discount: obj.discount,
                            discountPercent: obj.discountPercent,
                            total_input: obj.total_input,
                            product_receipt_id: [...receiptProducts],
                            product_receipt_qty: [...receiptProductsQty],
                            type: 'jus'
                        });
                    }
                });

                this.diskonGlobal = parseFloat(transactionData.discount || 0);
                // A sale saved before the Rp / % buttons has no unit: 100 or less was a percentage then.
                const legacyUnit = value => (value > 0 && value <= 100 ? 'percent' : 'amount');
                this.diskonGlobalType = transactionData.discount_type || legacyUnit(this.diskonGlobal);
                this.ongkirGlobal = parseFloat(transactionData.ongkir || 0);
                this.diskonOngkir = parseFloat(transactionData.ongkir_discount || 0);
                this.diskonOngkirType = transactionData.ongkir_discount_type || legacyUnit(this.diskonOngkir);

                $('#note').val(transactionData.note);
                $('#ongkir_date').val(transactionData.ongkir_date);
                $('#ongkir_time').val(transactionData.ongkir_time);
                // $('#ongkir_address').val(data.ongkir_address);

                if (transactionData.courier) {
                    const courierTypeLabel = transactionData.courier_type === 'external' ? 'External' : 'Internal';
                    const courierText = `${transactionData.courier.name} (${courierTypeLabel})`;
                    let optionCourier = new Option(courierText, transactionData.courier.id, true, true);
                    $('#courier_id').append(optionCourier).val(transactionData.courier.id).trigger('change');
                }

                if (transactionData.courier_type) {
                    $('#courier_type').val(transactionData.courier_type).trigger('change');
                } else if (transactionData.courier) {
                    $('#courier_type').val('internal').trigger('change');
                }

                if (transactionData.invoice_number) {
                    this.currentInvoiceNumber = transactionData.invoice_number;
                    const invoiceInput = document.querySelector('input[name="invoice_number"]');
                    if (invoiceInput) {
                        invoiceInput.value = transactionData.invoice_number;
                    }
                }

                if (transactionData.ongkir_address) {
                    let ongkirAddress = new Option(transactionData.ongkir_address, transactionData.ongkir_address, true, true);
                    $('#address_id').append(ongkirAddress).val(transactionData.ongkir_address).trigger('change');
                }

                if (transactionData.branch_proses) {
                    let branchProcess = new Option(transactionData.branch_proses.name, transactionData.branch_proses.id, true, true);
                    $('#branch_process_id').append(branchProcess).val(transactionData.branch_proses.id).trigger('change');
                }

                if (transactionData.branch) {
                    let branch = new Option(transactionData.branch.name, transactionData.branch.id, true, true);
                    $('#branch_id').append(branch).val(transactionData.branch.id).trigger('change');
                }

                if (transactionData.customer) {
                    let c = {
                        id: transactionData.customer_id || 0,
                        name: transactionData.customer?.name || 'Pelanggan Umum',
                        address: transactionData.customer?.address || '-',
                        phone: transactionData.customer?.whatsapp || '-',
                        tier_id: transactionData.customer?.customer_tier?.tier_id || '',
                        tier_name: transactionData.customer?.customer_tier?.tier_name || '-',
                        tier_style: transactionData.customer?.customer_tier?.tier_style || 'badge-light-secondary'
                    };

                    let option = new Option(c.name, c.id, true, true);
                    $(option).attr({
                        'data-name': c.name,
                        'data-address': c.address,
                        'data-whatsapp': c.phone,
                        'data-tier_id': c.tier_id,
                        'data-tier_name': c.tier_name,
                        'data-tier_style': c.tier_style
                    });
                    $('#customer_id').append(option).val(c.id).trigger('change');
                }
            },

            loadExistingOrderBook(data, detail) {
                this.cart = [];
                this.parcel = [];
                this.jus = [];

                // Load existing cart items
                const key = Date.now() + Math.floor(Math.random() * 1000);
                detail.map(item => {
                    const obj = {
                        id: item.id,
                        name: item.product.name,
                        price: this.sanitizeNumber(Number(item.product.price || 0)), // pastikan number dulu
                        hpp: parseFloat(item.product.hpp || 0),
                        qty: this.sanitizeNumber(Number(item.quantity)),
                        unit: item.product.unit?.abbreviation ?? '',
                        discount: this.sanitizeNumber(Number(item.discount || 0)),
                        discountPercent: item.discountPercent || 0,
                        fee: item.product.fee || 0,
                        total_input: this.sanitizeNumber(Number(item.subtotal || 0)),
                        typeProduct: item.type || 'product',
                    };
                    this.cart.push(obj);
                });

                if (data.customer) {
                    let c = {
                        id: data.customer_id || 0,
                        name: data.customer?.name || 'Pelanggan Umum',
                        address: data.customer?.address || '-',
                        phone: data.customer?.whatsapp || '-',
                        tier_id: data.customer?.customer_tier?.tier_id || '',
                        tier_name: data.customer?.customer_tier?.tier_name || '-',
                        tier_style: data.customer?.customer_tier?.tier_style || 'badge-light-secondary'
                    };

                    // Buat option baru
                    let option = new Option(c.name, c.id, true, true);

                    // Tambahkan atribut data-*
                    $(option).attr({
                        'data-name': c.name,
                        'data-address': c.address,
                        'data-whatsapp': c.phone,
                        'data-tier_id': c.tier_id,
                        'data-tier_name': c.tier_name,
                        'data-tier_style': c.tier_style
                    });

                    // Append ke select2 + set value
                    $('#customer_id').append(option).val(c.id).trigger('change');
                }

                if (data.branch) {
                    let optionBranch = new Option(data.branch.name, data.branch.id, true, true);
                    $('#branch_id').append(optionBranch).val(data.branch.id).trigger('change');
                }
            },

            // Open Jus
            openJusModal() {
                const referenceAddPage = this.isReferenceAddPage();
                if (referenceAddPage) {
                    this.showAddPage = true;
                    this.activeAddCategory = 'jus';
                } else {
                    this.showJusModal = true;
                }
                setTimeout(() => {
                    if (!referenceAddPage) {
                        const modal = new bootstrap.Modal(document.getElementById('jusModal'));
                        modal.show();
                    }
                    if ($('#select_jus').hasClass('select2-hidden-accessible')) return;

                    // Init select2
                    $('#select_jus').select2({
                        placeholder: 'Pilih Jus',
                        language: {
                            errorLoading: function() {
                                return "Belum ada kemasan yang dibuat.";
                            }
                        },
                        dropdownParent: $('#jusModal'),
                        ajax: {
                            url: '/ajax/listProduct', // ganti sesuai route
                            dataType: 'json',
                            delay: 250,
                            data: function(params) {
                                return {
                                    term: params.term, // term dari select2 untuk pencarian
                                    jenis: 'receipt', // contoh ambil dari input lain
                                    sellable: 1,
                                    branch: $('#branch_id').val(),
                                    limit: 10 // contoh parameter tambahan
                                };
                            },
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data.map(item => {
                                        let qtyInCart = 0;
                                        if (typeof this.calculateUsedStock === 'function') {
                                            qtyInCart = this.calculateUsedStock(item.id);
                                        } else {
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                        }
                                        let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                        return {
                                            id: item.id,
                                            text: item.name,
                                            unit: item.unit,
                                            price: item.price,
                                            hpp: item.hpp,
                                            receipt: item.product_receipt,
                                            stock_available: stock_available,
                                            original_stock: item.get_stock?.stock_available ?? 0,
                                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                        };
                                    })
                                };
                            }
                        },
                        templateResult: data => {
                            if (data.loading) return data.text;
                            const stock = data.stock_available ?? 0;
                            const isZero = stock <= 0;
                            const $el = $(`<span class="${isZero ? 'text-muted' : ''}">${data.text} <span class="badge badge-light-${stock > 0 ? 'success' : 'warning'} ms-2">Stok: ${Math.round(stock * 100) / 100}</span></span>`);
                            return $el;
                        },
                        templateSelection: data => {
                            const stock = data.stock_available ?? 0;
                            if (stock <= 0 && data.id) return $(`<span>${data.text} (Stok ${stock}, produksi otomatis)</span>`);
                            return data.text;
                        }
                    }).on('select2:select', (e) => {
                        const data = e.params.data;
                        const stock = data.stock_available ?? 0;
                        
                        this.addProduct.id = data.id;
                        this.addProduct.name = data.text;
                        this.addProduct.stock_available = stock;
                        this.addProduct.original_stock = data.original_stock ?? stock;
                        this.addProduct.unit = data.unit.abbreviation;
                        this.addProduct.price = data.price;
                        this.addProduct.hpp = data.hpp ?? 0;
                        subtotal = this.addProduct.qty * this.addProduct.price;
                        this.addProduct.formattedAddTotalInput = this.formatRupiah(this.addProduct
                            .total);
                        this.addProduct.receipt = data.receipt;
                        if (!(parseFloat(this.addProduct.qty) > 0)) this.addProduct.qty = 1;
                        this.updateAddTotalFromQty();
                        this.loadReceipt(data.receipt);
                    });
                    this.attachListProductPicker({
                        selector: '#select_jus',
                        title: 'Pilih Jus',
                        zeroLabel: 'Stok 0, produksi otomatis',
                        searchPlaceholder: 'Cari nama jus...',
                        triggerPlaceholder: 'Pilih produk jus...',
                        productRows: true,
                        onlyJus: true,
                        params: () => ({ jenis: 'receipt', branch: $('#branch_id').val(), limit: 10, sellable: 1 })
                    });
                }, 0);
            },

            // Popup (with overlay) to swap one ingredient of the juice recipe for this sale only.
            openJusSwapSheet($row) {
                const app = this;
                const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
                document.querySelectorAll('.pos-swap').forEach(n => n.remove());
                const root = document.createElement('div');
                root.className = 'pos-swap';
                root.innerHTML = `
                    <div class="pos-swap__card" role="dialog" aria-modal="true" aria-label="Ganti bahan">
                        <header class="pos-swap__head">
                            <div><h3>Ganti ${esc($row.find('.pos-ref-jus-line__top strong').text())}</h3><p>Hanya untuk transaksi ini, resep tidak berubah</p></div>
                            <button type="button" class="pos-swap__close" aria-label="Tutup"><i class="ph-bold ph-x"></i></button>
                        </header>
                        <div class="pos-swap__search"><input type="search" placeholder="Cari bahan pengganti..." autocomplete="off"></div>
                        <ul class="pos-swap__list"></ul>
                        <p class="pos-swap__empty" hidden>Produk tidak ditemukan</p>
                    </div>`;
                document.body.appendChild(root);
                const close = () => { root.remove(); document.removeEventListener('keydown', onKey, true); };
                const onKey = e => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
                document.addEventListener('keydown', onKey, true);
                root.addEventListener('pointerdown', e => { if (e.target === root) close(); });
                root.querySelector('.pos-swap__close').addEventListener('click', close);
                const list = root.querySelector('.pos-swap__list'), empty = root.querySelector('.pos-swap__empty'), input = root.querySelector('input');
                let timer = null, seq = 0;
                const load = async term => {
                    const mine = ++seq;
                    let rows = [];
                    try {
                        const url = '/ajax/listProduct?limit=20&branch=' + encodeURIComponent($('#branch_id').val() || '') + '&term=' + encodeURIComponent(term || '');
                        rows = await fetch(url, {headers: {Accept: 'application/json'}}).then(r => r.json());
                    } catch (e) { rows = []; }
                    if (mine !== seq || !root.isConnected) return;
                    list.innerHTML = '';
                    const stockOf = item => (item.get_stock?.stock_available ?? 0) - (typeof app.calculateUsedStock === 'function' ? app.calculateUsedStock(item.id) : 0);
                    rows = rows.slice().sort((a, b) => (stockOf(b) > 0) - (stockOf(a) > 0));
                    rows = rows.filter(item => (item.get_stock?.stock_available ?? 0) <= 900000000); // a service is not an ingredient
                    rows.forEach(item => {
                        const used = typeof app.calculateUsedStock === 'function' ? app.calculateUsedStock(item.id) : 0;
                        const stock = (item.get_stock?.stock_available ?? 0) - used;
                        const unit = (item.unit && (item.unit.abbreviation || item.unit.name)) || '';
                        const li = document.createElement('li');
                        li.className = 'pos-swap__item' + (stock <= 0 ? ' is-disabled' : '');
                        li.innerHTML = `<span><strong>${esc(item.name)}</strong><small>Rp ${Number(item.hpp || item.price || 0).toLocaleString('id-ID')}${unit ? ' / ' + esc(unit) : ''}</small></span><em>${stock <= 0 ? 'Stok habis' : (Math.round(stock * 100) / 100).toString().replace('.', ',') + (unit ? ' ' + esc(unit) : '')}</em>`;
                        if (stock > 0) li.addEventListener('click', () => {
                            const data = {id: item.id, text: item.name, unit: item.unit, price: item.price, hpp: item.hpp, receipt: item.product_receipt, stock_available: stock, original_stock: item.get_stock?.stock_available ?? 0, parent_id: item.parent_product ? item.parent_product.parent_id : item.id};
                            const $sel = $row.find("select[name='receipt_product_id[]']");
                            const inst = $sel.data('select2');
                            if (inst) inst.trigger('select', {data});
                            close();
                        });
                        list.appendChild(li);
                    });
                    empty.hidden = rows.length > 0;
                };
                input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => load(input.value.trim()), 250); });
                load('');
                setTimeout(() => input.focus(), 50);
            },

            paintJusLine($row, name, unit, cost) {
                $row.attr('data-cost', cost);
                const qty = parseFloat($row.find("input[name='receipt_qty[]']").val()) || 0;
                $row.find('.pos-ref-jus-line__top strong').text(name);
                $row.find('.pos-ref-jus-line__top small > span:first-child').text('Rp ' + Number(cost).toLocaleString('id-ID') + ' /');
                $row.find('.pos-ref-line-unit').text(unit);
                $row.find('.pos-ref-jus-line__costval').val(Math.round(cost * qty).toLocaleString('id-ID'));
            },

            applyJusSwap($row, data) {
                if (!$row.length || !$row.data('orig-id')) return;
                const unit = (data.unit && (data.unit.abbreviation || data.unit.name)) || '';
                const cost = Math.round(Number(data.hpp || data.price || 0));
                window.productStockMap = window.productStockMap || {};
                window.productStockMap[data.id] = data.parent_id || data.id;
                this.paintJusLine($row, data.text, unit, cost);
                const isSame = String(data.id) === String($row.attr('data-orig-id'));
                $row.toggleClass('is-swapped', !isSame);
            },

            resetJusSwap($row) {
                if (!$row.length) return;
                const id = $row.attr('data-orig-id'), name = $row.attr('data-orig-name');
                const $sel = $row.find("select[name='receipt_product_id[]']");
                const option = new Option(name, id, true, true);
                $(option).attr('data-original-stock', $row.attr('data-orig-stock'));
                $sel.empty().append(option).trigger('change');
                this.paintJusLine($row, name, $row.attr('data-orig-unit'), Number($row.attr('data-orig-cost')));
                $row.removeClass('is-swapped');
            },

            loadReceipt(data) {
                const app = this;
                console.log('receipt', data);

                const container = $('#receiptContainer');
                container.empty(); // bersihkan biar ga dobel

                const referenceRows = $('#jusModal').hasClass('pos-add-page');
                if (data && data.length > 0 && referenceRows) {
                    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
                    data.forEach(item => {
                        const ing = item.ingredients;
                        if (!ing) return;
                        const originalStock = ing.get_stock ? ing.get_stock.stock_available : 0;
                        const unit = (ing.unit && (ing.unit.abbreviation || ing.unit.name)) || (ing.get_stock && ing.get_stock.unit) || '';
                        const qty = item.quantity ?? 1;
                        const cost = Math.round(Number(ing.hpp || ing.price || 0));
                        window.productStockMap = window.productStockMap || {};
                        window.productStockMap[ing.id] = ing.parent_product ? ing.parent_product.parent_id : ing.id;
                        container.append(`
                        <div class="pos-ref-jus-line receipt-row" data-jus-swap role="button" tabindex="0" aria-label="Ganti bahan ${esc(ing.name)}" data-orig-id="${ing.id}" data-orig-name="${esc(ing.name)}" data-orig-unit="${esc(unit)}" data-orig-cost="${cost}" data-orig-stock="${originalStock}">
                            <div class="pos-ref-jus-line__top">
                                <strong>${esc(ing.name)}</strong>
                                <small><span>Rp ${cost.toLocaleString('id-ID')} /</span><span class="pos-ref-line-unit">${esc(unit)}</span></small>
                            </div>
                            <div class="pos-ref-jus-line__bottom">
                                <span class="pos-ref-jus-line__cost"><em>Rp</em><input type="text" inputmode="numeric" autocomplete="off" class="pos-ref-jus-line__costval" value="${Math.round(cost * Number(qty)).toLocaleString('id-ID')}" aria-label="Biaya ${esc(ing.name)}"></span>
                                <label class="pos-ref-jus-line__qty"><input type="number" step="any" name="receipt_qty[]" value="${esc(qty)}" aria-label="Kuantitas ${esc(ing.name)}"><span class="pos-ref-line-unit">${esc(unit)}</span></label>
                            </div>
                            <select name="receipt_product_id[]" class="receipt-select" hidden data-selected-id="${ing.id}" data-selected-text="${esc(ing.name)}" data-original-stock="${originalStock}"></select>
                        </div>`);
                    });
                } else if (data && data.length > 0) {
                    data.forEach(item => {
                        let originalStock = item.ingredients.get_stock ? item.ingredients.get_stock.stock_available : 0;
                        window.productStockMap = window.productStockMap || {};
                        window.productStockMap[item.ingredients.id] = item.ingredients.parent_product ? item.ingredients.parent_product.parent_id : item.ingredients.id;
                        
                        let row = `
                        <div class="row receipt-row mb-2">
                            <div class="col-9 mb-3">
                                <label class="form-label">Nama Produk</label>
                                <select name="receipt_product_id[]" class="form-select receipt-select" data-selected-id="${item.ingredients.id}" data-selected-text="${item.ingredients.name}" data-original-stock="${originalStock}">
                                </select>
                            </div>

                            <div class="col-3 mb-3">
                                <label class="form-label">Qty</label>
                                <input type="number" name="receipt_qty[]" class="form-control" value="${item.quantity ?? 1}">
                            </div>
                        </div>
                        <div class="row receipt-row mb-2">
                            <div class="col-12 mb-3 text-center text-muted">
                                <em>Quantity akan dihitung otomatis berdasarkan Jumlah yang akan dibeli</em>
                            </div>
                        </div>
                    `;
                        container.append(row);
                    });
                } else {
                    let row = `
                            <div class="row receipt-row mb-2">
                                <div class="col-12 mb-3 text-center text-muted">
                                    <em>Tidak ada bahan</em>
                                </div>
                            </div>
                        `;
                    container.append(row);
                }

                $('#pos-jus-count').text(container.find('.receipt-row').length && referenceRows && data && data.length ? '(' + data.length + ' Komponen)' : '');

                // Ganti bahan untuk transaksi ini saja; resep di master tidak berubah.
                container.off('click.jusSwap keydown.jusSwap').on('click.jusSwap', '[data-jus-swap]', e => {
                    if ($(e.target).closest('.pos-ref-jus-line__qty, .pos-ref-jus-line__costval').length) return; // quantity and cost stay editable
                    this.openJusSwapSheet($(e.currentTarget));
                }).on('input.jusSwap', "input[name='receipt_qty[]']", e => {
                    // Quantity drives the cost: cost = unit price x quantity.
                    const $line = $(e.currentTarget).closest('.pos-ref-jus-line');
                    const unit = Number($line.attr('data-cost') ?? $line.attr('data-orig-cost')) || 0;
                    const qty = parseFloat(String(e.currentTarget.value).replace(',', '.')) || 0;
                    $line.find('.pos-ref-jus-line__costval').val(Math.round(unit * qty).toLocaleString('id-ID'));
                }).on('input.jusSwap', '.pos-ref-jus-line__costval', e => {
                    // The cost drives the quantity: quantity = cost / unit price.
                    const $line = $(e.currentTarget).closest('.pos-ref-jus-line');
                    const unit = Number($line.attr('data-cost') ?? $line.attr('data-orig-cost')) || 0;
                    const digits = parseInt(String(e.currentTarget.value).replace(/\D/g, ''), 10) || 0;
                    e.currentTarget.value = digits ? digits.toLocaleString('id-ID') : '';
                    if (unit > 0) $line.find("input[name='receipt_qty[]']").val(String(Math.round(digits / unit * 10000) / 10000));
                }).on('keydown.jusSwap', '[data-jus-swap]', e => {
                    if (e.target !== e.currentTarget) return;
                    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); this.openJusSwapSheet($(e.currentTarget)); }
                });

                // aktifkan select2 di semua select yang baru dibuat
                container.find('.receipt-select').each(function() {
                    const selectedId = $(this).data('selected-id');
                    const selectedText = $(this).data('selected-text');

                    $(this).select2({
                        placeholder: 'Pilih Produk',
                        dropdownParent: $('#jusModal'),
                        ajax: {
                            url: '/ajax/listProduct',
                            dataType: 'json',
                            delay: 250,
                            data: function(params) {
                                return {
                                    term: params.term,
                                    branch: $('#branch_id').val(),
                                    limit: 10
                                };
                            },
                            processResults: data => {
                                window.productStockMap = window.productStockMap || {};
                                data.forEach(item => {
                                    window.productStockMap[item.id] = item.parent_product ? item.parent_product.parent_id : item.id;
                                });
                                return {
                                    results: data.map(item => {
                                        let qtyInCart = 0;
                                        if (typeof this.calculateUsedStock === 'function') {
                                            qtyInCart = this.calculateUsedStock(item.id);
                                        } else {
                                            const mainApp = window.mainCartInstance || (document.querySelector('[x-data="posApp()"]') ? document.querySelector('[x-data="posApp()"]').__x.$data : null);
                                            if (mainApp && typeof mainApp.calculateUsedStock === 'function') {
                                                qtyInCart = mainApp.calculateUsedStock(item.id);
                                            }
                                        }
                                        let stock_available = (item.get_stock?.stock_available ?? 0) - qtyInCart;
                                        return {
                                            id: item.id,
                                            text: item.name,
                                            unit: item.unit,
                                            price: item.price,
                                            hpp: item.hpp,
                                            receipt: item.product_receipt,
                                            stock_available: stock_available,
                                            original_stock: item.get_stock?.stock_available ?? 0,
                                            parent_id: item.parent_product ? item.parent_product.parent_id : item.id
                                        };
                                    })
                                };
                            }
                        },
                        templateResult: data => {
                            if (data.loading) return data.text;
                            const stock = data.stock_available ?? 0;
                            const disabled = stock <= 0;
                            const $el = $(`<span class="${disabled ? 'text-muted' : ''}">${data.text} <span class="badge badge-light-${stock > 0 ? 'success' : 'danger'} ms-2">Stok: ${Math.round(stock * 100) / 100}</span></span>`);
                            if (disabled) {
                                $el.css('cursor', 'not-allowed');
                            }
                            return $el;
                        },
                        templateSelection: data => {
                            const stock = data.stock_available ?? 0;
                            if (stock <= 0 && data.id) return $(`<span class="text-muted">${data.text} (Stok habis)</span>`);
                            return data.text;
                        }
                    }).on('select2:select', (e) => {
                        const data = e.params.data;
                        const stock = data.stock_available ?? 0;
                        if (stock <= 0) {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Stok tidak mencukupi',
                                text: 'Produk ' + data.text + ' tidak memiliki stok yang cukup.',
                            });
                            const $line = $(e.target).closest('.receipt-row');
                            if ($line.attr('data-orig-id')) app.resetJusSwap($line); else $(e.target).val(null).trigger('change');
                            return;
                        }
                        app.applyJusSwap($(e.target).closest('.receipt-row'), data);
                    });

                    // set value awal dari item receipt
                    if (selectedId) {
                        const originalStockVal = parseFloat($(this).attr('data-original-stock')) || 0;
                        let option = new Option(selectedText, selectedId, true, true);
                        $(option).attr('data-original-stock', originalStockVal);
                        $(this).append(option).trigger('change');
                    }
                });
            },

            saveJusToCart() {
                try {
                    if (!this.addProduct.id) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Produk belum dipilih',
                            text: 'Silakan pilih jus terlebih dahulu.',
                        });
                        return;
                    }
                    if (this.addProduct.price === null || this.addProduct.price === '') {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Harga produk belum diisi',
                            text: 'Silakan isi harga jus terlebih dahulu.',
                        });
                        return;
                    }
                    if (this.addProduct.qty <= 0) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Kuantitas tidak valid',
                            text: 'Jumlah produk harus lebih dari 0.',
                        });
                        return;
                    }

                    // save
                    let uniqueId = 'jus' + this.addProduct.id + '_' + Date.now();
                    
                    let receiptProducts = $("select[name='receipt_product_id[]']").map(function() { return $(this).val(); }).get();
                    let receiptProductsQty = $("input[name='receipt_qty[]']").map(function() { return $(this).val(); }).get();
                    let receiptProductsOriginalStock = $("select[name='receipt_product_id[]']").map(function() { 
                        let select2Data = $(this).select2('data');
                        if(select2Data && select2Data.length > 0 && select2Data[0].original_stock !== undefined) {
                            return select2Data[0].original_stock;
                        }
                        return $(this).find('option:selected').attr('data-original-stock') ?? $(this).attr('data-original-stock') ?? 0; 
                    }).get();
                    let receiptProductsText = $("select[name='receipt_product_id[]'] option:selected")
                        .map(function() {
                            return $(this).text() || '';
                        })
                        .get();

                    // Unit and cost per ingredient line, so a swapped ingredient comes back as it was when the item is edited.
                    const jusLines = $('#receiptContainer .pos-ref-jus-line');
                    let receiptProductsUnit = jusLines.map(function() { return $(this).find('.pos-ref-line-unit').first().text(); }).get();
                    let receiptProductsCost = jusLines.map(function() { return Number($(this).attr('data-cost') ?? $(this).attr('data-orig-cost')) || 0; }).get();

                    let discount = parseFloat(this.addProduct.discount) || 0;
                    let rawTotal = this.addProduct.formattedAddTotalInput || '';
                    let total_input = parseFloat(rawTotal.toString().replace(/[^\d]/g, '')) || 0;
                    
                    // Cek stok bahan — baca langsung dari DOM, bukan select2 data.
                    // The finished juice in stock is used first (as the server does); the ingredients only cover the rest, and a line
                    // that repeats an ingredient (two swaps to the same one) is added up before it is compared with the stock.
                    let stockErrors = [];
                    const finishedJus = Math.max(0, parseFloat(this.addProduct.stock_available) || 0);
                    const jusQtyNow = parseFloat(this.addProduct.qty) || 1;
                    const productionQty = Math.max(0, jusQtyNow - finishedJus);
                    const editingItem = this.addEditRef && this.addEditRef.type === 'jus' ? this.cart.find(i => i.id === this.addEditRef.key) : null;
                    const needByProduct = {};
                    $("select[name='receipt_product_id[]']").each((index, el) => {
                        const productId = $(el).val();
                        if (!productId) return; // skip jika belum dipilih

                        const selectedOption = $(el).find('option:selected');
                        let select2Data = $(el).select2('data');
                        let originalStock = 0;
                        if (select2Data && select2Data.length > 0 && select2Data[0].original_stock !== undefined) {
                            originalStock = parseFloat(select2Data[0].original_stock) || 0;
                        } else {
                            originalStock = parseFloat(selectedOption.attr('data-original-stock')) || parseFloat($(el).attr('data-original-stock')) || 0;
                        }
                        const entry = needByProduct[productId] = needByProduct[productId] || {name: selectedOption.text().trim() || `Bahan #${index + 1}`, originalStock, need: 0};
                        entry.need += (parseFloat($("input[name='receipt_qty[]']").eq(index).val()) || 0) * productionQty;
                    });
                    Object.keys(needByProduct).forEach(productId => {
                        const entry = needByProduct[productId];
                        if (entry.need <= 0) return;
                        let totalUsed = this.calculateUsedStock(productId);
                        if (editingItem && editingItem.data && editingItem.data.products) {
                            // The item being edited gives back what it used before (every line of it that used this ingredient).
                            editingItem.data.products.forEach((p, i) => {
                                if (p == productId) totalUsed -= (parseFloat(editingItem.data.productsQty[i]) || 0) * (parseFloat(editingItem.qty) || 0);
                            });
                        }
                        if ((totalUsed + entry.need) > entry.originalStock + 0.000001) {
                            stockErrors.push(`- ${entry.name} (Dibutuhkan: ${Math.round(entry.need * 100) / 100}, Sisa stok: ${Math.round((entry.originalStock - totalUsed) * 100) / 100})`);
                        }
                    });

                    if (stockErrors.length > 0) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Stok Bahan Tidak Mencukupi',
                            html: 'Beberapa bahan untuk jus ini tidak mencukupi:<br>' + stockErrors.join('<br>'),
                        });
                        return;
                    }

                    if (this.addEditRef && this.addEditRef.type === 'jus') {
                        const editIdx = this.cart.findIndex(i => i.id === this.addEditRef.key);
                        if (editIdx !== -1) {
                            Object.assign(this.cart[editIdx], {
                                name: this.addProduct.name || '',
                                price: this.addProduct.price || 0,
                                hpp: this.addProduct.hpp || 0,
                                qty: this.addProduct.qty || 1,
                                unit: this.addProduct.unit || '',
                                discount: discount,
                                discountPercent: this.addProduct.discountPercent || 0,
                                total_input: total_input,
                                data: {
                                    products: receiptProducts,
                                    productsQty: receiptProductsQty,
                                    productsText: receiptProductsText,
                                    productsOriginalStock: receiptProductsOriginalStock,
                                    productsUnit: receiptProductsUnit,
                                    productsCost: receiptProductsCost
                                },
                            });
                            const jusEdit = this.jus.findIndex(i => i.id === this.addEditRef.key);
                            if (jusEdit !== -1) {
                                Object.assign(this.jus[jusEdit], {
                                    productId: this.addProduct.id,
                                    price: this.addProduct.price || 0,
                                    hpp: this.addProduct.hpp || 0,
                                    qty: this.addProduct.qty || 1,
                                    unit: this.addProduct.unit || '',
                                    discount: discount,
                                    discountPercent: this.addProduct.discountPercent || 0,
                                    total_input: total_input,
                                    product_receipt_id: [...receiptProducts],
                                    product_receipt_qty: [...receiptProductsQty],
                                });
                            }
                        }
                        this.closeJusModal();
                        return;
                    }

                    this.cart.push({
                        id: uniqueId,
                        name: this.addProduct.name || '',
                        price: this.addProduct.price || 0,
                        hpp: this.addProduct.hpp || 0,
                        qty: this.addProduct.qty || 1,
                        unit: this.addProduct.unit || '',
                        discount: discount,
                        discountPercent: this.addProduct.discountPercent || 0,
                        total_input: total_input,
                        data: {
                            products: receiptProducts,
                            productsQty: receiptProductsQty,
                            productsText: receiptProductsText,
                            productsOriginalStock: receiptProductsOriginalStock,
                            productsUnit: receiptProductsUnit,
                            productsCost: receiptProductsCost
                        },
                        typeProduct: 'jus',
                    });

                    this.jus.push({
                        id: uniqueId,
                        productId: this.addProduct.id,
                        price: this.addProduct.price || 0,
                        hpp: this.addProduct.hpp || 0,
                        qty: this.addProduct.qty || 1,
                        unit: this.addProduct.unit || '',
                        discount: discount,
                        discountPercent: this.addProduct.discountPercent || 0,
                        total_input: total_input,
                        product_receipt_id: [...receiptProducts],
                        product_receipt_qty: [...receiptProductsQty],
                        type: 'jus',
                    });

                    console.log('cart', this.cart);
                    const container = $('#receiptContainer');
                    container.empty(); // bersihkan biar ga dobel
                    $('#select_jus').val(null).trigger('change');
                    this.resetAddForm();
                    $('#pos-jus-count').text('');
                } catch (e) {
                    console.error("SAVE JUS ERROR:", e);
                    Swal.fire({
                        icon: 'error',
                        title: 'Terjadi Kesalahan',
                        text: e.message || 'Silakan cek console untuk detailnya.'
                    });
                }
            },
            closeJusModal() {
                this.addEditRef = null;
                const referenceAddPage = this.isReferenceAddPage();
                this.showJusModal = false;
                if (referenceAddPage) {
                    this.showAddPage = false;
                    this.activeAddCategory = 'buah';
                }
                const modal = referenceAddPage ? null : bootstrap.Modal.getInstance(document.getElementById('jusModal'));
                if (modal) modal.hide();
                
                this.addProduct = {
                    id: null,
                    name: '',
                    unit: '',
                    price: 0,
                    hpp: 0,
                    discount: 0,
                    discountNominal: 0,
                    discountPercent: 0,
                    qty: '',
                    formattedAddTotalInput: this.formatRupiah(0)
                };
                $('#select_jus').val(null).trigger('change');
                const container = $('#receiptContainer');
                container.empty();
                $('#pos-jus-count').text('');
            },
        }
    }
</script>
