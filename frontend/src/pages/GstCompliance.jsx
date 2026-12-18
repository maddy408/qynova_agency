import { useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  FileJson, Upload, Download, Eye, X, CheckCircle2, ExternalLink,
  FileText, History, ClipboardList, ShieldCheck, Zap, Printer,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { gstApi } from '../api/gst';
import { invoicesApi } from '../api/invoices';
import { customersApi } from '../api/parties';
import { Card } from '../components/Card.jsx';
import { Badge } from '../components/Badge.jsx';
import { Button } from '../components/Button.jsx';
import { Pagination } from '../components/Pagination.jsx';
import { PrintPreviewModal } from '../components/PrintPreviewModal.jsx';
import { usePermission } from '../hooks/usePermission';

const GST_STATUS_VARIANT = { not_generated: 'neutral', generated: 'success', failed: 'danger', cancelled: 'danger' };
const GST_STATUS_LABEL = { not_generated: 'Not Generated', generated: 'Generated', failed: 'Failed', cancelled: 'Cancelled' };
const PAGE_SIZE = 10;

const PORTAL_URL = { einvoice: 'https://einvoice6.gst.gov.in/', ewaybill: 'https://ewaybillgst.gov.in/' };
const PORTAL_LABEL = { einvoice: 'E-Invoice Portal', ewaybill: 'E-Way Bill Portal' };

const UPLOAD_STEPS = [
  'Select the shop and the invoices you want to file.',
  'Validate the invoice information — fix anything flagged before exporting.',
  'Download the official-format JSON file.',
  'Open the relevant GST portal in a new tab.',
  'Log in using the authorized account for this shop.',
  'Upload the JSON file using the official bulk upload option on the portal.',
  'Generate the E-Invoice / E-Way Bill on the portal.',
  'Download the result file the portal gives you.',
  'Come back here and import that result file below.',
];

function HowToUploadPanel({ type }) {
  const [open, setOpen] = useState(false);
  return (
    <div className="rounded-2xl border border-[#D5E3F7] bg-[#F8FAFD] overflow-hidden">
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        className="w-full flex items-center justify-between px-4 py-3 text-xs font-bold text-[#0B1B45]"
      >
        <span className="flex items-center gap-2"><ShieldCheck size={15} className="text-[#2449C6]" /> How to upload to the official GST portal</span>
        <span className="text-slate-400">{open ? '−' : '+'}</span>
      </button>
      {open && (
        <div className="px-4 pb-4 text-xs text-slate-700">
          <ol className="list-decimal pl-5 space-y-1 mb-3">
            {UPLOAD_STEPS.map((s, i) => <li key={i}>{s}</li>)}
          </ol>
          <Button
            variant="secondary"
            size="sm"
            icon={<ExternalLink size={13} />}
            onClick={() => window.open(PORTAL_URL[type], '_blank', 'noopener,noreferrer')}
          >
            Open {PORTAL_LABEL[type]}
          </Button>
          <p className="mt-2 text-[11px] font-medium text-slate-400">
            This never logs in or uploads anything automatically — you sign in and upload yourself, using the account authorized for this shop's GSTIN.
          </p>
        </div>
      )}
    </div>
  );
}

function ErrorsList({ errors }) {
  if (!errors || errors.length === 0) return null;
  return (
    <ul className="mt-1 space-y-0.5 text-[11px] text-rose-600 font-medium">
      {errors.map((e, i) => <li key={i}>• {e}</li>)}
    </ul>
  );
}

function PreviewModal({ invoiceId, type, onClose, onOpenPdf }) {
  const { data, isLoading } = useQuery({
    queryKey: ['gst-preview', type, invoiceId],
    queryFn: () => (type === 'einvoice' ? gstApi.previewEinvoice(invoiceId) : gstApi.previewEwaybill(invoiceId)),
  });
  const isGenerated = Boolean(data?.already_generated);
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs">
      <div className="max-h-[85vh] w-full max-w-2xl overflow-auto rounded-3xl border border-[#D5E3F7] bg-white p-6 shadow-2xl">
        <div className="mb-3 flex items-center justify-between border-b border-[#EAF1FA] pb-3">
          <h3 className="font-bold text-[#0B1B45] flex items-center gap-2">
            <FileJson size={16} className="text-[#2449C6]" />
            {isGenerated
              ? (type === 'einvoice' ? 'E-Invoice Details & JSON' : 'E-Way Bill Details & JSON')
              : 'JSON Preview'}
            {data?.invoice_no && <span className="font-mono text-xs text-slate-500">· {data.invoice_no}</span>}
          </h3>
          <button onClick={onClose} className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600"><X size={18} /></button>
        </div>
        {isLoading && <p className="text-xs font-semibold text-slate-400">Loading…</p>}
        {isGenerated && (
          <div className="mb-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3.5 text-xs text-emerald-900">
            <div className="flex items-start justify-between gap-4">
              <div className="space-y-1 flex-1 min-w-0">
                <p className="font-bold text-emerald-800 flex items-center gap-1.5">
                  <CheckCircle2 size={14} />
                  {type === 'einvoice' ? 'E-Invoice Already Generated' : 'E-Way Bill Already Generated'}
                </p>
                {type === 'einvoice' ? (
                  <>
                    {data.irn && (
                      <p className="break-all"><span className="font-bold">IRN:</span> <span className="font-mono text-[11px]">{data.irn}</span></p>
                    )}
                    {data.ack_no && (
                      <p><span className="font-bold">Ack No:</span> <span className="font-mono">{data.ack_no}</span>{data.ack_date ? ` · ${data.ack_date}` : ''}</p>
                    )}
                  </>
                ) : (
                  <>
                    {data.eway_bill_no && (
                      <p><span className="font-bold">E-Way Bill No:</span> <span className="font-mono font-bold">{data.eway_bill_no}</span></p>
                    )}
                    {data.eway_bill_date && (
                      <p><span className="font-bold">Generated:</span> <span className="font-mono">{data.eway_bill_date}</span></p>
                    )}
                    {data.eway_bill_valid_until && (
                      <p><span className="font-bold">Valid Until:</span> <span className="font-mono">{data.eway_bill_valid_until}</span></p>
                    )}
                  </>
                )}
              </div>
              {type === 'einvoice' && data.einvoice_qr_code && (
                <div className="shrink-0 rounded-lg bg-white p-1.5 border border-emerald-200">
                  <QRCodeSVG value={data.einvoice_qr_code} size={96} level="L" />
                </div>
              )}
            </div>
          </div>
        )}
        {data && !isGenerated && data.errors?.length > 0 && (
          <div className="mb-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5">
            <p className="text-xs font-bold text-rose-700 mb-1">This invoice is not ready to export:</p>
            <ErrorsList errors={data.errors} />
          </div>
        )}
        {data?.json && (
          <pre className="rounded-xl bg-[#0B1B45] text-[#E8C985] text-[11px] p-4 overflow-auto max-h-[55vh] whitespace-pre-wrap">
            {JSON.stringify(data.json, null, 2)}
          </pre>
        )}
        <div className="mt-4 flex justify-end gap-2">
          {onOpenPdf && (
            <Button variant="gold" icon={<Printer size={14} />} onClick={() => { onClose(); onOpenPdf(invoiceId); }}>
              View / Download PDF
            </Button>
          )}
          <Button variant="secondary" onClick={onClose}>Close</Button>
        </div>
      </div>
    </div>
  );
}

