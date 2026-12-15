import { apiClient } from './client';

export const backupApi = {
  history: () => apiClient.get('/backup/history').then((r) => r.data),
  createFull: () => apiClient.post('/backup/full').then((r) => r.data),
  createExport: (dateFrom, dateTo, modules) =>
    apiClient.post('/backup/export', { date_from: dateFrom, date_to: dateTo, modules }).then((r) => r.data),
  restoreValidate: (backupId) => apiClient.post('/backup/restore/validate', { backup_id: backupId }).then((r) => r.data),
  restoreExecute: (backupId, confirm) =>
    apiClient.post('/backup/restore/execute', { backup_id: backupId, confirm }).then((r) => r.data),
  uploadForRestore: (file) => {
    const form = new FormData();
    form.append('file', file);
    return apiClient.post('/backup/restore/upload', form).then((r) => r.data);
  },
  automaticStatus: () => apiClient.get('/backup/automatic/status').then((r) => r.data),
  automaticRunDue: () => apiClient.post('/backup/automatic/run-due').then((r) => r.data),
  download: (backupId) => apiClient.get(`/backup/${backupId}/download`, { responseType: 'blob' }).then((r) => r.data),
};
