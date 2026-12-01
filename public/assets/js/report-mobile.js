(function () {
    'use strict';

    const formatMoney = value => 'Rp ' + Math.abs(Number(value) || 0).toLocaleString('id-ID', { maximumFractionDigits: 0 });
    const numericMoney = value => Number(value) || 0;
    const parseMoney = value => {
        if (typeof value === 'number') return value;
        const text = String(value ?? '').replace(/[^\d.,-]/g, '').replace(/^\.+/, '');
        if (/^-?\d+\.\d{1,2}$/.test(text)) return Number(text);
        return Number(text.replace(/\./g, '').replace(',', '.')) || 0;
    };
    const plainText = value => String(value ?? '').replace(/<[^>]*>/g, '').trim();
    const fullDateLabel = value => value ? new Date(value.slice(0, 10) + 'T12:00:00').toLocaleDateString('id-ID', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' }) : '';
    const toDateValue = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
    const nextDay = value => {
        const date = new Date(value.slice(0, 10) + 'T12:00:00');
        date.setDate(date.getDate() + 6);
        return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
    };

    window.erpReportMobile = function (config) {
        const today = config.today;
        const todayDate = new Date(today + 'T12:00:00');

        return {
            config,
            rows: [],
            totals: {},
            search: '',
            branch: 'all',
            courier: 'all',
            startDate: config.type === 'asset' ? '' : today,
            endDate: config.type === 'asset' ? '' : today,
            groupBy: 'product',
            timeGroup: 'daily',
            selectedYear: String(todayDate.getFullYear()),
            selectedWeekValue: '',
            filterOpen: false,
            infoOpen: false,
            loading: false,
            error: '',
            hasMore: false,
            nextStart: 0,
            recordsFiltered: 0,
            requestSequence: 0,
            historyOpen: false,
            historyLoading: false,
            historyRows: [],
            // Cards drawn at a time: a long period holds thousands, and search, filters and totals still use all of them.
            historyPageSize: 50,
            historyVisible: 50,
            historyError: '',
            historyRow: null,
            historySearch: '',
            historyDate: '',
            historyPayment: 'all',
            historyCourier: 'all',
            historyFilterOpen: false,
            historyFilterExpanded: false,
            historyCalendarOpen: false,
            historyCalendarMonth: todayDate.getMonth(),
            historyCalendarYear: todayDate.getFullYear(),
            historyTitle: '',
            historySub: '',
            historySequence: 0,

            init() {
                this.reload();
            },
            rupiah(value) { return (value < 0 ? '- ' : '') + formatMoney(value); },
            get hasFilter() {
                return this.branch !== 'all' || (config.type === 'shipping' && this.groupBy === 'product' && this.courier !== 'all') || Boolean(this.startDate || this.endDate);
            },
            get pagedHistory() { return this.filteredHistory.slice(0, this.historyVisible); },
            get hiddenHistoryCount() { return Math.max(0, this.filteredHistory.length - this.historyVisible); },
            showMoreHistory() { this.historyVisible += this.historyPageSize; },
            get filteredHistory() {
                const query = this.historySearch.trim().toLocaleLowerCase('id-ID');
                return this.historyRows.filter(entry => {
                    if (query && (config.type !== 'adjusted' || entry.type === 'Penjualan') && !String(entry.invoice || '').toLocaleLowerCase('id-ID').includes(query)) return false;
                    const date = String(entry.pos_date || entry.sortir_date || entry.date_raw || entry.tx_date_raw || entry.tx_date || '').slice(0, 10);
                    if (this.historyDate && date !== this.historyDate) return false;
                    if (config.type !== 'adjusted' || entry.type === 'Penjualan') {
                        const methods = Array.isArray(entry.payment_methods)
                            ? entry.payment_methods
                            : String(entry.payment || '').split(',').map(value => value.trim()).filter(Boolean);
                        if (this.historyPayment === 'split' && methods.length < 2) return false;
                        if (this.historyPayment !== 'all' && this.historyPayment !== 'split' && !methods.some(method => String(method).toLocaleLowerCase('id-ID') === this.historyPayment.toLocaleLowerCase('id-ID'))) return false;
                    }
                    if (config.type === 'shipping' && this.groupBy === 'date' && this.historyCourier !== 'all' && String(entry.courier_id ?? 'null') !== String(this.historyCourier)) return false;
                    return true;
                });
            },
            get adjustedHistorySummary() {
                return this.filteredHistory.reduce((summary, entry) => {
                    if (entry.type === 'Penjualan') {
                        const revenue = Number(entry.revenue_raw ?? parseMoney(entry.pendapatan_bersih));
                        const hpp = Number(entry.hpp_raw ?? parseMoney(entry.total_hpp));
                        summary.revenue += revenue;
                        summary.hpp += hpp;
                        summary.final += Number(entry.amount_raw ?? (revenue - hpp));
                    } else {
                        const correction = Number(entry.correction_raw ?? parseMoney(entry.koreksi_stock_raw));
                        summary.correction -= correction;
                        summary.final += Number(entry.amount_raw ?? -correction);
                    }
                    summary.grossProfit = summary.revenue - summary.hpp;
                    return summary;
                }, { revenue: 0, hpp: 0, grossProfit: 0, correction: 0, final: 0 });
            },
            get adjustedDailyBreakdown() {
                const days = new Map();
                this.filteredHistory.forEach(entry => {
                    const date = String(entry.date_raw || entry.pos_date || entry.sortir_date || entry.tx_date_raw || entry.tx_date || '').slice(0, 10);
                    if (!date) return;
                    if (!days.has(date)) days.set(date, { date, revenue: 0, hpp: 0, correction: 0 });
                    const day = days.get(date);
                    if (entry.type === 'Penjualan') {
                        day.revenue += Number(entry.revenue_raw ?? parseMoney(entry.pendapatan_bersih));
                        day.hpp += Number(entry.hpp_raw ?? parseMoney(entry.total_hpp));
                    } else {
                        day.correction -= Number(entry.correction_raw ?? parseMoney(entry.koreksi_stock_raw));
                    }
                });
                return [...days.values()]
                    .map(day => ({ ...day, grossProfit: day.revenue - day.hpp, final: day.revenue - day.hpp + day.correction }))
                    .sort((first, second) => second.date.localeCompare(first.date));
            },
            get historyCourierOptions() {
                const options = new Map();
                this.historyRows.forEach(entry => {
                    if (config.type === 'shipping' && this.groupBy === 'date') options.set(String(entry.courier_id ?? 'null'), plainText(entry.courier_name) || 'Tanpa Kurir / Lainnya');
                });
                return [...options].map(([id, name]) => ({ id, name }));
            },
            historyEntryMethods(entry) {
                return Array.isArray(entry.payment_methods)
                    ? entry.payment_methods.map(value => String(value).trim()).filter(Boolean)
                    : String(entry.payment || '').split(',').map(value => value.trim()).filter(Boolean);
            },
            // Only the payment methods that actually occur in this history.
            get historyPaymentOptions() {
                if (['asset', 'loss'].includes(config.type)) return ['Tunai', 'QRIS', 'Transfer'];
                const seen = new Map();
                this.historyRows.forEach(entry => this.historyEntryMethods(entry).forEach(method => {
                    const key = method.toLocaleLowerCase('id-ID');
                    if (!seen.has(key)) seen.set(key, method);
                }));
                return [...seen.values()].sort((a, b) => a.localeCompare(b, 'id'));
            },
            get historyHasSplit() { return this.historyRows.some(entry => this.historyEntryMethods(entry).length > 1); },
            get calendarWeekdays() { return ['M', 'S', 'S', 'R', 'K', 'J', 'S']; },
            get calendarMonths() { return ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember']; },
            historyCalendarMonthLabel() { return `${this.calendarMonths[this.historyCalendarMonth]} ${this.historyCalendarYear}`; },
            historyCalendarBlankDays() { return Array.from({ length: new Date(this.historyCalendarYear, this.historyCalendarMonth, 1).getDay() }, (_, index) => index); },
            historyCalendarDays() { return Array.from({ length: new Date(this.historyCalendarYear, this.historyCalendarMonth + 1, 0).getDate() }, (_, index) => index + 1); },
            historyCalendarDate(day) { return toDateValue(new Date(this.historyCalendarYear, this.historyCalendarMonth, day)); },
            isHistoryCalendarDateDisabled(day) {
                const value = this.historyCalendarDate(day);
                if (value > today) return true;
                if (this.startDate && value < this.startDate) return true;
                if (this.endDate && value > this.endDate) return true;
                return !this.historyRows.some(entry => String(entry.pos_date || entry.sortir_date || entry.date_raw || entry.tx_date_raw || entry.tx_date || '').slice(0, 10) === value);
            },
            openHistoryCalendar() {
                const selected = this.historyDate || today;
                const date = new Date(selected + 'T12:00:00');
                this.historyCalendarMonth = date.getMonth();
                this.historyCalendarYear = date.getFullYear();
                this.historyCalendarOpen = !this.historyCalendarOpen;
            },
            navigateHistoryCalendar(step) {
                const date = new Date(this.historyCalendarYear, this.historyCalendarMonth + step, 1);
                this.historyCalendarMonth = date.getMonth();
                this.historyCalendarYear = date.getFullYear();
            },
            selectHistoryCalendarDate(day) {
                if (this.isHistoryCalendarDateDisabled(day)) return;
                this.historyDate = this.historyCalendarDate(day);
                this.historyCalendarOpen = false;
            },
            fullDateLabel(value) { return fullDateLabel(value); },
            get summaryLines() {
                const total = key => parseMoney(this.totals[key]);
                if (config.type === 'asset') return [{ label: 'TOTAL', value: this.rupiah(total('grand_total')), info: true }];
                if (config.type === 'profit') {
                    const revenue = total('grand_total_pendapatan');
                    const profit = total('grand_total_laba');
                    const margin = revenue ? ((profit / revenue) * 100).toFixed(1).replace('.', ',') : '0,0';
                    return [
                        { label: 'Total Pendapatan', value: this.rupiah(revenue), style: 'report-mobile-summary__line--profit-subtotal' },
                        { label: 'Total HPP', value: '- ' + formatMoney(total('grand_total_hpp')), style: 'report-mobile-summary__line--profit-hpp' },
                        { label: 'LABA KOTOR', value: this.rupiah(profit), style: 'report-mobile-summary__line--profit-total', tone: profit >= 0 ? 'positive' : 'negative', badge: margin + '%' },
                    ];
                }
                if (config.type === 'adjusted') {
                    const adjusted = total('grand_total_laba_disesuaikan');
                    const revenue = total('grand_total_pendapatan');
                    const margin = revenue ? (adjusted / revenue * 100).toFixed(1) : '0.0';
                    const correction = parseMoney(this.totals.grand_total_koreksi_stock);
                    return [
                        { label: 'Laba Kotor', value: this.rupiah(total('grand_total_laba_kotor')) },
                        { label: '± Koreksi Stok', value: this.totals.grand_total_koreksi_stock || 'Rp 0', tone: correction >= 0 ? 'positive' : 'negative' },
                        { label: 'LABA DISESUAIKAN', value: this.rupiah(adjusted), style: 'report-mobile-summary__line--profit-total', tone: adjusted >= 0 ? 'positive' : 'negative', badge: margin + '%' },
                    ];
                }
                return [{ label: 'TOTAL', value: this.rupiah(total('grand_total')), info: config.type === 'loss' }];
            },
            // POS balancing corrects a sale, not a product, so the profit report leaves it out and only notes it.
            get balancingNote() {
                const amount = config.type === 'profit' ? Number(this.totals.balancing_total) || 0 : 0;
                if (Math.abs(amount) < 0.5) return '';
                return `Belum termasuk balancing POS: ${amount > 0 ? '+' : '-'} ${formatMoney(amount)}`;
            },
            rowTitle(row) {
                if (this.groupBy === 'date') return this.timeGroup === 'weekly' ? `${fullDateLabel(row.period_start)} - ${fullDateLabel(nextDay(row.period_start))}` : fullDateLabel(row.period_start);
                return plainText(config.type === 'shipping' ? row.courier_name : row.name) || 'Tanpa Nama';
            },
            // In the profit table a product name breaks before its bracket: "Strawberry Mencir" / "(Grade Super)".
            rowTitleBroken(row) {
                const title = this.rowTitle(row);
                return config.type === 'profit' && this.groupBy !== 'date' ? title.replace(/\s+\(/, '\n(') : title;
            },
            rowAmount(row) {
                if (this.groupBy === 'date') return numericMoney(row.amount);
                if (config.type === 'asset' || config.type === 'loss') return parseMoney(row.total_hpp);
                if (config.type === 'sales') return parseMoney(row.total);
                if (config.type === 'profit') return numericMoney(row.laba_kotor);
                if (config.type === 'adjusted') return numericMoney(row.laba_disesuaikan);
                return numericMoney(row.total_ongkir);
            },
            rowDisplayAmount(row) {
                const amount = this.rowAmount(row);
                return this.rupiah(amount);
            },
            adjustedCorrection(row) {
                const correction = numericMoney(this.groupBy === 'date' ? row.correction : row.koreksi_stock);
                return (correction > 0 ? '- ' : correction < 0 ? '+ ' : '') + formatMoney(correction);
            },
            rowMeta(row) {
                if (this.groupBy === 'date') return plainText(row.branch_name) || 'Pusat';
                if (config.type === 'asset') return `${row.total_stock ?? 0} ${plainText(row.abbreviation)}  @  ${this.rupiah(parseMoney(row.hpp))}`;
                if (config.type === 'sales') return `${row.qty_formatted ?? row.quantity ?? 0} ${plainText(row.unit)}  @  ${row.price || this.rupiah(parseMoney(row.total) / Math.max(1, numericMoney(row.quantity)))}`;
                if (config.type === 'profit') return `${row.qty_formatted ?? row.quantity ?? 0} ${plainText(row.unit)} · Pendapatan ${this.rupiah(numericMoney(row.total_pendapatan))}`;
                if (config.type === 'adjusted') return `Laba kotor ${this.rupiah(numericMoney(row.laba_kotor))} · Koreksi ${this.rupiah(numericMoney(row.koreksi_stock))}`;
                if (config.type === 'shipping') return plainText(row.branch_name) || 'Pusat';
                return `${row.quantity ?? 0} ${plainText(row.satuan)}  @  ${this.rupiah(parseMoney(row.hpp))}`;
            },
            assetQty(row) {
                const text = String(row.total_stock ?? 0).trim();
                return text.includes(',') ? text.replace(/0+$/, '').replace(/,$/, '') : text;
            },
            lossQty(row) {
                const text = String(row.quantity ?? 0).trim();
                return text.includes(',') ? text.replace(/0+$/, '').replace(/,$/, '') : text;
            },
            lossUnit(row) { return plainText(row.satuan); },
            lossPrice(row) { return this.rupiah(parseMoney(row.hpp)); },
            assetUnit(row) { return plainText(row.abbreviation); },
            assetPrice(row) { return this.rupiah(parseMoney(row.hpp)); },
            // Plain numbers (no "Rp"), like the stock history columns; the heading names the columns.
            profitCol(row, kind) {
                const value = kind === 'revenue' ? parseMoney(row.total_pendapatan) : (kind === 'hpp' ? parseMoney(row.total_hpp) : this.rowAmount(row));
                return (value < 0 ? '- ' : '') + formatMoney(Math.abs(value)).replace(/^Rp\.?\s*/, '');
            },
            profitSub(row) { return `Pendapatan ${this.rupiah(parseMoney(row.total_pendapatan))}  \u00b7  Modal ${this.rupiah(parseMoney(row.total_hpp))}`; },
            saleQty(row) { return String(row.qty_formatted ?? row.quantity ?? 0).trim(); },
            saleUnit(row) { return plainText(row.unit); },
            salePrice(row) { return row.price || this.rupiah(parseMoney(row.total) / Math.max(1, numericMoney(row.quantity))); },
            rowSecondary(row) {
                if (config.type === 'sales') return plainText(row.persentase_penjualan);
                return '';
            },
            async reload() {
                this.nextStart = 0;
                this.rows = [];
                this.totals = {};
                this.hasMore = false;
                this.recordsFiltered = 0;
                this.$refs.reportList?.scrollTo({ top: 0 });
                await this.fetchPage(false);
            },
            async loadMore() { if (!this.loading && this.hasMore) await this.fetchPage(true); },
            maybeLoadMore() {
                const list = this.$refs.reportList;
                if (!list || this.loading || !this.hasMore) return;
                if (list.scrollHeight - list.scrollTop - list.clientHeight < 280) this.loadMore();
            },
            async fetchPage(append) {
                const sequence = ++this.requestSequence;
                this.loading = true;
                this.error = '';
                const params = new URLSearchParams({
                    draw: String(sequence), start: String(append ? this.nextStart : 0), length: '50',
                    'search[value]': this.search.trim(), branch_id: this.branch,
                });
                if (config.type === 'adjusted' && this.groupBy === 'product') params.set('mobile_report', '1');
                if (config.type === 'shipping' && this.groupBy === 'product') params.set('courier_id', this.courier);
                if (config.type !== 'asset') {
                    params.set('start_date', this.startDate || '1900-01-01');
                    params.set('end_date', this.endDate || '2100-12-31');
                }
                try {
                    if (this.groupBy === 'date') {
                        params.set('group_by', 'date');
                        params.set('time_group', this.timeGroup);
                    }
                    const endpoint = this.groupBy === 'date' ? config.dateEndpoint : config.endpoint;
                    const response = await fetch(endpoint + '?' + params.toString(), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                    if (!response.ok || response.redirected) throw new Error(response.status === 401 || response.redirected ? 'Sesi telah berakhir. Masuk kembali untuk melanjutkan.' : response.status === 403 ? 'Anda tidak memiliki akses ke laporan ini.' : 'Laporan belum dapat dimuat. Coba lagi.');
                    const result = await response.json();
                    if (sequence !== this.requestSequence) return;
                    const incoming = Array.isArray(result.data) ? result.data : [];
                    this.rows = append ? [...this.rows, ...incoming] : incoming;
                    this.recordsFiltered = Number(result.recordsFiltered ?? result.recordsTotal ?? this.rows.length);
                    this.nextStart = this.rows.length;
                    this.hasMore = this.rows.length < this.recordsFiltered;
                    if (!append) this.totals = result;
                } catch (error) {
                    if (sequence === this.requestSequence) this.error = error.message === 'Failed to fetch' ? 'Periksa koneksi lalu coba lagi.' : error.message;
                } finally {
                    if (sequence === this.requestSequence) {
                        this.loading = false;
                        if (this.hasMore) this.$nextTick(() => this.maybeLoadMore());
                    }
                }
            },
            // The filter sheet is the shared filter-sheet component (id "report"). It edits a draft; this page
            // keeps what the list is filtered by and turns the chosen values into the same request fields.
            sheetValues() {
                return {
                    branch: this.branch,
                    start: this.startDate,
                    end: this.endDate,
                    extra: { groupBy: this.groupBy, timeGroup: this.timeGroup, courier: this.courier, year: String(this.selectedYear), week: this.selectedWeekValue },
                };
            },
            openFilter() {
                this.filterOpen = true;
                this.$dispatch('erp-filter-open', { id: 'report', values: this.sheetValues() });
            },
            closeFilter() { this.filterOpen = false; },
            // Mingguan reports pick a year and optionally one week; harian ones pick a date range.
            periodFor(timeGroup, values, extra) {
                if (config.type === 'asset') return ['', ''];
                if (timeGroup !== 'weekly') return [values.start || '', values.end || ''];
                if (extra.week) return extra.week.split('|');
                if (extra.year && extra.year !== 'all') return [`${extra.year}-01-01`, `${extra.year}-12-31`];
                return ['', ''];
            },
            applyFilters(values) {
                const extra = values.extra || {};
                const asset = config.type === 'asset';
                this.groupBy = asset ? 'product' : (extra.groupBy || 'product');
                this.timeGroup = asset ? 'daily' : (extra.timeGroup || 'daily');
                this.branch = values.branch || 'all';
                this.courier = config.type === 'shipping' && this.groupBy === 'product' ? (extra.courier || 'all') : 'all';
                this.selectedYear = String(extra.year || 'all');
                this.selectedWeekValue = extra.week || '';
                [this.startDate, this.endDate] = this.periodFor(this.timeGroup, values, extra);
                this.reload();
            },
            async openRow(row) {
                if (this.groupBy === 'date') {
                    await this.openDateHistory(row);
                    return;
                }
                if (config.type === 'asset') {
                    if (row.product_id) window.location.href = config.stockUrl + '/' + encodeURIComponent(row.product_id) + '/show';
                    return;
                }
                if (!config.history) return;
                const sequence = ++this.historySequence;
                this.historyRows = [];
                this.historyVisible = this.historyPageSize;
                this.historyError = '';
                this.historyRow = row;
                this.historySearch = '';
                this.historyDate = '';
                this.historyPayment = 'all';
                this.historyCourier = 'all';
                this.historyFilterOpen = false;
                this.historyFilterExpanded = false;
                this.historyCalendarOpen = false;
                this.historyTitle = this.rowTitle(row);
                this.historySub = config.type === 'shipping' && this.groupBy !== 'date' ? plainText(row.branch_name) : '';
                this.historyLoading = true;
                this.historyOpen = true;
                const params = new URLSearchParams({ branch: this.branch });
                if (config.type === 'shipping' && row.branch_id !== undefined) params.set('branch', row.branch_id == null ? 'null' : String(row.branch_id));
                if (this.startDate) params.set('start_date', this.startDate);
                if (this.endDate) params.set('end_date', this.endDate);
                params.set(config.type === 'shipping' ? 'courier_id' : 'product_id', row.courier_id ?? row.product_id ?? 'null');
                if (['sales', 'profit', 'adjusted'].includes(config.type) && row.price !== undefined && row.price !== null) {
                    params.set('price', String(parseMoney(row.price_value ?? row.price)));
                }
                try {
                    const response = await fetch(config.history + '?' + params.toString(), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                    if (!response.ok || response.redirected) throw new Error(response.status === 401 || response.redirected ? 'Sesi telah berakhir. Masuk kembali untuk melanjutkan.' : response.status === 403 ? 'Anda tidak memiliki akses ke riwayat ini.' : 'Riwayat belum dapat dimuat. Coba lagi.');
                    const result = await response.json();
                    if (sequence !== this.historySequence) return;
                    this.historyRows = Array.isArray(result.data) ? result.data : [];
                    this.historyTitle = result.product_name || result.courier_name || this.historyTitle;
                } catch (error) {
                    if (sequence === this.historySequence) { this.historyRows = []; this.historyError = error.message === 'Failed to fetch' ? 'Periksa koneksi lalu coba lagi.' : error.message; }
                } finally {
                    if (sequence === this.historySequence) this.historyLoading = false;
                }
            },
            async openDateHistory(row) {
                const sequence = ++this.historySequence;
                this.historyRows = [];
                this.historyVisible = this.historyPageSize;
                this.historyError = '';
                this.historyRow = row;
                this.historySearch = '';
                this.historyDate = '';
                this.historyPayment = 'all';
                this.historyCourier = 'all';
                this.historyFilterOpen = false;
                this.historyFilterExpanded = false;
                this.historyCalendarOpen = false;
                this.historyTitle = this.rowTitle(row);
                this.historySub = config.type === 'shipping' && this.groupBy !== 'date' ? plainText(row.branch_name) : '';
                this.historyLoading = true;
                this.historyOpen = true;
                const periodStart = String(row.period_start).slice(0, 10);
                const periodEnd = this.timeGroup === 'weekly' ? nextDay(periodStart) : periodStart;
                const params = new URLSearchParams({
                    start_date: this.startDate && this.startDate > periodStart ? this.startDate : periodStart,
                    end_date: this.endDate && this.endDate < periodEnd ? this.endDate : periodEnd,
                    branch_id: row.branch_id == null ? 'null' : String(row.branch_id),
                    search_text: this.search.trim(),
                    group_by: 'date',
                });
                try {
                    const response = await fetch(config.dateHistory + '?' + params.toString(), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                    if (!response.ok || response.redirected) throw new Error(response.status === 401 || response.redirected ? 'Sesi telah berakhir. Masuk kembali untuk melanjutkan.' : response.status === 403 ? 'Anda tidak memiliki akses ke riwayat ini.' : 'Riwayat belum dapat dimuat. Coba lagi.');
                    const result = await response.json();
                    if (sequence !== this.historySequence) return;
                    this.historyRows = Array.isArray(result.data) ? result.data : [];
                } catch (error) {
                    if (sequence === this.historySequence) { this.historyRows = []; this.historyError = error.message === 'Failed to fetch' ? 'Periksa koneksi lalu coba lagi.' : error.message; }
                } finally {
                    if (sequence === this.historySequence) this.historyLoading = false;
                }
            },
            historyAmountNegative(entry) { return /-\s*\d/.test(String(this.historyAmount(entry))); },
            // "Rp -10.000" is shown as "- Rp 10.000", like the other negative amounts.
            historyAmountText(entry) {
                const text = String(this.historyAmount(entry));
                return /^Rp\s*-\s*/.test(text) ? '- Rp ' + text.replace(/^Rp\s*-\s*/, '') : text;
            },
            historyAmount(entry) {
                if (config.type === 'shipping') return entry.total_bersih || entry.ongkir || 'Rp 0';
                if (this.groupBy === 'date') return entry.total || 'Rp 0';
                return entry.laba_disesuaikan || entry.laba_kotor || entry.total || entry.total_hpp || 'Rp 0';
            },
            // A receipt card opens its sale in Kasir / POS when the history row knows the sale id.
            entryUrl(entry) {
                if (entry.pos_url) return entry.pos_url;
                return entry.pos_id && config.posUrl ? `${config.posUrl}/${encodeURIComponent(entry.pos_id)}` : '';
            },
            historyTotalLabel(entry) {
                if (config.type === 'loss') return 'Total';
                if (this.groupBy === 'date' && entry?.total_label) return entry.total_label;
                if (config.type === 'profit') return 'Total Laba Kotor';
                if (config.type === 'adjusted') return entry.type === 'Penjualan' ? 'Laba Kotor' : 'Koreksi Stok';
                if (config.type === 'shipping') return 'Total Bersih';
                return 'Total';
            },
            historyDetails(entry) {
                if (this.groupBy === 'date') {
                    if (config.type === 'sales') return [
                        { label: 'Pembayaran', value: entry.payment },
                        { label: 'Subtotal', value: entry.subtotal },
                        { label: 'Diskon Produk', value: entry.product_discount },
                        { label: 'Diskon Prorata', value: entry.prorata_discount },
                    ].filter(line => line.value);
                    if (config.type === 'profit') return [
                        { label: 'Pembayaran', value: entry.payment },
                        { label: 'Harga Jual Satuan', value: entry.harga_satuan },
                        { label: 'Penjualan Kotor', value: entry.penjualan_kotor },
                        { label: 'Pendapatan Bersih', value: entry.pendapatan_bersih },
                        { label: 'HPP Satuan', value: entry.hpp_satuan },
                        { label: 'Total HPP', value: entry.total_hpp },
                    ].filter(line => line.value);
                    if (config.type === 'loss') return [
                        { label: 'Alasan', value: entry.reason },
                        { label: 'Jumlah Dibuang', value: entry.qty ?? entry.quantity },
                        { label: 'Kerugian (Nilai HPP)', value: entry.subtotal || entry.total_hpp },
                        { label: 'Diskon Produk', value: entry.product_discount },
                    ].filter(line => line.value);
                    if (config.type === 'adjusted') {
                        if (entry.type === 'Penjualan') return [
                            { label: 'Pembayaran', value: entry.payment },
                            { label: 'Laba Kotor', value: entry.laba_kotor },
                        ].filter(line => line.value);
                        return [
                            { label: 'Jenis', value: entry.type },
                            { label: 'Jumlah', value: entry.quantity && Number(entry.quantity) !== 0 ? Number(entry.quantity).toLocaleString('id-ID', { maximumFractionDigits: 2 }) : '' },
                            { label: 'Koreksi Stok', value: entry.koreksi_stock },
                        ].filter(line => line.value);
                    }
                    if (config.type === 'shipping') return [
                        { label: 'Kurir', value: entry.courier_name },
                        { label: 'Pelanggan', value: entry.customer_name },
                        { label: 'Alamat', value: entry.address },
                        { label: 'Pembayaran', value: entry.payment },
                        { label: 'Biaya Ongkir', value: entry.ongkir },
                        { label: 'Diskon Ongkir', value: entry.ongkir_discount },
                    ].filter(line => line.value && line.value !== '-');
                    return [
                        { label: 'Jumlah', value: entry.quantity && Number(entry.quantity) !== 0 ? Number(entry.quantity).toLocaleString('id-ID', { maximumFractionDigits: 2 }) : '' },
                        { label: 'Subtotal', value: entry.subtotal },
                    ].filter(line => line.value);
                }
                if (config.type === 'sales') return [
                    { label: 'Pembayaran', value: entry.payment },
                    { label: 'Jumlah Terjual', value: entry.qty },
                    { label: 'Subtotal', value: entry.subtotal },
                    { label: 'Diskon Produk', value: entry.product_discount },
                    { label: 'Diskon Prorata', value: entry.prorata_discount },
                ].filter(line => line.value);
                if (config.type === 'profit') return [
                    { label: 'Jumlah Terjual', value: entry.qty },
                    { label: 'Harga Jual Satuan', value: entry.harga_satuan },
                    { label: 'Penjualan Kotor', value: entry.penjualan_kotor },
                    { label: 'Pendapatan Bersih', value: entry.pendapatan_bersih },
                    { label: 'HPP Satuan', value: entry.hpp_satuan },
                    { label: 'Total HPP', value: entry.total_hpp },
                ].filter(line => line.value);
                if (config.type === 'adjusted') return [
                    { label: 'Jenis', value: entry.type },
                    { label: 'Laba Kotor', value: entry.laba_kotor },
                    { label: 'Koreksi Stok', value: entry.koreksi_stock },
                ].filter(line => line.value);
                if (config.type === 'shipping') return [
                    { label: 'Pelanggan', value: entry.customer_name },
                    { label: 'Alamat', value: entry.address },
                    { label: 'Pembayaran', value: entry.payment },
                    { label: 'Biaya Ongkir', value: entry.ongkir },
                    { label: 'Diskon Ongkir', value: entry.ongkir_discount },
                ].filter(line => line.value && line.value !== '-');
                if (config.type === 'loss') return [
                    { label: 'Alasan', value: entry.reason },
                    { label: 'Jumlah Dibuang', value: entry.qty },
                    { label: 'Kerugian (Nilai HPP)', value: entry.subtotal },
                    { label: 'Diskon Produk', value: entry.product_discount },
                ].filter(line => line.value);
                return [
                    { label: 'Jumlah', value: entry.qty },
                    { label: 'Subtotal', value: entry.subtotal },
                ].filter(line => line.value);
            },
        };
    };
})();
