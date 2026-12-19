(async function readWalletPackage(file) {
    const requireValid = valid => {
        if (!valid) throw new Error();
    };
    const fields = (value, keys) => {
        requireValid(value && typeof value === 'object' && !Array.isArray(value) &&
            Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key)));
    };
    const hex = bytes => Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    const sha256 = async bytes => new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));

    // All supported encodings have a nonzero first byte and a fixed decoded length.
    async function base58Check(text, length) {
        const alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        requireValid(text.length === (length === 78 ? 111 : 34) && text[0] !== '1');
        let number = 0n;
        for (const character of text) {
            const digit = alphabet.indexOf(character);
            requireValid(digit >= 0);
            number = number * 58n + BigInt(digit);
        }
        const bytes = new Uint8Array(length + 4);
        for (let i = bytes.length - 1; i >= 0; i--) {
            bytes[i] = Number(number & 255n);
            number >>= 8n;
        }
        requireValid(number === 0n && bytes[0] !== 0);
        const payload = bytes.subarray(0, length);
        const checksum = await sha256(await sha256(payload));
        requireValid(bytes.subarray(length).every((byte, i) => byte === checksum[i]));
        return payload;
    }

    async function checkAddress(family, address, testnet) {
        if (family === 'bitcoin') {
            requireValid(address.startsWith(testnet ? 'tb1q' : 'bc1q') &&
                /^[qpzry9x8gf2tvdw0s3jn54khce6mua7l]{38}$/.test(address.slice(4)));
        } else if (family === 'ethereum') {
            requireValid(/^0x[0-9a-fA-F]{40}$/.test(address) && !/^0x0+$/.test(address));
        } else {
            const payload = await base58Check(address, 21);
            const version = family === 'tron' ? 0x41 : (testnet ? 0x6f : 0x30);
            requireValid(payload[0] === version && payload.subarray(1).some(byte => byte !== 0));
        }
    }

    try {
        requireValid(globalThis.isSecureContext === true && globalThis.crypto?.subtle);
        requireValid(file instanceof File && /\.json$/i.test(file.name) && !/\.backup\./i.test(file.name) &&
            file.size > 0 && file.size < 32 * 1024);
        const bytes = new Uint8Array(await file.arrayBuffer());
        requireValid(bytes.length === file.size && bytes[0] === 0x7b);
        const json = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
        const data = JSON.parse(json);
        requireValid(JSON.stringify(data) === json);
        fields(data, ['package_version', 'environment', 'exported_at', 'entries']);
        requireValid(data.package_version === '1' && ['mainnet', 'testnet'].includes(data.environment) &&
            typeof data.exported_at === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/.test(data.exported_at) &&
            new Date(data.exported_at).toISOString() === data.exported_at);
        const testnet = data.environment === 'testnet';
        requireValid(Array.isArray(data.entries) && data.entries.length >= (testnet ? 3 : 5) && data.entries.length <= 5);

        // Mirror the versioned profiles. PHP independently re-derives both addresses and checks the token allowlist.
        const profiles = new Map([
            ['crypto_bitcoin_btc', ['BTC', 'p2wpkh', 'bitcoin-testnet', "m/84'/0'/0'/0", "m/84'/1'/0'/0"]],
            ['crypto_litecoin_ltc', ['LTC', 'p2pkh', 'litecoin-testnet', "m/44'/2'/0'/0", "m/44'/1'/1'/0"]],
            ['crypto_ethereum_eth', ['ETH', 'eip55', 'ethereum-sepolia', "m/44'/60'/0'/0", "m/44'/60'/2'/0"]],
            ['crypto_ethereum_usdt', ['USDT', 'eip55', 'ethereum-sepolia', "m/44'/60'/1'/0", "m/44'/60'/3'/0"]],
            ['crypto_tron_usdt', ['USDT', 'tron-base58check', 'tron-shasta', "m/44'/195'/0'/0", "m/44'/195'/1'/0"]],
        ]);
        const sources = new Set();
        for (const entry of data.entries) {
            fields(entry, ['template_tag', 'source_fingerprint', 'path', 'script', 'config']);
            const { template_tag: tag, source_fingerprint: source, config } = entry;
            requireValid(profiles.has(tag) && typeof source === 'string' && /^[0-9a-f]{64}$/.test(source) && !sources.has(source));
            const [asset, script, testNetwork, mainPath, testPath] = profiles.get(tag);
            profiles.delete(tag);
            sources.add(source);
            const family = testNetwork.split('-')[0];
            const keys = ['config_version', 'network', 'asset', 'extended_public_key', 'derivation_profile',
                'recovery_address_0', 'recovery_address_1', 'confirmation_policy'];
            if (asset === 'USDT') keys.push('contract_address');
            fields(config, keys);
            requireValid(keys.every(key => typeof config[key] === 'string' && config[key].length <= 128));
            requireValid(entry.script === script && entry.path === (testnet ? testPath : mainPath) &&
                config.config_version === '1' && config.asset === asset && config.network === (testnet ? testNetwork : family + '-mainnet') &&
                config.derivation_profile === 'tatum-v3-' + family + '-v1' && config.confirmation_policy === family + '-configured-v1');
            const key = config.extended_public_key;
            requireValid(key.startsWith(testnet ? 'tpub' : 'xpub'));
            const payload = await base58Check(key, 78);
            requireValid(hex(payload.subarray(0, 4)) === (testnet ? '043587cf' : '0488b21e') && payload[4] === 4 &&
                payload.subarray(9, 13).every(byte => byte === 0) && [2, 3].includes(payload[45]));
            const material = new TextEncoder().encode(family + ':' + hex(payload.subarray(13)));
            requireValid(hex(await sha256(material)) === source);
            const { recovery_address_0: first, recovery_address_1: second, contract_address: contract } = config;
            requireValid(family === 'ethereum' ? first.toLowerCase() !== second.toLowerCase() : first !== second);
            await checkAddress(family, first, testnet);
            await checkAddress(family, second, testnet);
            if (asset === 'USDT') {
                const production = family === 'ethereum'
                    ? '0xdac17f958d2ee523a2206206994597c13d831ec7' : 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
                await checkAddress(family, contract, testnet);
                requireValid(testnet ? contract.toLowerCase() !== production.toLowerCase() : contract === production);
            }
        }
        for (const [asset] of profiles.values()) requireValid(testnet && asset === 'USDT');
        return json;
    } catch {
        throw new Error('Invalid wallet package.');
    }
})