function ImportResultModal({ result, type, onClose }) {
  const queryClient = useQueryClient();
  const failedRows = (result.rows || []).filter((r) => r.result !== 'success');
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs">
      <div className="max-h-[85vh] w-full max-w-2xl overflow-auto rounded-3xl border border-[#D5E3F7] bg-white p-6 shadow-2xl">
        <div className="mb-3 flex items-center justify-between border-b border-[#EAF1FA] pb-3">
          <h3 className="font-bold text-[#0B1B45] flex items-center gap-2"><Upload size={16} className="text-[#2449C6]" /> Import Result</h3>
          <button onClick={() => { queryClient.invalidateQueries({ queryKey: ['gst-eligible'] }); onClose(); }} className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600"><X size={18} /></button>
        </div>
        <div className="mb-4 grid grid-cols-4 gap-2 text-center">
          <div className="rounded-xl bg-slate-50 p-2.5"><div className="text-lg font-black text-[#0B1B45]">{result.total}</div><div className="text-[10px] font-bold uppercase text-slate-500">Total</div></div>
          <div className="rounded-xl bg-emerald-50 p-2.5"><div className="text-lg font-black text-emerald-700">{result.success}</div><div className="text-[10px] font-bold uppercase text-emerald-600">Success</div></div>
          <div className="rounded-xl bg-amber-50 p-2.5"><div className="text-lg font-black text-amber-700">{result.duplicate}</div><div className="text-[10px] font-bold uppercase text-amber-600">Duplicate</div></div>
          <div className="rounded-xl bg-rose-50 p-2.5"><div className="text-lg font-black text-rose-700">{result.failed}</div><div className="text-[10px] font-bold uppercase text-rose-600">Failed</div></div>
        </div>
        {failedRows.length > 0 && (
          <div className="mb-3 space-y-2 max-h-72 overflow-y-auto pr-1">
            {failedRows.map((r, i) => (
              <div key={i} className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2.5">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] font-bold text-rose-800">
                  <span>Row {r.row}</span>
                  {r.invoice_no && <span>· {r.invoice_no}</span>}
                  <span className="capitalize">· {r.result.replace('_', ' ')}</span>
                </div>
                <p className="mt-1 text-xs text-rose-700 whitespace-pre-wrap break-words">{r.reason}</p>
              </div>
            ))}
          </div>
        )}
        {result.log_id && (
          <Button variant="secondary" size="sm" icon={<Download size={13} />} onClick={() => gstApi.downloadImportErrorReport(result.log_id)}>
            Download Error Report
          </Button>
        )}
      </div>
    </div>
  );
}

