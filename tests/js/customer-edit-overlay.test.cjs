const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const root = path.join(__dirname, '../..');
const partial = fs.readFileSync(path.join(root, 'Modules/Master/Resources/views/partials/mobile-index.blade.php'), 'utf8');
const markup = partial.slice(0, partial.indexOf('function masterList(')).replace(/\{\{--[\s\S]*?--\}\}/g, '');

// The customers list as it stands on /customers or on the server-rendered /customers/{id}/edit.
function list({initialEditOpen = false, initialEditUrl = '', hostHtml = ''} = {}) {
    const location = new URL(`http://127.0.0.1:8000${initialEditUrl || '/customers'}`);
    const sync = url => { location.href = new URL(url, location.href).href; };
    const pending = [];
    const initialized = [];
    const context = {
        URL,
        URLSearchParams,
        document: {},
        window: {
            location,
            history: {state: null, pushState(_s, _t, url) { sync(url); }, replaceState(_s, _t, url) { sync(url); }},
            initCustomerForms: () => initialized.push(host.innerHTML),
        },
        fetch: url => new Promise(resolve => pending.push({url, respond: html => resolve({ok: true, redirected: false, text: async () => html})})),
    };
    vm.runInNewContext(partial.slice(partial.indexOf('function masterList('), partial.lastIndexOf('</script>')), context);
    const model = context.masterList([], [], 'customers', 'name', [], 'Pelanggan', 'server', '', {}, false, '/customers', '/customers/create', initialEditOpen, initialEditUrl);
    const host = {innerHTML: hostHtml};
    model.$refs = {customerEditHost: host};
    model.$nextTick = callback => callback();
    return {model, host, pending, initialized};
}

test('the fetched edit form is not rendered through x-html, so picking a date cannot rebuild it', () => {
    // x-html starts the injected form inside its own effect: every value the date picker read while starting became
    // a dependency of that effect, so picking a birth date replaced the whole form and wiped what had been typed.
    assert.doesNotMatch(markup, /x-html="customerEdit/);
    assert.match(markup, /x-ref="customerEditHost"[^>]*>@if \(isset\(\$editingCustomer\)\)@include\('master::customer\.edit-overlay'/);
});

test('opening a customer fills the host with that customer\'s form and binds it', async () => {
    const {model, host, pending, initialized} = list();

    const opening = model.openCustomerEdit({id: 7});
    assert.match(pending[0].url, /\/customers\/7\/edit\?overlay=1$/);
    pending[0].respond('<form action="/customers/7"></form>');
    await opening;

    assert.equal(host.innerHTML, '<form action="/customers/7"></form>');
    assert.deepEqual(initialized, ['<form action="/customers/7"></form>']);
});

test('on the server-rendered edit page, opening another customer replaces the form that was there', async () => {
    const {model, host, pending} = list({initialEditOpen: true, initialEditUrl: '/customers/7/edit', hostHtml: '<form action="/customers/7"></form>'});

    const opening = model.openCustomerEdit({id: 8});
    assert.equal(host.innerHTML, '', 'the other customer never sees the previous form');
    pending[0].respond('<form action="/customers/8"></form>');
    await opening;

    assert.equal(host.innerHTML, '<form action="/customers/8"></form>');
});

test('a slow response for an earlier customer cannot replace the one opened after it', async () => {
    const {model, host, pending} = list();

    const first = model.openCustomerEdit({id: 7});
    const second = model.openCustomerEdit({id: 8});
    pending[1].respond('<form action="/customers/8"></form>');
    await second;
    pending[0].respond('<form action="/customers/7"></form>');
    await first;

    assert.equal(host.innerHTML, '<form action="/customers/8"></form>');
});
