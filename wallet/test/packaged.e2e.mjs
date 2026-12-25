import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { appendFileSync, existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { archiveName, manifest, releaseName, sha256 } from '../scripts/verify-release.mjs';
import { releaseUi, releaseUiFiles, updateTrust } from '../scripts/release.mjs';

const { version } = JSON.parse(readFileSync('package.json'));
const host = process.platform + '-' + process.arch;
const stable = process.env.WALLET_RELEASE_TEST === '1';
const channel = stable ? process.env.WALLET_RELEASE_CHANNEL ?? 'main' : 'candidate';
const dev = channel === 'dev';
const productName = dev ? 'SSCPay Wallet Dev' : 'SSCPay Wallet';
const packageName = dev ? 'sscpay-wallet-dev' : 'sscpay-wallet';

// Local builds only. Never extract or run third-party downloads with this test.
for (const platform of new Set([host, 'linux-x64'])) {
    test(platform + (host === platform ? ' isolated packaged startup' : ' archive inspection'), t => {
        return inspect(t, platform);
    });
}

async function inspect(t, platform) {
    const mac = platform === 'darwin-arm64';
    const tmp = mkdtempSync(join(tmpdir(), 'sscpay-archive-'));
    t.after(() => rmSync(tmp, { recursive: true, force: true }));
    const archive = stable ? join('release/stable', releaseName(platform, version)) : join('release', archiveName(platform, version));
    assert.deepEqual(await manifest(archive, version), readFileSync(archive + '.json'));
    if (mac) execFileSync('ditto', ['-x', '-k', archive, tmp]);
    else execFileSync('tar', ['-xzf', archive, '-C', tmp]);
    const folder = join(tmp, mac ? productName + '.app' : packageName);
    const binary = join(folder, mac ? 'Contents/MacOS/' + productName : packageName);
    const resources = join(folder, mac ? 'Contents/Resources' : 'resources');
    const app = join(resources, 'app');
    assert.ok(statSync(binary).mode & 0o100);
    assert.equal(existsSync(join(resources, 'default_app.asar')), false);
    assert.equal(existsSync(join(resources, 'app.asar')), false);
    assert.deepEqual(readdirSync(app).sort(), ['components.json', 'dist', 'node_modules', 'package.json', 'ui']);
    assert.deepEqual(readdirSync(join(app, 'dist')), ['src']);
    const pkg = JSON.parse(readFileSync(join(app, 'package.json')));
    assert.equal(pkg.version, version);
    assert.equal(pkg.productName, productName);
    assert.equal(pkg.name, packageName);
    assert.equal(pkg.releaseChannel, channel);
    assert.equal(pkg.mainnetEligible, channel === 'main');
    const pins = updateTrust(channel);
    assert.equal(pkg.updatePublicKey, pins.updatePublicKey);
    assert.equal(pkg.windowsCertSha256, pins.windowsCertSha256);
    const sources = readdirSync('src', { recursive: true })
        .filter(file => file.endsWith('.ts') || file.endsWith('.cts'))
        .map(file => 'dist/src/' + file.replaceAll('\\', '/').replace(/ts$/, 'js'));
    for (const path of [...sources, 'ui/index.html', 'ui/logo.png', 'ui/styles.css', 'ui/qr.js']) {
        if (releaseUiFiles.includes(path)) {
            assert.equal(readFileSync(join(app, path), 'utf8'), releaseUi(path, readFileSync(path, 'utf8'), version, stable, channel));
        } else {
            assert.equal(await sha256(join(app, path)), await sha256(path), path);
        }
    }
    const presets = readFileSync(join(app, 'dist/src/core/network-presets.js'), 'utf8');
    assert.equal(presets.match(/https:\/\//g)?.length, 8);
    assert.equal(presets.match(/\.gateway\.tatum\.io/g)?.length, 4);
    for (const coin of ['bitcoin', 'litecoin']) {
        assert.ok(presets.includes('https://' + coin + (channel === 'main' ? '-mainnet' : '-testnet') + '.gateway.tatum.io'));
    }
    assert.doesNotMatch(presets, channel === 'main' ? /-sepolia|-shasta|-testnet/ : /-mainnet/);
    for (const dev of ['electron', 'typescript', 'playwright-core']) {
        assert.equal(existsSync(join(app, 'node_modules', dev)), false);
    }
    if (mac) {
        execFileSync('codesign', ['--verify', '--deep', '--strict', folder]);
        const info = join(folder, 'Contents/Info.plist');
        const field = key => execFileSync('plutil', ['-extract', key, 'raw', '-o', '-', info], { encoding: 'utf8' }).trim();
        assert.equal(field('CFBundleIdentifier'), dev ? 'com.sscpay.wallet.dev' : 'com.sscpay.wallet');
        assert.equal(field('CFBundleDisplayName'), productName);
        assert.equal(field('CFBundleShortVersionString'), version);
        assert.equal(field('LSMinimumSystemVersion'), '13.0');
        const frameworks = join(folder, 'Contents/Frameworks');
        const nested = readdirSync(frameworks).filter(name => /\.(app|framework)$/.test(name));
        assert.ok(nested.includes('Electron Framework.framework') && nested.some(name => name.endsWith('.app')));
        for (const path of [folder, ...nested.map(name => join(frameworks, name))]) {
            const details = spawnSync('codesign', ['--display', '--verbose=4', path], { encoding: 'utf8' });
            assert.equal(details.status, 0, details.stderr);
            assert.match(details.stderr, /^Signature=adhoc$/m, path);
            assert.match(details.stderr, /flags=.*\bruntime\b/, path);
            if (path.endsWith('.app')) {
                const plist = execFileSync('codesign', ['--display', '--entitlements', '-', '--xml', path], { stdio: 'pipe' });
                const entitlements = execFileSync('plutil', ['-convert', 'json', '-o', '-', '-'], { input: plist });
                assert.deepEqual(JSON.parse(entitlements), {
                    'com.apple.security.cs.allow-jit': true,
                    'com.apple.security.cs.disable-library-validation': true,
                });
            }
        }
    } else {
        const service = readFileSync(join(folder, packageName + '.service'), 'utf8');
        assert.equal(service, readFileSync('scripts/sscpay-wallet.service', 'utf8')
            .replaceAll('sscpay-wallet', packageName).replace('SSCPay Wallet', productName));
        assert.ok(service.includes('WorkingDirectory=%h/.local/opt/' + packageName + '\n'));
        assert.ok(service.includes('ExecStart=%h/.local/opt/' + packageName + '/' + packageName + '\n'));
        assert.ok(!service.includes('--no-sandbox') && service.includes('NoNewPrivileges=yes'));
        assert.equal(statSync(join(folder, 'chrome-sandbox')).mode & 0o6000, 0);
    }

    if (host !== platform) return;
    const marker = 'SSCPAY_WALLET_SELF_TEST_OK';
    assert.ok(readFileSync(join(app, 'dist/src/main.js'), 'utf8').includes(marker));
    const env = { HOME: tmp, CFFIXED_USER_HOME: tmp, TMPDIR: tmp, PATH: '/usr/bin:/bin', LANG: 'en_US.UTF-8' };
    if (!mac) {
        for (const variable of ['XDG_RUNTIME_DIR', 'DISPLAY', 'WAYLAND_DISPLAY', 'XAUTHORITY']) {
            if (process.env[variable]) env[variable] = process.env[variable];
        }
    }
    const launch = (...flags) => execFileSync(binary, ['--self-test', ...flags], {
        env, cwd: tmp, encoding: 'utf8', timeout: 25000, killSignal: 'SIGKILL',
    }).trim();
    assert.equal(launch(), marker);
    const profiles = () => readdirSync(tmp).filter(name => name.startsWith('sscpay-self-test-'));
    assert.deepEqual(profiles(), []);
    env.SSCPAY_WALLET_SELF_TEST_PARENT = '1';
    assert.equal(launch('--user-data-dir=' + join(tmp, 'rejected')), '');
    assert.deepEqual(profiles(), []);
    assert.equal(launch(), marker);
    assert.equal(profiles().length, 1);
    assert.equal(readFileSync(join(tmp, profiles()[0], 'self-test.stage'), 'utf8'), 'passed');
    assert.equal(readdirSync(tmp, { recursive: true }).some(path => path.includes('addresses.sqlite')), false);
    if (mac) {
        appendFileSync(join(app, 'ui/index.html'), '\n<!-- changed after signing -->');
        const result = spawnSync('codesign', ['--verify', '--deep', '--strict', folder], { encoding: 'utf8' });
        assert.equal(result.status, 1, result.stderr);
        assert.match(result.stderr, /sealed resource|modified|invalid/i);
    }
}
