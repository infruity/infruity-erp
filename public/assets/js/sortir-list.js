(function (root) {
    function sortirList(config) {
        return {
            rows: [], total: 0, filtered: 0, search: '', loading: false, error: '', requestId: 0,
            filters: {status: 'all', branch: 'all', start: '', end: ''},
            filterOpen: false,
            selected: null, deleting: false, confirmingDelete: false, returnFocus: null,
            swipedId: null, swipeStart: null, swipedAt: 0,
            init() { this.load(); },
            money(value) { return 'Rp ' + Number(value || 0).toLocaleString('id-ID', {maximumFractionDigits: 2}); },
            statusLabel(status) { return ['paid', 'debt'].includes(status) ? 'Selesai' : (status === 'canceled' ? 'Dibatalkan' : 'Pending'); },
            dateLabel(value) {
                if (!value) return '—';
                const date = new Date(String(value).replace(' ', 'T'));
                return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString('id-ID', {day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'});
            },
            initials(name) {
                const branch = String(name || '').toUpperCase();
                if (branch.includes('GRESIK')) return 'GR';
                if (branch.includes('RUNGKUT')) return 'SR';
                if (branch.includes('BARAT') || branch.includes('SURABAYA')) return 'SB';
                if (branch.includes('SIDOARJO') || branch.includes('WARU')) return 'SD';
                if (branch.includes('MALANG') || branch.includes('KLOJEN')) return 'ML';
                return branch.slice(0,2) || 'CB';
            },
            branchTheme(name) { return ErpTone.style(name); },
            get activeFilters() { return this.filters.status !== 'all' || this.filters.branch !== 'all' || !!this.filters.start || !!this.filters.end; },
            get hasMore() { return this.rows.length < this.filtered; },
            openFilter() {
                this.filterOpen = true;
                this.$dispatch('erp-filter-open', {id: 'sortir', values: {...this.filters}});
            },
            closeFilter() { this.filterOpen = false; },
            isFinal(row) { return ['paid', 'debt', 'canceled'].includes(row?.status); },
            // Below 1280px a row is swiped left to reveal "Hapus"; wider screens keep it in the popup.
            swipeDown(row, event) { this.swipeStart = row.can_delete && !root.matchMedia?.('(min-width: 1280px)').matches ? {id: row.id, x: event.clientX, y: event.clientY} : null; },
            swipeMove(event) {
                if (!this.swipeStart) return;
                const dx = event.clientX - this.swipeStart.x;
                if (Math.abs(dx) < 35 || Math.abs(dx) < Math.abs(event.clientY - this.swipeStart.y)) return;
                this.swipedId = dx < 0 ? this.swipeStart.id : null;
                this.swipedAt = Date.now();
            },
            swipeUp() { this.swipeStart = null; },
            tapRow(row, event) {
                // The click that ends a swipe, or a tap while a row is open, must not open the popup.
                if (Date.now() - this.swipedAt < 400) return;
                if (this.swipedId !== null) { this.swipedId = null; return; }
                this.openDetail(row, event);
            },
            deleteRow(row) { this.swipedId = null; this.selected = row; return this.deleteSelected(); },
            openDetail(row, event) {
                this.returnFocus = event?.currentTarget || null; this.selected = row;
                this.$nextTick(() => document.getElementById('sortir-detail-dialog')?.focus());
            },
            closeDetail() { if (this.deleting) return; this.selected = null; this.returnFocus?.focus(); },
            trapFocus(event) {
                const controls = [...event.currentTarget.querySelectorAll('button:not(:disabled), a[href], input, select, [tabindex="0"]')].filter(el => el.getClientRects().length);
                if (!controls.length) { event.preventDefault(); return; }
                const first = controls[0], last = controls[controls.length - 1];
                if (event.shiftKey && (document.activeElement === first || document.activeElement === event.currentTarget.firstElementChild)) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            },
            applyFilters(values) {
                this.filters = {status: values.status, branch: values.branch, start: values.start, end: values.end};
                this.load();
            },
            resetFilters() { this.filters = {status:'all',branch:'all',start:'',end:''}; this.filterOpen = false; this.load(); },
            clearSearch() { this.search = ''; this.load(); },
            async load(append = false) {
                if (append && this.loading) return;
                const requestId = ++this.requestId;
                this.loading = true; this.error = '';
                if (!append) this.rows = [];
                const params = new URLSearchParams({mobile:'1',start:String(append ? this.rows.length : 0),length:'20',search:this.search,
                    status_filter:this.filters.status,cabang_filter:this.filters.branch,start_date:this.filters.start,end_date:this.filters.end});
                try {
                    const response = await fetch(config.endpoint + '?' + params, {headers:{Accept:'application/json'}});
                    const json = await response.json();
                    if (!response.ok || !Array.isArray(json.data)) throw new Error(json.message || 'Daftar sortir gagal dimuat.');
                    if (requestId !== this.requestId) return;
                    this.rows = append ? [...this.rows,...json.data] : json.data;
                    this.total = Number(json.recordsTotal || 0); this.filtered = Number(json.recordsFiltered || 0);
                } catch(error) {
                    if (requestId === this.requestId) this.error = error.name === 'TypeError' ? 'Periksa koneksi lalu coba lagi.' : (error.message || 'Periksa koneksi lalu coba lagi.');
                } finally { if (requestId === this.requestId) this.loading = false; }
            },
            async deleteSelected() {
                const row = this.selected;
                if (!row?.can_delete || this.deleting) return;
                this.confirmingDelete = true; // the detail popup steps aside so only the confirmation shows
                let decision;
                try { decision = (typeof ErpDialog !== 'undefined' && ErpDialog.confirmDelete)
                    ? { isConfirmed: await ErpDialog.confirmDelete({ what: 'Sortir', name: row.invoice_number, subject: 'Transaksi', suffix: 'akan dihapus. Perhitungan stok akan mengikuti perubahan ini.' }) }
                    : await Swal.fire({title:'Hapus transaksi sortir?',text:'Transaksi ' + row.invoice_number + ' akan dihapus. Perhitungan stok akan mengikuti perubahan ini.',icon:'warning',showCancelButton:true,confirmButtonText:'Hapus',cancelButtonText:'Batal',confirmButtonColor:'#dc2626'}); } finally { this.confirmingDelete = false; }
                if (!decision.isConfirmed) { this.selected = null; return; } // cancel goes back to the list, no popup left
                this.deleting = true;
                try {
                    const response = await fetch(row.delete_url,{method:'DELETE',headers:{'X-CSRF-TOKEN':config.csrf,Accept:'application/json'}});
                    const json = await response.json();
                    if (!response.ok || !json.success) throw new Error(json.message || 'Transaksi gagal dihapus.');
                    this.selected = null; await this.load();
                } catch(error) { await Swal.fire({icon:'error',title:'Gagal menghapus',text:error.message || 'Coba lagi.'}); }
                finally { this.deleting = false; }
            },
        };
    }
    root.sortirList = sortirList;
    if (typeof module !== 'undefined' && module.exports) module.exports = sortirList;
})(typeof window !== 'undefined' ? window : globalThis);
