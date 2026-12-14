const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// A product with variants is still sold on its own in the Kasir, at its own branch prices. The add/edit drawer used to
// hide that price as soon as variants were on, so nobody could see or change it (2026-12-14, Naga Merah Rp17.000).
const views = path.join(__dirname, '../../Modules/Master/Resources/views/products');
const script = fs.readFileSync(path.join(views, 'partials/create-script.blade.php'), 'utf8');

function load(name) {
    const start = script.indexOf(`        function ${name}(`);
    const end = script.indexOf('\n        }\n', start);
    assert.ok(start >= 0 && end > start, `${name} must be present`);
    return vm.runInNewContext(`(${script.slice(start, end + 10)})`);
}

function element(hidden = false) {
    const classes = new Set(hidden ? ['hidden'] : []);
    return {
        textContent: '',
        value: '',
        attributes: {},
        setAttribute(key, value) { this.attributes[key] = value; },
        classList: {
            toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
            contains: name => classes.has(name),
        },
    };
}

function drawer() {
    const parts = {
        '#product-has-variants': element(),
        '#product-variants': element(true),
        '#product-branch-prices': element(),
        '[data-price-label]': element(),
        '[data-price-required]': element(),
        '[data-parent-price-hint]': element(true),
        '#product-price': element(),
    };
    return { parts, querySelector: selector => parts[selector] };
}

const pricing = rules => ({ priceRules: rules, branchIdsFor: rule => rule.branches });

test('turning variants on keeps the parent price visible, labelled and optional', () => {
    const form = drawer();
    load('productPriceMode')(form, true);

    assert.equal(form.parts['#product-branch-prices'].classList.contains('hidden'), false);
    assert.equal(form.parts['#product-variants'].classList.contains('hidden'), false);
    assert.equal(form.parts['[data-price-label]'].textContent, 'Harga Induk');
    assert.equal(form.parts['[data-price-required]'].classList.contains('hidden'), true);
    assert.equal(form.parts['[data-parent-price-hint]'].classList.contains('hidden'), false);
});

test('turning variants off goes back to the required selling price', () => {
    const form = drawer();
    const mode = load('productPriceMode');
    mode(form, true);
    mode(form, false);

    assert.equal(form.parts['#product-variants'].classList.contains('hidden'), true);
    assert.equal(form.parts['[data-price-label]'].textContent, 'Harga Jual');
    assert.equal(form.parts['[data-price-required]'].classList.contains('hidden'), false);
    assert.equal(form.parts['[data-parent-price-hint]'].classList.contains('hidden'), true);
    assert.equal(form.parts['#product-price'].value, '');
});

test('a parent price may be empty but every price row needs a branch', () => {
    const problem = load('productPriceRuleProblem');

    assert.equal(problem(pricing([{ price: '', branches: ['1'] }]), true), '');
    assert.match(problem(pricing([{ price: 17000, branches: [] }]), true), /cabang/);
    assert.match(problem(pricing([{ price: '', branches: ['1'] }]), false), /harga/);
    assert.equal(problem(pricing([{ price: 17000, branches: ['1'] }]), false), '');
});

test('opening a new product after editing a variant product resets the price section', () => {
    const index = fs.readFileSync(path.join(views, 'index.blade.php'), 'utf8');
    const reset = index.slice(index.indexOf('function resetProductDrawer'), index.indexOf('function populateProductDrawer'));
    assert.match(reset, /productPriceMode\(form, false\)/);
});
