const test = require('node:test');
const assert = require('node:assert');
const {parts, backdatedAt, dayLabel} = require('../../public/assets/js/pos-transaction-time.js');

const now = new Date(2026, 11, 11, 9, 5);

test('clock parts are zero padded', () => {
    assert.deepStrictEqual(parts(now), {date: '2026-12-11', time: '09:05'});
});

test('an untouched field is a sale happening now', () => {
    assert.strictEqual(backdatedAt(false, '2026-12-10', '10:00', now), null);
});

test('a changed time is sent, the current minute is not', () => {
    assert.strictEqual(backdatedAt(true, '2026-12-10', '10:00', now), '2026-12-10T10:00');
    assert.strictEqual(backdatedAt(true, '2026-12-11', '09:05', now), null);
    assert.strictEqual(backdatedAt(true, '', '09:00', now), null);
});

test('the date field reads like Jadwal Pengiriman', () => {
    assert.strictEqual(dayLabel('2026-12-11'), 'Jum, 11 Des 2026');
});
