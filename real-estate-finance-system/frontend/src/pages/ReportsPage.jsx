import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { DownloadIcon, PrinterIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import ReceiptModal from '../components/ReceiptModal';
import { customersApi } from '../api/customersApi';
import { reportsApi } from '../api/reportsApi';
import { apiErrorMessage } from '../api/client';
import { DATE_RANGE_PRESETS, presetToRange } from '../support/dateRangePresets';

const CATEGORIES = {
  finance: {
    label: 'Finance Reports',
    types: {
      principal: 'Principal Report',
      profit: 'Profit Report',
      principal_outstanding: 'Principal Outstanding',
      profit_outstanding: 'Profit Outstanding',
      total_outstanding: 'Total Outstanding',
      customer_finance: 'Customer Finance Report',
      document_wise: 'Document-wise Report',
      overdue: 'Overdue Loans',
      daily_summary: 'Daily Summary (Grand Total)',
    },
  },
  collections: {
    label: 'Collection Reports',
    types: {
      daily: 'Daily Collection',
      monthly: 'Monthly Collection',
      date_wise: 'Date-wise Collection',
      customer_wise: 'Customer-wise Collection',
      staff_wise: 'Staff-wise Collection',
    },
  },
  accounts: {
    label: 'Account Reports',
    types: {
      bank: 'Bank Report',
      cash: 'Cash Report',
      income: 'Income Report',
      expense: 'Expense Report',
      profit_loss: 'Profit and Loss',
    },
  },
  land: {
    label: 'Land Reports',
    types: {
      available: 'Available Land',
      sold: 'Sold Land',
      buyer: 'Buyer Report',
      seller: 'Seller Report',
      rate_comparison: 'Rate Comparison',
      purchase_vs_sale: 'Purchase vs Sale',
      land_profit: 'Land Profit',
    },
  },
};

function money(v) {
  const n = Number(v);
  if (Number.isNaN(n)) return v;

  return `₹${n.toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

function isMoneyColumn(header) {
  // collection(?!s) deliberately matches the new daily_summary "Collection"
  // money column but NOT the existing "Collections" header elsewhere in
  // Reports, which is a row COUNT, not an amount.
  return /amount|principal|profit|collected|collection(?!s)|outstanding|balance|value|rate|revenue|expense|income|net|cost|advance|distributed|pending/i.test(header)
    && !/date|number|type|method|mobile|contact/i.test(header);
}

// Customer/payment-method filtering only applies to categories whose
// underlying tables actually carry those columns (finance_documents,
// collections) - land and account reports don't have a customer_id or
// payment_method dimension to filter by.
const FILTERABLE_CATEGORIES = ['finance', 'collections'];
const PAYMENT_METHODS = ['cash', 'bank', 'upi', 'cheque'];

export default function ReportsPage() {
  const [category, setCategory] = useState('finance');
  const [type, setType] = useState(Object.keys(CATEGORIES.finance.types)[0]);
  const [preset, setPreset] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [customerId, setCustomerId] = useState('');
  const [customers, setCustomers] = useState([]);
  const [paymentMethod, setPaymentMethod] = useState('');
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const [selectedRows, setSelectedRows] = useState([]);
  const [receipt, setReceipt] = useState(null);

  useEffect(() => {
    customersApi.search(undefined).then(setCustomers).catch(() => {});
  }, []);

  useEffect(() => {
    setLoading(true);
    setError(null);
    reportsApi
      .run(category, type, dateFrom, dateTo, customerId, paymentMethod)
      .then(setReport)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }, [category, type, dateFrom, dateTo, customerId, paymentMethod]);

  function handleCategoryChange(nextCategory) {
    setCategory(nextCategory);
    setType(Object.keys(CATEGORIES[nextCategory].types)[0]);
    setReport(null);
    if (!FILTERABLE_CATEGORIES.includes(nextCategory)) {
      setCustomerId('');
      setPaymentMethod('');
    }
  }

  function handlePresetChange(value) {
    setPreset(value);
    if (value !== 'custom') {
      const range = presetToRange(value);
      setDateFrom(range.from);
      setDateTo(range.to);
    }
  }

  function handleRun(e) {
    e?.preventDefault();
    setLoading(true);
    setError(null);
    reportsApi
      .run(category, type, dateFrom, dateTo, customerId, paymentMethod)
      .then(setReport)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  async function handleExport() {
    setError(null);
    try {
      const blob = await reportsApi.export(category, type, dateFrom, dateTo, customerId, paymentMethod);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `RealEstate_${category}_${type}_report.xlsx`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    } catch (err) {
      setError(apiErrorMessage(err, 'Export failed.'));
    }
  }

  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(25);

  // daily_summary bakes a Grand Total row as the LAST row of the table
  // (Part 8's explicit requirement - a grand total visible in the table
  // itself, not just the summary panel). That row must stay visible on
  // every page, not get paginated away or silently relocated - so it's
  // pulled out and pinned in its own <tfoot>, and only the day rows
  // above it are paginated.
  const isGrandTotalReport = type === 'daily_summary';
  const grandTotalRow = isGrandTotalReport && report?.rows?.length ? report.rows[report.rows.length - 1] : null;
  const dataRows = isGrandTotalReport && report?.rows?.length ? report.rows.slice(0, -1) : (report?.rows ?? []);
  const paged = usePagination(dataRows, page, pageSize);

  function toggleRow(globalIdx) {
    setSelectedRows((prev) =>
      prev.includes(globalIdx) ? prev.filter((i) => i !== globalIdx) : [...prev, globalIdx],
    );
  }

  function toggleAllCurrentPage() {
    const startIdx = (paged.currentPage - 1) * pageSize;
    const pageIndices = paged.pageItems.map((_, idx) => startIdx + idx);
    const allSelected = pageIndices.length > 0 && pageIndices.every((i) => selectedRows.includes(i));
    if (allSelected) {
      setSelectedRows((prev) => prev.filter((i) => !pageIndices.includes(i)));
    } else {
      setSelectedRows((prev) => Array.from(new Set([...prev, ...pageIndices])));
    }
  }

  const selectedTotals =
    report && selectedRows.length > 0
      ? report.headers
          .map((h, colIdx) => {
            if (!isMoneyColumn(h)) return null;
            const sum = selectedRows.reduce((acc, rowIdx) => {
              const val = Number(dataRows[rowIdx]?.[colIdx] ?? 0);
              return acc + (Number.isNaN(val) ? 0 : val);
            }, 0);
            return { header: h, total: sum };
          })
          .filter(Boolean)
      : [];

  function printSingleRow(row) {
    if (!report) return;
    setReceipt({
      title: `${CATEGORIES[category].types[type]} Receipt`,
      rows: report.headers.map((h, j) => [h, isMoneyColumn(h) ? money(row[j]) : (row[j] ?? '—')]),
    });
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb] print:h-auto print:overflow-visible">
      <div className="print:hidden">
        <AppHeader />
      </div>
      <main className="flex flex-1 flex-col gap-3 overflow-hidden p-4 print:overflow-visible">
        <div className="print:hidden flex flex-wrap items-center justify-between gap-2 shrink-0">
          <div className="flex gap-1 border-b border-slate-200">
            {Object.entries(CATEGORIES).map(([key, cat]) => (
              <button
                key={key}
                onClick={() => { handleCategoryChange(key); setPage(1); }}
                className={`rounded-t-lg px-3 py-1.5 text-xs font-semibold transition-colors ${category === key ? 'border-b-2 border-indigo-600 text-indigo-700 bg-white' : 'text-slate-500 hover:text-slate-700'}`}
              >
                {cat.label}
              </button>
            ))}
          </div>
          {category === 'accounts' && (
            <Link to="/ledger" className="text-xs font-semibold text-indigo-600 hover:underline">Open Consolidated Ledger &rarr;</Link>
          )}
        </div>

        <form onSubmit={handleRun} className="print:hidden shrink-0 rounded-2xl border border-slate-200/80 bg-white p-3.5 shadow-card">
          <div className="flex flex-wrap items-end gap-2.5">
            <div className="min-w-[180px] flex-1">
              <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Report</label>
              <select value={type} onChange={(e) => setType(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                {Object.entries(CATEGORIES[category].types).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
              </select>
            </div>
            <div className="min-w-[140px]">
              <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Date Range</label>
              <select value={preset} onChange={(e) => handlePresetChange(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                {DATE_RANGE_PRESETS.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
              </select>
            </div>
            <div className="flex items-end gap-2">
              <input type="date" value={dateFrom} onChange={(e) => { setDateFrom(e.target.value); setPreset('custom'); }} className="rounded-lg border border-slate-200 px-2 py-1.5 text-xs" />
              <input type="date" value={dateTo} onChange={(e) => { setDateTo(e.target.value); setPreset('custom'); }} className="rounded-lg border border-slate-200 px-2 py-1.5 text-xs" />
            </div>
            {FILTERABLE_CATEGORIES.includes(category) && (
              <>
                <div className="min-w-[160px]">
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Customer (optional)</label>
                  <select value={customerId} onChange={(e) => setCustomerId(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                    <option value="">All customers</option>
                    {customers.map((c) => <option key={c.id} value={c.id}>{c.name} ({c.customer_code})</option>)}
                  </select>
                </div>
                <div className="min-w-[120px]">
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Payment Method</label>
                  <select value={paymentMethod} onChange={(e) => setPaymentMethod(e.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                    <option value="">All methods</option>
                    {PAYMENT_METHODS.map((m) => <option key={m} value={m}>{m}</option>)}
                  </select>
                </div>
              </>
            )}
            <button type="submit" disabled={loading} className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50">
              {loading ? 'Loading…' : 'View Report'}
            </button>
            <button type="button" onClick={handleExport} disabled={!report} title="Export Excel" className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40">
              <DownloadIcon className="h-3.5 w-3.5" />
              Excel
            </button>
            <button type="button" onClick={() => window.print()} disabled={!report} title="Print / PDF" className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40">
              <PrinterIcon className="h-3.5 w-3.5" />
              Print
            </button>
          </div>
          {error && <p className="mt-2 text-xs text-rose-600">{error}</p>}
        </form>

        {report && (
          <div className="flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card print:overflow-visible print:border-0 print:shadow-none">
            <h2 className="hidden p-3 text-base font-semibold text-slate-900 print:block">
              {CATEGORIES[category].types[type]} ({dateFrom || 'All'} to {dateTo || 'All'})
            </h2>

            {report.summary && (
              <div className="grid grid-cols-3 gap-3 border-b border-slate-200 bg-slate-50/50 p-3 shrink-0">
                {Object.entries(report.summary).map(([key, value]) => (
                  <div key={key} className="rounded-xl border border-slate-200/80 bg-white px-3 py-2">
                    <p className="text-[10px] font-semibold uppercase tracking-wider text-slate-400">{key.replace(/_/g, ' ')}</p>
                    <p className="mt-0.5 text-sm font-bold tabular-nums text-slate-900">{money(value)}</p>
                  </div>
                ))}
              </div>
            )}

            {selectedTotals.length > 0 && (
              <div className="print:hidden flex flex-wrap items-center justify-between gap-2 border-b border-indigo-200 bg-indigo-50 px-4 py-2 text-xs">
                <div className="flex flex-wrap items-center gap-3">
                  <span className="font-bold text-indigo-800">{selectedRows.length} row(s) selected:</span>
                  {selectedTotals.map((t) => (
                    <span key={t.header} className="rounded-lg bg-white px-2.5 py-1 font-semibold text-slate-800 shadow-sm tabular-nums">
                      {t.header}: <strong className="text-indigo-700">{money(t.total)}</strong>
                    </span>
                  ))}
                </div>
                <button
                  type="button"
                  onClick={() => setSelectedRows([])}
                  className="text-[11px] font-semibold text-indigo-700 hover:underline"
                >
                  Clear Selection
                </button>
              </div>
            )}

            <div className="flex-1 overflow-auto print:overflow-visible">
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="print:hidden w-8 px-3 py-2.5">
                      <input
                        type="checkbox"
                        onChange={toggleAllCurrentPage}
                        checked={
                          paged.pageItems.length > 0 &&
                          paged.pageItems.every((_, idx) => selectedRows.includes((paged.currentPage - 1) * pageSize + idx))
                        }
                        className="rounded border-slate-300 text-indigo-600"
                      />
                    </th>
                    {report.headers.map((h) => <th key={h} className="px-4 py-2.5">{h}</th>)}
                    <th className="print:hidden px-3 py-2.5 text-right">Print</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.length === 0 && (
                    <tr><td colSpan={report.headers.length + 2} className="px-4 py-8 text-center text-slate-400">No data for this selection.</td></tr>
                  )}
                  {paged.pageItems.map((row, i) => {
                    const globalIdx = (paged.currentPage - 1) * pageSize + i;
                    const isChecked = selectedRows.includes(globalIdx);
                    return (
                      <tr key={globalIdx} className={`hover:bg-indigo-50/40 transition-colors ${isChecked ? 'bg-indigo-50/70' : ''}`}>
                        <td className="print:hidden px-3 py-2">
                          <input
                            type="checkbox"
                            checked={isChecked}
                            onChange={() => toggleRow(globalIdx)}
                            className="rounded border-slate-300 text-indigo-600"
                          />
                        </td>
                        {row.map((cell, j) => (
                          <td key={j} className="px-4 py-2 text-slate-700 tabular-nums">
                            {isMoneyColumn(report.headers[j]) ? money(cell) : (cell ?? '—')}
                          </td>
                        ))}
                        <td className="print:hidden px-3 py-2 text-right">
                          <button
                            type="button"
                            onClick={() => printSingleRow(row)}
                            title="Print Row Receipt"
                            className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
                          >
                            <PrinterIcon className="h-3.5 w-3.5" />
                          </button>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
                {grandTotalRow && (
                  <tfoot className="sticky bottom-0 border-t-2 border-slate-300 bg-slate-100">
                    <tr>
                      <td className="print:hidden" />
                      {grandTotalRow.map((cell, j) => (
                        <td key={j} className="px-4 py-2.5 font-bold text-slate-900 tabular-nums">
                          {isMoneyColumn(report.headers[j]) ? money(cell) : cell}
                        </td>
                      ))}
                      <td className="print:hidden" />
                    </tr>
                  </tfoot>
                )}
              </table>
            </div>

            <div className="print:hidden">
              <Pagination
                total={paged.total}
                page={paged.currentPage}
                pageSize={pageSize}
                onPageChange={setPage}
                onPageSizeChange={setPageSize}
              />
            </div>
          </div>
        )}
      </main>
      <ReceiptModal receipt={receipt} onClose={() => setReceipt(null)} />
    </div>
  );
}
