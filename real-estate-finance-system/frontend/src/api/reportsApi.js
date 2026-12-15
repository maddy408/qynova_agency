import { apiClient } from './client';

export const reportsApi = {
  run: (category, type, from, to, customerId, paymentMethod) =>
    apiClient
      .get(`/reports/${category}/${type}`, { params: { from: from || undefined, to: to || undefined, customer_id: customerId || undefined, payment_method: paymentMethod || undefined } })
      .then((r) => r.data),
  export: (category, type, from, to, customerId, paymentMethod) =>
    apiClient
      .get(`/reports/${category}/${type}/export`, {
        params: { from: from || undefined, to: to || undefined, customer_id: customerId || undefined, payment_method: paymentMethod || undefined },
        responseType: 'blob',
      })
      .then((r) => r.data),
};
