import { create } from 'zustand';
import { persist } from 'zustand/middleware';

export const DEFAULT_OFFLINE_API_BASE_URL = import.meta.env.DEV ? 'http://127.0.0.1:8098/api' : `${window.location.origin}/api`;

export const useAppStore = create(
  persist(
    (set) => ({
      mode: 'offline', // 'offline' | 'online'
      apiBaseUrl: DEFAULT_OFFLINE_API_BASE_URL,
      language: 'en', // 'en' | 'ta'

      setLanguage: (language) => set({ language }),

      setMode: (mode, apiBaseUrl) =>
        set({
          mode: mode || 'offline',
          apiBaseUrl: apiBaseUrl || DEFAULT_OFFLINE_API_BASE_URL,
        }),

      clearMode: () => set({ mode: 'offline', apiBaseUrl: DEFAULT_OFFLINE_API_BASE_URL }),
    }),
    { name: 'rfms_mode_config' },
  ),
);
