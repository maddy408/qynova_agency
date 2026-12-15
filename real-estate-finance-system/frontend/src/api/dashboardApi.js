import { apiClient } from './client';

export const dashboardApi = {
  summary: (from, to) =>
    apiClient
      .get('/dashboard/summary', { params: { from: from || undefined, to: to || undefined } })
      .then((r) => r.data),
};
