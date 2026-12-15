import { useAppStore } from '../store/useAppStore';
import useLicenseGateStatus from '../hooks/useLicenseGateStatus';
import LicenseActivationGate from './LicenseActivationGate';

/**
 * Wraps /login and /first-admin specifically (not ModeGate, which would
 * redirect TO these routes and cause a loop). Still needs to enforce the
 * license gate though - otherwise visiting /login directly on an
 * unactivated install would bypass activation entirely.
 */
export default function RequireMode({ children }) {
  const mode = useAppStore((s) => s.mode) || 'offline';
  const apiBaseUrl = useAppStore((s) => s.apiBaseUrl);
  const { loading, error, license, recheck } = useLicenseGateStatus([mode, apiBaseUrl]);

  if (loading) {
    return (
      <div className="flex h-screen items-center justify-center bg-[#f4f6fb] text-sm text-slate-500">
        Connecting to backend&hellip;
      </div>
    );
  }

  if (error) {
    return (
      <div className="flex h-screen items-center justify-center bg-[#f4f6fb] px-4">
        <div className="max-w-md rounded-2xl border border-rose-200 bg-white p-6 text-center shadow-card">
          <p className="font-semibold text-rose-700">Could not reach the backend</p>
          <p className="mt-2 text-xs text-slate-600">{error}</p>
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

  if (!license?.guard?.valid) {
    return <LicenseActivationGate status={license} onActivated={recheck} />;
  }

  return children;
}
