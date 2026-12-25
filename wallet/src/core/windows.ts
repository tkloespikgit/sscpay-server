import { lstatSync, mkdirSync } from 'node:fs';
import { win32 } from 'node:path';

// Electron's Windows instance lock is scoped to both the executable name and userData.
export function windowsLaunchAllowed(executable: string, args: string[], selfTest: boolean): boolean {
    return win32.basename(executable).toLowerCase() === 'sscpay wallet.exe' &&
        (selfTest ? args.length === 1 && args[0] === '--self-test' : args.length === 0);
}

// Check before resolving or opening a path. Win32 accepts UNC/device names and
// NTFS alternate data streams where an ordinary local file is expected.
export function windowsFilePath(path: string): boolean {
    if (!/^[A-Za-z]:[\\/]/.test(path)) return false;
    return path.slice(3).split(/[\\/]/).every(part => part.length > 0 &&
        !/[\x00-\x1f<>:"|?*]|[. ]$/.test(part) &&
        !/^(?:con|prn|aux|nul|conin\$|conout\$|(?:com|lpt)[0-9¹²³]) *(?:\.|$)/i.test(part));
}

export function windowsProfilePath(home: string, local: string | undefined, channel: boolean | 'candidate' = false): string {
    if (!local || !windowsFilePath(home) || !windowsFilePath(local) ||
        win32.relative(win32.join(home, 'AppData', 'Local'), local) !== '') {
        throw new Error('本机用户数据目录不可用。');
    }
    const name = channel === 'candidate' ? 'SSCPay Wallet Candidate' : channel ? 'SSCPay Wallet Dev' : 'SSCPay Wallet';
    return win32.join(local, name, 'User Data');
}

// Use the Windows user's local profile ACLs. Never put the transaction journal
// in roaming AppData, under the installation directory or behind a junction.
export function createWindowsProfile(home: string, local: string | undefined, channel: boolean | 'candidate' = false): string {
    const profile = windowsProfilePath(home, local, channel);
    let dir = win32.parse(profile).root;
    for (const part of profile.slice(dir.length).split('\\')) {
        dir = win32.join(dir, part);
        if ((dir === win32.dirname(profile) || dir === profile) && !lstatSync(dir, { throwIfNoEntry: false })) {
            mkdirSync(dir);
        }
        if (!lstatSync(dir).isDirectory()) throw new Error('本机用户目录不可重定向。');
    }
    return profile;
}