function InvoicePickerTab({ type }) {
  const canManage = usePermission('pos.manage_gst_filing');
  const queryClient = useQueryClient();
  const [filters, setFilters] = useState({ date_from: '', date_to: '', invoice_no: '' });
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState(new Set());
  const [previewId, setPreviewId] = useState(null);
  const [validation, setValidation] = useState(null);
  const [exportSummary, setExportSummary] = useState(null);
  const [actionError, setActionError] = useState('');
  const [apiSuccess, setApiSuccess] = useState('');
  const [generatingId, setGeneratingId] = useState(null);
  const [printInvoiceId, setPrintInvoiceId] = useState(null);
  const [importResult, setImportResult] = useState(null);
  const fileInputRef = useRef(null);

  const statusField = type === 'einvoice' ? 'einvoice_status' : 'eway_bill_status';

  const query = useQuery({
    queryKey: ['gst-eligible', type, filters],
    queryFn: () => gstApi.listEligibleInvoices({ date_from: filters.date_from || undefined, date_to: filters.date_to || undefined, invoice_no: filters.invoice_no || undefined }),
  });
  const customersQuery = useQuery({
    queryKey: ['customers'],
    queryFn: customersApi.list,
    enabled: type === 'einvoice',
  });
  const customerPincodeMap = useMemo(() => {
    const m = new Map();
    (customersQuery.data || []).forEach((c) => m.set(String(c.id), String(c.pincode || '').trim()));
    return m;
  }, [customersQuery.data]);
  const rows = query.data || [];
  const totalPages = Math.max(1, Math.ceil(rows.length / PAGE_SIZE));
  const pageRows = rows.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  const eligibleField = type === 'einvoice' ? 'einvoice_eligible' : 'eway_eligible';

  const toggleOne = (id) => setSelected((prev) => {
    const next = new Set(prev);
    next.has(id) ? next.delete(id) : next.add(id);
    return next;
  });
  const toggleAllOnPage = () => setSelected((prev) => {
    const next = new Set(prev);
    const allSelected = pageRows.every((r) => next.has(r.id));
    pageRows.forEach((r) => (allSelected ? next.delete(r.id) : next.add(r.id)));
    return next;
  });

  const validateMutation = useMutation({
    mutationFn: () => (type === 'einvoice' ? gstApi.validateEinvoice([...selected]) : gstApi.validateEwaybill([...selected])),
    onSuccess: (data) => { setValidation(data); setActionError(''); },
    onError: (err) => setActionError(err?.response?.data?.error || 'Validation failed.'),
  });

  const exportMutation = useMutation({
    mutationFn: () => (type === 'einvoice' ? gstApi.exportEinvoice([...selected]) : gstApi.exportEwaybill([...selected])),
    onSuccess: async (data) => {
      setExportSummary(data.summary);
      setActionError('');
      // The backend only ever returns a 2xx here when at least one invoice
      // actually made it into the file — never download/offer an empty array.
      if (data.log_id) {
        await gstApi.downloadExport(data.log_id, data.file_name);
        queryClient.invalidateQueries({ queryKey: ['gst-export-history'] });
      }
    },
    onError: (err) => {
      // A 422 with a per-invoice summary means "nothing was eligible" —
      // show exactly why for each invoice, not just a generic error string.
      const data = err?.response?.data;
      if (data?.summary) {
        setExportSummary(data.summary);
        setActionError('');
      } else {
        setExportSummary(null);
        setActionError(data?.error || 'Export failed.');
      }
    },
  });

  const importMutation = useMutation({
    mutationFn: (file) => (type === 'einvoice' ? gstApi.importEinvoiceResponse(file) : gstApi.importEwaybillResponse(file)),
    onSuccess: (data) => { setImportResult(data); queryClient.invalidateQueries({ queryKey: ['gst-eligible'] }); queryClient.invalidateQueries({ queryKey: ['gst-import-history'] }); },
    onError: (err) => setActionError(err?.response?.data?.error || 'Import failed — check the file format.'),
  });

  const generateMutation = useMutation({
    mutationFn: (id) => {
      setGeneratingId(id);
      return type === 'einvoice' ? invoicesApi.generateEInvoice(id) : invoicesApi.generateEWayBill(id);
    },
    onSuccess: (res) => {
      setGeneratingId(null);
      setActionError('');
      setApiSuccess(
        type === 'einvoice'
          ? `E-Invoice generated for ${res?.invoice?.invoice_no || 'invoice'}${res?.irn ? ` (IRN: ${res.irn})` : ''}.`
          : `E-Way Bill generated for ${res?.invoice?.invoice_no || 'invoice'}${res?.eway_bill_no ? ` (EWB #: ${res.eway_bill_no})` : ''}.`
      );
      queryClient.invalidateQueries({ queryKey: ['gst-eligible'] });
      queryClient.invalidateQueries({ queryKey: ['gst-preview'] });
      queryClient.invalidateQueries({ queryKey: ['invoices'] });
    },
    onError: (err) => {
      setGeneratingId(null);
      setApiSuccess('');
      setActionError(err?.response?.data?.error || 'API generation failed.');
    },
  });

  return (
    <div className="space-y-4">
      <HowToUploadPanel type={type} />

      <Card>
        <div className="flex flex-wrap items-center gap-2.5 p-4 border-b border-[#EAF1FA] bg-gradient-to-r from-[#F5F8FF] to-white">
          <input type="date" value={filters.date_from} onChange={(e) => { setFilters((f) => ({ ...f, date_from: e.target.value })); setPage(1); }} className="rounded-xl border border-[#D5E3F7] bg-white px-3 py-2 text-xs font-semibold" />
          <input type="date" value={filters.date_to} onChange={(e) => { setFilters((f) => ({ ...f, date_to: e.target.value })); setPage(1); }} className="rounded-xl border border-[#D5E3F7] bg-white px-3 py-2 text-xs font-semibold" />
          <input placeholder="Search invoice #" value={filters.invoice_no} onChange={(e) => { setFilters((f) => ({ ...f, invoice_no: e.target.value })); setPage(1); }} className="rounded-xl border border-[#D5E3F7] bg-white px-3 py-2 text-xs font-semibold flex-1 min-w-[160px]" />
          <span className="text-xs font-bold text-slate-500 ml-auto">{selected.size} selected</span>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-[#D5E3F7] bg-[#F1F5F9] font-bold uppercase tracking-wider text-slate-700">
                <th className="px-3 py-2.5"><input type="checkbox" onChange={toggleAllOnPage} checked={pageRows.length > 0 && pageRows.every((r) => selected.has(r.id))} /></th>
                <th className="px-3 py-2.5">Invoice #</th>
                <th className="px-3 py-2.5">Date</th>
                <th className="px-3 py-2.5">Shop</th>
                <th className="px-3 py-2.5">Seller GSTIN</th>
                <th className="px-3 py-2.5">Customer</th>
                <th className="px-3 py-2.5 text-right">Total</th>
                <th className="px-3 py-2.5">Status</th>
                <th className="px-3 py-2.5 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[#EAF1FA]">
              {pageRows.map((r) => (
                <tr key={r.id} className="hover:bg-[#F8FAFD]">
                  <td className="px-3 py-2"><input type="checkbox" checked={selected.has(r.id)} onChange={() => toggleOne(r.id)} /></td>
                  <td className="px-3 py-2 font-mono font-bold text-[#0B1B45]">{r.invoice_no}</td>
                  <td className="px-3 py-2 font-mono">{r.invoice_date}</td>
                  <td className="px-3 py-2">{r.shop_name}</td>
                  <td className="px-3 py-2 font-mono">{r.seller_gstin || '-'}</td>
                  <td className="px-3 py-2">{r.customer_name || 'Walk-in'}</td>
                  <td className="px-3 py-2 text-right font-bold">₹{r.grand_total}</td>
                  <td className="px-3 py-2">
                    <Badge variant={GST_STATUS_VARIANT[r[statusField]]}>{GST_STATUS_LABEL[r[statusField]]}</Badge>
                    {!r[eligibleField] && r[statusField] === 'not_generated' && <span className="ml-1 text-amber-600" title="Not eligible yet">⚠</span>}
                  </td>
                  <td className="px-3 py-2 text-right">
                    <div className="inline-flex items-center justify-end gap-1.5">
                      {canManage && r[statusField] !== 'generated' && r[statusField] !== 'cancelled' && (
                        <button
                          type="button"
                          disabled={generateMutation.isPending && generatingId === r.id}
                          onClick={() => {
                            if (type === 'einvoice') {
                              const rawPin = r.customer_pincode ?? (r.customer_id ? customerPincodeMap.get(String(r.customer_id)) : '');
                              if (!r.customer_id || (customersQuery.isSuccess && !/^\d{6}$/.test(String(rawPin || '').trim()))) {
                                setActionError('Customer Pincode is required for E-Invoice generation. Please update the customer details.');
                                return;
                              }
                            }
                            generateMutation.mutate(r.id);
                          }}
                          title={type === 'einvoice' ? 'Generate E-Invoice via API' : 'Generate E-Way Bill via API'}
                          className="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2 py-1 text-[11px] font-bold text-emerald-700 hover:bg-emerald-100 disabled:opacity-50"
                        >
                          <Zap size={11} />
                          {generateMutation.isPending && generatingId === r.id ? 'Generating…' : 'Generate API'}
                        </button>
                      )}
                      <button
                        type="button"
                        onClick={() => setPreviewId(r.id)}
                        title={r[statusField] === 'generated' ? 'View Details & JSON' : 'Preview JSON'}
                        className="rounded-lg border border-[#D5E3F7] bg-white p-1.5 text-slate-600 hover:bg-[#EDF5FF] hover:text-[#2449C6]"
                      >
                        <Eye size={13} />
                      </button>
                      <button
                        type="button"
                        onClick={() => setPrintInvoiceId(r.id)}
                        title="View / Download Tax Invoice PDF"
                        className="inline-flex items-center gap-1 rounded-lg border border-[#D5E3F7] bg-white px-2 py-1 text-[11px] font-bold text-[#0B1B45] hover:bg-[#EDF5FF] hover:text-[#2449C6]"
                      >
                        <Printer size={12} /> PDF
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
              {pageRows.length === 0 && (
                <tr><td colSpan={9} className="px-4 py-8 text-center text-slate-400 font-semibold">No eligible invoices found for these filters.</td></tr>
              )}
            </tbody>
          </table>
        </div>
        <Pagination page={page} total={rows.length} limit={PAGE_SIZE} onPageChange={setPage} label="invoices" />
      </Card>

      {canManage && (
        <Card className="p-4">
          <div className="flex flex-wrap items-center gap-2.5">
            <Button variant="secondary" size="sm" disabled={selected.size === 0 || validateMutation.isPending} onClick={() => validateMutation.mutate()}>
              {validateMutation.isPending ? 'Validating…' : `Validate Selected (${selected.size})`}
            </Button>
            <Button size="sm" disabled={selected.size === 0 || exportMutation.isPending} onClick={() => exportMutation.mutate()}>
              {exportMutation.isPending ? 'Exporting…' : 'Export Individual / Bulk JSON'}
            </Button>
            <div className="ml-auto flex items-center gap-2">
              <input ref={fileInputRef} type="file" accept=".json,.xlsx,.csv" className="hidden" onChange={(e) => { const f = e.target.files?.[0]; if (f) importMutation.mutate(f); e.target.value = ''; }} />
              <Button variant="gold" size="sm" icon={<Upload size={13} />} disabled={importMutation.isPending} onClick={() => fileInputRef.current?.click()}>
                {importMutation.isPending ? 'Importing…' : 'Import Response File'}
              </Button>
            </div>
          </div>

          {apiSuccess && <p className="mt-3 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-xl px-3 py-2">{apiSuccess}</p>}
          {actionError && <p className="mt-3 text-xs font-semibold text-rose-600 bg-rose-50 border border-rose-200 rounded-xl px-3 py-2">{actionError}</p>}

          {validation && (
            <div className="mt-3 rounded-xl border border-[#D5E3F7] bg-[#F8FAFD] p-3">
              <p className="text-xs font-bold text-[#0B1B45] mb-1.5">
                {validation.valid_count} ready to export · {validation.invalid_count} need fixes
              </p>
              {validation.per_invoice.filter((p) => p.errors.length > 0).map((p) => (
                <div key={p.invoice_id} className="mb-1.5">
                  <span className="text-xs font-bold text-slate-700">{p.invoice_no || `#${p.invoice_id}`}</span>
                  <ErrorsList errors={p.errors} />
                </div>
              ))}
            </div>
          )}

          {exportSummary && exportSummary.success_count > 0 && (
            <div className="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3 flex items-center gap-2 text-xs font-bold text-emerald-800">
              <CheckCircle2 size={15} /> Exported {exportSummary.success_count} of {exportSummary.invoice_count} invoices ({exportSummary.export_status}). File downloaded.
            </div>
          )}
          {exportSummary && exportSummary.success_count === 0 && (
            <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3">
              <p className="text-xs font-bold text-rose-800 mb-1.5">
                Nothing was eligible to export — no file was created. Fix these and try again:
              </p>
              {exportSummary.per_invoice.filter((p) => p.errors?.length > 0).map((p) => (
                <div key={p.invoice_id} className="mb-1.5">
                  <span className="text-xs font-bold text-rose-900">{p.invoice_no || `#${p.invoice_id}`}</span>
                  <ErrorsList errors={p.errors} />
                </div>
              ))}
            </div>
          )}
        </Card>
      )}

      {previewId && <PreviewModal invoiceId={previewId} type={type} onClose={() => setPreviewId(null)} onOpenPdf={(id) => setPrintInvoiceId(id)} />}
      {printInvoiceId && <PrintPreviewModal invoiceId={printInvoiceId} onClose={() => setPrintInvoiceId(null)} />}
      {importResult && <ImportResultModal result={importResult} type={type} onClose={() => setImportResult(null)} />}
    </div>
  );
}

function HistoryTab({ kind }) {
  const isExport = kind === 'export';
  const query = useQuery({
    queryKey: [isExport ? 'gst-export-history' : 'gst-import-history'],
    queryFn: () => (isExport ? gstApi.listExports() : gstApi.listImports()),
  });
  const rows = query.data || [];

  return (
    <Card>
      <div className="overflow-x-auto">
        <table className="w-full text-left text-xs">
          <thead>
            <tr className="border-b border-[#D5E3F7] bg-[#F1F5F9] font-bold uppercase tracking-wider text-slate-700">
              <th className="px-3 py-2.5">Date</th>
              <th className="px-3 py-2.5">Type</th>
              <th className="px-3 py-2.5">File</th>
              <th className="px-3 py-2.5 text-right">{isExport ? 'Invoices' : 'Records'}</th>
              <th className="px-3 py-2.5 text-right">Success</th>
              <th className="px-3 py-2.5 text-right">Failed</th>
              {!isExport && <th className="px-3 py-2.5 text-right">Duplicate</th>}
              <th className="px-3 py-2.5">Status</th>
              <th className="px-3 py-2.5">By</th>
              <th className="px-3 py-2.5 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-[#EAF1FA]">
            {rows.map((r) => (
              <tr key={r.id} className="hover:bg-[#F8FAFD]">
                <td className="px-3 py-2 font-mono">{r.created_at}</td>
                <td className="px-3 py-2 capitalize">{(r.export_type || r.import_type || '').replace('einvoice', 'E-Invoice').replace('ewaybill', 'E-Way Bill')}</td>
                <td className="px-3 py-2 font-mono truncate max-w-[220px]" title={r.file_name}>{r.file_name}</td>
                <td className="px-3 py-2 text-right">{r.invoice_count ?? r.total_records}</td>
                <td className="px-3 py-2 text-right text-emerald-600 font-bold">{r.success_count}</td>
                <td className="px-3 py-2 text-right text-rose-600 font-bold">{r.failed_count}</td>
                {!isExport && <td className="px-3 py-2 text-right text-amber-600 font-bold">{r.duplicate_count}</td>}
                <td className="px-3 py-2 capitalize">
                  <Badge variant={r.export_status === 'success' || r.import_status === 'success' ? 'success' : (r.export_status === 'failed' || r.import_status === 'failed' ? 'danger' : 'warning')}>
                    {r.export_status || r.import_status}
                  </Badge>
                </td>
                <td className="px-3 py-2">{r.created_by_name}</td>
                <td className="px-3 py-2 text-right">
                  {isExport ? (
                    <button onClick={() => gstApi.downloadExport(r.id, r.file_name)} className="rounded-lg border border-[#D5E3F7] bg-white p-1.5 text-slate-600 hover:bg-[#EDF5FF] hover:text-[#2449C6]"><Download size={13} /></button>
                  ) : (
                    r.failed_count > 0 && <button onClick={() => gstApi.downloadImportErrorReport(r.id)} className="rounded-lg border border-[#D5E3F7] bg-white p-1.5 text-slate-600 hover:bg-[#EDF5FF] hover:text-[#2449C6]"><Download size={13} /></button>
                  )}
                </td>
              </tr>
            ))}
            {rows.length === 0 && (
              <tr><td colSpan={10} className="px-4 py-8 text-center text-slate-400 font-semibold">No history yet.</td></tr>
            )}
          </tbody>
        </table>
      </div>
    </Card>
  );
}

const TABS = [
  { key: 'einvoice', label: 'E-Invoice Management', icon: FileJson },
  { key: 'ewaybill', label: 'E-Way Bill Management', icon: FileText },
  { key: 'export_history', label: 'JSON Export History', icon: ClipboardList },
  { key: 'import_history', label: 'Response Import History', icon: History },
];

export function GstCompliance() {
  const [tab, setTab] = useState('einvoice');

  return (
    <div className="space-y-6">
      <div className="border-b border-[#D5E3F7] pb-4">
        <h1 className="text-2xl font-black tracking-tight text-[#0B1B45] flex items-center gap-3">
          <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-[#0B1B45] to-[#2449C6] text-white shadow-xs">
            <ShieldCheck className="w-5 h-5" />
          </span>
          GST Compliance
        </h1>
        <p className="text-xs font-semibold text-slate-500 mt-1">
          Export invoices to the official E-Invoice / E-Way Bill JSON format, upload them on the government portal yourself, then import the result back here.
        </p>
      </div>

      <div className="flex flex-wrap gap-2">
        {TABS.map((t) => {
          const Icon = t.icon;
          return (
            <button
              key={t.key}
              onClick={() => setTab(t.key)}
              className={`flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-bold transition ${
                tab === t.key ? 'bg-gradient-to-r from-[#0B1B45] to-[#2449C6] text-white shadow-xs' : 'bg-white text-[#0B1B45] border border-[#D5E3F7] hover:bg-[#F5F8FF]'
              }`}
            >
              <Icon size={14} /> {t.label}
            </button>
          );
        })}
      </div>

      {tab === 'einvoice' && <InvoicePickerTab type="einvoice" />}
      {tab === 'ewaybill' && <InvoicePickerTab type="ewaybill" />}
      {tab === 'export_history' && <HistoryTab kind="export" />}
      {tab === 'import_history' && <HistoryTab kind="import" />}
    </div>
  );
}
