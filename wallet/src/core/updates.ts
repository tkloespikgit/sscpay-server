import { setTimeout as delay } from 'node:timers/promises';
import type { UpdateCommand, UpdateStatus } from '../contracts.js';
import type { UpdateDevice, UpdateDownload, VerifiedUpdate } from './update-download.js';

type Feed = Pick<UpdateDownload, 'check' | 'download' | 'verify' | 'clean'>;
interface Hooks {
    devices(signal: AbortSignal): AsyncIterable<UpdateDevice>;
    publish(status: UpdateStatus): void;
    confirm(update: VerifiedUpdate, signal: AbortSignal): Promise<boolean>;
    canInstall(): boolean;
    pending(): boolean;
    prepare(update: VerifiedUpdate, signal: AbortSignal): Promise<{ launch(): void; cancel(): void }>;
    mark(version: string): void;
    clear(): void;
    quit(): void;
}

const minute = 60_000;
const interval = 360 * minute;

// The renderer never supplies a path, download host, digest, public key or version.
export class WalletUpdates {
    private state: UpdateStatus = { phase: 'idle' };
    private ready?: VerifiedUpdate | undefined;
    private origin = '';
    private operation?: AbortController | undefined;
    private next = 0;

    constructor(private readonly feed: Feed, private readonly hooks: Hooks,
        private readonly pause = (signal: AbortSignal) => delay(2000, undefined, { signal })) {}

    get status(): UpdateStatus { return { ...this.state }; }

    get draining(): boolean { return this.state.phase === 'waiting'; }

    get installing(): boolean { return ['preparing', 'installing'].includes(this.state.phase); }

    get confirming(): boolean { return this.state.phase === 'confirming'; }

    private set(state: UpdateStatus): void {
        this.state = state;
        this.hooks.publish(this.status);
    }

    start(current: string, expected?: string): void {
        if (expected) {
            this.set({ phase: current === expected ? 'updated' : 'incomplete', version: current });
            this.next = Date.now() + minute;
        } else this.poll();
    }

    poll(): void {
        if (Date.now() >= this.next) void this.command('check');
    }

    cancel(): void {
        if (this.state.phase !== 'installing') this.operation?.abort();
    }

    private async check(signal: AbortSignal): Promise<void> {
        this.ready = undefined;
        this.origin = '';
        this.set({ phase: 'checking' });
        let paired = false;
        const checked = new Set<string>();
        for await (const device of this.hooks.devices(signal)) {
            paired = true;
            if (checked.has(device.origin)) continue;
            let release;
            try { release = await this.feed.check(device, signal); }
            catch { signal.throwIfAborted(); continue; }
            signal.throwIfAborted();
            checked.add(device.origin);
            if (!release) continue;
            await this.feed.clean(release.file);
            signal.throwIfAborted();
            const { version } = release;
            this.set({ phase: 'downloading', version, percent: 0 });
            const candidate = await this.feed.download(device, release, signal, (received, total) => {
                const percent = Math.floor(received / total * 100);
                if (!signal.aborted && percent !== this.state.percent) this.set({ phase: 'downloading', version, percent });
            });
            signal.throwIfAborted();
            this.ready = candidate;
            this.origin = device.origin;
            this.set({ phase: 'ready', version });
            return;
        }
        signal.throwIfAborted();
        if (paired && !checked.size) throw new Error('No verified response');
        if (paired) await this.feed.clean();
        this.set({ phase: paired ? 'current' : 'unpaired' });
    }

    private async current(update: VerifiedUpdate, signal: AbortSignal): Promise<boolean> {
        for await (const device of this.hooks.devices(signal)) {
            if (device.origin !== this.origin) continue;
            let latest;
            try { latest = await this.feed.check(device, signal); }
            catch { signal.throwIfAborted(); continue; }
            return latest?.manifest === update.manifest && latest.signature === update.signature;
        }
        return false;
    }

    private async install(update: VerifiedUpdate, signal: AbortSignal): Promise<void> {
        const { version } = update;
        if (!this.hooks.canInstall()) return this.set({ phase: 'ready', version, reason: 'busy' });
        this.set({ phase: 'confirming', version });
        const approved = await this.hooks.confirm(update, signal);
        signal.throwIfAborted();
        if (!approved) return this.set({ phase: 'ready', version });
        if (!this.hooks.canInstall()) return this.set({ phase: 'ready', version, reason: 'busy' });
        // While waiting, the wallet may reconcile existing work. New transfers cannot start.
        this.set({ phase: 'waiting', version });
        const deadline = performance.now() + 15 * minute;
        while (this.hooks.pending()) {
            if (performance.now() >= deadline) return this.set({ phase: 'ready', version, reason: 'pending' });
            await this.pause(signal);
            signal.throwIfAborted();
        }
        this.set({ phase: 'preparing', version });
        await this.feed.verify(update, signal);
        signal.throwIfAborted();
        if (!await this.current(update, signal)) {
            signal.throwIfAborted();
            this.ready = undefined;
            this.next = Date.now() + minute;
            return this.set({ phase: 'failed', reason: 'changed' });
        }
        signal.throwIfAborted();
        const helper = await this.hooks.prepare(update, signal);
        try {
            signal.throwIfAborted();
            if (!this.hooks.canInstall() || this.hooks.pending()) throw new Error('Wallet no longer idle');
            this.hooks.mark(version);
            helper.launch();
        } catch (error) {
            helper.cancel();
            this.hooks.clear();
            throw error;
        }
        this.set({ phase: 'installing', version });
        this.hooks.quit();
    }

    async command(command: UpdateCommand): Promise<UpdateStatus> {
        if (command === 'cancel') this.cancel();
        if (this.operation || this.state.phase === 'installing') return this.status;
        const candidate = this.ready;
        if (command === 'show' && candidate) this.set({ phase: 'ready', version: candidate.version });
        if (command === 'later' && candidate) {
            this.next = Date.now() + interval;
            this.set({ phase: 'later', version: candidate.version });
        }
        if (command !== 'check' && !(command === 'install' && candidate)) return this.status;
        const controller = new AbortController();
        this.operation = controller;
        this.next = Date.now() + interval;
        try {
            if (command === 'check') await this.check(controller.signal);
            else await this.install(candidate!, controller.signal);
        } catch {
            if (controller.signal.aborted) {
                this.set(this.ready ? { phase: 'ready', version: this.ready.version } : { phase: 'idle' });
                this.next = Date.now() + minute;
            } else {
                this.ready = undefined;
                this.next = Date.now() + 15 * minute;
                this.set({ phase: 'failed', reason: command === 'check' ? 'check' : 'install' });
            }
        } finally {
            this.operation = undefined;
        }
        return this.status;
    }
}
