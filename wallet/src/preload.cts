import type { Desktop } from './contracts.js';
const { contextBridge, ipcRenderer } = require('electron') as typeof import('electron');

const desktop: Desktop = {
    update: command => ipcRenderer.invoke('wallet:update', command),
    onUpdate: callback => {
        ipcRenderer.on('wallet:update-status', (_event, status) => callback(status));
    },
    request: action => ipcRenderer.invoke('wallet:request', action),
    onLock: callback => {
        ipcRenderer.on('wallet:locked', () => callback());
    },
    onGuarded: callback => {
        ipcRenderer.on('wallet:guarded', (_event, unattended, recovering) => callback(unattended === true, recovering === true));
    },
};
contextBridge.exposeInMainWorld('wallet', desktop);
