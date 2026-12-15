import { apiClient } from './client';

export const dataTransferApi = {
  modules: () => apiClient.get('/data-transfer/modules').then((r) => r.data),
  exportModule: (module, dateFrom, dateTo) =>
    apiClient
      .get(`/data-transfer/export/${module}`, { params: { from: dateFrom || undefined, to: dateTo || undefined }, responseType: 'blob' })
      .then((r) => r.data),
  importTemplate: (module) => apiClient.get(`/data-transfer/import/${module}/template`, { responseType: 'blob' }).then((r) => r.data),
  importValidate: (module, file) => {
    const form = new FormData();
    form.append('file', file);
    return apiClient.post(`/data-transfer/import/${module}/validate`, form).then((r) => r.data);
  },
  importConfirm: (module, rows) => apiClient.post(`/data-transfer/import/${module}/confirm`, { rows }).then((r) => r.data),
  importErrorReport: (module, rows) =>
    apiClient.post(`/data-transfer/import/${module}/error-report`, { rows }, { responseType: 'blob' }).then((r) => r.data),
};
