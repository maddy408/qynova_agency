import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import { licenseApi } from '../api/licenseApi';
import { apiErrorMessage } from '../api/client';
import { useAuthStore } from '../store/useAuthStore';

export default function LicenseScreen() {
  const user = useAuthStore((s) => s.user);
  const isAdmin = user?.role_name === 'admin';

  const [status, setStatus] = useState(null);
  const [licenseKey, setLicenseKey] = useState('');
  const [deviceName, setDeviceName] = useState('');
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [importError, setImportError] = useState(null);
  const [importing, setImporting] = useState(false);

  function load() {
    licenseApi.status().then(setStatus).catch((err) => setError(apiErrorMessage(err)));
  }

  useEffect(load, []);

  async function handleActivate(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await licenseApi.activate(licenseKey.trim(), deviceName.trim() || undefined);
      setLicenseKey('');
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not activate the license.'));
    } finally {
      load(); // refresh either way, so status + guard reflect the latest server response
      setSubmitting(false);
    }
  }

  async function handleImportFile(e) {
    const file = e.target.files?.[0];
    e.target.value = ''; // allow re-selecting the same file after a fix
    if (!file) return;
    setImporting(true);
    setImportError(null);
    try {
      const contents = await file.text();
      await licenseApi.importFile(contents);
    } catch (err) {
      setImportError(apiErrorMessage(err, 'Could not import this license file.'));
    } finally {
      load();
      setImporting(false);
    }
  }

  async function copyDeviceId() {
    if (status?.device_id) {
      await navigator.clipboard.writeText(status.device_id);
    }
  }

  return (
    <div className="min-h-screen bg-[#f4f6fb]">
      <AppHeader />
      <main className="w-full px-4 py-6 sm:px-6">
        <h1 className="text-lg font-semibold text-slate-900">License</h1>

        {status?.guard && status.status !== 'not_activated' && <GuardBanner guard={status.guard} />}

        {status && (
          <div className="mt-4 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
            <div className="flex items-center justify-between">
              <span className="text-sm font-medium text-slate-500">Status</span>
              <StatusPill status={status.status} />
            </div>
            <dl className="mt-4 grid grid-cols-2 gap-y-2 text-sm">
              <dt className="text-slate-400">Device ID</dt>
              <dd className="font-mono text-xs text-slate-700">{status.device_id}</dd>
              {status.license_key_last4 && (
                <>
                  <dt className="text-slate-400">License key</dt>
                  <dd className="text-slate-700">…{status.license_key_last4}</dd>
                </>
              )}
              {status.max_devices && (
                <>
                  <dt className="text-slate-400">Devices</dt>
                  <dd className="text-slate-700">
                    {status.active_device_count}/{status.max_devices}
                  </dd>
                </>
              )}
              {status.expiry_date && (
                <>
                  <dt className="text-slate-400">Expiry</dt>
                  <dd className="text-slate-700">{status.expiry_date}</dd>
                </>
              )}
              {status.last_error && (
                <>
                  <dt className="text-slate-400">Last error</dt>
                  <dd className="text-red-600">{status.last_error}</dd>
                </>
              )}
            </dl>
          </div>
        )}

        {isAdmin ? (
          <form onSubmit={handleActivate} className="mt-6 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
            <h2 className="text-sm font-semibold text-slate-900">Activate a license</h2>
            <p className="mt-1 text-sm text-slate-500">Enter the license key you received when you purchased this software.</p>
            <div className="mt-4 space-y-4">
              <div>
                <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">License key</label>
                <input
                  value={licenseKey}
                  onChange={(e) => setLicenseKey(e.target.value)}
                  placeholder="ABCD-1234-EFGH-5678"
                  required
                  className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-sm focus:border-blue-500 focus:outline-none"
                />
              </div>
              <div>
                <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Device name (optional)</label>
                <input
                  value={deviceName}
                  onChange={(e) => setDeviceName(e.target.value)}
                  placeholder="Office PC"
                  className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg"
                />
              </div>
            </div>
            {error && <p className="mt-3 text-sm text-red-600">{error}</p>}
            <button
              type="submit"
              disabled={submitting}
              className="mt-4 rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50"
            >
              {submitting ? 'Activating…' : 'Activate'}
            </button>
          </form>
        ) : (
          <p className="mt-6 text-sm text-slate-400">Only an admin can activate or change this installation's license.</p>
        )}

        {isAdmin && (
          <div className="mt-6 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
            <h2 className="text-sm font-semibold text-slate-900">Or activate offline with a license file</h2>
            <p className="mt-1 text-sm text-slate-500">
              No internet or license server needed. Send your provider this computer's Device ID — they'll send back a signed
              license file to import here.
            </p>
            {status?.device_id && (
              <div className="mt-4 flex items-center gap-2">
                <input
                  readOnly
                  value={status.device_id}
                  className="flex-1 rounded-md border border-slate-200 bg-slate-50 px-3 py-2 font-mono text-xs text-slate-700"
                />
                <button
                  type="button"
                  onClick={copyDeviceId}
                  className="rounded-md border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50"
                >
                  Copy
                </button>
              </div>
            )}
            <label className="mt-4 block text-xs font-medium uppercase tracking-wide text-slate-400">License file</label>
            <input
              type="file"
              accept=".qlf,.json"
              disabled={importing}
              onChange={handleImportFile}
              className="mt-1 w-full text-sm text-slate-600 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100"
            />
            {importing && <p className="mt-2 text-sm text-slate-500">Importing…</p>}
            {importError && <p className="mt-2 text-sm text-red-600">{importError}</p>}
          </div>
        )}
      </main>
    </div>
  );
}

const GUARD_REASON_MESSAGES = {
  not_activated: 'This installation has not been activated yet.',
  signature_invalid: 'The stored license could not be verified and may have been tampered with. Please re-activate.',
  device_mismatch: 'This license was issued for a different device. Please activate it on this device.',
  product_mismatch: 'This license is for a different product.',
  clock_rollback_detected: "This computer's clock appears to have been set backward. Please correct the system clock.",
  expired: 'This license has expired. Please contact your provider to renew.',
  revoked: 'This license has been revoked. Please contact your provider.',
  revalidation_required: 'This license requires periodic online verification, and the grace period has passed. Please connect to the internet and re-activate.',
};

function GuardBanner({ guard }) {
  if (guard.valid) {
    return (
      <div className="mt-4 rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
        License verified{guard.policy === 'periodic_revalidation' && guard.days_until_revalidation != null ? (
          <>
            {' '}
            &middot; next online check-in due in <strong>{guard.days_until_revalidation}</strong> day
            {guard.days_until_revalidation === 1 ? '' : 's'}
            {guard.grace_period_ending_soon && ' — connect to the internet soon'}
          </>
        ) : null}
      </div>
    );
  }

  return (
    <div className="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
      <strong>License invalid:</strong> {GUARD_REASON_MESSAGES[guard.reason] ?? guard.reason}
    </div>
  );
}

function StatusPill({ status }) {
  const styles = {
    active: 'bg-green-100 text-green-700',
    not_activated: 'bg-slate-100 text-slate-700',
  };
  return (
    <span className={'rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize ' + (styles[status] ?? 'bg-amber-100 text-amber-700')}>
      {status.replaceAll('_', ' ')}
    </span>
  );
}
