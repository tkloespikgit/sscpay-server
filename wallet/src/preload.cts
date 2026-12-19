import type { Desktop } from './contracts.js';
const { contextBridge, ipcRenderer } = require('electron') as typeof import('electron');

const desktop: Desktop = {
    request: action => ipcRenderer.invoke('wallet:request', action),
    onLock: callback => {
        ipcRenderer.on('wallet:locked', () => callback());
    },
    onGuarded: callback => {
        ipcRenderer.on('wallet:guarded', () => callback());
    },
};
contextBridge.exposeInMainWorld('wallet', desktop);
