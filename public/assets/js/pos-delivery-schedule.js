// Jadwal Pengiriman on the payment page: Tanggal opens a calendar under the field, Jam is typed into an hour and a minute box.
(function () {
    'use strict';

    const WEEKDAYS = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
    const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    const pad = number => String(number).padStart(2, '0');
    // Calendar days are handled in UTC so the device timezone cannot move them.
    const parse = iso => new Date(iso + 'T00:00:00Z');
    const toIso = date => date.toISOString().slice(0, 10);
    const addDays = (iso, days) => { const date = parse(iso); date.setUTCDate(date.getUTCDate() + days); return toIso(date); };
    const dayLabel = iso => { const date = parse(iso); return `${WEEKDAYS[date.getUTCDay()]}, ${pad(date.getUTCDate())} ${MONTHS[date.getUTCMonth()].slice(0, 3)}`; };
    const label = date => `${dayLabel(date)} ${date.slice(0, 4)}`;

    // What one box shows while typing. A first digit above `maxTens` can only be a single hour or minute: "9" is 09.
    function maskPart(text, maxTens) {
        const digits = String(text).replace(/\D/g, '').slice(0, 2);
        return digits.length === 1 && Number(digits) > maxTens ? '0' + digits : digits;
    }

    // A pasted "9:30", "09.30" or "0930", split over the two boxes.
    function splitTime(text) {
        const match = /^\s*(\d{1,2})[:.](\d{2})\s*$/.exec(String(text)) || /^\s*(\d{1,2})(\d{2})\s*$/.exec(String(text));
        return match ? [match[1].padStart(2, '0'), match[2]] : null;
    }

    // Minutes without an hour stay incomplete, so readTime refuses them.
    const joinTime = (hour, minute) => (!hour && !minute) ? '' : `${hour ? hour.padStart(2, '0') : ''}:${minute}`;

    // The finished value: '' for empty, hh:mm when valid, null when incomplete or impossible.
    function readTime(text) {
        const value = String(text).trim();
        if (value === '') return '';
        const match = /^(\d{2})(?::(\d{2})?)?$/.exec(value);
        if (!match || Number(match[1]) > 23 || Number(match[2] || 0) > 59) return null;
        return `${match[1]}:${match[2] || '00'}`;
    }

    function attach(box, options) {
        const pop = box.querySelector('[data-schedule-pop]');
        const opener = box.querySelector('[data-schedule-open="date"]');
        const timeField = box.querySelector('[data-schedule-time-field]');
        const hourInput = box.querySelector('[data-schedule-hour]');
        const minuteInput = box.querySelector('[data-schedule-minute]');
        const timeError = box.querySelector('[data-schedule-time-error]');
        if (!pop || !opener || !hourInput || !minuteInput) return;

        const part = name => pop.querySelector(`[data-schedule-${name}]`);
        const today = box.dataset.today;
        let saved = {date: box.dataset.date, time: box.dataset.time};
        let month = parse(today);
        let busy = false;
        let queue = Promise.resolve();

        // One request at a time, so an older value never lands after a newer one.
        const store = next => {
            const request = queue.then(async () => {
                const response = await options.save({ongkir_date: next.date || null, ongkir_time: next.time || null});
                if (!response.ok) throw new Error('HTTP ' + response.status);
                saved = next;
            });
            queue = request.catch(() => {});
            return request;
        };
        const typedTime = () => readTime(joinTime(hourInput.value, minuteInput.value));
        const writeTime = time => { [hourInput.value, minuteInput.value] = time ? time.split(':') : ['', '']; };
        const showTimeError = message => {
            timeError.textContent = message;
            timeError.hidden = !message;
            [hourInput, minuteInput].forEach(input => input.setAttribute('aria-invalid', String(!!message)));
        };

        const choice = (text, selected, action) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = text;
            button.className = selected ? 'is-on' : '';
            button.setAttribute('aria-pressed', String(selected));
            button.addEventListener('click', action);
            return button;
        };
        const firstOfMonth = date => new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), 1));

        const draw = () => {
            part('quick').replaceChildren(...[['Hari Ini', today], ['Besok', addDays(today, 1)]]
                .map(([text, value]) => {
                    const button = choice(text, saved.date === value, () => persist(value));
                    button.disabled = busy;
                    return button;
                }));

            const year = month.getUTCFullYear(), index = month.getUTCMonth();
            part('month').textContent = `${MONTHS[index]} ${year}`;
            part('prev').disabled = toIso(new Date(Date.UTC(year, index, 0))) < today;
            const cells = ['M', 'S', 'S', 'R', 'K', 'J', 'S'].map(text => {
                const cell = document.createElement('span');
                cell.textContent = text;
                return cell;
            });
            for (let blank = 0; blank < month.getUTCDay(); blank++) cells.push(document.createElement('span'));
            const days = new Date(Date.UTC(year, index + 1, 0)).getUTCDate();
            for (let day = 1; day <= days; day++) {
                const value = `${year}-${pad(index + 1)}-${pad(day)}`;
                const button = choice(String(day), saved.date === value, () => persist(value));
                button.disabled = busy || value < today;
                button.setAttribute('aria-label', label(value));
                cells.push(button);
            }
            part('grid').replaceChildren(...cells);

            part('clear').disabled = busy;
            part('clear').hidden = !saved.date;
        };

        const showDate = () => {
            box.querySelector('[data-schedule-date-value]').textContent = saved.date ? label(saved.date) : 'Tanggal';
            opener.classList.toggle('is-empty', !saved.date);
        };
        const close = refocus => {
            if (pop.hidden) return;
            pop.hidden = true;
            opener.setAttribute('aria-expanded', 'false');
            if (refocus) opener.focus();
        };
        const open = () => {
            month = firstOfMonth(parse(saved.date || today));
            part('error').hidden = true;
            pop.hidden = false;
            opener.setAttribute('aria-expanded', 'true');
            draw();
            pop.scrollIntoView({block: 'nearest'});
        };

        // Picking a day saves it at once: a new date keeps the typed time; an empty date clears both.
        const persist = async date => {
            if (busy) return;
            busy = true;
            part('error').hidden = true;
            draw();
            try {
                await queue;
                const typed = typedTime();
                const time = date ? (typed === null ? saved.time : typed) : '';
                await store({date, time});
                writeTime(time);
                showTimeError('');
                showDate();
                busy = false;
                close(true);
            } catch (error) {
                busy = false;
                part('error').textContent = 'Jadwal gagal disimpan. Coba sekali lagi.';
                part('error').hidden = false;
                draw();
            }
        };

        const commitTime = async () => {
            const time = typedTime();
            if (time === null) return showTimeError('Isi jam dengan format hh:mm, misalnya 09:30.');
            writeTime(time);
            await queue;
            // Without a date the time waits in the field and is saved together with the date.
            if (!saved.date) return showTimeError(time ? 'Pilih tanggal dulu supaya jam tersimpan.' : '');
            showTimeError('');
            if (time === saved.time) return;
            try {
                await store({date: saved.date, time});
            } catch (error) {
                writeTime(saved.time);
                showTimeError('Jam gagal disimpan. Coba sekali lagi.');
            }
        };

        [[hourInput, 2], [minuteInput, 5]].forEach(([input, maxTens]) => {
            input.addEventListener('focus', () => input.select());
            input.addEventListener('input', event => {
                // No zero is added while deleting.
                const deleting = String(event.inputType || '').startsWith('delete');
                // Some keyboards and autofill put the whole time into the hour box at once.
                const whole = !deleting && input === hourInput && input.value.length > 2 ? splitTime(input.value) : null;
                if (whole) {
                    [hourInput.value, minuteInput.value] = whole;
                    showTimeError('');
                    minuteInput.focus();
                    return;
                }
                input.value = deleting ? input.value.replace(/\D/g, '') : maskPart(input.value, maxTens);
                showTimeError('');
                if (!deleting && input === hourInput && input.value.length === 2) minuteInput.focus();
            });
            input.addEventListener('paste', event => {
                const parts = splitTime(event.clipboardData?.getData('text') || '');
                if (!parts) return;
                event.preventDefault();
                [hourInput.value, minuteInput.value] = parts;
                minuteInput.focus();
            });
            input.addEventListener('keydown', event => {
                if (event.key === 'Enter') { event.preventDefault(); input.blur(); return; }
                if (input === hourInput && (event.key === ':' || event.key === '.')) {
                    event.preventDefault();
                    if (input.value) { input.value = input.value.padStart(2, '0'); minuteInput.focus(); }
                }
                if (input === minuteInput && event.key === 'Backspace' && !input.value) {
                    event.preventDefault();
                    hourInput.focus();
                    hourInput.setSelectionRange(hourInput.value.length, hourInput.value.length);
                }
            });
        });
        // Saved once focus leaves both boxes, not while moving from the hour to the minute.
        timeField.addEventListener('focusout', event => { if (!timeField.contains(event.relatedTarget)) commitTime(); });
        timeField.addEventListener('click', event => { if (!event.target.closest('input')) hourInput.focus(); });
        opener.addEventListener('click', () => { if (pop.hidden) open(); else close(false); });
        part('prev').addEventListener('click', () => { month = new Date(Date.UTC(month.getUTCFullYear(), month.getUTCMonth() - 1, 1)); draw(); });
        part('next').addEventListener('click', () => { month = new Date(Date.UTC(month.getUTCFullYear(), month.getUTCMonth() + 1, 1)); draw(); });
        part('clear').addEventListener('click', () => persist(''));
        // composedPath, because a tapped day is redrawn before the event reaches the document.
        document.addEventListener('click', event => {
            const path = event.composedPath();
            if (!path.includes(pop) && !path.includes(opener)) close(false);
        });
        box.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !pop.hidden) { event.stopPropagation(); close(true); }
        });
    }

    const api = {attach, maskPart, splitTime, joinTime, readTime};
    if (typeof module === 'object' && module.exports) module.exports = api;
    if (typeof window !== 'undefined') window.PosDeliverySchedule = api;
})();
