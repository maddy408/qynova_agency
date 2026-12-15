import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { CashIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import { financeApi } from '../api/financeApi';
import { apiErrorMessage } from '../api/client';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

export default function PendingDuesPage() {
  const [loans, setLoans] = useState([]);
  const [tab, setTab] = useState('all'); // 'all' | 'overdue'
  const [query, setQuery] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  useEffect(() => {
    setLoading(true);
    financeApi
      .search(undefined)
      .then(setLoans)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }, []);

  const today = new Date().toISOString().slice(0, 10);

  const pendingLoans = useMemo(() => {
    return loans.filter((l) => {
      if (l.status === 'closed') return false;
      const out = Number(l.total_outstanding || 0);
      if (out <= 0) return false;
      if (tab === 'overdue' && (!l.due_date || l.due_date >= today)) return false;
      const q = query.trim().toLowerCase();
      if (!q) return true;
      return [l.document_number, l.customer_code, l.customer_name, l.customer_mobile]
        .filter(Boolean)
        .some((v) => String(v).toLowerCase().includes(q));
    });
  }, [loans, tab, query, today]);

  const totalPendingAmount = pendingLoans.reduce((s, l) => s + Number(l.total_outstanding || 0), 0);
  const uniqueCustomers = new Set(pendingLoans.map((l) => l.customer_id)).size;
  const paged = usePagination(pendingLoans, page, pageSize);

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />
      <main className="flex flex-1 flex-col gap-3 overflow-hidden p-4">
        <div className="flex flex-wrap items-center justify-between gap-3 shrink-0">
          <div className="flex items-center gap-2">
            <h1 className="text-base font-bold text-slate-900">Pending Dues &amp; Arrears</h1>
            <div className="ml-2 flex rounded-lg bg-slate-200/70 p-0.5 text-xs">
              <button
                type="button"
                onClick={() => { setTab('all'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-semibold ${tab === 'all' ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-600'}`}
              >
                All Pending ({pendingLoans.length})
              </button>
              <button
                type="button"
                onClick={() => { setTab('overdue'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-semibold ${tab === 'overdue' ? 'bg-rose-600 text-white shadow-sm' : 'text-slate-600'}`}
              >
                Overdue Only
              </button>
            </div>
          </div>

          <div className="flex items-center gap-3">
            <div className="rounded-xl border border-slate-200 bg-white px-3.5 py-1.5 text-xs shadow-sm">
              <span className="text-slate-400">Pending Customers: </span>
              <strong className="text-slate-900">{uniqueCustomers}</strong>
            </div>
            <div className="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-1.5 text-xs shadow-sm">
              <span className="text-rose-600">Total Pending Dues: </span>
              <strong className="text-rose-700 tabular-nums">{money(totalPendingAmount)}</strong>
            </div>
          </div>
        </div>

        <div className="flex items-center gap-2 shrink-0">
          <input
            value={query}
            onChange={(e) => { setQuery(e.target.value); setPage(1); }}
            placeholder="Search customer, code, mobile, loan no..."
            className="w-full max-w-md rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs shadow-sm"
          />
        </div>

        {error && <p className="rounded-xl bg-rose-50 px-4 py-2 text-xs text-rose-700">{error}</p>}

        <div className="flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex-1 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-4 py-2.5">Loan No</th>
                  <th className="px-4 py-2.5">Customer</th>
                  <th className="px-4 py-2.5">Mobile</th>
                  <th className="px-4 py-2.5">Due Date</th>
                  <th className="px-4 py-2.5 text-right">Principal</th>
                  <th className="px-4 py-2.5 text-right">Pending Balance</th>
                  <th className="px-4 py-2.5 text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {loading && <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-400">Loading…</td></tr>}
                {!loading && paged.pageItems.length === 0 && <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-400">No pending dues found.</td></tr>}
                {!loading && paged.pageItems.map((l) => {
                  const isOverdue = l.due_date && l.due_date < today;
                  return (
                    <tr key={l.id} className="hover:bg-indigo-50/40">
                      <td className="px-4 py-2.5 font-mono font-semibold text-indigo-700">{l.document_number}</td>
                      <td className="px-4 py-2.5">
                        <div className="font-semibold text-slate-900">{l.customer_name}</div>
                        <div className="text-[10px] font-mono text-slate-400">{l.customer_code}</div>
                      </td>
                      <td className="px-4 py-2.5 text-slate-600">{l.customer_mobile || '—'}</td>
                      <td className="px-4 py-2.5">
                        <span className={isOverdue ? 'font-semibold text-rose-600' : 'text-slate-600'}>
                          {l.due_date || '—'} {isOverdue && '(Overdue)'}
                        </span>
                      </td>
                      <td className="px-4 py-2.5 text-right tabular-nums text-slate-700">{money(l.principal_amount)}</td>
                      <td className="px-4 py-2.5 text-right font-bold tabular-nums text-rose-600">{money(l.total_outstanding)}</td>
                      <td className="px-4 py-2.5 text-right">
                        <Link
                          to={`/collections/${l.id}`}
                          className="inline-flex items-center gap-1 rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-semibold text-white hover:bg-indigo-700"
                        >
                          <CashIcon className="h-3.5 w-3.5" />
                          Collect
                        </Link>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
          <Pagination total={paged.total} page={paged.currentPage} pageSize={pageSize} onPageChange={setPage} onPageSizeChange={setPageSize} />
        </div>
      </main>
    </div>
  );
}
