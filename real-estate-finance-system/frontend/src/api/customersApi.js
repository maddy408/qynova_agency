import { apiClient } from './client';

export const customersApi = {
  search: (q) => apiClient.get('/customers', { params: { q } }).then((r) => r.data.customers),
  get: (id) => apiClient.get(`/customers/${id}`).then((r) => r.data.customer),
  create: (payload) => apiClient.post('/customers', payload).then((r) => r.data.customer),
  update: (id, payload) => apiClient.post(`/customers/${id}`, payload).then((r) => r.data.customer),
  setStatus: (id, status) => apiClient.post(`/customers/${id}/status`, { status }).then((r) => r.data.customer),
  delete: (id) => apiClient.post(`/customers/${id}/delete`).then((r) => r.data),
};
