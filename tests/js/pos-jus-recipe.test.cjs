// A reopened Pending note must give each juice line its own recipe per glass, because saving it again takes the
// ingredients from that. Only the glasses that were not in stock are made, so a production covers part of a line.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const cashier = fs.readFileSync(path.join(__dirname, '..', '..', 'Modules/Pos/Resources/views/pos/js/js-buah.blade.php'), 'utf8')
    .replace(/\r/g, '');

/** The source of one object method, found by name and matched to its closing brace. */
function method(source, name) {
    const start = source.search(new RegExp(`\\n\\s*${name}\\([^)\\n]*\\)\\s*\\{`));
    assert.notStrictEqual(start, -1, `${name}() not found`);
    let depth = 0;
    for (let i = source.indexOf('{', start); i < source.length; i++) {
        if (source[i] === '{') depth++;
        if (source[i] === '}' && --depth === 0) return source.slice(start, i + 1).trim();
    }
    throw new Error(`${name}() is not closed`);
}

// The page around the cart: every jQuery call chains and does nothing.
const chain = () => new Proxy(function () {}, { get: () => () => chain(), apply: () => chain() });
global.$ = () => chain();
global.Option = function () {};
global.document = { querySelector: () => null };

function reopen(detail, productions) {
    const cart = new Function(`return ({\n${method(cashier, 'loadExistingData')}\n});`)();
    Object.assign(cart, { sanitizeNumber: Number, formatShortNumber: String, formatRupiah: String });
    cart.loadExistingData({ productions }, detail);
    return cart;
}

const line = (id, quantity, productId = 9) => ({
    id, type: 'jus', product_id: productId, quantity, price: 10000, subtotal: 10000 * quantity,
    product: { name: 'Jus', unit: {}, product_receipt: [{ quantity: '0.50', ingredients: { id: 5, name: 'Buah' } }] },
});
// A run that made `quantity` glasses with `perGlass` of ingredient 5 each.
const run = (id, quantity, perGlass, productId = 9) => ({
    id, product_id: productId, quantity: String(quantity),
    production_details: [{ product_id: 5, quantity: String(quantity * perGlass) }],
});
const perGlass = cart => cart.jus.map(jus => jus.product_receipt_qty[0]);

test('a line partly taken from stock keeps its recipe per glass', () => {
    assert.deepStrictEqual(perGlass(reopen([line(1, 3)], [run(1, 2, 0.2)])), [0.2]);
});

test('two lines of the same juice each get their own production', () => {
    const cart = reopen([line(1, 2), line(2, 1)], [run(1, 2, 0.2), run(2, 1, 0.3)]);

    assert.deepStrictEqual(perGlass(cart), [0.2, 0.3]);
});

test('productions belong to the last lines, because stock is used up by the first ones', () => {
    // Line 1 came from stock entirely (falls back to the product recipe), line 2 was made.
    const cart = reopen([line(1, 1), line(2, 2)], [run(7, 2, 0.2)]);

    assert.deepStrictEqual(perGlass(cart), [0.5, 0.2]);
});

test('the order the server sends lines and productions in does not matter', () => {
    const cart = reopen([line(2, 1), line(1, 2)], [run(2, 1, 0.3), run(1, 2, 0.2)]);

    assert.deepStrictEqual(cart.jus.map(jus => [jus.qty, jus.product_receipt_qty[0]]), [[1, 0.3], [2, 0.2]]);
});

test('another juice does not take this juice\'s production', () => {
    const cart = reopen([line(1, 2), line(2, 1, 8)], [run(1, 1, 0.3, 8), run(2, 2, 0.2)]);

    assert.deepStrictEqual(perGlass(cart), [0.2, 0.3]);
});
