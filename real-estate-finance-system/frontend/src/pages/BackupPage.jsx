import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import { DownloadIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import { backupApi } from '../api/backupApi';
import { apiErrorMessage } from '../api/client';
import { BACKUP_RANGE_PRESETS, backupPresetToRange } from '../support/backupRangePresets';

function fileSize(bytes) {
  const n = Number(bytes);
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function triggerBrowserDownload(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

const RESTORABLE_TYPES_PREFIX = 'automatic_';
const RESTORABLE_TYPES = ['full', 'uploaded_full', 'safety_before_restore'];
function isRestorable(type) {
  return RESTORABLE_TYPES.includes(type) || type.startsWith(RESTORABLE_TYPES_PREFIX);
}

const TYPE_LABELS = {
  full: 'Full Backup',
  uploaded_full: 'Uploaded Full Backup',
  safety_before_restore: 'Safety Backup (auto, before a restore)',
  restore_completed: 'Restore Completed',
  date_range_export: 'Date-Range Transaction Export',
  automatic_daily: 'Automatic Backup (Daily)',
  automatic_weekly: 'Automatic Backup (Weekly)',
  automatic_monthly: 'Automatic Backup (Monthly)',
};

export default function BackupPage() {
  const [history, setHistory] = useState([]);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const pagedHistory = usePagination(history, page, pageSize);
  const [exportModules, setExportModules] = useState({});
  const [automatic, setAutomatic] = useState(null);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);

  // Quick Backup
  const [preset, setPreset] = useState('all_time');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [selectedModules, setSelectedModules] = useState([]);
  const [creating, setCreating] = useState(false);

  // Restore
  const [restoreBackupId, setRestoreBackupId] = useState('');
  const [uploadFile, setUploadFile] = useState(null);
  const [validated, setValidated] = useState(null);
  const [confirmText, setConfirmText] = useState('');
  const [restoring, setRestoring] = useState(false);
  const [validating, setValidating] = useState(false);

  function load() {
    backupApi.history().then((data) => {
      setHistory(data.backups);
      setExportModules(data.export_modules);
      setSelectedModules((prev) => (prev.length ? prev : Object.keys(data.export_modules)));
    }).catch((err) => setError(apiErrorMessage(err)));
    backupApi.automaticStatus().then(setAutomatic).catch(() => setAutomatic(null));
  }

  useEffect(load, []);

  function handlePresetChange(value) {
    setPreset(value);
    if (value !== 'custom' && value !== 'all_time') {
      const range = backupPresetToRange(value);
      setDateFrom(range.from);
      setDateTo(range.to);
    }
  }

  function toggleModule(key) {
    setSelectedModules((prev) => (prev.includes(key) ? prev.filter((m) => m !== key) : [...prev, key]));
  }

  async function handleCreateBackup(e) {
    e.preventDefault();
    setCreating(true);
    setError(null);
    setNotice(null);
    try {
      if (preset === 'all_time') {
        const { backup } = await backupApi.createFull();
        setNotice(`Full backup created: ${backup.backup_name} (${fileSize(backup.file_size)}).`);
      } else {
        const { backup } = await backupApi.createExport(dateFrom, dateTo, selectedModules);
        setNotice(`Date-range export created: ${backup.backup_name} (${fileSize(backup.file_size)}).`);
      }
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Backup failed.'));
    } finally {
      setCreating(false);
    }
  }

  async function handleDownload(backup) {
    setError(null);
    try {
      const blob = await backupApi.download(backup.id);
      triggerBrowserDownload(blob, backup.backup_name);
    } catch (err) {
      setError(apiErrorMessage(err, 'Download failed.'));
    }
  }

  async function handleValidate(e) {
    e.preventDefault();
    setValidating(true);
    setError(null);
    setValidated(null);
    setConfirmText('');
    try {
      let backupId = restoreBackupId;
      if (uploadFile) {
        const { backup } = await backupApi.uploadForRestore(uploadFile);
        backupId = backup.id;
        setRestoreBackupId(backup.id);
        setUploadFile(null);
        if (backup.already_imported) {
          setNotice('This exact backup file was already imported before - reusing the existing record instead of creating a duplicate.');
        }
        load();
      }
      if (!backupId) {
        setError('Select a backup, or upload a backup file, to restore.');
        return;
      }
      const result = await backupApi.restoreValidate(backupId);
      setValidated(result);
    } catch (err) {
      setError(apiErrorMessage(err, 'This backup could not be validated for restore.'));
    } finally {
      setValidating(false);
    }
  }

  async function handleRestore() {
    if (!validated) return;
    setRestoring(true);
    setError(null);
    setNotice(null);
    try {
      const result = await backupApi.restoreExecute(validated.backup.id, confirmText);
      const counts = result.restored_table_counts;
      const tableCount = Object.keys(counts).length;
      setNotice(
        `Restore completed. ${tableCount} tables restored. A safety backup of the pre-restore state was saved as "${result.safety_backup.backup_name}".`
      );
      setValidated(null);
      setConfirmText('');
      setRestoreBackupId('');
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Restore failed.'));
    } finally {
      setRestoring(false);
    }
  }

  async function handleRunDueBackups() {
    setError(null);
    setNotice(null);
    try {
      const { ran } = await backupApi.automaticRunDue();
      const frequencies = Object.keys(ran);
      setNotice(frequencies.length ? `Ran ${frequencies.join(', ')} automatic backup(s).` : 'No automatic backup is due right now.');
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not run automatic backups.'));
    }
  }

  const restorableHistory = history.filter((b) => isRestorable(b.backup_type));

  return (
    <div className="min-h-screen bg-[#f4f6fb]">
      <AppHeader />
      <main className="w-full px-4 py-6 sm:px-6">
        <h1 className="text-lg font-semibold text-slate-900">Backup &amp; Restore</h1>
        <p className="mt-1 text-sm text-slate-500">
          A backup on this same computer is not sufficient protection — copy downloaded backups to a USB drive or other external storage regularly.
        </p>

        {error && <p className="mt-4 rounded-md bg-red-50 px-4 py-2 text-sm text-red-700">{error}</p>}
        {notice && <p className="mt-4 rounded-md bg-green-50 px-4 py-2 text-sm text-green-700">{notice}</p>}

        {/* Quick Backup */}
        <form onSubmit={handleCreateBackup} className="mt-4 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
          <h2 className="text-sm font-semibold text-slate-900">Create a Backup</h2>
          <div className="mt-4 grid gap-4 sm:grid-cols-3">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Quick Option</label>
              <select value={preset} onChange={(e) => handlePresetChange(e.target.value)} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                {BACKUP_RANGE_PRESETS.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
              </select>
            </div>
            {preset !== 'all_time' && (
              <div className="flex items-end gap-2 sm:col-span-2">
                <input type="date" value={dateFrom} onChange={(e) => { setDateFrom(e.target.value); setPreset('custom'); }} className="w-full rounded-md border border-slate-300 px-2 py-2 text-sm focus:border-blue-500 focus:outline-none" />
                <input type="date" value={dateTo} onChange={(e) => { setDateTo(e.target.value); setPreset('custom'); }} className="w-full rounded-md border border-slate-300 px-2 py-2 text-sm focus:border-blue-500 focus:outline-none" />
              </div>
            )}
          </div>

          {preset === 'all_time' ? (
            <p className="mt-4 text-sm text-slate-500">
              Creates a complete, restorable backup of every module (Customers, Users, Finance, Collections, Bank, Cash, Income, Expenses, Ledger, Land, Buyer, Seller, Land Sales, Attachments, Settings, Permissions).
            </p>
          ) : (
            <div className="mt-4">
              <p className="text-xs font-medium uppercase tracking-wide text-slate-400">Modules (CSV export - not a restorable backup)</p>
              <div className="mt-2 grid grid-cols-2 gap-1.5 sm:grid-cols-3">
                {Object.entries(exportModules).map(([key, def]) => (
                  <label key={key} className="flex items-center gap-1.5 text-sm text-slate-700">
                    <input type="checkbox" checked={selectedModules.includes(key)} onChange={() => toggleModule(key)} />
                    {def.label}
                  </label>
                ))}
              </div>
            </div>
          )}

          <button type="submit" disabled={creating} className="mt-4 rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50">
            {creating ? 'Creating…' : preset === 'all_time' ? 'Create Full Backup' : 'Create Date-Range Export'}
          </button>
        </form>

        {/* Automatic Backup */}
        {automatic && (
          <div className="mt-6 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
            <h2 className="text-sm font-semibold text-slate-900">Automatic Backup</h2>
            <p className="mt-1 text-sm text-slate-500">
              Full backups taken Daily/Weekly/Monthly. For truly unattended operation, register
              <code className="mx-1 rounded bg-slate-100 px-1 py-0.5 text-xs">backend/bin/run_scheduled_backup.php</code>
              with Windows Task Scheduler - this button is for running it manually right now.
            </p>
            <div className="mt-3 grid gap-3 sm:grid-cols-3">
              {['daily', 'weekly', 'monthly'].map((freq) => (
                <div key={freq} className="rounded-md border border-slate-200 p-3">
                  <p className="text-xs font-medium uppercase tracking-wide text-slate-400">{freq}</p>
                  <p className="mt-1 text-sm text-slate-700">{automatic[freq].last_run ? `Last run: ${automatic[freq].last_run}` : 'Never run'}</p>
                  <p className={`text-sm ${automatic[freq].due_now ? 'text-amber-600' : 'text-slate-400'}`}>{automatic[freq].due_now ? 'Due now' : `Next due: ${automatic[freq].next_due}`}</p>
                </div>
              ))}
            </div>
            <button onClick={handleRunDueBackups} className="mt-4 rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors">
              Run Due Backups Now
            </button>
          </div>
        )}

        {/* Restore */}
        <div className="mt-6 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
          <h2 className="text-sm font-semibold text-slate-900">Restore</h2>
          <form onSubmit={handleValidate} className="mt-4 grid gap-4 sm:grid-cols-2">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Select a Backup</label>
              <select value={restoreBackupId} onChange={(e) => { setRestoreBackupId(e.target.value); setValidated(null); }} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                <option value="">Select…</option>
                {restorableHistory.map((b) => (
                  <option key={b.id} value={b.id}>{b.backup_name} ({TYPE_LABELS[b.backup_type] || b.backup_type})</option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Or Upload a Backup File (from USB)</label>
              <input type="file" accept=".zip" onChange={(e) => { setUploadFile(e.target.files[0] || null); setValidated(null); }} className="mt-1 w-full rounded-md border border-slate-300 px-3 py-1.5 text-sm" />
            </div>
            <div className="sm:col-span-2">
              <button type="submit" disabled={validating} className="rounded-md bg-slate-700 px-4 py-2 text-sm font-medium text-white hover:bg-slate-600 disabled:opacity-50">
                {validating ? 'Validating…' : 'Validate Backup'}
              </button>
            </div>
          </form>

          {validated && (
            <div className="mt-4 rounded-md border border-amber-300 bg-amber-50 p-4">
              <p className="text-sm font-medium text-amber-900">Backup details</p>
              <ul className="mt-1 text-sm text-amber-800">
                <li>Driver: {validated.metadata.driver}</li>
                <li>Taken at: {validated.metadata.created_at}</li>
                <li>Schema version: {validated.metadata.schema_version}</li>
              </ul>
              <p className="mt-3 text-sm text-amber-900">
                This will overwrite ALL current business data with the contents of this backup. A safety backup of the
                current state is created automatically first, but this action cannot be undone from the UI. Type{' '}
                <strong>RESTORE</strong> below to confirm.
              </p>
              <div className="mt-3 flex items-center gap-2">
                <input value={confirmText} onChange={(e) => setConfirmText(e.target.value)} placeholder="Type RESTORE to confirm" className="w-56 rounded-md border border-amber-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none" />
                <button onClick={handleRestore} disabled={restoring || confirmText !== 'RESTORE'} className="rounded-md bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-500 disabled:opacity-50">
                  {restoring ? 'Restoring…' : 'Restore Now'}
                </button>
              </div>
            </div>
          )}
        </div>

        {/* Backup History */}
        <div className="mt-6 overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b border-slate-200 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-400">
                <tr>
                  <th className="px-4 py-2">Backup Name</th>
                  <th className="px-4 py-2">Type</th>
                  <th className="px-4 py-2">Date Range</th>
                  <th className="px-4 py-2">Size</th>
                  <th className="px-4 py-2">Created</th>
                  <th className="px-4 py-2">Status</th>
                  <th className="px-4 py-2 text-right">Download</th>
                </tr>
              </thead>
              <tbody>
                {pagedHistory.pageItems.length === 0 && (
                  <tr><td colSpan={7} className="px-4 py-6 text-center text-slate-400">No backups taken yet.</td></tr>
                )}
                {pagedHistory.pageItems.map((b) => (
                  <tr key={b.id} className="border-b border-slate-100 last:border-0 hover:bg-indigo-50/40">
                    <td className="px-4 py-2 text-slate-900">{b.backup_name}</td>
                    <td className="px-4 py-2 text-slate-600">{TYPE_LABELS[b.backup_type] || b.backup_type}</td>
                    <td className="px-4 py-2 text-slate-600">{b.date_from ? `${b.date_from} → ${b.date_to}` : '—'}</td>
                    <td className="px-4 py-2 text-slate-600">{fileSize(b.file_size)}</td>
                    <td className="px-4 py-2 text-slate-600">{b.created_at}</td>
                    <td className="px-4 py-2 capitalize text-slate-600">{b.status}</td>
                    <td className="px-4 py-2 text-right">
                      {b.backup_type !== 'restore_completed' && (
                        <button
                          type="button"
                          onClick={() => handleDownload(b)}
                          title="Download Backup"
                          aria-label="Download Backup"
                          className="inline-flex rounded-lg border border-slate-200 p-1.5 text-indigo-600 hover:bg-indigo-50"
                        >
                          <DownloadIcon className="h-3.5 w-3.5" />
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination
            total={pagedHistory.total}
            page={pagedHistory.currentPage}
            pageSize={pageSize}
            onPageChange={setPage}
            onPageSizeChange={setPageSize}
          />
        </div>
      </main>
    </div>
  );
}
