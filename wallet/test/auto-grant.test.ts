import assert from 'node:assert/strict';
import { test } from 'node:test';
import { autoGrant, autoSign } from '../src/core/auto-grant.js';
import { checkPolicy, makePolicy, settingsOf } from '../src/core/auto-policy.js';
import type { AutoPolicy, AutoSettings, AutoSignRequest, ChainRequest } from '../src/core/auto-types.js';
import { verifyEvm } from '../src/core/evm-sign.js';
import { networkPreset } from '../src/core/network-presets.js';
import { verifyTron } from '../src/core/tron-sign.js';
import { verifySigned } from '../src/core/utxo-sign.js';
import { InputError, restoreBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';
import { activateMainnet, clearMainnet } from '../src/core/mainnet.js';

async function authorized(number: number, mainnet = false, duration?: AutoSettings['durationMinutes']) {
    const f = fixture(number, mainnet, duration);
    const envelope = await autoGrant(f.grant);
    assert.deepEqual(Object.keys(envelope), ['sealed']);
    assert.ok(!f.grant.backup.some(Boolean) && !f.grant.key.some(Boolean));
    const input = (request: ChainRequest, policy: AutoPolicy = f.policy): AutoSignRequest => ({
        kind: 'autoSign', ...envelope, request, policy, key: Buffer.from(f.key),
    });
    return { ...f, input };
}

for (const [index, name] of ['BTC', 'LTC', 'ETH', 'ERC20', 'TRC20'].entries()) {
    test(name + ' isolated mainnet signing requires the original live scope and optional payer grant', async t => {
        t.after(() => clearMainnet());
        const f = await authorized(index, true);
        const requests = index < 2 ? [f.bitcoin()] : index === 2 ? [f.ethereum()] :
            index === 3 ? [f.ethereum(true), f.ethereum()] : [f.shasta(true), f.shasta()];
        for (const request of requests) {
            const result = await autoSign(f.input(request));
            if (!('kind' in request)) {
                assert.ok('vsize' in result);
                verifySigned(request.spend, result);
            } else if (request.kind === 'evm') {
                verifyEvm(request.intent, result);
            } else {
                assert.ok('rawData' in result);
                verifyTron(request.intent, result);
            }
        }
        clearMainnet();
        await assert.rejects(autoSign(f.input(requests[0]!)), InputError);
        activateMainnet(f.policy.scope, { auto: false, fund: true, delegate: false });
        await assert.rejects(autoSign(f.input(requests[0]!)), InputError);
        if (index >= 3) {
            activateMainnet(f.policy.scope, { auto: true, fund: false, delegate: false });
            await assert.rejects(autoSign(f.input(requests[0]!)), InputError);
        }
    });
    test(name + ' automatically signs the approved branch with no backup or password in the job', async () => {
        const f = await authorized(index);
        if (index < 2) {
            const request = f.bitcoin();
            const msg = f.input(request);
            const result = await autoSign(msg);
            assert.ok('vsize' in result);
            verifySigned(request.spend, result);
            assert.ok(!msg.key.some(Boolean));
        } else if (index < 4) {
            for (const request of index === 2 ? [f.ethereum()] : [f.ethereum(true), f.ethereum()]) {
                const result = await autoSign(f.input(request));
                assert.deepEqual(Object.keys(result).sort(), ['raw', 'txid']);
                verifyEvm(request.intent, result);
            }
        } else {
            for (const request of [f.shasta(true), f.shasta()]) {
                const result = await autoSign(f.input(request));
                assert.ok('rawData' in result);
                verifyTron(request.intent, result);
            }
        }
    });
}

test('even a correctly bound policy cannot authorize a preset from another environment', async () => {
    const { grant } = fixture(2);
    const wallet = await restoreBackup(Buffer.from(grant.backup), grant.password, grant.passphrase);
    const policy = makePolicy(wallet, grant.policy.scope,
        { ...settingsOf(grant.policy), nodeUrl: networkPreset('ethereum-mainnet')!.url });
    await assert.rejects(autoGrant({ ...grant, policy }), InputError);
    assert.ok(!grant.backup.some(Boolean) && !grant.key.some(Boolean));
});

test('an automatic grant rejects substituted wallet material and clears failed unlock buffers', async () => {
    for (const changed of [{ passphrase: 'other phrase' }, { password: 'bad password' }, { key: Buffer.alloc(32) },
        { policy: { ...fixture(4).policy, walletId: '0'.repeat(24) } }]) {
        const request = { ...fixture(4).grant, ...changed };
        await assert.rejects(autoGrant(request), InputError);
        assert.ok(!request.backup.some(Boolean) && !request.key.some(Boolean));
    }
});

test('the sealed capability cannot be moved between policies, hosts, custodians or assets', async () => {
    const f = await authorized(3);
    const request = f.ethereum(true);
    const base = f.input(request);
    for (const offset of [0, 12, 28, base.sealed.length - 1]) {
        const altered = f.input(request);
        altered.sealed = Uint8Array.from(altered.sealed);
        altered.sealed[offset] = altered.sealed[offset]! ^ 1;
        await assert.rejects(autoSign(altered), InputError);
        assert.ok(!altered.key.some(Boolean));
    }
    const wrongKey = f.input(request);
    wrongKey.key[10] = wrongKey.key[10]! ^ 1;
    await assert.rejects(autoSign(wrongKey), InputError);
    await assert.rejects(autoSign(f.input(fixture(4).shasta())), InputError);
    const issuedAt = base.policy.issuedAt - 1000;
    assert.ok(base.policy.expires !== null);
    const expires = base.policy.expires - 1000;
    await assert.rejects(autoSign(f.input(request, { ...base.policy, issuedAt, expires })), InputError);
    for (const field of ['owner', 'merchant_id', 'method_id'] as const) {
        const changed = structuredClone(request);
        changed.intent.scope.binding[field] = field === 'owner' ? 'user:43' : '9';
        await assert.rejects(autoSign(f.input(changed)), InputError);
    }
    const foreign = structuredClone(request);
    foreign.intent.scope.origin = 'https://elsewhere.example.test';
    await assert.rejects(autoSign(f.input(foreign)), InputError);
});

test('legacy automatic grants cannot gain resource delegation or a second gas payment in a signing request', async () => {
    const tron = await authorized(4);
    const request = tron.shasta(true);
    for (const change of [{ allowCreate: true }, { maxBandwidth: '1000000' }, { waitForResources: false }]) {
        await assert.rejects(autoSign(tron.input({ ...request, intent: { ...request.intent, ...change } })), InputError);
    }
    const eth = await authorized(3);
    const fund = eth.ethereum(true);
    await assert.rejects(autoSign(eth.input({ ...fund, intent: { ...fund.intent, allowTopUp: true } })), InputError);
});

test('Sepolia automatic sponsorship seals a payer only for the approved delegate and disallows direct transfers', async () => {
    const f = fixture(3);
    const { backup, password, passphrase } = f.grant;
    const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
    const settings = { ...settingsOf(f.policy), maxFunding: '0', dailyFunding: '0' };
    const sponsorDelegate = '0x' + '72'.repeat(20);
    const policy = makePolicy(wallet, f.policy.scope, { ...settings, sponsorDelegate });
    const directPolicy = makePolicy(wallet, f.policy.scope, settings);
    assert.notEqual(policy.version, directPolicy.version);
    const envelope = await autoGrant({ ...f.grant, backup: Buffer.from(backup), key: Buffer.from(f.key), policy });
    const directEnvelope = await autoGrant({ ...f.grant, policy: directPolicy });
    const input = (request: ChainRequest, direct = false): AutoSignRequest => ({
        kind: 'autoSign', request, key: Buffer.from(f.key), policy: direct ? directPolicy : policy,
        ...(direct ? directEnvelope : envelope),
    });
    const request = f.ethereum();
    const { intent } = request;
    intent.maxFunding = '0';
    const direct = structuredClone(request);
    intent.from = intent.feeAddress;
    intent.nonce = intent.snapshot.feeNonce;
    intent.snapshot.sourceWei = '0';
    intent.gasLimit = intent.snapshot.gasLimit = 150000;
    intent.maxFeePerGas = intent.snapshot.maxFeePerGas = '1500000000';
    intent.sponsor = { delegate: sponsorDelegate, deadline: Math.floor(Date.now() / 1000) + 600 };

    const approved = input(request);
    const signed = await autoSign(approved);
    assert.match(signed.raw, /^0x04/);
    assert.ok('revokeSignature' in signed && signed.revokeSignature);
    verifyEvm(intent, { raw: signed.raw, txid: signed.txid });
    assert.ok(!approved.key.some(Boolean));
    await assert.rejects(autoSign(input(direct)), InputError);
    await assert.rejects(autoSign(input(request, true)), InputError);
    const changed = structuredClone(request);
    changed.intent.sponsor!.delegate = '0x' + '73'.repeat(20);
    await assert.rejects(autoSign(input(changed)), InputError);
    verifyEvm(direct.intent, await autoSign(input(direct, true)));
});

test('no automatic signature after expiration, clock rollback or a policy boundary violation', async t => {
    const f = await authorized(3);
    const request = f.ethereum(true);
    for (const changes of [{ maxFunding: '300000000000000' }, { maxCost: '400000000000000' },
        { minimum: 1 }, { target: fixture(2).policy.target }, { item: { ...request.intent.item, status: 'pending' } },
        { item: { ...request.intent.item, status: 'resolved', credited: false } },
        { item: { ...request.intent.item, status: 'confirmed', credited: false, review: true } }]) {
        await assert.rejects(autoSign(f.input({ ...request, intent: { ...request.intent, ...changes } })), InputError);
    }
    const large = structuredClone(request);
    large.intent.snapshot.tokenUnits = large.intent.item.evidence[0]!.units = '100000001';
    await assert.rejects(autoSign(f.input(large)), InputError);
    const small = structuredClone(request);
    small.intent.snapshot.tokenUnits = small.intent.item.evidence[0]!.units = '2000000';
    await assert.rejects(autoSign(f.input(small)), InputError);
    await assert.rejects(autoSign(f.input({ ...request, password: 'not automatic' })), InputError);
    t.mock.timers.enable({ apis: ['Date'], now: f.policy.issuedAt - 1 });
    await assert.rejects(autoSign(f.input(request)), InputError);
    assert.ok(f.policy.expires !== null);
    t.mock.timers.setTime(f.policy.expires);
    request.expires = Date.now() + 120000;
    await assert.rejects(autoSign(f.input(request)), InputError);
});

test('one order per automatic UTXO signature with the exact fee ceiling and payout', async () => {
    const f = await authorized(0);
    const request = f.bitcoin();
    for (const changed of [{ maxRate: 11 }, { maxFee: '2000' }, { target: f.policy.target.toUpperCase() }]) {
        await assert.rejects(autoSign(f.input({ ...request, spend: { ...request.spend, ...changed } })), InputError);
    }
    await assert.rejects(autoSign(f.input({ ...request, items: [...request.items, ...request.items] })), InputError);
});

test('a permanent channel pairing requires an explicit continuous or unattended policy to omit its expiry', async t => {
    t.after(() => clearMainnet());
    const f = fixture(2, true);
    const { backup, password, passphrase, policy } = f.grant;
    const wallet = await restoreBackup(backup, password, passphrase);
    const { scope } = policy;
    assert.equal(scope.timestamp, null);
    assert.equal(policy.expires, policy.issuedAt + 15 * 60000);
    assert.throws(() => checkPolicy(wallet, { ...policy, expires: null }), InputError);
    const settings = settingsOf(policy);
    const continuous = makePolicy(wallet, scope, { ...settings, durationMinutes: 'continuous' });
    assert.equal(continuous.expires, null);
    assert.notEqual(continuous.version, policy.version);
    const unattended = makePolicy(wallet, scope, { ...settings, durationMinutes: 'unattended' });
    assert.equal(unattended.expires, null);
    assert.notEqual(unattended.version, continuous.version);
    assert.throws(() => checkPolicy(wallet, { ...continuous, durationMinutes: 'unattended' }), InputError);
    assert.throws(() => checkPolicy(wallet, { ...continuous, expires: policy.expires }), InputError);
    assert.throws(() => makePolicy(wallet, { ...scope, timestamp: new Date(Date.now() + 3600000).toISOString() },
        { ...settings, durationMinutes: 'continuous' }), /永久配对/);
    for (const durationMinutes of [null, 0, 4, 1441, '1440', 'forever', false]) {
        assert.throws(() => makePolicy(wallet, scope, { ...settings, durationMinutes } as AutoSettings), InputError);
    }
    for (const durationMinutes of [5, 1440]) {
        const timed = makePolicy(wallet, scope, { ...settings, durationMinutes });
        assert.equal(timed.expires, timed.issuedAt + durationMinutes * 60000);
    }
    assert.throws(() => fixture(2, false, 'continuous'), InputError);
    assert.throws(() => fixture(2, false, 'unattended'), InputError);
});

test('a continuous signer rejects stale grants and individual signing requests even after a day of operation', async t => {
    t.after(() => clearMainnet());
    const now = Date.UTC(2026, 11, 21, 12);
    t.mock.timers.enable({ apis: ['Date'], now });
    const f = await authorized(2, true, 'continuous');
    const changed = fixture(2, true);
    const request = f.ethereum();
    await assert.rejects(autoSign(f.input(request, changed.policy)), InputError);
    const stale = fixture(2, true, 'continuous');
    t.mock.timers.tick(180001);
    await assert.rejects(autoGrant(stale.grant), InputError);
    await assert.rejects(autoSign(f.input(request)), InputError);
    t.mock.timers.tick(24 * 3600000);
    request.expires = Date.now() + 180001;
    await assert.rejects(autoSign(f.input(request)), InputError);
    request.expires = Date.now() + 120000;
    verifyEvm(request.intent, await autoSign(f.input(request)));
    clearMainnet(f.policy.scope.id);
    await assert.rejects(autoSign(f.input(request)), InputError);
});
