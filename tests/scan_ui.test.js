// Runs the real script from admin/scan_qr.php against a tiny fake page. Run: node tests/scan_ui.test.js
// Prints "name|1|detail" lines; tests/run.php turns them into checks.
const fs = require('fs'), path = require('path'), vm = require('vm');
const page = fs.readFileSync(path.join(__dirname, '..', 'admin', 'scan_qr.php'), 'utf8');
const source = page.slice(page.lastIndexOf('<script>') + 8, page.lastIndexOf('</script>'))
    .replace(/const CSRF = <\?php.*?\?>;/, 'const CSRF = "t";');

const els = {};
let focused = null, clock = 100000, reply = null;
const sent = [];
function el(id) {
    return els[id] ||= {
        id, value: '', textContent: '', className: '', disabled: false, hidden: id === 'qrAlert' || id === 'stopped', offsetParent: {},
        dataset: id === 'closeForm' ? { template: 'Close? ({n} now)' } : { label: 'S1' }, on: {},
        classList: { add() {}, remove() {}, toggle() {} },
        addEventListener(type, fn) { (this.on[type] ||= []).push(fn); },
        fire(type) { (this.on[type] || []).forEach(fn => fn({ preventDefault() {} })); },
        click() { if (!this.disabled) this.fire('click'); },
        focus() { focused = this; },
    };
}
// Same rule as Bootstrap 5.3: show()/hide() do nothing while a fade is still running.
const dialog = { open: false, moving: null };
class Modal {
    constructor(node) { this.node = node; }
    show() { if (dialog.open || dialog.moving) return; dialog.open = true; dialog.moving = 'shown.bs.modal'; }
    hide() { if (!dialog.open || dialog.moving) return; dialog.moving = 'hidden.bs.modal'; }
}
function settle() {
    while (dialog.moving) {
        const type = dialog.moving; dialog.moving = null;
        if (type === 'hidden.bs.modal') dialog.open = false;
        el('verifyModal').fire(type);
    }
}
const missingCell = { dataset: { count: 'missing' }, textContent: '' };
const context = {
    document: { querySelectorAll: () => [missingCell], getElementById: el, get activeElement() { return focused; }, body: {}, contains: () => true, addEventListener() {} },
    window: { isSecureContext: true }, location: {}, bootstrap: { Modal }, URLSearchParams, encodeURIComponent,
    Date: { now: () => clock },
    fetch: async (url, opt) => { sent.push(opt.body.get('action')); const r = reply; return { json: async () => r }; },
};
vm.createContext(context);
vm.runInContext(source, context);

const good = { success: true, existing_status: null, student: { name: 'Ann', student_number: 'T1', course: 'C', year_level: 1, section: 'A', photo: null } };
const bad = { success: false, error: 'invalid_qr', message: 'This QR code is not recognised.' };
const check = (name, ok, detail = '') => console.log(`${name}|${ok ? 1 : 0}|${detail}`);
const tick = () => new Promise(r => setImmediate(r));
const typed = async code => { el('manualQRInput').value = code; focused = el('manualBtn'); el('manualBtn').click(); await tick(); };
const camera = async code => { context.lookup(code); await tick(); };
const count = a => sent.filter(x => x === a).length;

(async () => {
    el('offeringSel').value = '1'; el('dateSel').value = '2026-02-02';

    reply = good; await typed('code-a');
    el('vCancel').click();                       // while the dialog is still fading in
    await camera('code-a');
    check('a scan while the dialog is closing is ignored', count('preview') === 1, sent.join());
    el('vConfirm').click(); await tick();
    settle();
    check('Cancel during the opening fade really closes the dialog', !dialog.open);
    check('rapid Cancel writes nothing', count('confirm') === 0, sent.join());
    check('rapid Cancel unlocks the controls and returns focus', !el('manualBtn').disabled && !el('manualQRInput').disabled && focused === el('manualBtn'));
    check('rapid Cancel says nothing was recorded', el('result').textContent === 'Cancelled — nothing recorded.', el('result').textContent);

    await typed('code-a'); settle();
    check('the dialog opens again after a rapid Cancel', dialog.open && count('preview') === 2);
    el('vCancel').click(); settle();
    check('Cancel on a settled dialog closes it', !dialog.open && !el('manualBtn').disabled);

    reply = bad; await camera('junk');
    check('invalid code shows the persistent alert', !el('qrAlert').hidden && el('qrAlertTitle').textContent.startsWith('Invalid QR code'), el('qrAlertTitle').textContent);
    check('invalid code opens no dialog', !dialog.open && !dialog.moving);
    el('vConfirm').click(); await tick();
    check('nothing can be confirmed after an invalid scan', count('confirm') === 0);
    const before = count('preview');
    for (let i = 0; i < 20; i++) { clock += 100; await camera('junk'); }
    check('repeated camera frames of the same bad code are not re-sent', count('preview') === before, `${count('preview') - before} extra`);
    await typed('junk');
    check('typing the same bad code checks it again', count('preview') === before + 1);

    reply = good; await camera('code-a'); settle();
    check('a good scan clears the alert and opens the preview', el('qrAlert').hidden && dialog.open);
    reply = { success: true, status: 'present' };
    el('vConfirm').click(); await tick(); settle();
    check('Confirm writes once and closes the dialog', count('confirm') === 1 && !dialog.open && !el('manualBtn').disabled);

    reply = good; await typed('code-a');
    reply = { success: true, status: 'present' };
    el('vConfirm').click(); await tick();          // confirm answered before the fade ended
    settle();
    check('a very fast Confirm also closes the dialog', !dialog.open && count('confirm') === 2);

    reply = good; await typed('code-a'); settle();
    reply = { success: true, status: 'present', counts: { missing: 3 } };
    el('vConfirm').click(); await tick(); settle();
    check('a saved scan refreshes the counts and the Close question', missingCell.textContent === 3 && el('closeForm').dataset.confirm === 'Close? (3 now)', el('closeForm').dataset.confirm);

    const closed = { success: false, error: 'session', message: 'Attendance is closed for this class date.' };
    reply = good; await typed('code-a'); settle();
    reply = closed; el('vConfirm').click(); await tick();
    check('Confirm refused because the session closed: says so and cannot be retried', el('vError').textContent === closed.message && el('vConfirm').disabled && !el('stopped').hidden);
    el('vCancel').click(); settle();
    const stoppedAt = sent.length;
    await camera('code-b'); await typed('code-b');
    check('after that nothing more is sent, and typing is disabled', sent.length === stoppedAt && el('manualBtn').disabled && el('manualQRInput').disabled, `${sent.length - stoppedAt} extra`);

    vm.runInContext('stopped = false; lockControls(false)', context); el('stopped').hidden = true;
    reply = { success: false, error: 'session', message: 'Attendance is paused. Resume it before scanning.' };
    await camera('code-c');
    check('a lookup refused because the session is paused also stops scanning', !el('stopped').hidden && el('stoppedText').textContent.includes('paused') && el('manualBtn').disabled && !dialog.open && !dialog.moving);
})();
