const test = require('node:test');
const assert = require('node:assert/strict');
const { init } = require('../../public/assets/js/report-back-to-list.js');

const LIST = 'http://x.test/reports';

function fakeWindow({ mobile = true, state = null, referrer = '' } = {}) {
    const calls = { replaceState: [], pushState: [], back: 0, replaced: null };
    let popHandler = null;
    const win = {
        calls,
        matchMedia: () => ({ matches: mobile }),
        document: { referrer },
        location: { href: 'http://x.test/report-total-aset', replace: (url) => { calls.replaced = url; } },
        history: {
            state,
            replaceState: (s) => { calls.replaceState.push(s); win.history.state = s; },
            pushState: (s) => { calls.pushState.push(s); win.history.state = s; },
            back: () => { calls.back += 1; },
        },
        addEventListener: (name, fn) => { if (name === 'popstate') popHandler = fn; },
        pop: (s) => popHandler({ state: s }),
    };
    return win;
}

test('puts a marker under the page and a guard on top, once per visit', () => {
    const win = fakeWindow();
    init(LIST, win);
    assert.equal(win.calls.replaceState[0].erpReportRoot, true);
    assert.equal(win.calls.pushState[0].erpReportGuard, true);

    const reloaded = fakeWindow({ state: { erpReportGuard: true } });
    init(LIST, reloaded);
    assert.equal(reloaded.calls.replaceState.length, 0);
    assert.equal(reloaded.calls.pushState.length, 0);
});

test('does nothing on a desktop screen', () => {
    const win = fakeWindow({ mobile: false });
    init(LIST, win);
    assert.equal(win.calls.pushState.length, 0);
    assert.equal(win.calls.replaceState.length, 0);
});

test('back onto the marker goes one more step back when the page was opened from the list', () => {
    const win = fakeWindow({ referrer: LIST });
    init(LIST, win);
    win.pop({ erpReportRoot: true });
    assert.equal(win.calls.back, 1);
    assert.equal(win.calls.replaced, null);
});

test('back onto the marker opens the list when the page was opened from somewhere else', () => {
    const win = fakeWindow({ referrer: 'http://x.test/dashboard' });
    init(LIST, win);
    win.pop({ erpReportRoot: true });
    assert.equal(win.calls.replaced, LIST);
    assert.equal(win.calls.back, 0);
});

test('other history steps are left alone', () => {
    const win = fakeWindow();
    init(LIST, win);
    win.pop({ somethingElse: true });
    win.pop(null);
    assert.equal(win.calls.back, 0);
    assert.equal(win.calls.replaced, null);
});
