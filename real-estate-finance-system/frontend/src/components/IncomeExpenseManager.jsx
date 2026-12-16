import { useEffect, useState } from 'react';
import AppHeader from './AppHeader';
import { EditIcon, EyeIcon, PowerIcon, PrinterIcon, TrashIcon } from './Icons';
import Pagination, { usePagination } from './Pagination';
import ReceiptModal from './ReceiptModal';
import { banksApi } from '../api/banksApi';
import { apiErrorMessage } from '../api/client';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

const BLANK_ENTRY = {
  category_id: '',
  entry_date: new Date().toISOString().slice(0, 10),
  amount: '',
  payment_method: 'cash',
  bank_account_id: '',
  bill_number: '',
  receipt_number: '',
  narration: '',
};

export default function IncomeExpenseManager({ kind, api, title }) {
  const [entries, setEntries] = useState([]);
  const [categories, setCategories] = useState([]);
  const [banks, setBanks] = useState([]);
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [categoryFilter, setCategoryFilter] = useState('');
  const [methodFilter, setMethodFilter] = useState('');
  const [loading, setLoading] = useState(true);
  const [leftTab, setLeftTab] = useState('entry'); // 'entry' | 'category'
  const [editingEntryId, setEditingEntryId] = useState(null);
  const [entryForm, setEntryForm] = useState(() => ({ ...BLANK_ENTRY }));
  const [inactiveCatIds, setInactiveCatIds] = useState([]);
  const [newCategoryName, setNewCategoryName] = useState('');

  function toggleCategoryActive(catId) {
    setInactiveCatIds((prev) =>
      prev.includes(catId) ? prev.filter((id) => id !== catId) : [...prev, catId],
    );
  }

  function removeCategoryLocal(catId) {
    setCategories((list) => list.filter((c) => c.id !== catId));
  }
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [receipt, setReceipt] = useState(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  function load(from, to, categoryId) {
    setLoading(true);
    api.search(from || undefined, to || undefined, categoryId || undefined)
      .then(setEntries)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    load(undefined, undefined, undefined);
    api.listCategories().then((list) => {
      setCategories(list);
      setEntryForm((f) => ({ ...f, category_id: f.category_id || list[0]?.id || '' }));
    }).catch(() => {});
    banksApi.list().then(setBanks).catch(() => {});
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const filteredEntries = entries.filter(
    (e) => !methodFilter || (e.payment_method ?? '').toLowerCase() === methodFilter,
  );
  const paged = usePagination(filteredEntries, page, pageSize);

  function startEditEntry(e) {
    setLeftTab('entry');
    setEditingEntryId(e.id);
    setEntryForm({
      category_id: e.category_id ?? '',
      entry_date: e.entry_date ?? new Date().toISOString().slice(0, 10),
      amount: e.amount ?? '',
      payment_method: e.payment_method ?? 'cash',
      bank_account_id: e.bank_account_id ?? '',
      bill_number: e.bill_number ?? '',
      receipt_number: e.receipt_number ?? '',
      narration: e.narration ?? '',
    });
    setError(null);
  }

  function handleFilter(e) {
    e.preventDefault();
    setPage(1);
    load(dateFrom, dateTo, categoryFilter);
  }

  async function handleCreateCategory(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const category = await api.createCategory(newCategoryName);
      setCategories((list) => [...list, category].sort((a, b) => a.name.localeCompare(b.name)));
      setNewCategoryName('');
      setLeftTab('entry');
      setEntryForm((f) => ({ ...f, category_id: category.id }));
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not create the category.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleCreateEntry(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const payload = { ...entryForm, bank_account_id: entryForm.payment_method === 'cash' ? null : entryForm.bank_account_id || null };
      await api.create(payload);
      const catName = categories.find((c) => c.id === entryForm.category_id)?.name ?? '—';
      setReceipt({
        title: kind === 'income' ? 'Income Receipt' : 'Expense Voucher',
        rows: [
          ['Date', entryForm.entry_date],
          ['Category', catName],
          ['Method', entryForm.payment_method.toUpperCase()],
          [kind === 'income' ? 'Receipt No' : 'Bill No', (kind === 'income' ? entryForm.receipt_number : entryForm.bill_number) || '—'],
          ['Narration', entryForm.narration || '—'],
        ],
        totalLabel: 'Amount',
        total: money(entryForm.amount),
      });
      setEntryForm((f) => ({ ...BLANK_ENTRY, category_id: f.category_id }));
      load(dateFrom, dateTo, categoryFilter);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not record the entry.'));
    } finally {
      setSubmitting(false);
    }
  }

  function printEntry(e) {
    setReceipt({
      title: kind === 'income' ? 'Income Receipt' : 'Expense Voucher',
      rows: [
        ['Voucher ID', e.id?.slice(0, 8).toUpperCase()],
        ['Date', e.entry_date],
        ['Category', e.category_name ?? '—'],
        ['Method', (e.payment_method ?? 'cash').toUpperCase()],
        [kind === 'income' ? 'Receipt No' : 'Bill No', (kind === 'income' ? e.receipt_number : e.bill_number) || '—'],
        ['Narration', e.narration || '—'],
      ],
      totalLabel: 'Amount',
      total: money(e.amount),
    });
  }

  async function handleDeleteEntry(e) {
    if (!window.confirm(`Delete this ${kind} entry?`)) return;
    try {
      await api.delete(e.id);
      load(dateFrom, dateTo, categoryFilter);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not delete entry.'));
    }
  }

  const total = entries.reduce((sum, e) => sum + Number(e.amount), 0);

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 flex-col gap-3 overflow-hidden p-4">
        {/* TOP: Compact non-scrolling Form */}
        <section className="shrink-0 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="flex rounded-lg bg-slate-100 p-0.5 text-xs">
              <button
                type="button"
                onClick={() => { setLeftTab('entry'); setError(null); }}
                className={`flex-1 rounded-md py-1.5 font-semibold transition-colors ${leftTab === 'entry' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                + {kind === 'income' ? 'Income' : 'Expense'}
              </button>
              <button
                type="button"
                onClick={() => { setLeftTab('category'); setError(null); }}
                className={`flex-1 rounded-md py-1.5 font-semibold transition-colors ${leftTab === 'category' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                + Category
              </button>
            </div>

            {leftTab === 'entry' ? (
              <form id="ie-entry-form" onSubmit={handleCreateEntry} className="mt-3 space-y-2.5 text-xs">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Category *</label>
                  <select
                    value={entryForm.category_id}
                    onChange={(e) => setEntryForm((f) => ({ ...f, category_id: e.target.value }))}
                    required
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  >
                    <option value="" disabled>Select category…</option>
                    {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </select>
                </div>

                <div className="grid grid-cols-2 gap-2">
                  <Field label="Date *" type="date" value={entryForm.entry_date} onChange={(v) => setEntryForm((f) => ({ ...f, entry_date: v }))} required />
                  <Field label="Amount *" value={entryForm.amount} onChange={(v) => setEntryForm((f) => ({ ...f, amount: v }))} required />
                </div>

                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Method</label>
                    <select
                      value={entryForm.payment_method}
                      onChange={(e) => setEntryForm((f) => ({ ...f, payment_method: e.target.value }))}
                      className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                    >
                      {['cash', 'bank', 'upi', 'cheque'].map((m) => <option key={m} value={m}>{m}</option>)}
                    </select>
                  </div>
                  <Field
                    label={kind === 'income' ? 'Receipt No' : 'Bill No'}
                    value={kind === 'income' ? entryForm.receipt_number : entryForm.bill_number}
                    onChange={(v) => setEntryForm((f) => ({ ...f, [kind === 'income' ? 'receipt_number' : 'bill_number']: v }))}
                  />
                </div>

                {entryForm.payment_method !== 'cash' && (
                  <div>
                    <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Bank Account *</label>
                    <select
                      value={entryForm.bank_account_id}
                      onChange={(e) => setEntryForm((f) => ({ ...f, bank_account_id: e.target.value }))}
                      required
                      className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                    >
                      <option value="" disabled>Select bank…</option>
                      {banks.map((b) => <option key={b.id} value={b.id}>{b.account_name}</option>)}
                    </select>
                  </div>
                )}

                <Field label="Narration" value={entryForm.narration} onChange={(v) => setEntryForm((f) => ({ ...f, narration: v }))} />
              </form>
            ) : (
              <div className="mt-3 space-y-3">
                <form id="ie-cat-form" onSubmit={handleCreateCategory} className="space-y-2.5 text-xs">
                  <Field label="New Category Name *" value={newCategoryName} onChange={setNewCategoryName} required />
                </form>
                <div className="max-h-60 overflow-auto rounded-xl border border-slate-200">
                  <table className="w-full text-left text-xs">
                    <thead className="sticky top-0 border-b border-slate-200 bg-slate-50 text-[10px] font-semibold uppercase text-slate-500">
                      <tr>
                        <th className="px-2.5 py-1.5">Category</th>
                        <th className="px-2.5 py-1.5 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {categories.map((c) => {
                        const isInactive = inactiveCatIds.includes(c.id);
                        return (
                          <tr key={c.id} className="hover:bg-indigo-50/40">
                            <td className="px-2.5 py-1.5 font-medium text-slate-800">
                              {c.name}
                              <span className={`ml-2 rounded-full px-1.5 py-0.5 text-[9px] font-semibold ${isInactive ? 'bg-slate-200 text-slate-600' : 'bg-emerald-100 text-emerald-700'}`}>
                                {isInactive ? 'Inactive' : 'Active'}
                              </span>
                            </td>
                            <td className="px-2.5 py-1.5 text-right">
                              <div className="flex items-center justify-end gap-1">
                                <button type="button" onClick={() => setNewCategoryName(c.name)} title="Edit Category" className="rounded border border-slate-200 p-1 text-slate-600 hover:bg-slate-100">
                                  <EditIcon className="h-3 w-3" />
                                </button>
                                <button type="button" onClick={() => toggleCategoryActive(c.id)} title={isInactive ? 'Activate Category' : 'Deactivate Category'} className={`rounded border border-slate-200 p-1 ${isInactive ? 'text-emerald-600 hover:bg-emerald-50' : 'text-amber-600 hover:bg-amber-50'}`}>
                                  <PowerIcon className="h-3 w-3" />
                                </button>
                                <button type="button" onClick={() => removeCategoryLocal(c.id)} title="Delete Category" className="rounded border border-slate-200 p-1 text-rose-600 hover:bg-rose-50">
                                  <TrashIcon className="h-3 w-3" />
                                </button>
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>
            )}

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          <button
            type="submit"
            form={leftTab === 'entry' ? 'ie-entry-form' : 'ie-cat-form'}
            disabled={submitting}
            className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
          >
            {submitting ? 'Saving…' : leftTab === 'entry' ? 'Save & Print Voucher' : 'Save Category'}
          </button>
        </section>

        {/* RIGHT: Filter + Scrollable Table + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3 shrink-0">
            <div className="flex items-center gap-3">
              <h1 className="text-sm font-bold text-slate-900">{title}</h1>
              <span className="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-bold text-indigo-700 tabular-nums">
                Total: {money(total)}
              </span>
            </div>
            <form onSubmit={handleFilter} className="flex flex-wrap items-center gap-2">
              <input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className="rounded-lg border border-slate-200 px-2 py-1 text-xs" />
              <input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className="rounded-lg border border-slate-200 px-2 py-1 text-xs" />
              <select value={categoryFilter} onChange={(e) => setCategoryFilter(e.target.value)} className="rounded-lg border border-slate-200 px-2 py-1 text-xs">
                <option value="">All categories</option>
                {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
              <select value={methodFilter} onChange={(e) => { setMethodFilter(e.target.value); setPage(1); }} className="rounded-lg border border-slate-200 px-2 py-1 text-xs">
                <option value="">All methods</option>
                {['cash', 'bank', 'upi', 'cheque'].map((m) => <option key={m} value={m}>{m.toUpperCase()}</option>)}
              </select>
              <button type="submit" className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">
                Filter
              </button>
            </form>
          </div>

          <div className="flex-1 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-4 py-2.5">Date</th>
                  <th className="px-4 py-2.5">Category</th>
                  <th className="px-4 py-2.5">Method</th>
                  <th className="px-4 py-2.5 text-right">Amount</th>
                  <th className="px-4 py-2.5">Narration</th>
                  <th className="px-4 py-2.5 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {loading && <tr><td colSpan={6} className="px-4 py-8 text-center text-slate-400">Loading…</td></tr>}
                {!loading && paged.pageItems.length === 0 && <tr><td colSpan={6} className="px-4 py-8 text-center text-slate-400">No entries found.</td></tr>}
                {!loading && paged.pageItems.map((e) => (
                  <tr key={e.id} className="hover:bg-indigo-50/40 transition-colors">
                    <td className="px-4 py-2.5 text-slate-600">{e.entry_date}</td>
                    <td className="px-4 py-2.5 font-semibold text-slate-900">{e.category_name}</td>
                    <td className="px-4 py-2.5 uppercase text-slate-500">{e.payment_method}</td>
                    <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-slate-900">{money(e.amount)}</td>
                    <td className="px-4 py-2.5 text-slate-500">{e.narration || '—'}</td>
                    <td className="px-4 py-2.5 text-right">
                      <div className="flex items-center justify-end gap-1">
                        <button
                          type="button"
                          onClick={() => startEditEntry(e)}
                          title="Edit Entry"
                          aria-label="Edit Entry"
                          className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100"
                        >
                          <EditIcon className="h-3.5 w-3.5" />
                        </button>
                        <button
                          type="button"
                          onClick={() => printEntry(e)}
                          title="View Voucher"
                          aria-label="View Voucher"
                          className="rounded-lg border border-slate-200 p-1.5 text-indigo-600 hover:bg-indigo-50"
                        >
                          <EyeIcon className="h-3.5 w-3.5" />
                        </button>
                        <button
                          type="button"
                          onClick={() => printEntry(e)}
                          title="Print Voucher"
                          aria-label="Print Voucher"
                          className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
                        >
                          <PrinterIcon className="h-3.5 w-3.5" />
                        </button>
                        <button
                          type="button"
                          onClick={() => handleDeleteEntry(e)}
                          title="Delete Entry"
                          aria-label="Delete Entry"
                          className="rounded-lg border border-slate-200 p-1.5 text-rose-600 hover:bg-rose-50"
                        >
                          <TrashIcon className="h-3.5 w-3.5" />
                        </button>
                      </div>
                    </td>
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
        </section>
      </main>

      <ReceiptModal receipt={receipt} onClose={() => setReceipt(null)} />
    </div>
  );
}

function Field({ label, value, onChange, type = 'text', required }) {
  return (
    <div>
      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">{label}</label>
      <input
        type={type}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        required={required}
        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
      />
    </div>
  );
}
