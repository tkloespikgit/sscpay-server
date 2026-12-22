import { test } from 'node:test';
import assert from 'node:assert/strict';
import { contracts } from '../src/core/payment-config.js';
import { hash } from '../src/core/sync-protocol.js';
import { approval, networks, review, template } from './evidence.js';

const build = hash('local test only');

for (const asset of Object.keys(networks) as (keyof typeof networks)[]) {
    test(asset + ' requires independent evidence for this build and rejects ledger, custody and receipt inconsistencies', () => {
        const data = template(asset, build);
        assert.throws(() => review(asset, build, JSON.stringify(data)));
        for (const name of Object.keys(data)) {
            if (name.endsWith('Digest')) Object.assign(data, { [name]: hash(name) });
        }
        const evm = data.network === 'ethereum-sepolia';
        const id = (name: string) => (evm ? '0x' : '') + hash(name);
        const token = asset.startsWith('USDT');
        const row = {
            ...data, testContract: !token ? '' : evm ? '0x' + 'c'.repeat(40) : 'TWCL826n2tBuoR7mp6oj5FzgitmfWSwCGZ',
            receiptTx: id('receipt'), receiptBlock: id('first'), sweepTx: id('sweep'), sweepBlock: id('second'),
            withdrawalTx: id('withdrawal'), receiptHeight: '100', sweepHeight: '120', networkFee: '7',
            sourceBefore: '9007199254740993', sourceAfter: '0', treasuryBefore: '100',
            treasuryAfter: token ? '9007199254741093' : '9007199254741086',
            ledgerAfterDigest: data.ledgerBeforeDigest, notificationsBefore: '1', notificationsAfter: '1',
            unresolvedFindings: '0', result: 'reviewed',
        };
        review(asset, build, JSON.stringify(row, null, 2));
        const scopeDigest = hash('merchant and channel');
        const scope = '17.42.' + scopeDigest;
        const testnet = JSON.stringify(row);
        const live = template(asset, build, true);
        const canary = { ...row, format: live.format, network: live.network, chainIdOrGenesis: live.chainIdOrGenesis,
            testContract: live.testContract, scopeDigest, orderDigest: hash('live-order'), receiptTx: id('live-receipt'),
            sweepTx: id('live-sweep'), withdrawalTx: id('live-withdrawal'), independentReviewDigest: hash('canary-review') };
        const prefix = ['v1', row.version, asset.toLowerCase().replace('-', '_'), scope, build, hash(testnet)].join(':');
        assert.equal(approval(asset, build, scope, testnet), prefix + ':-');
        assert.equal(approval(asset, build, scope, testnet, JSON.stringify(canary)), prefix + ':' + hash(JSON.stringify(canary)));
        assert.throws(() => approval(asset, build, 'channel.42.' + hash('assigned platform channel'), testnet));
        assert.throws(() => approval(asset, build, scope, testnet, testnet));
        assert.throws(() => approval(asset, build, '18.42.' + hash('another merchant'), testnet, JSON.stringify(canary)));
        for (const patch of [{ testContract: row.testContract || 'other' }, { sweepTx: row.sweepTx }, { chainIdOrGenesis: data.chainIdOrGenesis },
            { result: 'pending' }, { independentReviewDigest: row.independentReviewDigest }, { unresolvedFindings: '1' }]) {
            assert.throws(() => approval(asset, build, scope, testnet, JSON.stringify({ ...canary, ...patch })));
        }
        assert.throws(() => review(asset, hash('other build'), JSON.stringify(row)));
        assert.throws(() => review(asset, build, JSON.stringify(row).replace('{', '{"asset":"BTC",')));
        for (const patch of [
            { version: '0.0.1' }, { scopeDigest: '' }, { asset: 'OTHER' }, { chainIdOrGenesis: '1' },
            { testContract: evm ? contracts('mainnet').ethereum : contracts('mainnet').tron },
            { receiptTx: row.sweepTx }, { sweepHeight: '90' }, { withdrawalTx: row.sweepTx },
            { sourceBefore: '9007199254740992' }, { networkFee: '-1' }, { ledgerAfterDigest: hash('changed') },
            { reviewerDigest: row.operatorDigest }, { callbackDigest: '' }, { notificationsAfter: '2' },
            { unresolvedFindings: '1' }, { password: 'forbidden' }, { result: 'simulated' },
        ]) {
            assert.throws(() => review(asset, build, JSON.stringify({ ...row, ...patch })), Object.keys(patch)[0]);
        }
    });
}
