import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { EditIcon, EyeIcon, TrashIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import { customersApi } from '../api/customersApi';
import { banksApi } from '../api/banksApi';
import { financeApi } from '../api/financeApi';
import { apiErrorMessage } from '../api/client';

const BLANK = {
  customer_id: '', loan_type: 'document', patta_number: '', survey_number: '',
  gold_item_description: '', gold_weight_grams: '', gold_purity: '',
  principal_amount: '', profit_amount: '0',
  profit_type: 'manual', start_date: new Date().toISOString().slice(0, 10),
  due_date_mode: 'none', due_date: '', tenure_days: '',
  payment_method: 'cash', bank_account_id: '', cheque_number: '', cheque_date: '', narration: '', remarks: '',
};

const LOAN_TYPE_LABELS = { document: 'Document', gold: 'Gold Loan', interest: 'Interest Loan' };

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

function addDays(dateStr, days) {
  const n = Number(days);
  if (!dateStr || !n || n <= 0) return null;
  const d = new Date(dateStr);
  if (Number.isNaN(d.getTime())) return null;
  d.setDate(d.getDate() + n);
  return d.toISOString().slice(0, 10);
}

export default function FinancePage() {
  const [searchParams] = useSearchParams();
  const [documents, setDocuments] = useState([]);
  const [customers, setCustomers] = useState([]);
  const [banks, setBanks] = useState([]);
  const [query, setQuery] = useState('');
  const [loading, setLoading] = useState(true);
  const [editingId, setEditingId] = useState(null);
  const [editingLockedAmounts, setEditingLockedAmounts] = useState(false);
  const [form, setForm] = useState(BLANK);
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  function load(q) {
    setLoading(true);
    financeApi.search(q).then(setDocuments).catch((err) => setError(apiErrorMessage(err))).finally(() => setLoading(false));
  }

  useEffect(() => {
    const customerId = searchParams.get('customer');
    customersApi.search(undefined).then((list) => {
      const activeList = list.filter((c) => c.status === 'active');
      setCustomers(activeList);
      if (customerId) {
        const match = activeList.find((c) => c.id === customerId);
        if (match) {
          load(match.name);
          setQuery(match.name);
          setForm((f) => ({ ...f, customer_id: customerId }));
          return;
        }
      }
      setForm((f) => ({ ...f, customer_id: f.customer_id || activeList[0]?.id || '' }));
      load(undefined);
    });
    banksApi.list().then(setBanks).catch(() => {});
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const paged = usePagination(documents, page, pageSize);

  function handleSearch(e) {
    e.preventDefault();
    setPage(1);
    load(query || undefined);
  }

  function startEdit(doc) {
    setEditingId(doc.id);
    const collected = Number(doc.principal_collected || 0) + Number(doc.profit_collected || 0);
    setEditingLockedAmounts(collected > 0);
    setForm({
      ...BLANK,
      customer_id: doc.customer_id ?? '',
      loan_type: doc.loan_type ?? 'document',
      patta_number: doc.patta_number ?? '',
      survey_number: doc.survey_number ?? '',
      gold_item_description: doc.gold_item_description ?? '',
      gold_weight_grams: doc.gold_weight_grams ?? '',
      gold_purity: doc.gold_purity ?? '',
      principal_amount: doc.principal_amount ?? '',
      profit_amount: doc.profit_amount ?? '0',
      profit_type: doc.profit_type ?? 'manual',
      start_date: doc.start_date ?? new Date().toISOString().slice(0, 10),
      due_date_mode: doc.due_date ? 'custom' : 'none',
      due_date: doc.due_date ?? '',
      tenure_days: '',
      payment_method: doc.payment_method ?? 'cash',
      bank_account_id: doc.bank_account_id ?? '',
      narration: doc.narration ?? '',
      remarks: doc.remarks ?? '',
    });
    setError(null);
  }

  function cancelEdit() {
    setEditingId(null);
    setEditingLockedAmounts(false);
    setForm((f) => ({ ...BLANK, customer_id: customers[0]?.id || f.customer_id || '' }));
    setError(null);
  }

  async function handleCreate(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const payload = {
        ...form,
        bank_account_id: form.payment_method === 'cash' ? null : form.bank_account_id || null,
        due_date: form.due_date_mode === 'custom' ? form.due_date : null,
        tenure_days: form.due_date_mode === 'auto' ? form.tenure_days : null,
      };
      delete payload.due_date_mode;
      if (editingId) {
        await financeApi.update(editingId, payload);
        setEditingId(null);
      } else {
        await financeApi.create(payload);
      }
      setForm((f) => ({ ...BLANK, customer_id: f.customer_id || customers[0]?.id || '' }));
      load(query || undefined);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not save the finance document.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleDelete(doc) {
    if (!window.confirm(`Delete loan ${doc.document_number}?`)) return;
    try {
      await financeApi.delete(doc.id);
      load(query || undefined);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not delete loan.'));
    }
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 gap-4 overflow-hidden p-4">
        {/* LEFT: Compact non-scrolling Finance Form */}
        <section className="flex w-[350px] lg:w-[380px] shrink-0 flex-col justify-between rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="flex items-center justify-between border-b border-slate-100 pb-2">
              <h1 className="text-sm font-bold text-slate-900">
                {editingId ? 'Edit Finance Document' : 'New Finance Document'}
              </h1>
              {editingId && (
                <button type="button" onClick={cancelEdit} className="text-[11px] font-semibold text-indigo-600 hover:underline">
                  + New
                </button>
              )}
            </div>

            <form id="finance-form" onSubmit={handleCreate} className="mt-2.5 space-y-2 text-xs">
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Customer *</label>
                  <select
                    value={form.customer_id}
                    onChange={(e) => setForm((f) => ({ ...f, customer_id: e.target.value }))}
                    required
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                  >
                    <option value="" disabled>Select…</option>
                    {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </select>
                </div>
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Loan Type</label>
                  <select
                    value={form.loan_type}
                    onChange={(e) => setForm((f) => ({ ...f, loan_type: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                  >
                    {Object.entries(LOAN_TYPE_LABELS).map(([v, label]) => <option key={v} value={v}>{label}</option>)}
                  </select>
                </div>
              </div>

              {form.loan_type === 'document' && (
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Patta No" value={form.patta_number} onChange={(v) => setForm((f) => ({ ...f, patta_number: v }))} />
                  <Field label="Survey No" value={form.survey_number} onChange={(v) => setForm((f) => ({ ...f, survey_number: v }))} />
                </div>
              )}

              {form.loan_type === 'gold' && (
                <div className="grid grid-cols-3 gap-2">
                  <Field label="Gold Item *" value={form.gold_item_description} onChange={(v) => setForm((f) => ({ ...f, gold_item_description: v }))} required />
                  <Field label="Weight (g) *" type="number" step="0.01" min="0" value={form.gold_weight_grams} onChange={(v) => setForm((f) => ({ ...f, gold_weight_grams: v }))} required />
                  <Field label="Purity (K)" type="number" step="0.01" min="0" value={form.gold_purity} onChange={(v) => setForm((f) => ({ ...f, gold_purity: v }))} />
                </div>
              )}

              <div className="grid grid-cols-2 gap-2">
                <Field label={editingLockedAmounts ? 'Principal (Locked)' : 'Principal *'} type="number" step="0.01" min="0" disabled={editingLockedAmounts} value={form.principal_amount} onChange={(v) => setForm((f) => ({ ...f, principal_amount: v }))} required />
                <Field label={editingLockedAmounts ? 'Profit (Locked)' : 'Profit'} type="number" step="0.01" min="0" disabled={editingLockedAmounts} value={form.profit_amount} onChange={(v) => setForm((f) => ({ ...f, profit_amount: v }))} />
              </div>

              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Profit Type</label>
                  <select
                    value={form.profit_type}
                    onChange={(e) => setForm((f) => ({ ...f, profit_type: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                  >
                    {['daily', 'monthly', 'yearly', 'fixed', 'manual'].map((t) => <option key={t} value={t}>{t}</option>)}
                  </select>
                </div>
                <Field label="Start Date *" type="date" value={form.start_date} onChange={(v) => setForm((f) => ({ ...f, start_date: v }))} required />
              </div>

              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Due Schedule</label>
                  <select
                    value={form.due_date_mode}
                    onChange={(e) => setForm((f) => ({ ...f, due_date_mode: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                  >
                    <option value="none">No Due Date</option>
                    <option value="auto">Auto Schedule (Days)</option>
                    <option value="custom">Custom Due Date</option>
                  </select>
                </div>
                {form.due_date_mode === 'auto' ? (
                  <div>
                    <Field label="Tenure Days *" value={form.tenure_days} onChange={(v) => setForm((f) => ({ ...f, tenure_days: v }))} required />
                    {addDays(form.start_date, form.tenure_days) && (
                      <p className="mt-0.5 text-[10px] font-medium text-indigo-600">
                        Auto Due: {addDays(form.start_date, form.tenure_days)}
                      </p>
                    )}
                  </div>
                ) : form.due_date_mode === 'custom' ? (
                  <div>
                    <Field label="Custom Due Date *" type="date" value={form.due_date} onChange={(v) => setForm((f) => ({ ...f, due_date: v }))} required />
                    <p className="mt-0.5 text-[10px] text-slate-400">Assigned custom schedule</p>
                  </div>
                ) : (
                  <div>
                    <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Method</label>
                    <select
                      value={form.payment_method}
                      onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))}
                      className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                    >
                      {['cash', 'bank', 'cheque', 'upi'].map((m) => <option key={m} value={m}>{m}</option>)}
                    </select>
                  </div>
                )}
              </div>

              {form.due_date_mode !== 'none' && (
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Payment Method</label>
                  <select
                    value={form.payment_method}
                    onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                  >
                    {['cash', 'bank', 'cheque', 'upi'].map((m) => <option key={m} value={m}>{m}</option>)}
                  </select>
                </div>
              )}

              {form.payment_method !== 'cash' && (
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Bank Account *</label>
                  <select
                    value={form.bank_account_id}
                    onChange={(e) => setForm((f) => ({ ...f, bank_account_id: e.target.value }))}
                    required
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs"
                  >
                    <option value="" disabled>Select bank…</option>
                    {banks.map((b) => <option key={b.id} value={b.id}>{b.account_name}</option>)}
                  </select>
                </div>
              )}

              <Field label="Narration" value={form.narration} onChange={(v) => setForm((f) => ({ ...f, narration: v }))} />
            </form>

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          <button
            type="submit"
            form="finance-form"
            disabled={submitting}
            className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
          >
            {submitting ? 'Saving…' : editingId ? 'Update Finance Document' : 'Create Finance Document'}
          </button>
        </section>

        {/* RIGHT: Search + Scrollable Table + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3 shrink-0">
            <h2 className="text-sm font-bold text-slate-900">Finance Documents ({documents.length})</h2>
            <form onSubmit={handleSearch} className="flex w-full max-w-sm gap-2">
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Search loan no, customer, mobile…"
                className="flex-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs"
              />
              <button type="submit" className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">
                Search
              </button>
            </form>
          </div>

          <div className="flex-1 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-4 py-2.5">Loan No</th>
                  <th className="px-4 py-2.5">Customer</th>
                  <th className="px-4 py-2.5">Type</th>
                  <th className="px-4 py-2.5 text-right">Principal</th>
                  <th className="px-4 py-2.5 text-right">Profit</th>
                  <th className="px-4 py-2.5 text-right">Outstanding</th>
                  <th className="px-4 py-2.5">Due Date</th>
                  <th className="px-4 py-2.5">Status</th>
                  <th className="px-4 py-2.5 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {loading && <tr><td colSpan={9} className="px-4 py-8 text-center text-slate-400">Loading…</td></tr>}
                {!loading && paged.pageItems.length === 0 && <tr><td colSpan={9} className="px-4 py-8 text-center text-slate-400">No finance documents found.</td></tr>}
                {!loading && paged.pageItems.map((d) => (
                  <tr key={d.id} className="hover:bg-indigo-50/40 transition-colors">
                    <td className="px-4 py-2.5 font-mono font-semibold text-indigo-700">{d.document_number}</td>
                    <td className="px-4 py-2.5 font-semibold text-slate-900">{d.customer_name}</td>
                    <td className="px-4 py-2.5">
                      <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold capitalize text-slate-700">
                        {LOAN_TYPE_LABELS[d.loan_type] ?? d.loan_type}
                      </span>
                    </td>
                    <td className="px-4 py-2.5 text-right tabular-nums text-slate-800">{money(d.principal_amount)}</td>
                    <td className="px-4 py-2.5 text-right tabular-nums text-emerald-700">{money(d.profit_amount)}</td>
                    <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-rose-600">{money(d.total_outstanding)}</td>
                    <td className="px-4 py-2.5 text-slate-500">{d.due_date || '—'}</td>
                    <td className="px-4 py-2.5">
                      <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${d.status === 'closed' ? 'bg-slate-200 text-slate-700' : Number(d.total_outstanding || 0) <= 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-indigo-100 text-indigo-700'}`}>
                        {d.status === 'closed' ? 'Closed' : Number(d.total_outstanding || 0) <= 0 ? 'Settled' : 'Active'}
                      </span>
                    </td>
                    <td className="px-4 py-2.5 text-right">
                      <div className="flex items-center justify-end gap-1">
                        <Link
                          to={`/finance/${d.id}`}
                          title="View Loan"
                          aria-label="View Loan"
                          className="inline-flex rounded-lg border border-slate-200 p-1.5 text-indigo-600 hover:bg-indigo-50"
                        >
                          <EyeIcon className="h-3.5 w-3.5" />
                        </Link>
                        <button
                          type="button"
                          onClick={() => startEdit(d)}
                          title="Edit Loan"
                          aria-label="Edit Loan"
                          className="inline-flex rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100"
                        >
                          <EditIcon className="h-3.5 w-3.5" />
                        </button>
                        <button
                          type="button"
                          onClick={() => handleDelete(d)}
                          title="Delete Loan"
                          aria-label="Delete Loan"
                          className="inline-flex rounded-lg border border-slate-200 p-1.5 text-rose-600 hover:bg-rose-50"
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
    </div>
  );
}

function Field({ label, value, onChange, type = 'text', required, step, min, disabled }) {
  return (
    <div>
      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">{label}</label>
      <input
        type={type}
        step={step}
        min={min}
        disabled={disabled}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        required={required}
        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs disabled:bg-slate-100 disabled:text-slate-500"
      />
    </div>
  );
}
