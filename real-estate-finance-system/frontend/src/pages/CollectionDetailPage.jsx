import { useEffect, useMemo, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { CashIcon, PrinterIcon } from '../components/Icons';
import ReceiptModal from '../components/ReceiptModal';
import { banksApi } from '../api/banksApi';
import { apiErrorMessage } from '../api/client';
import { collectionsApi, financeApi } from '../api/financeApi';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

function buildSchedule(doc, collections) {
  const totalPayable = Number(doc.principal_amount || 0) + Number(doc.profit_amount || 0);
  const totalPaid = collections.reduce((s, c) => s + Number(c.principal_collected || 0) + Number(c.profit_collected || 0), 0);
  const count = 10;
  const perDue = totalPayable / count;
  const start = new Date(doc.start_date || new Date().toISOString().slice(0, 10));
  const end = doc.due_date ? new Date(doc.due_date) : new Date(start.getTime() + 30 * 86400000);
  const stepMs = Math.max(86400000, Math.round((end - start) / count));
  const todayStr = new Date().toISOString().slice(0, 10);

  let remainingPaid = totalPaid;
  const rows = [];
  for (let i = 0; i < count; i++) {
    const d = new Date(start.getTime() + stepMs * (i + 1));
    const dueDate = d.toISOString().slice(0, 10);
    const paidForThis = Math.min(perDue, Math.max(0, remainingPaid));
    remainingPaid = Math.max(0, remainingPaid - paidForThis);
    const balance = Math.max(0, perDue - paidForThis);
    let status = 'PENDING';
    if (balance <= 0.01) status = 'COMPLETED';
    else if (paidForThis > 0) status = 'PARTIAL';
    else if (dueDate < todayStr) status = 'OVERDUE';

    rows.push({
      no: i + 1,
      dueDate,
      installment: perDue,
      paid: paidForThis,
      balance,
      status,
    });
  }
  return rows;
}

const STATUS_BADGE = {
  COMPLETED: 'bg-emerald-100 text-emerald-700',
  PARTIAL: 'bg-amber-100 text-amber-700',
  OVERDUE: 'bg-rose-100 text-rose-700',
  PENDING: 'bg-slate-100 text-slate-600',
};

export default function CollectionDetailPage() {
  const { id } = useParams();
  const [doc, setDoc] = useState(null);
  const [collections, setCollections] = useState([]);
  const [banks, setBanks] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [collectDue, setCollectDue] = useState(null);
  const [showCloseModal, setShowCloseModal] = useState(false);
  const [closeRemarks, setCloseRemarks] = useState('');
  const [receipt, setReceipt] = useState(null);
  const [submitting, setSubmitting] = useState(false);

  const [form, setForm] = useState({
    collection_date: new Date().toISOString().slice(0, 10),
    principal_collected: '',
    profit_collected: '0',
    payment_method: 'cash',
    bank_account_id: '',
    narration: '',
  });

  function load() {
    setLoading(true);
    Promise.all([financeApi.get(id), collectionsApi.listForFinance(id), banksApi.list()])
      .then(([d, cols, bks]) => {
        setDoc(d);
        setCollections(cols);
        setBanks(bks);
      })
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  useEffect(load, [id]);

  const schedule = useMemo(() => (doc ? buildSchedule(doc, collections) : []), [doc, collections]);
  const totalPaid = collections.reduce((s, c) => s + Number(c.principal_collected || 0) + Number(c.profit_collected || 0), 0);

  function openCollectModal(dueRow) {
    setCollectDue(dueRow);
    setForm((f) => ({
      ...f,
      principal_collected: String(Math.round(dueRow.balance)),
      profit_collected: '0',
      narration: `Due #${dueRow.no} collection`,
    }));
  }

  async function handleCollect(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const res = await collectionsApi.record({
        finance_document_id: id,
        collection_date: form.collection_date,
        principal_collected: form.principal_collected || '0',
        profit_collected: form.profit_collected || '0',
        payment_method: form.payment_method,
        bank_account_id: form.payment_method === 'cash' ? null : form.bank_account_id || null,
        narration: form.narration || null,
      });
      const total = Number(form.principal_collected || 0) + Number(form.profit_collected || 0);
      setReceipt({
        title: 'Loan Collection Receipt',
        rows: [
          ['Receipt ID', res.collection_id?.slice(0, 8).toUpperCase() ?? 'COL'],
          ['Date', form.collection_date],
          ['Loan No', doc.document_number],
          ['Customer', doc.customer_name],
          ['Due #', collectDue ? `#${collectDue.no}` : '—'],
          ['Principal Paid', money(form.principal_collected || 0)],
          ['Profit Paid', money(form.profit_collected || 0)],
          ['Method', form.payment_method.toUpperCase()],
          ['Narration', form.narration || '—'],
        ],
        totalLabel: 'Amount Collected',
        total: money(total),
      });
      setCollectDue(null);
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not record collection.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleCloseLoan(e) {
    e.preventDefault();
    setSubmitting(true);
    try {
      await financeApi.close(id, closeRemarks || 'Loan closed');
      setShowCloseModal(false);
      load();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not close loan.'));
    } finally {
      setSubmitting(false);
    }
  }

  function printPaymentReceipt(c) {
    setReceipt({
      title: 'Loan Collection Receipt',
      rows: [
        ['Receipt ID', c.id?.slice(0, 8).toUpperCase()],
        ['Date', c.collection_date],
        ['Loan No', doc.document_number],
        ['Customer', doc.customer_name],
        ['Principal Paid', money(c.principal_collected)],
        ['Profit Paid', money(c.profit_collected)],
        ['Method', (c.payment_method ?? 'cash').toUpperCase()],
        ['Narration', c.narration || '—'],
      ],
      totalLabel: 'Amount Collected',
      total: money(Number(c.principal_collected || 0) + Number(c.profit_collected || 0)),
    });
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      {loading ? (
        <p className="p-8 text-sm text-slate-400">Loading loan…</p>
      ) : doc && (
        <main className="flex flex-1 flex-col gap-3 overflow-hidden p-4">
          {/* Top Bar */}
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200/80 bg-white px-4 py-2.5 shadow-card shrink-0">
            <div className="flex items-center gap-3">
              <Link to="/collections" className="rounded-lg border border-slate-200 px-3 py-1 text-xs font-medium text-slate-600 hover:bg-slate-50">
                &larr; Collection Workload
              </Link>
              <h1 className="text-sm font-bold text-slate-900">Collect &mdash; {doc.document_number}</h1>
              <span className={`rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase ${doc.status === 'closed' ? 'bg-slate-200 text-slate-700' : 'bg-emerald-100 text-emerald-700'}`}>
                {doc.status || 'ACTIVE'}
              </span>
            </div>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => window.print()}
                className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
              >
                <PrinterIcon className="h-3.5 w-3.5" />
                Print Statement
              </button>
              {doc.status !== 'closed' && (
                <button
                  type="button"
                  onClick={() => setShowCloseModal(true)}
                  className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700"
                >
                  Close Loan
                </button>
              )}
            </div>
          </div>

          {error && <p className="rounded-xl bg-rose-50 px-4 py-2 text-xs text-rose-700">{error}</p>}

          <div className="flex min-h-0 flex-1 gap-4 overflow-hidden">
            {/* Left: Loan Summary Card */}
            <section className="w-[300px] shrink-0 overflow-auto rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
              <div className="flex items-center gap-3 border-b border-slate-100 pb-3">
                <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-900 text-sm font-bold text-white">
                  {(doc.customer_name || 'C').charAt(0).toUpperCase()}
                </span>
                <div>
                  <p className="text-sm font-bold text-slate-900">{doc.customer_name}</p>
                  <p className="text-[11px] font-mono text-slate-400">{doc.customer_code}</p>
                </div>
              </div>

              <dl className="mt-3 space-y-2 text-xs">
                <div className="flex justify-between"><dt className="text-slate-400">Loan No</dt><dd className="font-mono font-semibold text-indigo-700">{doc.document_number}</dd></div>
                <div className="flex justify-between"><dt className="text-slate-400">Principal</dt><dd className="font-semibold tabular-nums">{money(doc.principal_amount)}</dd></div>
                <div className="flex justify-between"><dt className="text-slate-400">Profit</dt><dd className="font-semibold tabular-nums">{money(doc.profit_amount)}</dd></div>
                <div className="flex justify-between"><dt className="text-slate-400">Total Paid</dt><dd className="font-bold text-emerald-700 tabular-nums">{money(totalPaid)}</dd></div>
                <div className="flex justify-between border-t border-slate-100 pt-2"><dt className="text-slate-500 font-semibold">Pending Due</dt><dd className="font-bold text-rose-600 tabular-nums">{money(doc.total_outstanding)}</dd></div>
              </dl>

              <div className="mt-4 border-t border-slate-100 pt-3">
                <p className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Payment History ({collections.length})</p>
                <div className="mt-2 space-y-1.5">
                  {collections.map((c) => (
                    <div key={c.id} className="flex items-center justify-between rounded-lg border border-slate-100 bg-slate-50 px-2.5 py-1.5 text-[11px]">
                      <div>
                        <p className="font-semibold text-slate-800 tabular-nums">{money(Number(c.principal_collected || 0) + Number(c.profit_collected || 0))}</p>
                        <p className="text-[10px] text-slate-400">{c.collection_date} &middot; {c.payment_method}</p>
                      </div>
                      <button
                        type="button"
                        onClick={() => printPaymentReceipt(c)}
                        title="Print Receipt"
                        className="rounded border border-slate-200 bg-white p-1 text-slate-600 hover:text-indigo-700"
                      >
                        <PrinterIcon className="h-3.5 w-3.5" />
                      </button>
                    </div>
                  ))}
                </div>
              </div>
            </section>

            {/* Right: Due Schedule Table */}
            <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
              <div className="border-b border-slate-200 px-4 py-3 shrink-0">
                <h2 className="text-sm font-bold text-slate-900">Installment Schedule &amp; Collect</h2>
              </div>
              <div className="flex-1 overflow-auto">
                <table className="w-full text-left text-xs">
                  <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                    <tr>
                      <th className="px-4 py-2.5">#</th>
                      <th className="px-4 py-2.5">Due Date</th>
                      <th className="px-4 py-2.5 text-right">Due Amount</th>
                      <th className="px-4 py-2.5 text-right">Paid</th>
                      <th className="px-4 py-2.5 text-right">Balance</th>
                      <th className="px-4 py-2.5">Status</th>
                      <th className="px-4 py-2.5 text-right">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {schedule.map((row) => (
                      <tr key={row.no} className="hover:bg-indigo-50/40">
                        <td className="px-4 py-2.5 font-mono font-semibold text-slate-700">#{row.no}</td>
                        <td className="px-4 py-2.5 text-slate-600">{row.dueDate}</td>
                        <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-slate-900">{money(row.installment)}</td>
                        <td className="px-4 py-2.5 text-right tabular-nums text-emerald-700">{money(row.paid)}</td>
                        <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-rose-600">{money(row.balance)}</td>
                        <td className="px-4 py-2.5">
                          <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${STATUS_BADGE[row.status]}`}>{row.status}</span>
                        </td>
                        <td className="px-4 py-2.5 text-right">
                          {doc.status !== 'closed' && (
                            <button
                              type="button"
                              onClick={() => openCollectModal(row)}
                              className="inline-flex items-center gap-1 rounded-lg bg-indigo-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-indigo-700"
                            >
                              <CashIcon className="h-3.5 w-3.5" />
                              Collect
                            </button>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          </div>
        </main>
      )}

      {/* Collect Modal with Previous Partial Payment History */}
      {collectDue && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4">
          <form onSubmit={handleCollect} className="w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-5 shadow-2xl">
            <div className="flex items-center justify-between border-b border-slate-100 pb-2.5">
              <h3 className="text-sm font-bold text-slate-900">Collect &mdash; {doc.document_number} (Due #{collectDue.no})</h3>
              <button type="button" onClick={() => setCollectDue(null)} className="text-xs text-slate-400 hover:text-slate-600">✕</button>
            </div>

            {collections.length > 0 && (
              <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50/70 p-2.5 text-xs">
                <p className="text-[11px] font-bold text-amber-900">Previous Payment History (Partial Payments)</p>
                <div className="mt-1.5 max-h-24 space-y-1 overflow-auto">
                  {collections.slice(0, 5).map((c) => (
                    <div key={c.id} className="flex items-center justify-between rounded bg-white px-2 py-1 text-[11px]">
                      <span>{c.collection_date} &middot; {c.payment_method}</span>
                      <div className="flex items-center gap-2">
                        <span className="font-semibold text-emerald-700 tabular-nums">{money(Number(c.principal_collected || 0) + Number(c.profit_collected || 0))}</span>
                        <button type="button" onClick={() => printPaymentReceipt(c)} className="text-indigo-600 hover:text-indigo-800" title="Print Receipt">
                          <PrinterIcon className="h-3.5 w-3.5" />
                        </button>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}

            <div className="mt-3 grid grid-cols-2 gap-2.5 text-xs">
              <div>
                <label className="block text-[10px] font-semibold uppercase text-slate-500">Collection Date *</label>
                <input type="date" required value={form.collection_date} onChange={(e) => setForm((f) => ({ ...f, collection_date: e.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs" />
              </div>
              <div>
                <label className="block text-[10px] font-semibold uppercase text-slate-500">Payment Method</label>
                <select value={form.payment_method} onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                  <option value="cash">Cash</option>
                  <option value="bank">Bank</option>
                  <option value="upi">UPI</option>
                  <option value="cheque">Cheque</option>
                </select>
              </div>
              <div>
                <label className="block text-[10px] font-semibold uppercase text-slate-500">Principal Paid *</label>
                <input type="number" step="0.01" min="0" required value={form.principal_collected} onChange={(e) => setForm((f) => ({ ...f, principal_collected: e.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs" />
              </div>
              <div>
                <label className="block text-[10px] font-semibold uppercase text-slate-500">Profit Paid</label>
                <input type="number" step="0.01" min="0" value={form.profit_collected} onChange={(e) => setForm((f) => ({ ...f, profit_collected: e.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs" />
              </div>
              {form.payment_method !== 'cash' && (
                <div className="col-span-2">
                  <label className="block text-[10px] font-semibold uppercase text-slate-500">Bank Account *</label>
                  <select required value={form.bank_account_id} onChange={(e) => setForm((f) => ({ ...f, bank_account_id: e.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs">
                    <option value="">Select bank…</option>
                    {banks.map((b) => <option key={b.id} value={b.id}>{b.account_name}</option>)}
                  </select>
                </div>
              )}
              <div className="col-span-2">
                <label className="block text-[10px] font-semibold uppercase text-slate-500">Remarks</label>
                <input value={form.narration} onChange={(e) => setForm((f) => ({ ...f, narration: e.target.value }))} className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs" />
              </div>
            </div>

            <div className="mt-4 flex justify-end gap-2">
              <button type="button" onClick={() => setCollectDue(null)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600">Cancel</button>
              <button type="submit" disabled={submitting} className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
                {submitting ? 'Saving…' : 'Collect & Print Receipt'}
              </button>
            </div>
          </form>
        </div>
      )}

      {/* Close Loan Modal */}
      {showCloseModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4">
          <form onSubmit={handleCloseLoan} className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
            <h3 className="text-base font-bold text-slate-900">Close Loan &mdash; {doc.document_number}</h3>
            <p className="mt-1 text-xs text-slate-500">Customer: <strong>{doc.customer_name}</strong> &middot; Outstanding: <strong>{money(doc.total_outstanding)}</strong></p>
            <div className="mt-4">
              <label className="block text-[10px] font-semibold uppercase text-slate-500">Closing Remarks</label>
              <input value={closeRemarks} onChange={(e) => setCloseRemarks(e.target.value)} placeholder="Final settlement / closed..." className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-xs" />
            </div>
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={() => setShowCloseModal(false)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600">Cancel</button>
              <button type="submit" disabled={submitting} className="rounded-lg bg-rose-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-rose-700 disabled:opacity-50">
                {submitting ? 'Closing…' : 'Confirm Close Loan'}
              </button>
            </div>
          </form>
        </div>
      )}

      <ReceiptModal receipt={receipt} onClose={() => setReceipt(null)} />
    </div>
  );
}
