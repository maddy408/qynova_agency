import { apiClient } from './client';

export const networkSettingsApi = {
  get: () => apiClient.get('/settings/network').then((r) => r.data),
  update: (lanAccessEnabled) => apiClient.post('/settings/network', { lan_access_enabled: lanAccessEnabled }).then((r) => r.data),
};
