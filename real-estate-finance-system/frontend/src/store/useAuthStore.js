import { create } from 'zustand';
import { persist } from 'zustand/middleware';

/**
 * Session only - the token and the logged-in user's profile. This is a
 * thin client-side cache of what the backend already authoritatively
 * tracks (Part 6); losing it just means logging in again, nothing here is
 * the source of truth for anything financial.
 */
export const useAuthStore = create(
  persist(
    (set) => ({
      token: null,
      user: null,

      setSession: (token, user) => set({ token, user }),

      clearSession: () => set({ token: null, user: null }),
    }),
    { name: 'rfms_session' },
  ),
);
