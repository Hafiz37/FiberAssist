const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const requests = [];
const alerts = [];
const elements = new Map();
function element(id) {
    if (!elements.has(id)) elements.set(id, {
        value: '', textContent: '', innerHTML: '', style: {}, disabled: false,
        focus() {}, reset() { element('messageCustomerNote').value = ''; element('messageInternalNote').value = ''; }
    });
    return elements.get(id);
}
const context = vm.createContext({
    document: { addEventListener() {}, getElementById: element },
    console, setInterval, clearInterval, setTimeout, clearTimeout,
    alert: text => alerts.push(text), confirm: () => true,
    fetch: async (url, options) => {
        requests.push({ url, options });
        return { json: async () => ({ status: 'SUCCESS', authenticated: true, user: {}, csrf_token: 'session-token', notif_skipped_reason: 'Nomor tidak valid' }) };
    }
});
vm.runInContext(fs.readFileSync(require('node:path').join(__dirname, '../public/dashboard/js/app.js'), 'utf8'), context);
(async () => {
    const html = context.renderNotifBadge({notif_status:'FAILED',notif_id:1,no_tiket:'TEST-1',notif_error_reason:'<img src=x onerror=alert(1)>"'});
    assert.ok(!html.includes('<img'));
    assert.ok(html.includes('&lt;img'));
    assert.ok(html.includes('Kirim Ulang'));
    assert.ok(!context.renderNotifBadge({notif_status:'UNKNOWN',notif_error_reason:'Timeout'}).includes('Kirim Ulang'));
    assert.ok(context.renderNotifBadge({notif_status:'PROCESSING'}).includes('Sedang dikirim'));
    vm.runInContext('showDashboardView = () => {}; loadData = () => {}; loadTickets = async () => {}; renderTable = () => {};', context);
    await context.checkSession();
    vm.runInContext("allTickets = [{no_tiket:'TEST-1',wa_consent:1,wa_consent_recorded_at:'2026-12-13',wa_consent_source:'test'}]", context);
    await context.updateTicketStatus('TEST-1','IN_PROGRESS');
    assert.equal(element('messageModal').style.display, 'flex');
    await context.submitTicketMessage({preventDefault(){}});
    assert.equal(requests.at(-1).options.headers['X-CSRF-Token'], 'session-token');
    assert.ok(element('messageFormFeedback').textContent.includes('Nomor tidak valid'));
    const requestCount = requests.length;
    vm.runInContext("allTickets = [{no_tiket:'TEST-1',wa_consent:0}]; renderTable = () => {};", context);
    await context.updateTicketStatus('TEST-1','IN_PROGRESS');
    assert.equal(requests.length, requestCount);
    assert.equal(element('consentModal').style.display, 'flex');
    assert.equal(element('consentTicketNumber').textContent, '#TEST-1');
    await context.submitTicketConsent({preventDefault(){}});
    assert.equal(requests.length, requestCount);
    assert.ok(element('consentFeedback').textContent.includes('Centang konfirmasi'));
    assert.ok(context.renderNotifBadge({wa_consent:0}).includes('Izin belum tercatat'));
    console.log('PASS dashboard: parsing, escaped errors, notification states, CSRF header, skipped-notification feedback');
})().catch(error => { console.error(error); process.exitCode = 1; });
