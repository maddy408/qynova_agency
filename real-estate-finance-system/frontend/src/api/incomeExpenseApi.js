import { apiClient } from './client';

export const incomeApi = {
  listCategories: () => apiClient.get('/income/categories').then((r) => r.data.categories),
  createCategory: (name) => apiClient.post('/income/categories', { name }).then((r) => r.data.category),
  search: (from, to, categoryId) => apiClient.get('/income', { params: { from, to, category_id: categoryId } }).then((r) => r.data.entries),
  create: (payload) => apiClient.post('/income', payload).then((r) => r.data.entry),
  delete: (id) => apiClient.post(`/income/${id}/delete`).then((r) => r.data),
};

export const expenseApi = {
  listCategories: () => apiClient.get('/expense/categories').then((r) => r.data.categories),
  createCategory: (name) => apiClient.post('/expense/categories', { name }).then((r) => r.data.category),
  search: (from, to, categoryId) => apiClient.get('/expense', { params: { from, to, category_id: categoryId } }).then((r) => r.data.entries),
  create: (payload) => apiClient.post('/expense', payload).then((r) => r.data.entry),
  delete: (id) => apiClient.post(`/expense/${id}/delete`).then((r) => r.data),
};
