import { useState } from 'react';
import { licenseApi } from '../api/licenseApi';
import { apiErrorMessage } from '../api/client';

/**
 * The pre-login license gate (mirrors the Chit Fund Manager sibling app):
 * shown before first-run owner setup or login can happen at all, so a
 * fresh install is useless without a valid license first. Calls the
 * unauthenticated licenseApi.publicStatus()/publicImportFile() - there is
 * no token yet at this point, by definition.
 */
export default function LicenseActivationGate({ status, onActivated }) {
  const [licenseKey, setLicenseKey] = useState('');
  const [deviceName, setDeviceName] = useState('');
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [importError, setImportError] = useState(null);
  const [importing, setImporting] = useState(false);
  const [copied, setCopied] = useState(false);

  async function handleActivate(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await licenseApi.publicActivate(licenseKey.trim(), deviceName.trim() || undefined);
      onActivated();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not activate the license.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleImportFile(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    setImporting(true);
    setImportError(null);
    try {
      const contents = await file.text();
      await licenseApi.publicImportFile(contents);
      onActivated();
    } catch (err) {
      setImportError(apiErrorMessage(err, 'Could not import this license file.'));
    } finally {
      setImporting(false);
    }
  }

  async function copyDeviceId() {
    if (status?.device_id) {
      await navigator.clipboard.writeText(status.device_id);
      setCopied(true);
      setTimeout(() => setCopied(false), 1500);
    }
  }

  return (
    <div className="flex min-h-screen items-center justify-center bg-gradient-to-br from-slate-900 via-slate-900 to-indigo-950 px-4 py-10">
      <div className="w-full max-w-lg">
        <div className="mb-6 text-center">
          <span className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 text-base font-bold text-white shadow-lg">
            RF
          </span>
          <h1 className="text-2xl font-bold tracking-tight text-white">Activate Real Estate &amp; Finance Management</h1>
          <p className="mt-1 text-sm text-slate-300">This application works fully offline, but needs a one-time activation.</p>
        </div>

        <div className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-2xl">
          <h2 className="text-sm font-semibold text-slate-900">Step 1 &mdash; Your Device ID</h2>
          <p className="mt-1 text-xs text-slate-500">
            Send this ID to your provider (phone, email, WhatsApp) to request activation for this computer.
          </p>
          {status?.device_id && (
            <div className="mt-3 flex items-center gap-2">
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
                {copied ? 'Copied' : 'Copy'}
              </button>
            </div>
          )}

          <h2 className="mt-6 text-sm font-semibold text-slate-900">Step 2 &mdash; Import your license file</h2>
          <p className="mt-1 text-xs text-slate-500">
            Your provider will send back a signed license file. Select it below.
          </p>
          <input
            type="file"
            accept=".qlf,.json"
            disabled={importing}
            onChange={handleImportFile}
            className="mt-3 w-full text-sm text-slate-600 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-indigo-700 hover:file:bg-indigo-100"
          />
          {importing && <p className="mt-2 text-sm text-slate-500">Importing&hellip;</p>}
          {importError && <p className="mt-2 text-sm text-red-600">{importError}</p>}

          <div className="my-5 flex items-center gap-3 text-xs text-slate-400">
            <div className="h-px flex-1 bg-slate-200" />
            OR
            <div className="h-px flex-1 bg-slate-200" />
          </div>

          <form onSubmit={handleActivate}>
            <h2 className="text-sm font-semibold text-slate-900">Activate with a license key</h2>
            <p className="mt-1 text-xs text-slate-500">If a license server is reachable on your network, you can activate with a key instead.</p>
            <div className="mt-3 space-y-3">
              <input
                value={licenseKey}
                onChange={(e) => setLicenseKey(e.target.value)}
                placeholder="ABCD-1234-EFGH-5678"
                required
                className="w-full rounded-md border border-slate-300 px-3 py-2 font-mono text-sm focus:border-blue-500 focus:outline-none"
              />
              <input
                value={deviceName}
                onChange={(e) => setDeviceName(e.target.value)}
                placeholder="Device name (optional)"
                className="w-full rounded-md border border-slate-200 px-3 py-2 text-sm"
              />
            </div>
            {error && <p className="mt-3 text-sm text-red-600">{error}</p>}
            <button
              type="submit"
              disabled={submitting}
              className="mt-4 w-full rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50"
            >
              {submitting ? 'Activating…' : 'Activate'}
            </button>
          </form>
        </div>
      </div>
    </div>
  );
}
