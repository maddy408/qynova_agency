import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { licensesApi } from '../api/adminApi';
import { apiErrorMessage } from '../api/client';
import StatusBadge from '../components/StatusBadge';

export default function LicenseDetailPage() {
  const { id } = useParams();
  const [license, setLicense] = useState(null);
  const [devices, setDevices] = useState([]);
  const [history, setHistory] = useState([]);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);
  const [details, setDetails] = useState({ max_devices: 3, expiry_date: '', revalidation_grace_days: '' });

  function reload() {
    licensesApi.get(id).then((l) => {
      setLicense(l);
      setDetails({
        max_devices: l.max_devices,
        expiry_date: l.expiry_date ?? '',
        revalidation_grace_days: l.revalidation_grace_days ?? '',
      });
    });
    licensesApi.listDevices(id).then(setDevices);
    licensesApi.listActivity(id).then(setHistory);
  }

  useEffect(() => {
    reload();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  async function changeStatus(status) {
    const notes = status === 'suspended' || status === 'revoked' ? window.prompt(`Reason for ${status}? (optional)`) : null;
    setBusy(true);
    setError(null);
    try {
      await licensesApi.setStatus(id, status, notes || undefined);
      reload();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not change license status.'));
    } finally {
      setBusy(false);
    }
  }

  async function saveDetails(e) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await licensesApi.updateDetails(id, {
        max_devices: Number(details.max_devices),
        expiry_date: details.expiry_date || null,
        revalidation_grace_days: details.revalidation_grace_days ? Number(details.revalidation_grace_days) : null,
      });
      reload();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not update license details.'));
    } finally {
      setBusy(false);
    }
  }

  async function deactivateDevice(deviceRowId) {
    if (!window.confirm('Deactivate this device? It will free up a device slot.')) return;
    setBusy(true);
    try {
      await licensesApi.deactivateDevice(id, deviceRowId);
      reload();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not deactivate device.'));
    } finally {
      setBusy(false);
    }
  }

  if (!license) {
    return <div className="text-slate-500">Loading…</div>;
  }

  const isRevoked = license.status === 'revoked';

  return (
    <div className="mx-auto max-w-4xl">
      <Link to="/licenses" className="text-sm text-slate-500 hover:underline">
        ← Back to licenses
      </Link>

      <div className="mt-2 flex items-center justify-between">
        <h1 className="text-lg font-semibold text-slate-900">
          {license.customer_name} <span className="font-mono text-base text-slate-500">…{license.license_key_last4}</span>
        </h1>
        <StatusBadge status={license.status} />
      </div>
      <p className="text-sm text-slate-500">{license.product_name} &middot; {license.license_type}</p>

      {error && <p className="mt-3 text-sm text-red-600">{error}</p>}

      <div className="mt-4 flex gap-2">
        <ActionButton disabled={busy || license.status === 'active' || isRevoked} onClick={() => changeStatus('active')} tone="green">
          Activate
        </ActionButton>
        <ActionButton disabled={busy || license.status === 'suspended' || isRevoked} onClick={() => changeStatus('suspended')} tone="amber">
          Suspend
        </ActionButton>
        <ActionButton disabled={busy || isRevoked} onClick={() => changeStatus('revoked')} tone="red">
          Revoke
        </ActionButton>
      </div>
      {isRevoked && <p className="mt-2 text-xs text-slate-400">Revoked licenses are permanent - issue a new license if this customer needs access again.</p>}

      <form onSubmit={saveDetails} className="mt-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h2 className="text-sm font-semibold text-slate-900">License limits</h2>
        <div className="mt-4 grid gap-4 sm:grid-cols-2">
          <div>
            <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Max devices</label>
            <input
              type="number"
              min={1}
              disabled={isRevoked}
              value={details.max_devices}
              onChange={(e) => setDetails((d) => ({ ...d, max_devices: e.target.value }))}
              className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none disabled:bg-slate-100"
            />
          </div>
          <div>
            <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Expiry date</label>
            <input
              type="date"
              disabled={isRevoked}
              value={details.expiry_date}
              onChange={(e) => setDetails((d) => ({ ...d, expiry_date: e.target.value }))}
              className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none disabled:bg-slate-100"
            />
          </div>
          <div>
            <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">
              Require online check-in every (days)
            </label>
            <input
              type="number"
              min={1}
              disabled={isRevoked}
              placeholder="Blank = not required"
              value={details.revalidation_grace_days}
              onChange={(e) => setDetails((d) => ({ ...d, revalidation_grace_days: e.target.value }))}
              className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none disabled:bg-slate-100"
            />
          </div>
        </div>
        <button
          type="submit"
          disabled={busy || isRevoked}
          className="mt-4 rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700 disabled:opacity-50"
        >
          Save limits
        </button>
      </form>

      <div className="mt-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h2 className="text-sm font-semibold text-slate-900">
          Devices ({devices.length}/{license.max_devices})
        </h2>
        {devices.length === 0 ? (
          <p className="mt-2 text-sm text-slate-400">No devices have activated this license yet.</p>
        ) : (
          <ul className="mt-3 divide-y divide-slate-100">
            {devices.map((d) => (
              <li key={d.id} className="flex items-center justify-between py-2 text-sm">
                <div>
                  <p className="font-medium text-slate-800">{d.device_name || d.device_id}</p>
                  <p className="text-xs text-slate-400">
                    Activated {d.activated_at} &middot; <StatusBadge status={d.status === 'active' ? 'active' : 'suspended'} />
                  </p>
                </div>
                {d.status === 'active' && (
                  <button onClick={() => deactivateDevice(d.id)} className="text-sm text-red-600 hover:underline">
                    Deactivate
                  </button>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>

      <div className="mt-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h2 className="text-sm font-semibold text-slate-900">Activation history</h2>
        <ul className="mt-3 divide-y divide-slate-100">
          {history.map((h) => (
            <li key={h.id} className="py-2 text-sm">
              <span className="font-medium text-slate-800">{h.action.replaceAll('_', ' ')}</span>
              <span className="text-slate-400"> &middot; {h.created_at}</span>
              {h.performed_by_username && <span className="text-slate-400"> &middot; by {h.performed_by_username}</span>}
              {h.notes && <p className="text-xs text-slate-500">{h.notes}</p>}
            </li>
          ))}
        </ul>
      </div>
    </div>
  );
}

function ActionButton({ children, disabled, onClick, tone }) {
  const tones = {
    green: 'bg-green-600 hover:bg-green-500',
    amber: 'bg-amber-600 hover:bg-amber-500',
    red: 'bg-red-600 hover:bg-red-500',
  };
  return (
    <button
      disabled={disabled}
      onClick={onClick}
      className={'rounded-md px-3 py-1.5 text-sm font-medium text-white disabled:opacity-40 ' + tones[tone]}
    >
      {children}
    </button>
  );
}
