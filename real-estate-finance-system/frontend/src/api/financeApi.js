import { apiClient } from './client';

export const financeApi = {
  search: (q) => apiClient.get('/finance', { params: { q } }).then((r) => r.data.finance_documents),
  get: (id) => apiClient.get(`/finance/${id}`).then((r) => r.data.finance_document),
  create: (payload) => apiClient.post('/finance', payload).then((r) => r.data.finance_document),
  update: (id, payload) => apiClient.post(`/finance/${id}`, payload).then((r) => r.data.finance_document),
  close: (id, remarks) => apiClient.post(`/finance/${id}/close`, { remarks }).then((r) => r.data.finance_document),
  delete: (id) => apiClient.post(`/finance/${id}/delete`).then((r) => r.data),
};

export const collectionsApi = {
  record: (payload) => apiClient.post('/collections', payload).then((r) => r.data),
  listForFinance: (financeId) => apiClient.get(`/finance/${financeId}/collections`).then((r) => r.data.collections),
  listRecent: (from, to) => apiClient.get('/collections', { params: { from, to } }).then((r) => r.data.collections),
};
