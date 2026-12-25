import { app, type BrowserWindow } from 'electron';

export type ObservedWindow = BrowserWindow & { protectionChanges: boolean[] };

// Loaded before main.ts so the initial protection and the restored preference are both observable.
app.on('browser-window-created', (_event, window) => {
    const apply = window.setContentProtection.bind(window);
    const protectionChanges: boolean[] = [];
    Object.assign(window, {
        protectionChanges,
        setContentProtection(enabled: boolean) {
            apply(enabled);
            if (protectionChanges.at(-1) !== enabled) protectionChanges.push(enabled);
        },
    });
});
