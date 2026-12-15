import { apiClient } from './client';

export const cashApi = {
  status: () => apiClient.get('/cash').then((r) => r.data),
  receipt: (amount, narration) => apiClient.post('/cash/receipt', { amount, narration }).then((r) => r.data),
  payment: (amount, narration) => apiClient.post('/cash/payment', { amount, narration }).then((r) => r.data),
  delete: (id) => apiClient.post(`/cash/${id}/delete`).then((r) => r.data),
};
