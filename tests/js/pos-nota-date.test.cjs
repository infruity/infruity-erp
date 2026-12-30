// A till left open past midnight: a Tanggal Transaksi nobody picked follows the day, a picked one stays.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const cashier = fs.readFileSync(path.join(__dirname, '..', '..', 'Modules/Pos/Resources/views/pos/js/js-buah.blade.php'), 'utf8')
    .replace(/\r/g, '');
const source = cashier.match(/\n\s*followToday\(input, now\) \{[\s\S]*?\n {12}\},/);

const follow = (input, now) => {
    assert.ok(source, 'followToday() not found');
    new Function(`return ({${source[0]}});`)().followToday(input, now);
    return input;
};
const nextMorning = new Date(2026, 11, 31, 7, 0);

test('an untouched date moves to the new day', () => {
    const input = follow({ value: '2026-12-30', defaultValue: '2026-12-30' }, nextMorning);

    assert.deepStrictEqual([input.value, input.defaultValue], ['2026-12-31', '2026-12-31']);
});

test('a date the cashier picked stays', () => {
    const input = follow({ value: '2026-12-28', defaultValue: '2026-12-30' }, nextMorning);

    assert.strictEqual(input.value, '2026-12-28');
});

test('a form without a default date field is left alone', () => {
    assert.doesNotThrow(() => follow(null, nextMorning));
});

test('only a default date is followed', () => {
    assert.match(cashier, /input\[name="date"\]\[data-follows-today\]/);
});
