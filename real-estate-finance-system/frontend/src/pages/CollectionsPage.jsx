import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { CashIcon, EyeIcon, PrinterIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import ReceiptModal from '../components/ReceiptModal';
import { banksApi } from '../api/banksApi';
import { apiErrorMessage } from '../api/client';
import { collectionsApi, financeApi } from '../api/financeApi';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

function computeDailyDue(doc) {
  const principal = Number(doc.principal_amount || 0);
  const profit = Number(doc.profit_amount || 0);
  const totalPayable = principal + profit;
  const outstanding = Number(doc.total_outstanding ?? Math.max(0, totalPayable - Number(doc.principal_collected || 0) - Number(doc.profit_collected || 0)));

  if (outstanding <= 0) return 0;

  let totalDays = 30;
  if (doc.start_date && doc.due_date) {
    const start = new Date(doc.start_date);
    const due = new Date(doc.due_date);
    totalDays = Math.max(1, Math.round((due - start) / 86400000));
  }

  if (doc.profit_type === 'daily') {
    return (principal / totalDays) + profit;
  }
  if (doc.profit_type === 'monthly') {
    return (principal / totalDays) + (profit / 30);
  }

  return totalPayable / totalDays;
}

const TODAY = new Date().toISOString().slice(0, 10);

export default function CollectionsPage() {
  const [tab, setTab] = useState('loans'); // 'loans' | 'recent'
  const [loans, setLoans] = useState([]);
  const [recent, setRecent] = useState([]);
  const [banks, setBanks] = useState([]);
  const [query, setQuery] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [selectedLoan, setSelectedLoan] = useState(null);
  const [receipt, setReceipt] = useState(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [submitting, setSubmitting] = useState(false);

  const [form, setForm] = useState({
    collection_date: TODAY,
    principal_collected: '',
    profit_collected: '0',
    payment_method: 'cash',
    bank_account_id: '',
    narration: '',
  });

  function loadAll(searchQuery) {
    setLoading(true);
    Promise.all([
      financeApi.search(searchQuery),
      collectionsApi.listRecent(),
      banksApi.list(),
    ])
      .then(([loanRows, recentRows, bankRows]) => {
        setLoans(loanRows);
        setRecent(recentRows);
        setBanks(bankRows);
        if (!selectedLoan && loanRows.length > 0) {
          const firstOpen = loanRows.find((l) => Number(l.total_outstanding) > 0) || loanRows[0];
          selectForCollect(firstOpen);
        }
      })
      .catch((err) => setError(apiErrorMessage(err, 'Could not load collections data.')))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    loadAll(undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function selectForCollect(loan) {
    setSelectedLoan(loan);
    const daily = computeDailyDue(loan);
    const maxP = Number(loan.principal_outstanding ?? loan.principal_amount ?? 0);
    const suggested = Math.min(maxP, Math.round(daily));
    setForm((f) => ({
      ...f,
      principal_collected: suggested > 0 ? String(suggested) : '',
      profit_collected: '0',
      narration: `Collection for ${loan.document_number}`,
    }));
  }

  const filteredLoans = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return loans;
    return loans.filter((l) =>
      [l.document_number, l.customer_code, l.customer_name, l.customer_mobile]
        .filter(Boolean)
        .some((v) => String(v).toLowerCase().includes(q)),
    );
  }, [loans, query]);

  const filteredRecent = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return recent;
    return recent.filter((c) =>
      [c.document_number, c.customer_name, c.payment_method, c.narration]
        .filter(Boolean)
        .some((v) => String(v).toLowerCase().includes(q)),
    );
  }, [recent, query]);

  const activeList = tab === 'loans' ? filteredLoans : filteredRecent;
  const paged = usePagination(activeList, page, pageSize);

  function handleSearch(e) {
    e.preventDefault();
    setPage(1);
    loadAll(query.trim() || undefined);
  }

  async function handleCollect(e) {
    e.preventDefault();
    if (!selectedLoan) return;
    setSubmitting(true);
    setError(null);
    try {
      const res = await collectionsApi.record({
        finance_document_id: selectedLoan.id,
        collection_date: form.collection_date,
        principal_collected: form.principal_collected || '0',
        profit_collected: form.profit_collected || '0',
        payment_method: form.payment_method,
        bank_account_id: form.payment_method === 'bank' ? form.bank_account_id : null,
        narration: form.narration || null,
      });

      const totalAmt = Number(form.principal_collected || 0) + Number(form.profit_collected || 0);
      setReceipt({
        title: 'Collection Receipt',
        rows: [
          ['Receipt ID', res.collection_id?.slice(0, 8).toUpperCase() ?? 'COL'],
          ['Date', form.collection_date],
          ['Loan No', selectedLoan.document_number],
          ['Customer ID', selectedLoan.customer_code ?? '—'],
          ['Customer', selectedLoan.customer_name],
          ['Mobile', selectedLoan.customer_mobile ?? '—'],
          ['Distributed Amt', money(selectedLoan.principal_amount)],
          ['Principal Paid', money(form.principal_collected || 0)],
          ['Profit Paid', money(form.profit_collected || 0)],
          ['Payment Method', form.payment_method.toUpperCase()],
          ['Narration', form.narration || '—'],
        ],
        totalLabel: 'Total Collected',
        total: money(totalAmt),
      });

      loadAll(query.trim() || undefined);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not record collection.'));
    } finally {
      setSubmitting(false);
    }
  }

  function printRecentCollection(c) {
    setReceipt({
      title: 'Collection Receipt',
      rows: [
        ['Receipt ID', c.id?.slice(0, 8).toUpperCase()],
        ['Date', c.collection_date],
        ['Loan No', c.document_number ?? '—'],
        ['Customer', c.customer_name ?? '—'],
        ['Principal Paid', money(c.principal_collected)],
        ['Profit Paid', money(c.profit_collected)],
        ['Payment Method', (c.payment_method ?? 'cash').toUpperCase()],
        ['Narration', c.narration ?? '—'],
      ],
      totalLabel: 'Total Collected',
      total: money(Number(c.principal_collected || 0) + Number(c.profit_collected || 0)),
    });
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 gap-4 overflow-hidden p-4">
        {/* LEFT: Non-scrolling Collect Form */}
        <section className="flex w-[340px] lg:w-[370px] shrink-0 flex-col justify-between rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="flex items-center justify-between border-b border-slate-100 pb-2.5">
              <h1 className="text-sm font-bold text-slate-900">Collect Payment</h1>
              {selectedLoan && (
                <span className="rounded-full bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-700">
                  {selectedLoan.document_number}
                </span>
              )}
            </div>

            {selectedLoan ? (
              <>
                <div className="mt-3 rounded-xl border border-indigo-100 bg-indigo-50/50 p-3 text-xs">
                  <div className="flex items-center justify-between">
                    <span className="font-semibold text-slate-900">{selectedLoan.customer_name}</span>
                    <span className="font-mono text-[11px] text-slate-500">{selectedLoan.customer_code}</span>
                  </div>
                  <p className="text-[11px] text-slate-500">{selectedLoan.customer_mobile || 'No mobile'}</p>
                  <div className="mt-2 grid grid-cols-3 gap-2 border-t border-indigo-100 pt-2 text-[11px]">
                    <div>
                      <p className="text-slate-400">Distributed</p>
                      <p className="font-bold text-slate-800 tabular-nums">{money(selectedLoan.principal_amount)}</p>
                    </div>
                    <div>
                      <p className="text-slate-400">Outstanding</p>
                      <p className="font-bold text-rose-600 tabular-nums">{money(selectedLoan.total_outstanding)}</p>
                    </div>
                    <div>
                      <p className="text-slate-400">Daily Due</p>
                      <p className="font-bold text-amber-700 tabular-nums">{money(computeDailyDue(selectedLoan))}</p>
                    </div>
                  </div>
                </div>

                <form id="collect-form" onSubmit={handleCollect} className="mt-3 space-y-2.5 text-xs">
                  <div className="grid grid-cols-2 gap-2.5">
                    <div>
                      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Date</label>
                      <input
                        type="date"
                        required
                        value={form.collection_date}
                        onChange={(e) => setForm((f) => ({ ...f, collection_date: e.target.value }))}
                        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                      />
                    </div>
                    <div>
                      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Method</label>
                      <select
                        value={form.payment_method}
                        onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))}
                        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                      >
                        <option value="cash">Cash</option>
                        <option value="bank">Bank</option>
                      </select>
                    </div>
                  </div>

                  <div className="grid grid-cols-2 gap-2.5">
                    <div>
                      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Principal Paid</label>
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        required
                        value={form.principal_collected}
                        onChange={(e) => setForm((f) => ({ ...f, principal_collected: e.target.value }))}
                        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                      />
                    </div>
                    <div>
                      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Profit Paid</label>
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={form.profit_collected}
                        onChange={(e) => setForm((f) => ({ ...f, profit_collected: e.target.value }))}
                        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                      />
                    </div>
                  </div>

                  {form.payment_method === 'bank' && (
                    <div>
                      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Bank Account</label>
                      <select
                        required
                        value={form.bank_account_id}
                        onChange={(e) => setForm((f) => ({ ...f, bank_account_id: e.target.value }))}
                        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                      >
                        <option value="">Select bank…</option>
                        {banks.map((b) => (
                          <option key={b.id} value={b.id}>{b.account_name}</option>
                        ))}
                      </select>
                    </div>
                  )}

                  <div>
                    <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Narration</label>
                    <input
                      type="text"
                      value={form.narration}
                      onChange={(e) => setForm((f) => ({ ...f, narration: e.target.value }))}
                      className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                    />
                  </div>
                </form>
              </>
            ) : (
              <p className="mt-6 text-center text-xs text-slate-400">Select a loan from the table to collect payment.</p>
            )}

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          {selectedLoan && (
            <button
              type="submit"
              form="collect-form"
              disabled={submitting}
              className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
            >
              {submitting ? 'Recording…' : 'Collect & Print Receipt'}
            </button>
          )}
        </section>

        {/* RIGHT: Search + Scrollable Table Only + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3 shrink-0">
            <form onSubmit={handleSearch} className="flex flex-1 min-w-[240px] max-w-lg gap-2">
              <input
                type="text"
                placeholder="Search Loan No, Customer ID, Name, or Mobile..."
                value={query}
                onChange={(e) => {
                  setQuery(e.target.value);
                  setPage(1);
                }}
                className="flex-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs"
              />
              <button
                type="submit"
                className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700"
              >
                Search
              </button>
            </form>

            <div className="flex rounded-lg bg-slate-100 p-0.5 text-xs">
              <button
                type="button"
                onClick={() => { setTab('loans'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-medium transition-colors ${tab === 'loans' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                Loans ({filteredLoans.length})
              </button>
              <button
                type="button"
                onClick={() => { setTab('recent'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-medium transition-colors ${tab === 'recent' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                Recent Receipts ({filteredRecent.length})
              </button>
            </div>
          </div>

          <div className="flex-1 overflow-auto">
            {loading ? (
              <p className="p-6 text-xs text-slate-400">Loading…</p>
            ) : tab === 'loans' ? (
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="px-3 py-2.5">Loan No</th>
                    <th className="px-3 py-2.5">Customer</th>
                    <th className="px-3 py-2.5">Mobile</th>
                    <th className="px-3 py-2.5 text-right">Distributed</th>
                    <th className="px-3 py-2.5 text-right">Collected</th>
                    <th className="px-3 py-2.5 text-right">Outstanding</th>
                    <th className="px-3 py-2.5 text-right">Daily Due</th>
                    <th className="px-3 py-2.5 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.map((l) => {
                    const daily = computeDailyDue(l);
                    const collected = Number(l.principal_collected || 0) + Number(l.profit_collected || 0);
                    const isSelected = selectedLoan?.id === l.id;
                    return (
                      <tr key={l.id} className={`hover:bg-indigo-50/40 transition-colors ${isSelected ? 'bg-indigo-50/70' : ''}`}>
                        <td className="px-3 py-2.5 font-mono font-semibold text-indigo-700">{l.document_number}</td>
                        <td className="px-3 py-2.5">
                          <div className="font-semibold text-slate-800">{l.customer_name}</div>
                          <div className="text-[10px] font-mono text-slate-400">{l.customer_code}</div>
                        </td>
                        <td className="px-3 py-2.5 text-slate-600">{l.customer_mobile || '—'}</td>
                        <td className="px-3 py-2.5 text-right font-semibold tabular-nums text-slate-800">{money(l.principal_amount)}</td>
                        <td className="px-3 py-2.5 text-right tabular-nums text-emerald-700">{money(collected)}</td>
                        <td className="px-3 py-2.5 text-right font-semibold tabular-nums text-rose-600">{money(l.total_outstanding)}</td>
                        <td className="px-3 py-2.5 text-right font-semibold tabular-nums text-amber-700">{money(daily)}</td>
                        <td className="px-3 py-2.5">
                          <div className="flex items-center justify-end gap-1">
                            <Link
                              to={`/collections/${l.id}`}
                              title="Open Loan Collection Schedule"
                              className="inline-flex items-center gap-1 rounded-lg bg-indigo-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-indigo-700"
                            >
                              <CashIcon className="h-3.5 w-3.5" />
                              Schedule
                            </Link>
                            <button
                              type="button"
                              onClick={() => selectForCollect(l)}
                              title="Quick Collect"
                              className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
                            >
                              <CashIcon className="h-3.5 w-3.5" />
                              Collect
                            </button>
                            <Link
                              to={`/finance/${l.id}`}
                              title="View Loan Details"
                              className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 hover:text-indigo-700"
                            >
                              <EyeIcon className="h-3.5 w-3.5" />
                            </Link>
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                  {paged.pageItems.length === 0 && (
                    <tr>
                      <td colSpan={8} className="px-4 py-8 text-center text-slate-400">No matching loans found.</td>
                    </tr>
                  )}
                </tbody>
              </table>
            ) : (
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="px-3 py-2.5">Date</th>
                    <th className="px-3 py-2.5">Loan No</th>
                    <th className="px-3 py-2.5">Customer</th>
                    <th className="px-3 py-2.5 text-right">Principal</th>
                    <th className="px-3 py-2.5 text-right">Profit</th>
                    <th className="px-3 py-2.5">Method</th>
                    <th className="px-3 py-2.5 text-right">Print</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.map((c) => (
                    <tr key={c.id} className="hover:bg-indigo-50/40 transition-colors">
                      <td className="px-3 py-2.5 text-slate-600">{c.collection_date}</td>
                      <td className="px-3 py-2.5 font-mono font-semibold text-indigo-700">{c.document_number ?? '—'}</td>
                      <td className="px-3 py-2.5 font-medium text-slate-800">{c.customer_name ?? '—'}</td>
                      <td className="px-3 py-2.5 text-right tabular-nums text-emerald-700">{money(c.principal_collected)}</td>
                      <td className="px-3 py-2.5 text-right tabular-nums text-slate-700">{money(c.profit_collected)}</td>
                      <td className="px-3 py-2.5 uppercase text-slate-500">{c.payment_method}</td>
                      <td className="px-3 py-2.5 text-right">
                        <button
                          type="button"
                          onClick={() => printRecentCollection(c)}
                          title="Print Receipt"
                          className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
                        >
                          <PrinterIcon className="h-3.5 w-3.5" />
                        </button>
                      </td>
                    </tr>
                  ))}
                  {paged.pageItems.length === 0 && (
                    <tr>
                      <td colSpan={7} className="px-4 py-8 text-center text-slate-400">No collection receipts found.</td>
                    </tr>
                  )}
                </tbody>
              </table>
            )}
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
