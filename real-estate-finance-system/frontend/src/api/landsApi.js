import { apiClient } from './client';

export const landsApi = {
  search: (q, status) => apiClient.get('/lands', { params: { q, status } }).then((r) => r.data.lands),
  get: (id) => apiClient.get(`/lands/${id}`).then((r) => r.data.land),
  create: (payload) => apiClient.post('/lands', payload).then((r) => r.data.land),
  update: (id, payload) => apiClient.post(`/lands/${id}`, payload).then((r) => r.data.land),
  setStatus: (id, status) => apiClient.post(`/lands/${id}/status`, { status }).then((r) => r.data.land),
  delete: (id) => apiClient.post(`/lands/${id}/delete`).then((r) => r.data),

  listRateOffers: (id) => apiClient.get(`/lands/${id}/rate-offers`).then((r) => r.data),
  addRateOffer: (id, payload) => apiClient.post(`/lands/${id}/rate-offers`, payload).then((r) => r.data),

  listSellers: (id) => apiClient.get(`/lands/${id}/sellers`).then((r) => r.data.sellers),
  addSeller: (id, payload) => apiClient.post(`/lands/${id}/sellers`, payload).then((r) => r.data.seller),

  listBuyers: (id) => apiClient.get(`/lands/${id}/buyers`).then((r) => r.data.buyers),
  addBuyer: (id, payload) => apiClient.post(`/lands/${id}/buyers`, payload).then((r) => r.data.buyer),

  listAllBuyers: () => apiClient.get('/buyers').then((r) => r.data.buyers),
  createBuyer: (payload) => apiClient.post('/buyers', payload).then((r) => r.data.buyer),
};

export const landSalesApi = {
  listAll: () => apiClient.get('/land-sales').then((r) => r.data.land_sales),
  listForLand: (landId) => apiClient.get(`/lands/${landId}/sales`).then((r) => r.data.land_sales),
  confirm: (landId, payload) => apiClient.post(`/lands/${landId}/sale`, payload).then((r) => r.data.land_sale),
  get: (id) => apiClient.get(`/land-sales/${id}`).then((r) => r.data.land_sale),
  recordPayment: (id, payload) => apiClient.post(`/land-sales/${id}/payments`, payload).then((r) => r.data.land_sale),
  listPayments: (id) => apiClient.get(`/land-sales/${id}/payments`).then((r) => r.data.payments),
};
