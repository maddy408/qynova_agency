import { apiClient } from './client';

export const banksApi = {
  list: () => apiClient.get('/banks').then((r) => r.data.accounts),
  create: (payload) => apiClient.post('/banks', payload).then((r) => r.data.account),
  update: (id, payload) => apiClient.post(`/banks/${id}`, payload).then((r) => r.data.account),
  delete: (id) => apiClient.post(`/banks/${id}/delete`).then((r) => r.data),
  deposit: (id, amount, narration) => apiClient.post(`/banks/${id}/deposit`, { amount, narration }).then((r) => r.data.account),
  withdraw: (id, amount, narration) => apiClient.post(`/banks/${id}/withdraw`, { amount, narration }).then((r) => r.data.account),
  listTransactions: (id) => apiClient.get(`/banks/${id}/transactions`).then((r) => r.data.transactions),
};
