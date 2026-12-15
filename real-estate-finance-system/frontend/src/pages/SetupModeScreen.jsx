import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { DEFAULT_OFFLINE_API_BASE_URL, useAppStore } from '../store/useAppStore';

export default function SetupModeScreen() {
  const navigate = useNavigate();
  const setMode = useAppStore((s) => s.setMode);
  const currentMode = useAppStore((s) => s.mode);
  const currentUrl = useAppStore((s) => s.apiBaseUrl);

  const [offlineUrl, setOfflineUrl] = useState(currentUrl && currentMode === 'offline' ? currentUrl : DEFAULT_OFFLINE_API_BASE_URL);
  const [onlineUrl, setOnlineUrl] = useState(currentUrl && currentMode === 'online' ? currentUrl : '');
  const [onlineError, setOnlineError] = useState(null);

  function chooseOffline() {
    setMode('offline', offlineUrl.trim() || DEFAULT_OFFLINE_API_BASE_URL);
    navigate('/', { replace: true });
  }

  function chooseOnline(event) {
    event.preventDefault();
    const trimmed = onlineUrl.trim();
    if (!/^https?:\/\/.+/.test(trimmed)) {
      setOnlineError('Enter a full URL, e.g. http://192.168.1.50:8100/api');
      return;
    }
    setOnlineError(null);
    setMode('online', trimmed.replace(/\/+$/, ''));
    navigate('/', { replace: true });
  }

  return (
    <div className="flex min-h-screen items-center justify-center bg-gradient-to-br from-slate-900 via-slate-900 to-indigo-950 px-4 py-10">
      <div className="w-full max-w-2xl">
        <div className="mb-8 text-center">
          <span className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 text-base font-bold text-white shadow-lg">
            RF
          </span>
          <h1 className="text-2xl font-bold tracking-tight text-white">Real Estate &amp; Finance Management</h1>
          <p className="mt-1 text-sm text-slate-300">Choose how this computer should connect before continuing.</p>
        </div>

        {currentMode && (
          <p className="mb-6 rounded-xl bg-amber-500/10 border border-amber-400/30 px-4 py-2.5 text-center text-xs text-amber-200">
            Currently connected in <strong>{currentMode === 'offline' ? 'Offline' : 'Online'}</strong> mode. Choosing a mode below
            will switch the active connection; local and cloud data are independent and are never merged automatically.
          </p>
        )}

        <div className="grid gap-6 sm:grid-cols-2">
          <div className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold text-slate-900">Offline Mode</h2>
            <p className="mt-1 text-xs leading-relaxed text-slate-500">
              Uses the local SQLite database on this computer. Works without an internet connection.
            </p>
            <label className="mt-4 block text-[11px] font-semibold uppercase tracking-wider text-slate-500">Local API address</label>
            <input
              type="text"
              value={offlineUrl}
              onChange={(e) => setOfflineUrl(e.target.value)}
              className="mt-1.5 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
            />
            <button
              onClick={chooseOffline}
              className="mt-4 w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors"
            >
              Use Offline Mode
            </button>
          </div>

          <div className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-2xl">
            <h2 className="text-lg font-bold text-slate-900">Online Mode</h2>
            <p className="mt-1 text-xs leading-relaxed text-slate-500">
              Connects to another computer on this same network running Offline Mode with Network Access enabled.
            </p>
            <form onSubmit={chooseOnline}>
              <label className="mt-4 block text-[11px] font-semibold uppercase tracking-wider text-slate-500">Other computer's API address</label>
              <input
                type="text"
                placeholder="http://192.168.1.50:8100/api"
                value={onlineUrl}
                onChange={(e) => setOnlineUrl(e.target.value)}
                className="mt-1.5 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
              />
              <p className="mt-1.5 text-[11px] text-slate-400">
                Ask that computer's admin for its IPv4 address and port (shown on its Settings page).
              </p>
              {onlineError && <p className="mt-1.5 text-xs text-rose-600">{onlineError}</p>}
              <button
                type="submit"
                className="mt-4 w-full rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 transition-colors"
              >
                Use Online Mode
              </button>
            </form>
          </div>
        </div>
      </div>
    </div>
  );
}
