import { useEffect, useState } from 'react';
import { Navigate } from 'react-router-dom';
import { authApi } from '../api/authApi';
import { licenseApi } from '../api/licenseApi';
import { apiErrorMessage } from '../api/client';
import LicenseActivationGate from './LicenseActivationGate';
import { useAppStore } from '../store/useAppStore';
import { useAuthStore } from '../store/useAuthStore';

export default function ModeGate({ children }) {
  const mode = useAppStore((s) => s.mode) || 'offline';
  const apiBaseUrl = useAppStore((s) => s.apiBaseUrl);
  const token = useAuthStore((s) => s.token);
  const [status, setStatus] = useState({ loading: true, error: null, needsFirstTimeSetup: null, license: null });

  function check() {
    setStatus((s) => ({ ...s, loading: true }));
    // License activation is checked BEFORE first-run owner setup or login
    // (mirrors the Chit Fund Manager sibling app) - a fresh install must
    // be activated before anything else is reachable at all.
    Promise.all([authApi.status(), licenseApi.publicStatus()])
      .then(([authData, license]) =>
        setStatus({ loading: false, error: null, needsFirstTimeSetup: authData.needs_first_time_setup, license }),
      )
      .catch((error) =>
        setStatus({ loading: false, error: apiErrorMessage(error, 'Could not reach the backend.'), needsFirstTimeSetup: null, license: null }),
      );
  }

  useEffect(check, [mode, apiBaseUrl]);

  if (status.loading) {
    return (
      <div className="flex h-screen items-center justify-center bg-[#f4f6fb] text-sm text-slate-500">
        Connecting to backend&hellip;
      </div>
    );
  }

  if (status.error) {
    return (
      <div className="flex h-screen items-center justify-center bg-[#f4f6fb] px-4">
        <div className="max-w-md rounded-2xl border border-rose-200 bg-white p-6 text-center shadow-card">
          <p className="font-semibold text-rose-700">Could not reach the backend</p>
          <p className="mt-2 text-xs text-slate-600">{status.error}</p>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-4 rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700"
          >
            Retry Connection
          </button>
        </div>
      </div>
    );
  }

  if (!status.license?.guard?.valid) {
    return <LicenseActivationGate status={status.license} onActivated={check} />;
  }

  if (status.needsFirstTimeSetup) {
    return <Navigate to="/first-admin" replace />;
  }

  if (!token) {
    return <Navigate to="/login" replace />;
  }

  return children;
}
