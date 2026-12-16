import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import { ArrowDownIcon, ArrowUpIcon, EyeIcon, PrinterIcon, TrashIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import ReceiptModal from '../components/ReceiptModal';
import { cashApi } from '../api/cashApi';
import { apiErrorMessage } from '../api/client';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

export default function CashPage() {
  const [status, setStatus] = useState(null);
  const [mode, setMode] = useState('receipt');
  const [typeFilter, setTypeFilter] = useState('all'); // 'all' | 'receipt' | 'payment'
  const [amount, setAmount] = useState('');
  const [narration, setNarration] = useState('');
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [receipt, setReceipt] = useState(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  function load() {
    cashApi.status().then(setStatus).catch((err) => setError(apiErrorMessage(err)));
  }

  useEffect(load, []);

  const filteredTransactions = (status?.transactions ?? []).filter(
    (t) => typeFilter === 'all' || t.transaction_type === typeFilter,
  );
  const paged = usePagination(filteredTransactions, page, pageSize);

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      if (mode === 'receipt') {
        await cashApi.receipt(amount, narration || undefined);
      } else {
        await cashApi.payment(amount, narration || undefined);
      }
      setReceipt({
        title: mode === 'receipt' ? 'Cash Receipt Voucher' : 'Cash Payment Voucher',
        rows: [
          ['Date', new Date().toISOString().slice(0, 10)],
          ['Type', mode.toUpperCase()],
          ['Narration', narration || '—'],
        ],
        totalLabel: 'Amount',
        total: money(amount),
      });
      setAmount('');
      setNarration('');
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Transaction failed.'));
    } finally {
      setSubmitting(false);
    }
  }

  function printRow(t) {
    setReceipt({
      title: t.transaction_type === 'receipt' ? 'Cash Receipt Voucher' : 'Cash Payment Voucher',
      rows: [
        ['Voucher ID', t.id?.slice(0, 8).toUpperCase()],
        ['Date', t.transaction_date],
        ['Type', (t.transaction_type ?? '').toUpperCase()],
        ['Narration', t.narration || '—'],
      ],
      totalLabel: 'Amount',
      total: money(t.amount),
    });
  }

  async function handleDelete(t) {
    if (!window.confirm('Delete this cash transaction?')) return;
    try {
      await cashApi.delete(t.id);
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not delete cash transaction.'));
    }
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 gap-4 overflow-hidden p-4">
        {/* LEFT: Compact non-scrolling Cash Form */}
        <section className="flex w-[340px] shrink-0 flex-col justify-between rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5">
              <p className="text-[11px] font-semibold uppercase tracking-wider text-emerald-700">Cash in Hand</p>
              <p className="mt-1 text-2xl font-bold tabular-nums text-emerald-900">
                {status ? money(status.balance) : '—'}
              </p>
            </div>

            <form id="cash-form" onSubmit={handleSubmit} className="mt-4 space-y-3 text-xs">
              <div>
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Transaction Type</label>
                <div className="mt-1 grid grid-cols-2 gap-2">
                  <button
                    type="button"
                    onClick={() => setMode('receipt')}
                    className={`inline-flex items-center justify-center gap-1 rounded-lg border py-1.5 font-semibold ${mode === 'receipt' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 text-slate-600'}`}
                  >
                    <ArrowDownIcon className="h-3.5 w-3.5" />
                    Receipt
                  </button>
                  <button
                    type="button"
                    onClick={() => setMode('payment')}
                    className={`inline-flex items-center justify-center gap-1 rounded-lg border py-1.5 font-semibold ${mode === 'payment' ? 'border-amber-600 bg-amber-600 text-white' : 'border-slate-200 text-slate-600'}`}
                  >
                    <ArrowUpIcon className="h-3.5 w-3.5" />
                    Payment
                  </button>
                </div>
              </div>

              <div>
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Amount *</label>
                <input
                  value={amount}
                  onChange={(e) => setAmount(e.target.value)}
                  required
                  className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                />
              </div>

              <div>
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Narration (optional)</label>
                <input
                  value={narration}
                  onChange={(e) => setNarration(e.target.value)}
                  className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                />
              </div>
            </form>

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          <button
            type="submit"
            form="cash-form"
            disabled={submitting}
            className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
          >
            {submitting ? 'Saving…' : 'Confirm & Print Voucher'}
          </button>
        </section>

        {/* RIGHT: Scrollable Cash Transactions Table + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3 shrink-0">
            <h1 className="text-sm font-bold text-slate-900">Cash Transactions ({paged.total})</h1>
            <select
              value={typeFilter}
              onChange={(e) => { setTypeFilter(e.target.value); setPage(1); }}
              className="rounded-lg border border-slate-200 px-2.5 py-1 text-xs"
            >
              <option value="all">All Types</option>
              <option value="receipt">Receipts Only</option>
              <option value="payment">Payments Only</option>
            </select>
          </div>

          <div className="flex-1 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-4 py-2.5">Date</th>
                  <th className="px-4 py-2.5">Type</th>
                  <th className="px-4 py-2.5 text-right">Amount</th>
                  <th className="px-4 py-2.5">Narration</th>
                  <th className="px-4 py-2.5 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {paged.pageItems.length === 0 ? (
                  <tr>
                    <td colSpan={5} className="px-4 py-8 text-center text-slate-400">No cash transactions yet.</td>
                  </tr>
                ) : (
                  paged.pageItems.map((t) => (
                    <tr key={t.id} className="hover:bg-indigo-50/40 transition-colors">
                      <td className="px-4 py-2.5 text-slate-600">{t.transaction_date}</td>
                      <td className="px-4 py-2.5">
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold capitalize ${t.transaction_type === 'receipt' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>
                          {t.transaction_type}
                        </span>
                      </td>
                      <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-slate-900">{money(t.amount)}</td>
                      <td className="px-4 py-2.5 text-slate-500">{t.narration || '—'}</td>
                      <td className="px-4 py-2.5 text-right">
                        <div className="flex items-center justify-end gap-1">
                          <button
                            type="button"
                            onClick={() => printRow(t)}
                            title="View / Print Voucher"
                            aria-label="View / Print Voucher"
                            className="rounded-lg border border-slate-200 p-1.5 text-indigo-600 hover:bg-indigo-50"
                          >
                            <EyeIcon className="h-3.5 w-3.5" />
                          </button>
                          <button
                            type="button"
                            onClick={() => printRow(t)}
                            title="Print Voucher"
                            aria-label="Print Voucher"
                            className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
                          >
                            <PrinterIcon className="h-3.5 w-3.5" />
                          </button>
                          <button
                            type="button"
                            onClick={() => handleDelete(t)}
                            title="Delete Transaction"
                            aria-label="Delete Transaction"
                            className="rounded-lg border border-slate-200 p-1.5 text-rose-600 hover:bg-rose-50"
                          >
                            <TrashIcon className="h-3.5 w-3.5" />
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))
                )}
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
        </section>
      </main>

      <ReceiptModal receipt={receipt} onClose={() => setReceipt(null)} />
    </div>
  );
}
