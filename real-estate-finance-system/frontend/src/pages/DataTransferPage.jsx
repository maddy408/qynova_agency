import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import { dataTransferApi } from '../api/dataTransferApi';
import { apiErrorMessage } from '../api/client';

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

const STATUS_STYLES = {
  valid: 'text-green-700 bg-green-50',
  duplicate: 'text-amber-700 bg-amber-50',
  invalid: 'text-red-700 bg-red-50',
  created: 'text-green-700 bg-green-50',
};

export default function DataTransferPage() {
  const [exportModules, setExportModules] = useState({});
  const [importModules, setImportModules] = useState({});
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);

  // Export
  const [exportModule, setExportModule] = useState('customers');
  const [exportFrom, setExportFrom] = useState('');
  const [exportTo, setExportTo] = useState('');
  const [exporting, setExporting] = useState(false);

  // Import
  const [importModule, setImportModule] = useState('customers');
  const [uploadFile, setUploadFile] = useState(null);
  const [validation, setValidation] = useState(null);
  const [validating, setValidating] = useState(false);
  const [importing, setImporting] = useState(false);
  const [importSummary, setImportSummary] = useState(null);

  useEffect(() => {
    dataTransferApi.modules().then((data) => {
      setExportModules(data.export_modules);
      setImportModules(data.import_modules);
      setExportModule(Object.keys(data.export_modules)[0]);
      setImportModule(Object.keys(data.import_modules)[0]);
    }).catch((err) => setError(apiErrorMessage(err)));
  }, []);

  function resetImportState() {
    setValidation(null);
    setImportSummary(null);
    setUploadFile(null);
  }

  async function handleExport(e) {
    e.preventDefault();
    setExporting(true);
    setError(null);
    setNotice(null);
    try {
      const blob = await dataTransferApi.exportModule(exportModule, exportFrom, exportTo);
      triggerBrowserDownload(blob, `RealEstate_${exportModule}_export.xlsx`);
      setNotice(`${exportModules[exportModule]} exported.`);
    } catch (err) {
      setError(apiErrorMessage(err, 'Export failed.'));
    } finally {
      setExporting(false);
    }
  }

  async function handleDownloadTemplate() {
    setError(null);
    try {
      const blob = await dataTransferApi.importTemplate(importModule);
      triggerBrowserDownload(blob, `RealEstate_${importModule}_ImportTemplate.xlsx`);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not download template.'));
    }
  }

  async function handleValidate(e) {
    e.preventDefault();
    if (!uploadFile) {
      setError('Choose a filled-in Excel file to upload first.');
      return;
    }
    setValidating(true);
    setError(null);
    setNotice(null);
    setImportSummary(null);
    try {
      const result = await dataTransferApi.importValidate(importModule, uploadFile);
      setValidation(result);
    } catch (err) {
      setError(apiErrorMessage(err, 'Validation failed.'));
    } finally {
      setValidating(false);
    }
  }

  async function handleConfirmImport() {
    if (!validation) return;
    setImporting(true);
    setError(null);
    try {
      const result = await dataTransferApi.importConfirm(importModule, validation.rows);
      setImportSummary(result);
      setValidation(null);
      setUploadFile(null);
    } catch (err) {
      setError(apiErrorMessage(err, 'Import failed.'));
    } finally {
      setImporting(false);
    }
  }

  async function handleDownloadErrorReport(rows) {
    setError(null);
    try {
      const blob = await dataTransferApi.importErrorReport(importModule, rows);
      triggerBrowserDownload(blob, `RealEstate_${importModule}_ImportErrors.xlsx`);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not download error report.'));
    }
  }

  return (
    <div className="min-h-screen bg-[#f4f6fb]">
      <AppHeader />
      <main className="w-full px-4 py-6 sm:px-6">
        <h1 className="text-lg font-semibold text-slate-900">Data Transfer (Excel Import &amp; Export)</h1>
        <p className="mt-1 text-sm text-slate-500">
          For a complete migration with all relationships and attachments, use a full backup (Backup &amp; Restore) rather than Excel alone.
        </p>

        {error && <p className="mt-4 rounded-md bg-red-50 px-4 py-2 text-sm text-red-700">{error}</p>}
        {notice && <p className="mt-4 rounded-md bg-green-50 px-4 py-2 text-sm text-green-700">{notice}</p>}

        {/* Export */}
        <form onSubmit={handleExport} className="mt-4 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
          <h2 className="text-sm font-semibold text-slate-900">Export</h2>
          <div className="mt-4 grid gap-4 sm:grid-cols-4">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Module</label>
              <select value={exportModule} onChange={(e) => setExportModule(e.target.value)} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                {Object.entries(exportModules).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">From (optional)</label>
              <input type="date" value={exportFrom} onChange={(e) => setExportFrom(e.target.value)} className="mt-1 w-full rounded-md border border-slate-300 px-2 py-2 text-sm focus:border-blue-500 focus:outline-none" />
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">To (optional)</label>
              <input type="date" value={exportTo} onChange={(e) => setExportTo(e.target.value)} className="mt-1 w-full rounded-md border border-slate-300 px-2 py-2 text-sm focus:border-blue-500 focus:outline-none" />
            </div>
            <div className="flex items-end">
              <button type="submit" disabled={exporting} className="w-full rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50">
                {exporting ? 'Exporting…' : 'Export .xlsx'}
              </button>
            </div>
          </div>
        </form>

        {/* Import */}
        <div className="mt-6 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
          <h2 className="text-sm font-semibold text-slate-900">Import</h2>
          <p className="mt-1 text-xs text-slate-500">Select Module → Download Template → Fill it in → Upload → Validate → review → Confirm Import.</p>

          <form onSubmit={handleValidate} className="mt-4 grid gap-4 sm:grid-cols-4">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Module</label>
              <select value={importModule} onChange={(e) => { setImportModule(e.target.value); resetImportState(); }} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                {Object.entries(importModules).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
              </select>
            </div>
            <div className="flex items-end">
              <button type="button" onClick={handleDownloadTemplate} className="w-full rounded-md bg-slate-700 px-4 py-2 text-sm font-medium text-white hover:bg-slate-600">
                Download Template
              </button>
            </div>
            <div className="sm:col-span-2">
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Upload Filled Template</label>
              <input type="file" accept=".xlsx" onChange={(e) => { setUploadFile(e.target.files[0] || null); setValidation(null); setImportSummary(null); }} className="mt-1 w-full rounded-md border border-slate-300 px-3 py-1.5 text-sm" />
            </div>
            <div className="sm:col-span-4">
              <button type="submit" disabled={validating} className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50">
                {validating ? 'Validating…' : 'Validate'}
              </button>
            </div>
          </form>

          {validation && (
            <div className="mt-6">
              <div className="grid grid-cols-4 gap-3">
                <SummaryStat label="Total Rows" value={validation.summary.total} />
                <SummaryStat label="Valid" value={validation.summary.valid} tone="text-green-700" />
                <SummaryStat label="Duplicate" value={validation.summary.duplicate} tone="text-amber-700" />
                <SummaryStat label="Invalid" value={validation.summary.invalid} tone="text-red-700" />
              </div>

              <div className="mt-4 flex gap-2">
                <button
                  onClick={handleConfirmImport}
                  disabled={importing || validation.summary.valid === 0}
                  className="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50"
                >
                  {importing ? 'Importing…' : `Confirm Import (${validation.summary.valid} row${validation.summary.valid === 1 ? '' : 's'})`}
                </button>
                {(validation.summary.invalid > 0 || validation.summary.duplicate > 0) && (
                  <button onClick={() => handleDownloadErrorReport(validation.rows)} className="rounded-md border border-red-300 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">
                    Download Error Report
                  </button>
                )}
              </div>

              <RowsPreview columns={validation.columns} rows={validation.rows} />
            </div>
          )}

          {importSummary && (
            <div className="mt-6 rounded-md border border-green-200 bg-green-50 p-4">
              <p className="text-sm font-medium text-green-900">
                Import complete: {importSummary.created} created, {importSummary.skipped_duplicate} skipped as duplicates, {importSummary.failed} failed.
              </p>
              {importSummary.failed > 0 && (
                <button onClick={() => handleDownloadErrorReport(importSummary.rows)} className="mt-2 rounded-md border border-red-300 bg-white px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50">
                  Download Error Report
                </button>
              )}
            </div>
          )}
        </div>
      </main>
    </div>
  );
}

function SummaryStat({ label, value, tone = 'text-slate-900' }) {
  return (
    <div className="rounded-md border border-slate-200 p-3 text-center">
      <p className="text-xs uppercase tracking-wide text-slate-400">{label}</p>
      <p className={`mt-1 text-xl font-semibold ${tone}`}>{value}</p>
    </div>
  );
}

function RowsPreview({ columns, rows }) {
  return (
    <div className="mt-4 overflow-x-auto rounded-xl border border-slate-200">
      <table className="w-full text-sm">
        <thead className="border-b border-slate-200 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-400">
          <tr>
            <th className="px-3 py-2">Row</th>
            {columns.map((c) => <th key={c} className="px-3 py-2">{c.replace(/_/g, ' ')}</th>)}
            <th className="px-3 py-2">Status</th>
            <th className="px-3 py-2">Reason</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.row_number} className={`border-b border-slate-100 last:border-0 ${STATUS_STYLES[row.status] || ''}`}>
              <td className="px-3 py-2">{row.row_number}</td>
              {columns.map((c) => <td key={c} className="px-3 py-2">{row.data[c] || '—'}</td>)}
              <td className="px-3 py-2 font-medium capitalize">{row.status}</td>
              <td className="px-3 py-2">{row.errors?.join('; ') || '—'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
