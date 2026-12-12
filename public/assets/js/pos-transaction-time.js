// "Waktu Transaksi" on the Kasir form. It follows the clock unless the cashier ticks it on; only a ticked, different
// time is sent to the server as a transaksi susulan.
(function (root) {
    const pad = number => String(number).padStart(2, '0');
    const parts = now => ({
        date: now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate()),
        time: pad(now.getHours()) + ':' + pad(now.getMinutes()),
    });
    // The value to send, or null when the sale is happening now.
    function backdatedAt(changed, date, time, now) {
        if (!changed || !date || !time) return null;
        const current = parts(now);
        return date === current.date && time === current.time ? null : date + 'T' + time;
    }

    const WEEKDAYS = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
    const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    // "Jum, 11 Des 2026"
    function dayLabel(iso) {
        const [year, month, day] = iso.split('-').map(Number);
        return WEEKDAYS[new Date(year, month - 1, day).getDay()] + ', ' + pad(day) + ' ' + MONTHS[month - 1].slice(0, 3) + ' ' + year;
    }

    // `time` is PosDeliverySchedule, which already knows how the hh:mm boxes are typed.
    function mount(box, time) {
        const find = name => box.querySelector('[data-' + name + ']');
        const dateInput = box.querySelector('#pos_date'), timeInput = box.querySelector('#pos_time');
        const opener = find('when-open'), pop = find('when-pop'), timeField = find('when-time-field');
        const hour = find('schedule-hour'), minute = find('schedule-minute');
        const toggle = find('when-toggle'), error = find('when-error');
        let changed = box.dataset.backdated === 'true';
        toggle.checked = changed;
        let month = new Date();

        const value = () => backdatedAt(changed, dateInput.value, timeInput.value, new Date());
        const show = () => {
            find('when-label').textContent = dayLabel(dateInput.value);
            [hour.value, minute.value] = timeInput.value.split(':');
            [opener, hour, minute].forEach(control => { control.disabled = !changed; });
            box.classList.toggle('is-off', !changed);
        };
        const followClock = () => {
            if (changed || timeField.contains(root.document.activeElement)) return;
            const current = parts(new Date());
            dateInput.value = current.date; timeInput.value = current.time;
            show();
        };
        const showError = message => { error.textContent = message; error.hidden = !message; };
        // The form's autosave listens to the hidden date field.
        const announce = () => dateInput.dispatchEvent(new Event('input', {bubbles: true}));
        const choose = (date, clock) => {
            const current = parts(new Date());
            if (date === current.date && clock > current.time) {
                showError('Jam tidak boleh melewati waktu sekarang.');
                show();
                return;
            }
            showError('');
            dateInput.value = date; timeInput.value = clock;
            show(); announce();
        };

        const close = () => { pop.hidden = true; opener.setAttribute('aria-expanded', 'false'); };
        const dayButton = (text, iso, today) => {
            const button = root.document.createElement('button');
            button.type = 'button';
            button.textContent = text;
            button.className = iso === dateInput.value ? 'is-on' : '';
            button.disabled = iso < box.dataset.min || iso > today;
            button.setAttribute('aria-label', dayLabel(iso));
            button.addEventListener('click', () => {
                // Today with a later clock than now (picked after typing an evening hour) falls back to now.
                const current = parts(new Date());
                const clock = iso === current.date && timeInput.value > current.time ? current.time : timeInput.value;
                close(); choose(iso, clock);
            });
            return button;
        };
        const draw = () => {
            const now = new Date(), today = parts(now).date;
            const yesterday = parts(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1)).date;
            find('when-quick').replaceChildren(dayButton('Hari Ini', today, today), dayButton('Kemarin', yesterday, today));
            [...find('when-quick').children].forEach((button, i) => { button.textContent = ['Hari Ini', 'Kemarin'][i]; });

            const year = month.getFullYear(), index = month.getMonth(), prefix = year + '-' + pad(index + 1);
            find('when-month').textContent = MONTHS[index] + ' ' + year;
            find('when-prev').disabled = prefix <= box.dataset.min.slice(0, 7);
            find('when-next').disabled = prefix >= today.slice(0, 7);
            const blank = () => root.document.createElement('span');
            const cells = ['M', 'S', 'S', 'R', 'K', 'J', 'S'].map(text => Object.assign(blank(), {textContent: text}));
            for (let i = 0; i < new Date(year, index, 1).getDay(); i++) cells.push(blank());
            for (let day = 1; day <= new Date(year, index + 1, 0).getDate(); day++) cells.push(dayButton(String(day), prefix + '-' + pad(day), today));
            find('when-grid').replaceChildren(...cells);
        };

        opener.addEventListener('click', () => {
            if (!pop.hidden) return close();
            const [year, index] = dateInput.value.split('-').map(Number);
            month = new Date(year, index - 1, 1);
            draw();
            pop.hidden = false;
            opener.setAttribute('aria-expanded', 'true');
        });
        find('when-prev').addEventListener('click', () => { month = new Date(month.getFullYear(), month.getMonth() - 1, 1); draw(); });
        find('when-next').addEventListener('click', () => { month = new Date(month.getFullYear(), month.getMonth() + 1, 1); draw(); });
        // composedPath, because the calendar is redrawn before the click reaches the document.
        root.document.addEventListener('click', event => {
            const path = event.composedPath();
            if (!path.includes(pop) && !path.includes(opener)) close();
        });
        box.addEventListener('keydown', event => { if (event.key === 'Escape' && !pop.hidden) { event.stopPropagation(); close(); opener.focus(); } });

        [[hour, 2], [minute, 5]].forEach(([input, maxTens]) => {
            input.addEventListener('focus', () => input.select());
            input.addEventListener('input', event => {
                const deleting = String(event.inputType || '').startsWith('delete');
                const whole = !deleting && input === hour && input.value.length > 2 ? time.splitTime(input.value) : null;
                if (whole) { [hour.value, minute.value] = whole; minute.focus(); return; }
                input.value = deleting ? input.value.replace(/\D/g, '') : time.maskPart(input.value, maxTens);
                if (!deleting && input === hour && input.value.length === 2) minute.focus();
            });
            input.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); input.blur(); } });
        });
        // Taken once focus leaves both boxes; an unfinished time goes back to what it was.
        timeField.addEventListener('focusout', event => {
            if (timeField.contains(event.relatedTarget)) return;
            const typed = time.readTime(time.joinTime(hour.value, minute.value));
            if (!typed) { show(); showError(typed === null ? 'Isi jam dengan format hh:mm, misalnya 09:30.' : ''); return; }
            if (typed === timeInput.value) { show(); return; }
            choose(dateInput.value, typed);
        });
        timeField.addEventListener('click', event => { if (!event.target.closest('input')) hour.focus(); });
        // Unticking goes back to the clock.
        toggle.addEventListener('change', () => {
            changed = toggle.checked;
            showError(''); close();
            followClock(); show(); announce();
        });

        followClock(); show();
        root.setInterval(followClock, 15000);
        root.posBackdatedAt = value;
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = {parts, backdatedAt, dayLabel, mount};
    else { const box = root.document.getElementById('pos-when'); if (box) mount(box, root.PosDeliverySchedule); }
})(typeof window !== 'undefined' ? window : globalThis);
