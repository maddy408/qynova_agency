import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import { networkSettingsApi } from '../api/networkSettingsApi';
import { apiErrorMessage } from '../api/client';
import { useReceiptSettingsStore } from '../store/useReceiptSettingsStore';

export default function SettingsPage() {
  const [status, setStatus] = useState(null);
  const [error, setError] = useState(null);
  const [saving, setSaving] = useState(false);

  const rs = useReceiptSettingsStore();
  const [form, setForm] = useState({
    companyName: rs.companyName,
    companyAddress: rs.companyAddress,
    companyPhone: rs.companyPhone,
    footerNote: rs.footerNote,
    invoicePrefix: rs.invoicePrefix,
    voucherPrefix: rs.voucherPrefix,
    paperSize: rs.paperSize,
    printerName: rs.printerName,
    printCopies: rs.printCopies,
    autoPrint: rs.autoPrint,
  });
  const [savedToast, setSavedToast] = useState(false);

  function load() {
    networkSettingsApi.get().then(setStatus).catch((err) => setError(apiErrorMessage(err)));
  }

  useEffect(load, []);

  async function toggle() {
    setSaving(true);
    setError(null);
    try {
      const next = await networkSettingsApi.update(!status.lan_access_enabled);
      setStatus(next);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not update this setting.'));
    } finally {
      setSaving(false);
    }
  }

  function saveReceiptSettings(e) {
    e.preventDefault();
    rs.updateSettings({
      ...form,
      companyName: form.companyName.trim() || 'Real Estate & Finance Management',
      companyAddress: form.companyAddress.trim(),
      companyPhone: form.companyPhone.trim(),
      footerNote: form.footerNote.trim(),
      invoicePrefix: form.invoicePrefix.trim() || 'INV-',
      voucherPrefix: form.voucherPrefix.trim() || 'VCH-',
      printerName: form.printerName.trim() || 'Default System Printer',
      printCopies: Number(form.printCopies) || 1,
    });
    setSavedToast(true);
    setTimeout(() => setSavedToast(false), 2500);
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />
      <main className="grid flex-1 gap-4 overflow-hidden p-4 lg:grid-cols-2">
        {/* LEFT: Printer, Invoice Prefix & Company Settings */}
        <section className="flex flex-col justify-between overflow-auto rounded-2xl border border-slate-200/80 bg-white p-5 shadow-card">
          <div>
            <h1 className="border-b border-slate-100 pb-2 text-sm font-bold text-slate-900">
              Printer &amp; Invoice Settings
            </h1>

            <form id="receipt-settings-form" onSubmit={saveReceiptSettings} className="mt-3 space-y-2.5 text-xs">
              <div className="grid grid-cols-2 gap-2.5">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Company Name</label>
                  <input
                    value={form.companyName}
                    onChange={(e) => setForm((f) => ({ ...f, companyName: e.target.value }))}
                    required
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  />
                </div>
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Phone Number</label>
                  <input
                    value={form.companyPhone}
                    onChange={(e) => setForm((f) => ({ ...f, companyPhone: e.target.value }))}
                    placeholder="+91 98765 43210"
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  />
                </div>
              </div>

              <div>
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Office Address</label>
                <input
                  value={form.companyAddress}
                  onChange={(e) => setForm((f) => ({ ...f, companyAddress: e.target.value }))}
                  className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                />
              </div>

              <div className="grid grid-cols-2 gap-2.5">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Invoice / Receipt Prefix</label>
                  <input
                    value={form.invoicePrefix}
                    onChange={(e) => setForm((f) => ({ ...f, invoicePrefix: e.target.value }))}
                    placeholder="INV-"
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 font-mono text-xs"
                  />
                </div>
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Voucher Prefix</label>
                  <input
                    value={form.voucherPrefix}
                    onChange={(e) => setForm((f) => ({ ...f, voucherPrefix: e.target.value }))}
                    placeholder="VCH-"
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 font-mono text-xs"
                  />
                </div>
              </div>

              <div className="grid grid-cols-3 gap-2.5">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Paper Size</label>
                  <select
                    value={form.paperSize}
                    onChange={(e) => setForm((f) => ({ ...f, paperSize: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  >
                    <option value="58mm">Thermal 58mm</option>
                    <option value="80mm">Thermal 80mm</option>
                    <option value="A5">A5 Half-Page</option>
                    <option value="A4">A4 Full-Page</option>
                  </select>
                </div>
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Print Copies</label>
                  <select
                    value={form.printCopies}
                    onChange={(e) => setForm((f) => ({ ...f, printCopies: Number(e.target.value) }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  >
                    <option value={1}>1 Copy</option>
                    <option value={2}>2 Copies</option>
                  </select>
                </div>
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Printer Name</label>
                  <input
                    value={form.printerName}
                    onChange={(e) => setForm((f) => ({ ...f, printerName: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  />
                </div>
              </div>

              <div>
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Receipt Footer Note</label>
                <input
                  value={form.footerNote}
                  onChange={(e) => setForm((f) => ({ ...f, footerNote: e.target.value }))}
                  className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                />
              </div>

              <label className="flex items-center gap-2 pt-1 text-xs font-medium text-slate-700">
                <input
                  type="checkbox"
                  checked={form.autoPrint}
                  onChange={(e) => setForm((f) => ({ ...f, autoPrint: e.target.checked }))}
                  className="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                />
                Automatically open browser print dialog when a receipt is generated
              </label>
            </form>

            {savedToast && (
              <p className="mt-2.5 rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-1.5 text-xs font-medium text-emerald-700">
                Printer &amp; invoice settings saved!
              </p>
            )}
          </div>

          <button
            type="submit"
            form="receipt-settings-form"
            className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors"
          >
            Save Printer &amp; Invoice Settings
          </button>
        </section>

        {/* RIGHT: Network Access Settings */}
        <section className="flex flex-col overflow-auto rounded-2xl border border-slate-200/80 bg-white p-5 shadow-card">
          <h2 className="border-b border-slate-100 pb-2 text-sm font-bold text-slate-900">Network Access</h2>
          <p className="mt-2 text-xs text-slate-500">
            By default this application only answers requests from this same computer. Turn this on so other
            computers on your office network can connect to it too &mdash; reading and writing the SAME local data.
          </p>

          {error && <p className="mt-3 text-xs text-rose-600">{error}</p>}

          {status && (
            <>
              <div className="mt-4 flex items-center justify-between rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                <div>
                  <p className="text-xs font-semibold text-slate-900">Allow other computers on this network to connect</p>
                  <p className="text-[11px] text-slate-500">Takes effect the next time the application is restarted.</p>
                </div>
                <button
                  onClick={toggle}
                  disabled={saving}
                  aria-pressed={status.lan_access_enabled}
                  className={
                    'relative h-6 w-11 shrink-0 rounded-full transition-colors disabled:opacity-50 ' +
                    (status.lan_access_enabled ? 'bg-indigo-600' : 'bg-slate-300')
                  }
                >
                  <span
                    className={
                      'absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform ' +
                      (status.lan_access_enabled ? 'translate-x-5' : 'translate-x-0.5')
                    }
                  />
                </button>
              </div>

              {status.lan_access_enabled && (
                <div className="mt-4 rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-3 text-xs text-indigo-900">
                  <p className="font-semibold">To connect from another computer on this network:</p>
                  <ol className="mt-2 list-decimal space-y-1 pl-5">
                    <li>Restart this application (close with <strong>stop.bat</strong>, then run <strong>start.bat</strong>).</li>
                    <li>Run <code className="rounded bg-white px-1 py-0.5">ipconfig</code> to find this PC&apos;s <strong>IPv4 Address</strong>.</li>
                    <li>On the other PC, choose <strong>Online Mode</strong> and enter <code className="rounded bg-white px-1 py-0.5">http://&lt;IPv4&gt;:{status.port}/api</code>.</li>
                  </ol>
                </div>
              )}
            </>
          )}
        </section>
      </main>
    </div>
  );
}
