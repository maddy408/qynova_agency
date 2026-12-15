import { apiClient } from './client';

export const licenseApi = {
  status: () => apiClient.get('/license/status').then((r) => r.data.license),
  activate: (licenseKey, deviceName) =>
    apiClient.post('/license/activate', { license_key: licenseKey, device_name: deviceName }).then((r) => r.data.license),
  // Offline activation: the provider signs a .qlf file naming this device's
  // ID as authorized, sent out-of-band (email/WhatsApp/USB) - no network
  // call to a license server is needed to use it, unlike activate() above.
  importFile: (fileContents) =>
    apiClient.post('/license/import', { file_contents: fileContents }).then((r) => r.data.license),
  // Pre-login counterparts, reachable with no auth token - used by the
  // Bootstrap/ModeGate activation gate, before any account exists to log
  // in with.
  publicStatus: () => apiClient.get('/license/public-status').then((r) => r.data.license),
  publicImportFile: (fileContents) =>
    apiClient.post('/license/public-import', { file_contents: fileContents }).then((r) => r.data.license),
  publicActivate: (licenseKey, deviceName) =>
    apiClient.post('/license/public-activate', { license_key: licenseKey, device_name: deviceName }).then((r) => r.data.license),
};
