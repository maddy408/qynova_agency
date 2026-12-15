import { apiClient } from './client';

export const ledgerApi = {
  view: (type, referenceId, from, to) =>
    apiClient.get(`/ledger/${type}`, { params: { reference_id: referenceId || undefined, from: from || undefined, to: to || undefined } }).then((r) => r.data),
  transactions: (customerId, from, to) =>
    apiClient.get('/ledger/transactions', { params: { customer_id: customerId || undefined, from: from || undefined, to: to || undefined } }).then((r) => r.data),
};
