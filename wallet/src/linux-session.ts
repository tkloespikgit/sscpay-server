import { execFileSync } from 'node:child_process';

// A systemd user service runs outside the login session. "auto" selects the
// user's graphical session in that case. Never fall back to an arbitrary seat.
function readSession(): string {
    return execFileSync('/usr/bin/loginctl', ['show-session', 'auto', '--no-pager',
        '--property=Id,User,Class,Type,Active,State,Remote,LockedHint,Seat'], {
        env: { LC_ALL: 'C' }, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'],
        timeout: 1200, killSignal: 'SIGKILL', maxBuffer: 4096,
    });
}

export class LinuxSession {
    private id: string | undefined;

    constructor(private readonly uid: number, private readonly read = readSession) {}

    active(): boolean {
        try {
            const properties = new Map<string, string>();
            for (const line of this.read().trim().split('\n')) {
                const pair = /^([a-zA-Z]+)=([a-zA-Z0-9_.-]+)$/.exec(line);
                if (!pair || properties.has(pair[1]!)) return false;
                properties.set(pair[1]!, pair[2]!);
            }
            const id = properties.get('Id');
            if (!id || (this.id && this.id !== id) || !this.uid || properties.get('User') !== String(this.uid) ||
                properties.get('Class') !== 'user' || !['x11', 'wayland'].includes(properties.get('Type') ?? '') ||
                !properties.get('Seat') || properties.get('Remote') !== 'no' || properties.get('Active') !== 'yes' ||
                properties.get('State') !== 'active' || properties.get('LockedHint') !== 'no') return false;
            this.id = id;
            return true;
        } catch {
            return false;
        }
    }
}
