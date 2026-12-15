import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import Pagination, { usePagination } from '../components/Pagination';
import { banksApi } from '../api/banksApi';
import { customersApi } from '../api/customersApi';
import { financeApi } from '../api/financeApi';
import { landSalesApi } from '../api/landsApi';
import { ledgerApi } from '../api/ledgerApi';
import { apiErrorMessage } from '../api/client';
import { DATE_RANGE_PRESETS, presetToRange } from '../support/dateRangePresets';

function money(v) {
  return `₹${Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

// referenceKind says which picker (if any) a ledger type needs - null
// means it's always viewed as a full chronological feed with no picker.
// 'customer_optional' (Phase 7's transaction-wise ledger) is like
// 'customer' except a selection is never required - the full feed loads
// by default, and picking a customer narrows it, rather than the picker
// gating whether anything loads at all.
const LEDGER_TYPES = [
  { value: 'transactions', label: 'Finance Ledger (Distribution/Collection)', referenceKind: 'customer_optional' },
  { value: 'customer', label: 'Customer Ledger', referenceKind: 'customer' },
  { value: 'principal', label: 'Principal Ledger', referenceKind: 'finance' },
  { value: 'profit', label: 'Profit Ledger', referenceKind: 'finance' },
  { value: 'collection', label: 'Collection Ledger', referenceKind: null },
  { value: 'bank', label: 'Bank Ledger', referenceKind: 'bank' },
  { value: 'cash', label: 'Cash Ledger', referenceKind: null },
  { value: 'income', label: 'Income Ledger', referenceKind: null },
  { value: 'expense', label: 'Expense Ledger', referenceKind: null },
  { value: 'land_sale', label: 'Land Sale Ledger', referenceKind: 'land_sale' },
];

export default function LedgerPage() {
  const [ledgerType, setLedgerType] = useState('transactions');
  const [referenceOptions, setReferenceOptions] = useState([]);
  const [referenceId, setReferenceId] = useState('');
  const [preset, setPreset] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(25);

  const activeType = LEDGER_TYPES.find((t) => t.value === ledgerType);

  useEffect(() => {
    setReferenceId('');
    setReport(null);
    setPage(1);
    if (!activeType.referenceKind) {
      setReferenceOptions([]);
      fetchLedger(ledgerType, '', dateFrom, dateTo);
      return;
    }
    if (activeType.referenceKind === 'customer_optional') {
      customersApi.search(undefined).then((list) => setReferenceOptions(list.map((c) => ({ value: c.id, label: c.name })))).catch(() => setReferenceOptions([]));
      fetchLedger(ledgerType, '', dateFrom, dateTo);
      return;
    }
    loadReferenceOptions(activeType.referenceKind)
      .then((opts) => {
        setReferenceOptions(opts);
        if (opts.length > 0) {
          setReferenceId(opts[0].value);
          fetchLedger(ledgerType, opts[0].value, dateFrom, dateTo);
        }
      })
      .catch(() => setReferenceOptions([]));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ledgerType]);

  function fetchLedger(typeVal, refVal, fromVal, toVal) {
    setLoading(true);
    setError(null);
    const request = typeVal === 'transactions' ? ledgerApi.transactions(refVal, fromVal, toVal) : ledgerApi.view(typeVal, refVal, fromVal, toVal);
    request
      .then(setReport)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  function loadReferenceOptions(kind) {
    if (kind === 'customer') return customersApi.search(undefined).then((list) => list.map((c) => ({ value: c.id, label: c.name })));
    if (kind === 'bank') return banksApi.list().then((list) => list.map((b) => ({ value: b.id, label: b.account_name })));
    if (kind === 'finance') return financeApi.search(undefined).then((list) => list.map((f) => ({ value: f.id, label: `${f.document_number} · ${f.customer_name}` })));
    if (kind === 'land_sale') return landSalesApi.listAll().then((list) => list.map((s) => ({ value: s.id, label: `${s.land_name} · ${s.buyer_name}` })));
    return Promise.resolve([]);
  }

  function handlePresetChange(value) {
    setPreset(value);
    if (value !== 'custom') {
      const range = presetToRange(value);
      setDateFrom(range.from);
      setDateTo(range.to);
      if (!activeType.referenceKind || activeType.referenceKind === 'customer_optional' || referenceId) {
        fetchLedger(ledgerType, referenceId, range.from, range.to);
      }
    }
  }

  function handleReferenceChange(nextId) {
    setReferenceId(nextId);
    setPage(1);
    if (nextId || activeType.referenceKind === 'customer_optional') {
      fetchLedger(ledgerType, nextId, dateFrom, dateTo);
    } else {
      setReport(null);
    }
  }

  function handleLoad(e) {
    e?.preventDefault();
    if (activeType.referenceKind && activeType.referenceKind !== 'customer_optional' && !referenceId) {
      setError(`Select a ${activeType.label.replace(' Ledger', '').toLowerCase()} first.`);
      return;
    }
    setPage(1);
    fetchLedger(ledgerType, referenceId, dateFrom, dateTo);
  }

  const paged = usePagination(report?.entries ?? [], page, pageSize);

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />
      <main className="flex flex-1 flex-col gap-3 overflow-hidden p-4">
        <form onSubmit={handleLoad} className="shrink-0 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div className="flex flex-wrap items-end gap-3">
            <div className="min-w-[160px]">
              <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Ledger</label>
              <select value={ledgerType} onChange={(e) => setLedgerType(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                {LEDGER_TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
              </select>
            </div>

            {activeType.referenceKind && (
              <div className="min-w-[180px]">
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500 capitalize">
                  {activeType.referenceKind === 'customer_optional' ? 'Customer (optional)' : activeType.referenceKind.replace('_', ' ')}
                </label>
                <select value={referenceId} onChange={(e) => handleReferenceChange(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                  <option value="">{activeType.referenceKind === 'customer_optional' ? 'All customers' : 'Select…'}</option>
                  {referenceOptions.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </select>
              </div>
            )}

            <div className="min-w-[140px]">
              <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Date range</label>
              <select value={preset} onChange={(e) => handlePresetChange(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                {DATE_RANGE_PRESETS.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
              </select>
            </div>

            <div className="flex items-end gap-2">
              <input type="date" value={dateFrom} onChange={(e) => { setDateFrom(e.target.value); setPreset('custom'); }} className="rounded-lg border border-slate-200 px-2 py-1.5 text-xs" />
              <input type="date" value={dateTo} onChange={(e) => { setDateTo(e.target.value); setPreset('custom'); }} className="rounded-lg border border-slate-200 px-2 py-1.5 text-xs" />
            </div>

            <button type="submit" disabled={loading} className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50">
              {loading ? 'Loading…' : 'View Ledger'}
            </button>

            {report && ledgerType !== 'transactions' && (
              <div className="ml-auto flex items-center gap-3 text-xs">
                <span className="rounded-lg bg-slate-100 px-2.5 py-1 font-medium text-slate-700">Debit: <strong>{money(report.total_debit)}</strong></span>
                <span className="rounded-lg bg-emerald-50 px-2.5 py-1 font-medium text-emerald-700">Credit: <strong>{money(report.total_credit)}</strong></span>
                <span className="rounded-lg bg-indigo-50 px-2.5 py-1 font-medium text-indigo-700">Closing: <strong>{money(report.closing_balance)}</strong></span>
              </div>
            )}
          </div>
          {error && <p className="mt-2 text-xs text-rose-600">{error}</p>}
        </form>

        {report && ledgerType === 'transactions' && (
          <TransactionLedgerView report={report} paged={paged} page={page} pageSize={pageSize} setPage={setPage} setPageSize={setPageSize} />
        )}

        {report && ledgerType !== 'transactions' && (
          <div className="flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
            <div className="flex-1 overflow-auto">
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="px-4 py-2.5">Date</th>
                    <th className="px-4 py-2.5">Description</th>
                    <th className="px-4 py-2.5 text-right">Debit</th>
                    <th className="px-4 py-2.5 text-right">Credit</th>
                    <th className="px-4 py-2.5 text-right">Running Balance</th>
                    <th className="px-4 py-2.5">Method</th>
                    <th className="px-4 py-2.5">Narration</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.length === 0 && (
                    <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-400">No ledger entries for this selection.</td></tr>
                  )}
                  {paged.pageItems.map((entry) => (
                    <tr key={entry.id} className="hover:bg-indigo-50/40 transition-colors">
                      <td className="px-4 py-2 text-slate-600">{entry.entry_date}</td>
                      <td className="px-4 py-2 font-medium text-slate-900">{entry.description || '—'}</td>
                      <td className="px-4 py-2 text-right tabular-nums text-slate-600">{Number(entry.debit_amount) > 0 ? money(entry.debit_amount) : '—'}</td>
                      <td className="px-4 py-2 text-right tabular-nums text-emerald-700">{Number(entry.credit_amount) > 0 ? money(entry.credit_amount) : '—'}</td>
                      <td className="px-4 py-2 text-right font-semibold tabular-nums text-slate-900">{money(entry.running_balance)}</td>
                      <td className="px-4 py-2 uppercase text-slate-500">{entry.payment_method || '—'}</td>
                      <td className="px-4 py-2 text-slate-500">{entry.narration || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination
              total={paged.total}
              page={paged.currentPage}
              pageSize={pageSize}
              onPageChange={setPage}
              onPageSizeChange={setPageSize}
            />
          </div>
        )}
      </main>
    </div>
  );
}

/**
 * Phase 7's transaction-wise ledger: a distinct row shape (Distributed/
 * Collection/Profit/Pending/Balance) from the generic debit/credit view
 * above, so it gets its own render branch rather than being squeezed
 * into the same table columns.
 */
function TransactionLedgerView({ report, paged, pageSize, setPage, setPageSize }) {
  const { summary, daily_totals: dailyTotals, customer_summary: customerSummary } = report;

  return (
    <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto">
      <div className="grid shrink-0 grid-cols-2 gap-3 sm:grid-cols-5">
        <SummaryCard label="Total Distributed" value={money(summary.total_distributed)} accent="violet" />
        <SummaryCard label="Total Collected" value={money(summary.total_collected)} accent="emerald" />
        <SummaryCard label="Total Profit" value={money(summary.total_profit)} accent="emerald" />
        <SummaryCard label="Total Pending" value={money(summary.total_pending)} accent="amber" />
        <SummaryCard label="Total Outstanding" value={money(summary.total_outstanding)} accent="rose" />
      </div>

      {customerSummary && (
        <div className="shrink-0 rounded-2xl border border-indigo-200/70 bg-indigo-50/40 p-4 shadow-card">
          <p className="text-sm font-bold text-slate-900">
            {customerSummary.customer_name} <span className="font-normal text-slate-500">· {customerSummary.customer_code}</span>
          </p>
          <div className="mt-2 grid grid-cols-2 gap-3 text-xs sm:grid-cols-5">
            <div><p className="text-slate-400">Distributed</p><p className="font-semibold tabular-nums text-slate-900">{money(customerSummary.total_distributed)}</p></div>
            <div><p className="text-slate-400">Collected</p><p className="font-semibold tabular-nums text-slate-900">{money(customerSummary.total_collected)}</p></div>
            <div><p className="text-slate-400">Profit</p><p className="font-semibold tabular-nums text-slate-900">{money(customerSummary.total_profit)}</p></div>
            <div><p className="text-slate-400">Pending</p><p className="font-semibold tabular-nums text-amber-700">{money(customerSummary.pending_collection)}</p></div>
            <div><p className="text-slate-400">Outstanding</p><p className="font-semibold tabular-nums text-rose-700">{money(customerSummary.outstanding)}</p></div>
          </div>
        </div>
      )}

      <div className="flex min-h-[260px] shrink-0 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
        <div className="overflow-auto">
          <table className="w-full text-left text-xs">
            <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
              <tr>
                <th className="px-3 py-2.5">Date</th>
                <th className="px-3 py-2.5">Transaction ID</th>
                <th className="px-3 py-2.5">Customer</th>
                <th className="px-3 py-2.5">Type</th>
                <th className="px-3 py-2.5 text-right">Distributed</th>
                <th className="px-3 py-2.5 text-right">Collection</th>
                <th className="px-3 py-2.5 text-right">Profit</th>
                <th className="px-3 py-2.5 text-right">Pending</th>
                <th className="px-3 py-2.5">Method</th>
                <th className="px-3 py-2.5">Remarks</th>
                <th className="px-3 py-2.5 text-right">Balance</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {paged.pageItems.length === 0 && (
                <tr><td colSpan={11} className="px-4 py-8 text-center text-slate-400">No transactions for this selection.</td></tr>
              )}
              {paged.pageItems.map((entry, i) => (
                <tr key={i} className="hover:bg-indigo-50/40 transition-colors">
                  <td className="px-3 py-2 text-slate-600">{entry.date}</td>
                  <td className="px-3 py-2 font-mono text-slate-700">{entry.transaction_id}</td>
                  <td className="px-3 py-2 font-medium text-slate-900">{entry.customer_name}</td>
                  <td className={`px-3 py-2 font-semibold ${entry.transaction_type === 'Distribution' ? 'text-violet-700' : 'text-emerald-700'}`}>{entry.transaction_type}</td>
                  <td className="px-3 py-2 text-right tabular-nums text-violet-700">{Number(entry.distributed_amount) > 0 ? money(entry.distributed_amount) : '—'}</td>
                  <td className="px-3 py-2 text-right tabular-nums text-emerald-700">{Number(entry.collection_amount) > 0 ? money(entry.collection_amount) : '—'}</td>
                  <td className="px-3 py-2 text-right tabular-nums text-slate-600">{money(entry.profit_amount)}</td>
                  <td className="px-3 py-2 text-right tabular-nums text-amber-700">{money(entry.pending_amount)}</td>
                  <td className="px-3 py-2 uppercase text-slate-500">{entry.payment_method || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{entry.remarks || '—'}</td>
                  <td className="px-3 py-2 text-right font-semibold tabular-nums text-slate-900">{money(entry.balance)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <Pagination total={paged.total} page={paged.currentPage} pageSize={pageSize} onPageChange={setPage} onPageSizeChange={setPageSize} />
      </div>

      {dailyTotals.length > 0 && (
        <details className="shrink-0 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <summary className="cursor-pointer text-xs font-bold uppercase tracking-wider text-slate-500">Daily Totals ({dailyTotals.length} days)</summary>
          <div className="mt-3 max-h-64 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-3 py-1.5">Date</th>
                  <th className="px-3 py-1.5 text-right">Distributed</th>
                  <th className="px-3 py-1.5 text-right">Collection</th>
                  <th className="px-3 py-1.5 text-right">Profit</th>
                  <th className="px-3 py-1.5 text-right">Net Pending</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {dailyTotals.map((d) => (
                  <tr key={d.date}>
                    <td className="px-3 py-1.5 text-slate-600">{d.date}</td>
                    <td className="px-3 py-1.5 text-right tabular-nums text-violet-700">{money(d.distributed)}</td>
                    <td className="px-3 py-1.5 text-right tabular-nums text-emerald-700">{money(d.collection)}</td>
                    <td className="px-3 py-1.5 text-right tabular-nums text-slate-600">{money(d.profit)}</td>
                    <td className="px-3 py-1.5 text-right tabular-nums text-amber-700">{money(d.pending)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </details>
      )}
    </div>
  );
}

function SummaryCard({ label, value, accent }) {
  const colors = { violet: 'text-violet-700', emerald: 'text-emerald-700', amber: 'text-amber-700', rose: 'text-rose-700' };
  return (
    <div className="rounded-2xl border border-slate-200/80 bg-white px-4 py-3 shadow-card">
      <p className="text-[10px] font-semibold uppercase tracking-wider text-slate-400">{label}</p>
      <p className={`mt-1 text-base font-bold tabular-nums ${colors[accent] || 'text-slate-900'}`}>{value}</p>
    </div>
  );
}
