// node --test tests/Integration/SmartRouteAdminOperations.test.cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function view(name) {
    return fs.readFileSync(path.join(__dirname, '../../resources/views/admin', name + '.blade.php'), 'utf8');
}
const source = view('smart-route').split('function smartRoute() {')[1].split('</script>')[0]
    .replace("@include('admin.console-state')", () => view('console-state'))
    .replace('@json($secure_path)', "'admin'");

function setup() {
    const ctx = {URLSearchParams, confirm: () => true};
    const app = vm.runInNewContext('function smartRoute() {' + source + '\nsmartRoute()', ctx);
    const calls = [];
    app.apiFetch = (url, method, body) => new Promise((resolve, reject) => {
        calls.push({url, method, body, data: data => resolve({data}), reject});
    });
    app.showToast = () => {};
    app.operationReads.server.ready = app.operationReads.pool.ready = true;
    app.ingressServers = [1, 2].map(id => ({server_type: 'trojan', server_id: id}));
    return {app, calls, ctx};
}
function row(id) {
    return {server_type: 'trojan', server_id:id, exposure_tier:'intl_only', ingress_host: 'host' + id};
}

test('a slow mapping read cannot fill another node or overwrite unsaved edits', async () => {
    const {app, calls, ctx} = setup();
    app.selectedIngressServerKey = 'trojan_1';
    const first = app.loadSelectedIngressMappings();
    app.selectedIngressServerKey = 'trojan_2';
    const second = app.loadSelectedIngressMappings();
    assert.equal(app.mappingReady(), false);
    calls[1].data([row(2)]);
    await second;
    app.ingressForm.intl_only.ingress_host = 'draft';
    calls[0].data([row(1)]);
    await first;
    assert.equal(app.mappingReady(), true);
    assert.equal(app.ingressForm.intl_only.ingress_host, 'draft');
    assert.equal(app.hasOperationEdits(), true);
    ctx.confirm = () => false;
    const select = {value: 'trojan_1'};
    app.changeMappingTarget(select, false);
    assert.equal(select.value, 'trojan_2');
    assert.equal(app.mappingKey, 'trojan_2');
    assert.equal(calls.length, 2);
});

test('malformed or mismatched mappings fail closed; successful saves touch only edited layers', async () => {
    const {app, calls} = setup();
    app.selectedIngressServerKey = 'trojan_1';
    for (const data of [{}, [row(2)]]) {
        const load = app.loadSelectedIngressMappings();
        calls.at(-1).data(data);
        await load;
        assert.ok(app.operationReads.mapping.error);
        app.ingressForm.intl_only.ingress_host = 'example.org';
        await app.saveIngressMappings();
    }
    const load = app.loadSelectedIngressMappings();
    calls[2].data([row(1)]);
    await load;
    app.ingressForm.public_intl.ingress_host = 'new.example';
    const save = app.saveIngressMappings();
    assert.equal(calls[3].body.server_id, 1);
    assert.equal(calls[3].body.mappings.length, 1);
    assert.equal(calls[3].body.mappings[0].exposure_tier, 'public_intl');
    calls[3].reject(new Error('unavailable'));
    await save;
    assert.equal(app.mappingDirty(), true);
});

test('stale search and detail responses cannot replace newer results', async () => {
    const {app, calls} = setup();
    const a = app.loadDevices();
    app.deviceSearch = 'test';
    const b = app.loadDevices();
    calls[1].data({items:[{user_id:42}], total:1});
    await b;
    calls[0].reject(new Error('older failure'));
    await a;
    assert.equal(app.deviceTotal, 1);
    assert.equal(app.operationReads.device.error, '');
    const c = app.showDeviceDetail({device_id:'c'});
    const d = app.showDeviceDetail({device_id:'d'});
    calls[3].data({device:{device_id:'d'}});
    await d;
    calls[2].data({device:{device_id:'c'}});
    await c;
    assert.equal(app.detailData.device.device_id, 'd');
});

test('invalid deletion scopes never request a preview', async () => {
    const {app, ctx, calls} = setup();
    for (const invalid of ['0', '-10', '1.5', '7abc', '10000']) {
        ctx.prompt = () => invalid;
        await app.bulkPurgeInactive();
        app.openAuditPurge();
        app.auditPurgeBeforeDays = invalid;
        await app.confirmAuditPurge();
    }
    app.auditPurgeActions = [];
    app.auditPurgeBeforeDays = '';
    await app.confirmAuditPurge();
    assert.equal(calls.length, 0);
});

test('missing or rejected confirmation tokens never cause a destructive retry', async () => {
    const {app, calls} = setup();
    let purge = app.bulkPurgeAllUnbound();
    calls[0].data({dry_run:true, estimated_affected:1});
    await purge;
    assert.equal(calls.length, 1);
    app.openAuditPurge();
    purge = app.confirmAuditPurge();
    assert.equal(calls[1].body.dry_run, true);
    calls[1].data({dry_run:true, estimated_affected:2, confirm_token:'original'});
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls[2].body.confirm_token, 'original');
    calls[2].reject({status:422, data:{confirm_token:'changed'}});
    await purge;
    assert.equal(calls.length, 3);
    assert.equal(app.auditPurgeModal, true);
});
