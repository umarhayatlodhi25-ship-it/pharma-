const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('pharmaDesktop', {
  getDeviceInfo: () => ipcRenderer.invoke('pharma:get-device-info'),
  getServerConfig: () => ipcRenderer.invoke('pharma:get-server-config'),
  setServerConfig: (serverUrl) => ipcRenderer.invoke('pharma:set-server-config', serverUrl),
  checkHealth: () => ipcRenderer.invoke('pharma:check-health'),
  retryConnection: () => ipcRenderer.invoke('pharma:retry-connection'),
  printReceipt: (options = {}) => ipcRenderer.invoke('pharma:print-receipt', options),
});

