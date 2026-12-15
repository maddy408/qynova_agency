import axios from 'axios';
import { DEFAULT_OFFLINE_API_BASE_URL, useAppStore } from '../store/useAppStore';
import { useAuthStore } from '../store/useAuthStore';

export const apiClient = axios.create();

apiClient.interceptors.request.use((config) => {
  const { apiBaseUrl } = useAppStore.getState();
  const { token } = useAuthStore.getState();

  config.baseURL = apiBaseUrl || DEFAULT_OFFLINE_API_BASE_URL;
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }

  return config;
});

apiClient.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response?.status === 401) {
      // Session expired/invalid - discard it client-side and let the
      // route guard send the user back to the login screen. We never try
      // to silently re-authenticate.
      useAuthStore.getState().clearSession();
    }

    return Promise.reject(error);
  },
);

export function apiErrorMessage(error, fallback = 'Something went wrong. Please try again.') {
  return error?.response?.data?.error ?? fallback;
}
