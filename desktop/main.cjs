const { app, BrowserWindow, dialog, ipcMain, Menu, session } = require('electron');
const path = require('path');
const fs = require('fs');
const net = require('net');
const http = require('http');
const https = require('https');
const crypto = require('crypto');
const os = require('os');
const { spawn } = require('child_process');

let serverProcess = null;
let mainWindow = null;

function getConfigPath() {
  return path.join(app.getPath('userData'), 'lan-config.json');
}

function getOrCreateDeviceId() {
  const idFile = path.join(app.getPath('userData'), 'device-id.txt');
  if (fs.existsSync(idFile)) {
    return fs.readFileSync(idFile, 'utf8').trim();
  }
  const hostname = os.hostname().replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 16) || 'PC';
  const id = `${hostname}-${crypto.randomBytes(4).toString('hex')}`;
  fs.mkdirSync(app.getPath('userData'), { recursive: true });
  fs.writeFileSync(idFile, id, { mode: 0o600 });
  return id;
}

function loadLanConfig() {
  const defaultCfg = {
    mode: process.env.PHARMA_DESKTOP_MODE || 'client', // 'client' (LAN) or 'standalone' (local single-PC)
    serverUrl: process.env.PHARMA_SERVER_URL || 'http://192.168.1.10:8000',
  };
  const cfgPath = getConfigPath();
  if (!fs.existsSync(cfgPath)) {
    return defaultCfg;
  }
  try {
    const parsed = JSON.parse(fs.readFileSync(cfgPath, 'utf8'));
    return {
      mode: parsed.mode || defaultCfg.mode,
      serverUrl: parsed.serverUrl || defaultCfg.serverUrl,
    };
  } catch {
    return defaultCfg;
  }
}

function saveLanConfig(nextCfg) {
  const current = loadLanConfig();
  const merged = { ...current, ...nextCfg };
  fs.mkdirSync(app.getPath('userData'), { recursive: true });
  fs.writeFileSync(getConfigPath(), JSON.stringify(merged, null, 2));
  return merged;
}

function isValidLanUrl(rawUrl) {
  try {
    const u = new URL(rawUrl);
    return u.protocol === 'http:' || u.protocol === 'https:';
  } catch {
    return false;
  }
}

function checkServerHealth(serverUrl) {
  return new Promise((resolve) => {
    if (!isValidLanUrl(serverUrl)) {
      resolve({ ok: false, error: 'Invalid server URL' });
      return;
    }
    const target = new URL('/api/lan/health', serverUrl);
    const client = target.protocol === 'https:' ? https : http;
    const req = client.get(
      target,
      {
        timeout: 3000,
        headers: { 'X-Device-Id': getOrCreateDeviceId() },
      },
      (res) => {
        res.resume();
        resolve({ ok: res.statusCode >= 200 && res.statusCode < 500, statusCode: res.statusCode });
      }
    );
    req.on('timeout', () => {
      req.destroy();
      resolve({ ok: false, error: 'timeout' });
    });
    req.on('error', (err) => {
      resolve({ ok: false, error: err.code || err.message });
    });
  });
}

// =========================================================================
// Standalone / Single-PC Fallback Server Support (Preserved)
// =========================================================================
function getDirectories() {
  const dataDir = path.join(app.getPath('userData'), 'data');
  fs.mkdirSync(dataDir, { recursive: true });
  const backupsDir = path.join(app.getPath('userData'), 'backups');
  fs.mkdirSync(backupsDir, { recursive: true });

  const installedSource = app.isPackaged
    ? path.join(process.resourcesPath, 'app-source')
    : path.resolve(__dirname, '..');
  let sourceRoot = installedSource;

  if (app.isPackaged) {
    sourceRoot = path.join(app.getPath('userData'), 'app-source');
    const markerFile = path.join(app.getPath('userData'), 'source-version.txt');
    const marker = app.getVersion();
    if (!fs.existsSync(markerFile) || fs.readFileSync(markerFile, 'utf8').trim() !== marker) {
      fs.rmSync(sourceRoot, { recursive: true, force: true });
      fs.cpSync(installedSource, sourceRoot, { recursive: true, dereference: false });
      fs.writeFileSync(markerFile, marker);
    }
  }

  const phpExe = app.isPackaged
    ? path.join(process.resourcesPath, 'php', 'php.exe')
    : 'C:\\xampp\\php\\php.exe';

  return { dataDir, backupsDir, sourceRoot, phpExe, dbFile: path.join(dataDir, 'pharma.sqlite') };
}

function availablePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.unref();
    server.on('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const port = server.address().port;
      server.close(() => resolve(port));
    });
  });
}

function waitForHttp(url, attempts = 60) {
  return new Promise((resolve, reject) => {
    let count = 0;
    const check = () => {
      const request = net.connect(url.port, url.hostname, () => resolve());
      request.setTimeout(500);
      request.on('timeout', () => request.destroy());
      request.on('error', () => {
        count += 1;
        if (count >= attempts) reject(new Error('Laravel server did not start'));
        else setTimeout(check, 250);
      });
    };
    check();
  });
}

