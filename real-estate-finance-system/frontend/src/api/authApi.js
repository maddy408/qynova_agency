import { apiClient } from './client';

export const authApi = {
  status: () => apiClient.get('/auth/status').then((r) => r.data),

  setup: (username, password, fullName) =>
    apiClient.post('/auth/setup', { username, password, full_name: fullName }).then((r) => r.data),

  login: (username, password) => apiClient.post('/auth/login', { username, password }).then((r) => r.data),

  me: () => apiClient.get('/auth/me').then((r) => r.data),

  logout: () => apiClient.post('/auth/logout').then((r) => r.data),

  changeOwnPassword: (currentPassword, newPassword) =>
    apiClient
      .post('/auth/change-password', { current_password: currentPassword, new_password: newPassword })
      .then((r) => r.data),

  listUsers: () => apiClient.get('/auth/users').then((r) => r.data),

  createUser: (username, password, fullName, roleName) =>
    apiClient
      .post('/auth/users', { username, password, full_name: fullName, role_name: roleName })
      .then((r) => r.data),

  setUserActive: (userId, active) =>
    apiClient.post(`/auth/users/${userId}/${active ? 'activate' : 'deactivate'}`).then((r) => r.data),

  resetUserPassword: (userId, newPassword) =>
    apiClient.post(`/auth/users/${userId}/reset-password`, { new_password: newPassword }).then((r) => r.data),
};
