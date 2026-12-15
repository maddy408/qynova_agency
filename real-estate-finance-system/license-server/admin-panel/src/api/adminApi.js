import { apiClient } from './client';

export const adminApi = {
  status: () => apiClient.get('/auth/status').then((r) => r.data),
  setup: (username, password, fullName) =>
    apiClient.post('/auth/setup', { username, password, full_name: fullName }).then((r) => r.data),
  login: (username, password) => apiClient.post('/auth/login', { username, password }).then((r) => r.data),
  me: () => apiClient.get('/auth/me').then((r) => r.data),
  logout: () => apiClient.post('/auth/logout').then((r) => r.data),
};

export const customersApi = {
  search: (q) => apiClient.get('/customers', { params: { q } }).then((r) => r.data.customers),
  get: (id) => apiClient.get(`/customers/${id}`).then((r) => r.data.customer),
  create: (payload) => apiClient.post('/customers', payload).then((r) => r.data.customer),
  update: (id, payload) => apiClient.post(`/customers/${id}`, payload).then((r) => r.data.customer),
};

export const productsApi = {
  list: () => apiClient.get('/products').then((r) => r.data.products),
};

export const licensesApi = {
  search: (q) => apiClient.get('/licenses', { params: { q } }).then((r) => r.data.licenses),
  get: (id) => apiClient.get(`/licenses/${id}`).then((r) => r.data.license),
  generate: (payload) => apiClient.post('/licenses', payload).then((r) => r.data),
  setStatus: (id, status, notes) => apiClient.post(`/licenses/${id}/status`, { status, notes }).then((r) => r.data.license),
  updateDetails: (id, payload) => apiClient.post(`/licenses/${id}/details`, payload).then((r) => r.data.license),
  listDevices: (id) => apiClient.get(`/licenses/${id}/devices`).then((r) => r.data.devices),
  deactivateDevice: (id, deviceRowId) =>
    apiClient.post(`/licenses/${id}/devices/${deviceRowId}/deactivate`).then((r) => r.data.device),
  listActivity: (id) => apiClient.get(`/licenses/${id}/activity`).then((r) => r.data.history),
};
