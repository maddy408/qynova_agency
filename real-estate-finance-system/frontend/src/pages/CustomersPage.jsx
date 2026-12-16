import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { CashIcon, EditIcon, PlusIcon, PowerIcon, TrashIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import { customersApi } from '../api/customersApi';
import { apiErrorMessage } from '../api/client';
import { useT } from '../support/i18n';

const BLANK = { name: '', mobile: '', alternate_mobile: '', address: '', city: '', notes: '' };

export default function CustomersPage() {
  const t = useT();
  const [customers, setCustomers] = useState([]);
  const [query, setQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('all'); // 'all' | 'active' | 'inactive'
  const [loading, setLoading] = useState(true);
  const [editingId, setEditingId] = useState(null); // null = new mode
  const [form, setForm] = useState(BLANK);
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  function load(q) {
    setLoading(true);
    customersApi
      .search(q)
      .then(setCustomers)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    load(undefined);
  }, []);

  const filteredCustomers = customers.filter(
    (c) => statusFilter === 'all' || c.status === statusFilter,
  );
  const paged = usePagination(filteredCustomers, page, pageSize);

  function handleSearch(e) {
    e.preventDefault();
    setPage(1);
    load(query || undefined);
  }

  function resetToNew() {
    setEditingId(null);
    setForm(BLANK);
    setError(null);
  }

  function startEdit(customer) {
    setEditingId(customer.id);
    setForm({
      name: customer.name ?? '',
      mobile: customer.mobile ?? '',
      alternate_mobile: customer.alternate_mobile ?? '',
      address: customer.address ?? '',
      city: customer.city ?? '',
      notes: customer.notes ?? '',
    });
    setError(null);
  }

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      if (!editingId) {
        await customersApi.create(form);
      } else {
        await customersApi.update(editingId, form);
      }
      resetToNew();
      load(query || undefined);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not save the customer.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function toggleStatus(customer) {
    try {
      await customersApi.setStatus(customer.id, customer.status === 'active' ? 'inactive' : 'active');
      load(query || undefined);
    } catch (err) {
      setError(apiErrorMessage(err));
    }
  }

  async function handleDelete(customer) {
    if (!window.confirm(`Delete customer "${customer.name}"?`)) return;
    try {
      await customersApi.delete(customer.id);
      if (editingId === customer.id) resetToNew();
      load(query || undefined);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not delete customer.'));
    }
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 gap-4 overflow-hidden p-4">
        {/* LEFT: Compact non-scrolling Form */}
        <section className="flex w-[330px] lg:w-[360px] shrink-0 flex-col justify-between rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="flex items-center justify-between border-b border-slate-100 pb-2.5">
              <h1 className="text-sm font-bold text-slate-900">
                {editingId ? t('editCustomer') : t('addCustomer')}
              </h1>
              {editingId && (
                <button
                  type="button"
                  onClick={resetToNew}
                  title="New Customer"
                  className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-[11px] font-medium text-slate-600 hover:bg-slate-100"
                >
                  <PlusIcon className="h-3 w-3" />
                  New
                </button>
              )}
            </div>

            <form id="customer-form" onSubmit={handleSubmit} className="mt-3 space-y-2.5 text-xs">
              <Field label="Name *" value={form.name} onChange={(v) => setForm((f) => ({ ...f, name: v }))} required />
              <div className="grid grid-cols-2 gap-2.5">
                <Field label="Mobile (10 digits)" type="tel" pattern="[6-9][0-9]{9}" maxLength={10} title="Enter valid 10-digit mobile starting with 6, 7, 8, or 9" value={form.mobile} onChange={(v) => setForm((f) => ({ ...f, mobile: v.replace(/\D/g, '').slice(0, 10) }))} />
                <Field label="Alt. Mobile" type="tel" pattern="[6-9][0-9]{9}" maxLength={10} title="Enter valid 10-digit mobile starting with 6, 7, 8, or 9" value={form.alternate_mobile} onChange={(v) => setForm((f) => ({ ...f, alternate_mobile: v.replace(/\D/g, '').slice(0, 10) }))} />
              </div>
              <div className="grid grid-cols-2 gap-2.5">
                <Field label="City" value={form.city} onChange={(v) => setForm((f) => ({ ...f, city: v }))} />
                <Field label="Address" value={form.address} onChange={(v) => setForm((f) => ({ ...f, address: v }))} />
              </div>
              <div>
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Notes</label>
                <input
                  value={form.notes}
                  onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
                  placeholder="Optional notes…"
                  className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                />
              </div>
            </form>

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          <div className="mt-3 flex gap-2">
            <button
              type="submit"
              form="customer-form"
              disabled={submitting}
              className="flex-1 rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
            >
              {submitting ? 'Saving…' : editingId ? 'Update Customer' : 'Save Customer'}
            </button>
            {editingId && (
              <button
                type="button"
                onClick={resetToNew}
                className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-medium text-slate-600 hover:bg-slate-100"
              >
                Cancel
              </button>
            )}
          </div>
        </section>

        {/* RIGHT: Search + Table-only Scroll + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-3 shrink-0">
            <h2 className="text-sm font-bold text-slate-900">{t('customers')} ({filteredCustomers.length})</h2>
            <form onSubmit={handleSearch} className="flex w-full max-w-md gap-2">
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Search name, mobile, or code…"
                className="flex-1 rounded-lg border border-slate-200 px-3 py-1.5 text-xs"
              />
              <select
                value={statusFilter}
                onChange={(e) => { setStatusFilter(e.target.value); setPage(1); }}
                className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
              >
                <option value="all">{t('allStatuses')}</option>
                <option value="active">{t('active')}</option>
                <option value="inactive">{t('inactive')}</option>
              </select>
              <button type="submit" className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">
                {t('search')}
              </button>
            </form>
          </div>

          <div className="flex-1 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-4 py-2.5">Code</th>
                  <th className="px-4 py-2.5">Name</th>
                  <th className="px-4 py-2.5">Mobile</th>
                  <th className="px-4 py-2.5">City</th>
                  <th className="px-4 py-2.5">Status</th>
                  <th className="px-4 py-2.5 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {loading && (
                  <tr>
                    <td colSpan={6} className="px-4 py-8 text-center text-slate-400">Loading…</td>
                  </tr>
                )}
                {!loading && paged.pageItems.length === 0 && (
                  <tr>
                    <td colSpan={6} className="px-4 py-8 text-center text-slate-400">No customers found.</td>
                  </tr>
                )}
                {!loading && paged.pageItems.map((c) => (
                  <tr key={c.id} className="hover:bg-indigo-50/40 transition-colors">
                    <td className="px-4 py-2.5 font-mono text-[11px] text-slate-500">{c.customer_code}</td>
                    <td className="px-4 py-2.5 font-semibold text-slate-900">{c.name}</td>
                    <td className="px-4 py-2.5 text-slate-600">{c.mobile || '—'}</td>
                    <td className="px-4 py-2.5 text-slate-600">{c.city || '—'}</td>
                    <td className="px-4 py-2.5">
                      <span className={'rounded-full px-2 py-0.5 text-[10px] font-semibold ' + (c.status === 'active' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500')}>
                        {c.status}
                      </span>
                    </td>
                    <td className="px-4 py-2.5">
                      <div className="flex items-center justify-end gap-1">
                        <button
                          type="button"
                          onClick={() => startEdit(c)}
                          title="Edit Customer"
                          aria-label="Edit Customer"
                          className="rounded-lg border border-slate-200 p-1.5 text-indigo-600 hover:bg-indigo-50"
                        >
                          <EditIcon className="h-3.5 w-3.5" />
                        </button>
                        <button
                          type="button"
                          onClick={() => toggleStatus(c)}
                          title={c.status === 'active' ? 'Deactivate Customer' : 'Activate Customer'}
                          aria-label={c.status === 'active' ? 'Deactivate Customer' : 'Activate Customer'}
                          className={'rounded-lg border border-slate-200 p-1.5 ' + (c.status === 'active' ? 'text-amber-600 hover:bg-amber-50' : 'text-emerald-600 hover:bg-emerald-50')}
                        >
                          <PowerIcon className="h-3.5 w-3.5" />
                        </button>
                        <Link
                          to={`/finance?customer=${c.id}`}
                          title="View Finance Loans"
                          aria-label="View Finance Loans"
                          className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 hover:text-indigo-700"
                        >
                          <CashIcon className="h-3.5 w-3.5" />
                        </Link>
                        <button
                          type="button"
                          onClick={() => handleDelete(c)}
                          title="Delete Customer"
                          aria-label="Delete Customer"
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
    </div>
  );
}

function Field({ label, value, onChange, required, type = 'text', pattern, maxLength, title }) {
  return (
    <div>
      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">{label}</label>
      <input
        type={type}
        pattern={pattern}
        maxLength={maxLength}
        title={title}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        required={required}
        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
      />
    </div>
  );
}