async function startStandaloneServer() {
  const dirs = getDirectories();
  const port = await availablePort();
  const keyFile = path.join(app.getPath('userData'), 'app.key');
  const appKey = fs.existsSync(keyFile)
    ? fs.readFileSync(keyFile, 'utf8').trim()
    : `base64:${crypto.randomBytes(32).toString('base64')}`;
  if (!fs.existsSync(keyFile)) fs.writeFileSync(keyFile, appKey, { mode: 0o600 });

  const env = {
    ...process.env,
    APP_ENV: 'production',
    APP_DEBUG: 'false',
    FORCE_HTTPS: 'false',
    APP_URL: `http://127.0.0.1:${port}`,
    APP_KEY: appKey,
    DB_CONNECTION: 'sqlite',
    SQLITE_DATABASE: dirs.dbFile,
    DB_DATABASE: dirs.dbFile,
    SESSION_DRIVER: 'database',
    CACHE_STORE: 'database',
    QUEUE_CONNECTION: 'database',
  };

  serverProcess = spawn(dirs.phpExe, ['artisan', 'serve', '--host=127.0.0.1', `--port=${port}`], {
    cwd: dirs.sourceRoot,
    env,
    windowsHide: true,
    stdio: 'ignore',
  });

  await waitForHttp({ hostname: '127.0.0.1', port });
  return `http://127.0.0.1:${port}`;
}

function createWindow(targetUrl) {
  const deviceId = getOrCreateDeviceId();

  // Inject X-Device-Id header on all LAN requests to the central server
  session.defaultSession.webRequest.onBeforeSendHeaders((details, callback) => {
    details.requestHeaders['X-Device-Id'] = deviceId;
    callback({ requestHeaders: details.requestHeaders });
  });

  mainWindow = new BrowserWindow({
    width: 1440,
    height: 900,
    minWidth: 1024,
    minHeight: 700,
    title: 'Pharma System — LAN Client',
    webPreferences: {
      preload: path.join(__dirname, 'preload.cjs'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
    },
  });

  mainWindow.webContents.on('did-fail-load', () => {
    if (mainWindow && !mainWindow.isDestroyed()) {
      mainWindow.loadFile(path.join(__dirname, 'offline.html'));
    }
  });

  mainWindow.loadURL(targetUrl);

  const menu = Menu.buildFromTemplate([
    {
      label: 'File',
      submenu: [
        { label: 'Reconnect to Server', click: () => mainWindow.loadURL(loadLanConfig().serverUrl) },
        { label: 'Change Server IP', click: () => mainWindow.loadFile(path.join(__dirname, 'offline.html')) },
        { role: 'reload' },
        { role: 'togglefullscreen' },
        { role: 'quit' },
      ],
    },
  ]);
  Menu.setApplicationMenu(menu);
}

// =========================================================================
// IPC Handlers (Strict Context-Isolated Bridge)
// =========================================================================
ipcMain.handle('pharma:get-device-info', () => ({
  deviceId: getOrCreateDeviceId(),
  platform: process.platform,
  mode: loadLanConfig().mode,
}));

ipcMain.handle('pharma:get-server-config', () => loadLanConfig());

ipcMain.handle('pharma:set-server-config', (_event, serverUrl) => {
  if (!isValidLanUrl(serverUrl)) {
    throw new Error('Invalid server URL. Must start with http:// or https://');
  }
  return saveLanConfig({ serverUrl: serverUrl.replace(/\/+$/, '') });
});

ipcMain.handle('pharma:check-health', async () => {
  const cfg = loadLanConfig();
  return checkServerHealth(cfg.serverUrl);
});

ipcMain.handle('pharma:retry-connection', async () => {
  const cfg = loadLanConfig();
  if (mainWindow && !mainWindow.isDestroyed() && isValidLanUrl(cfg.serverUrl)) {
    await mainWindow.loadURL(cfg.serverUrl);
    return true;
  }
  return false;
});

ipcMain.handle('pharma:print-receipt', async (_event, options = {}) => {
  if (!mainWindow || mainWindow.isDestroyed()) return false;
  return new Promise((resolve) => {
    mainWindow.webContents.print(
      {
        silent: Boolean(options.silent),
        printBackground: true,
        deviceName: typeof options.deviceName === 'string' ? options.deviceName : '',
      },
      (success) => resolve(success)
    );
  });
});

app.whenReady().then(async () => {
  try {
    const cfg = loadLanConfig();
    if (cfg.mode === 'standalone') {
      const url = await startStandaloneServer();
      createWindow(url);
    } else {
      const health = await checkServerHealth(cfg.serverUrl);
      createWindow(cfg.serverUrl);
      if (!health.ok && mainWindow) {
        mainWindow.loadFile(path.join(__dirname, 'offline.html'));
      }
    }
  } catch (error) {
    await dialog.showErrorBox('Pharma System could not start', error.message);
    app.quit();
  }

  app.on('activate', () => {
    if (BrowserWindow.getAllWindows().length === 0 && mainWindow) mainWindow.show();
  });
});

app.on('before-quit', () => {
  if (serverProcess && !serverProcess.killed) serverProcess.kill();
});
