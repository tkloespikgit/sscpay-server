/** This utility accepts one payment or a time-limited grant. Never return errors or plaintext key material over IPC. */
process.parentPort.once('message', async ({ data: envelope }) => {
    try {
        const { request: data, grant } = envelope;
        const { activateMainnet, assertScopeAllowed } = await import('./core/mainnet.js');
        if (grant) activateMainnet(grant.scope, grant.permissions);
        const scope = data.policy?.scope ?? data.intent?.scope ?? data.scope;
        assertScopeAllowed(scope, data.policy ? 'auto' : 'sweep');
        let signed;
        switch (data?.kind) {
            case 'autoGrant': signed = await (await import('./core/auto-grant.js')).autoGrant(data); break;
            case 'autoSign': signed = await (await import('./core/auto-grant.js')).autoSign(data); break;
            case 'tron': signed = await (await import('./core/tron-sign.js')).signTron(data); break;
            case 'evm': signed = await (await import('./core/evm-sign.js')).signEvm(data); break;
            case undefined: signed = await (await import('./core/sign-request.js')).signRequest(data); break;
            default: throw new Error();
        }
        process.parentPort.postMessage({ signed });
    } catch {
        process.parentPort.postMessage({ failed: true });
    }
});
