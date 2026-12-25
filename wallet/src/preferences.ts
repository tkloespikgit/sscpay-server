import { randomUUID } from 'node:crypto';
import { lstatSync, readFileSync, renameSync, unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { DesktopPreferences, PreferenceStatus } from './contracts.js';
import { InputError } from './core/wallet.js';

const defaults: DesktopPreferences = {
    idleMinutes: 5, lockOnMinimize: true, closeToTray: true,
    notifications: true, startup: false, startHidden: false, allowRemoteDisplay: false,
};

function validate(value: DesktopPreferences): DesktopPreferences {
    if (!value || typeof value !== 'object' || Object.keys(value).length !== Object.keys(defaults).length ||
        !Object.keys(defaults).every(key => Object.hasOwn(value, key)) ||
        ![0, 1, 5, 10, 15, 30].includes(value.idleMinutes) ||
        ![value.lockOnMinimize, value.closeToTray, value.notifications, value.startup, value.startHidden, value.allowRemoteDisplay]
            .every(flag => typeof flag === 'boolean')) {
        throw new InputError('请检查锁定时间和应用设置。');
    }
    return { ...value };
}

interface Support {
    startup: boolean;
    notifications: boolean;
    register(enabled: boolean): Promise<void>;
    protect(enabled: boolean): void;
}

/** Device preferences contain neither wallet data nor signing authority. */
export class Preferences {
    private readonly path: string;
    private saved = defaults;
    private writing = false;
    private sensitive: 'none' | 'editing' | 'cleared' = 'none';

    constructor(profile: string, private readonly support: Support) {
        this.path = join(profile, 'desktop-preferences-v1.json');
        try {
            const info = lstatSync(this.path);
            const uid = process.getuid?.();
            if (info.isFile() && info.nlink === 1 && info.size <= 1024 &&
                (uid === undefined || (info.uid === uid && !(info.mode & 0o077)))) {
                // Older files predate the opt-in. Do not infer consent from other settings.
                this.saved = validate({ allowRemoteDisplay: false, ...JSON.parse(readFileSync(this.path, 'utf8')) });
            }
        } catch { /* Missing or damaged preferences fall back to automatic locking. */ }
        this.support.protect(!this.saved.allowRemoteDisplay);
    }

    get current(): Readonly<DesktopPreferences> { return this.saved; }

    protectSensitive(): void {
        this.support.protect(true);
        this.sensitive = 'editing';
    }

    // Releasing protection requires both the main process ending the draft and
    // the renderer acknowledging that the sensitive page has been replaced.
    draftEnded(): void {
        if (this.sensitive === 'editing') this.sensitive = 'cleared';
    }

    finishSensitive(): void {
        if (this.sensitive === 'none') return;
        if (this.sensitive !== 'cleared') throw new InputError('请先结束助记词操作。');
        this.support.protect(!this.saved.allowRemoteDisplay);
        this.sensitive = 'none';
    }

    status(required: boolean): PreferenceStatus {
        const startup = required || (this.support.startup && this.saved.startup);
        return { ...this.saved, kind: 'preferences', startup, startHidden: this.support.startup && startup && this.saved.startHidden,
            startupRequired: required, startupAvailable: this.support.startup, notificationsAvailable: this.support.notifications };
    }

    async unattended(enabled: boolean): Promise<void> {
        // Removing the last unattended credential must not undo an independent user preference.
        if (enabled || !this.saved.startup) await this.support.register(enabled);
    }

    async save(value: DesktopPreferences, required: boolean): Promise<PreferenceStatus> {
        const settings = validate(value);
        if (this.writing) throw new InputError('正在保存设置，请稍后再试。');
        if (required && !settings.startup) throw new InputError('请先停止无人值守，再关闭登录启动。');
        if (!required && settings.startup && !this.support.startup) {
            throw new InputError('仅正式安装的钱包可注册登录启动。');
        }
        if (!settings.startup || !this.support.startup) settings.startHidden = false;
        if (required) settings.startup = this.saved.startup;
        const changed = this.support.startup && this.saved.startup !== settings.startup;
        const displayChanged = this.saved.allowRemoteDisplay !== settings.allowRemoteDisplay;
        const temporary = this.path + '.' + randomUUID();
        let registered = false;
        let staged = false;
        this.writing = true;
        try {
            const info = lstatSync(this.path, { throwIfNoEntry: false });
            if (info && (!info.isFile() || info.nlink !== 1)) throw new Error();
            writeFileSync(temporary, JSON.stringify(settings), { flag: 'wx', mode: 0o600, flush: true });
            staged = true;
            if (changed) {
                await this.support.register(settings.startup);
                registered = true;
            }
            if (displayChanged && this.sensitive === 'none') this.support.protect(!settings.allowRemoteDisplay);
            renameSync(temporary, this.path);
            this.saved = settings;
            return this.status(required);
        } catch {
            if (displayChanged && this.sensitive === 'none') {
                try { this.support.protect(!this.saved.allowRemoteDisplay); } catch { /* Keep the old preference. */ }
            }
            if (registered) await this.support.register(this.saved.startup).catch(() => {});
            if (staged) {
                try { unlinkSync(temporary); } catch { /* The private file has no effect on startup. */ }
            }
            throw new InputError(changed ? '无法保存设置，请检查系统登录启动权限和安装位置。' : '无法保存设置，请检查本机目录权限。');
        } finally {
            this.writing = false;
        }
    }
}
