import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { PrinterIcon } from '../components/Icons';
import ReceiptModal from '../components/ReceiptModal';
import { banksApi } from '../api/banksApi';
import { collectionsApi, financeApi } from '../api/financeApi';
import { apiErrorMessage } from '../api/client';

function money(v) {
  return `₹${Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

const LOAN_TYPE_LABELS = { document: 'Document', gold: 'Gold Loan', interest: 'Interest Loan' };

export default function FinanceDetailPage() {
  const { id } = useParams();
  const [financeDoc, setDocument] = useState(null);
  const [collections, setCollections] = useState([]);
  const [banks, setBanks] = useState([]);
  const [receipt, setReceipt] = useState(null);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState(() => ({
    collection_date: new Date().toISOString().slice(0, 10), principal_collected: '0', profit_collected: '0',
    payment_method: 'cash', bank_account_id: '', cheque_number: '', cheque_date: '', narration: '',
  }));
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [showEditForm, setShowEditForm] = useState(false);
  const [editForm, setEditForm] = useState(null);
  const [editError, setEditError] = useState(null);
  const [editSubmitting, setEditSubmitting] = useState(false);

  function reload() {
    financeApi.get(id).then(setDocument);
    collectionsApi.listForFinance(id).then(setCollections);
  }

  useEffect(() => {
    reload();
    banksApi.list().then(setBanks).catch(() => {});
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  async function handleRecord(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const payload = { ...form, finance_document_id: id, bank_account_id: form.payment_method === 'cash' ? null : form.bank_account_id || null };
      await collectionsApi.record(payload);
      setShowForm(false);
      setForm((f) => ({ ...f, principal_collected: '0', profit_collected: '0', narration: '' }));
      reload();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not record the collection.'));
    } finally {
      setSubmitting(false);
    }
  }

  function openEditForm() {
    setEditError(null);
    setEditForm({
      due_date_mode: financeDoc.due_date ? 'custom' : 'none',
      due_date: financeDoc.due_date || '',
      tenure_days: '',
      patta_number: financeDoc.patta_number || '',
      survey_number: financeDoc.survey_number || '',
      gold_item_description: financeDoc.gold_item_description || '',
      gold_weight_grams: financeDoc.gold_weight_grams || '',
      gold_purity: financeDoc.gold_purity || '',
      narration: financeDoc.narration || '',
      remarks: financeDoc.remarks || '',
    });
    setShowEditForm(true);
  }

  async function handleUpdate(e) {
    e.preventDefault();
    setEditSubmitting(true);
    setEditError(null);
    try {
      const payload = {
        ...editForm,
        due_date: editForm.due_date_mode === 'custom' ? editForm.due_date : null,
        tenure_days: editForm.due_date_mode === 'auto' ? editForm.tenure_days : null,
      };
      delete payload.due_date_mode;
      await financeApi.update(id, payload);
      setShowEditForm(false);
      reload();
    } catch (err) {
      setEditError(apiErrorMessage(err, 'Could not update the finance document.'));
    } finally {
      setEditSubmitting(false);
    }
  }

  if (!financeDoc) {
    return <div className="p-8 text-slate-500">Loading…</div>;
  }

  const principalOutstanding = Number(financeDoc.principal_amount) - Number(financeDoc.principal_collected);
  const profitOutstanding = Number(financeDoc.profit_amount) - Number(financeDoc.profit_collected);

  return (
    <div className="min-h-screen bg-[#f4f6fb]">
      <AppHeader />
      <main className="w-full px-4 py-6 sm:px-6">
        <Link to="/finance" className="text-sm text-slate-500 hover:underline">← Back to finance</Link>

        <div className="mt-2 flex items-center justify-between">
          <h1 className="text-lg font-semibold text-slate-900">
            {financeDoc.document_number} <span className="font-normal text-slate-500">· {financeDoc.customer_name}</span>
          </h1>
          <div className="flex items-center gap-2">
            <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700">{LOAN_TYPE_LABELS[financeDoc.loan_type] || financeDoc.loan_type}</span>
            <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold capitalize text-slate-700">{financeDoc.status}</span>
          </div>
        </div>

        <div className="mt-2 flex flex-wrap items-center gap-3 text-sm text-slate-600">
          {financeDoc.loan_type === 'document' && (financeDoc.patta_number || financeDoc.survey_number) && (
            <span>Patta: {financeDoc.patta_number || '—'} · Survey: {financeDoc.survey_number || '—'}</span>
          )}
          {financeDoc.loan_type === 'gold' && (
            <span>{financeDoc.gold_item_description || 'Gold item'} · {financeDoc.gold_weight_grams || '—'}g · {financeDoc.gold_purity || '—'}</span>
          )}
          <span>Due: {financeDoc.due_date || 'Not set'}</span>
          {financeDoc.is_overdue && <span className="rounded bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700">Overdue by {financeDoc.overdue_days} day(s)</span>}
          <button onClick={openEditForm} className="text-indigo-600 hover:text-indigo-800 hover:underline">Edit details</button>
        </div>

        <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
          <Stat label="Principal" value={money(financeDoc.principal_amount)} />
          <Stat label="Principal outstanding" value={money(principalOutstanding)} />
          <Stat label="Profit" value={money(financeDoc.profit_amount)} />
          <Stat label="Profit outstanding" value={money(profitOutstanding)} />
        </div>

        {showEditForm && editForm && (
          <form onSubmit={handleUpdate} className="mt-4 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
            <h2 className="text-sm font-semibold text-slate-900">Edit finance document details</h2>
            <div className="mt-4 grid gap-4 sm:grid-cols-2">
              {financeDoc.loan_type === 'document' && (
                <>
                  <Field label="Patta number" value={editForm.patta_number} onChange={(v) => setEditForm((f) => ({ ...f, patta_number: v }))} />
                  <Field label="Survey number" value={editForm.survey_number} onChange={(v) => setEditForm((f) => ({ ...f, survey_number: v }))} />
                </>
              )}
              {financeDoc.loan_type === 'gold' && (
                <>
                  <Field label="Gold item description" value={editForm.gold_item_description} onChange={(v) => setEditForm((f) => ({ ...f, gold_item_description: v }))} required />
                  <Field label="Gold weight (grams)" value={editForm.gold_weight_grams} onChange={(v) => setEditForm((f) => ({ ...f, gold_weight_grams: v }))} required />
                  <Field label="Gold purity" value={editForm.gold_purity} onChange={(v) => setEditForm((f) => ({ ...f, gold_purity: v }))} />
                </>
              )}
              <div>
                <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Due date</label>
                <select value={editForm.due_date_mode} onChange={(e) => setEditForm((f) => ({ ...f, due_date_mode: e.target.value }))} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                  <option value="none">None</option>
                  <option value="auto">Auto (tenure in days from start date)</option>
                  <option value="custom">Custom date</option>
                </select>
              </div>
              {editForm.due_date_mode === 'auto' && (
                <Field label="Tenure (days)" value={editForm.tenure_days} onChange={(v) => setEditForm((f) => ({ ...f, tenure_days: v }))} required />
              )}
              {editForm.due_date_mode === 'custom' && (
                <Field label="Due date" type="date" value={editForm.due_date} onChange={(v) => setEditForm((f) => ({ ...f, due_date: v }))} required />
              )}
              <Field label="Narration" value={editForm.narration} onChange={(v) => setEditForm((f) => ({ ...f, narration: v }))} />
              <Field label="Remarks" value={editForm.remarks} onChange={(v) => setEditForm((f) => ({ ...f, remarks: v }))} />
            </div>
            {editError && <p className="mt-3 text-sm text-red-600">{editError}</p>}
            <div className="mt-4 flex gap-2">
              <button type="submit" disabled={editSubmitting} className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50">
                {editSubmitting ? 'Saving…' : 'Save changes'}
              </button>
              <button type="button" onClick={() => setShowEditForm(false)} className="rounded-md px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
            </div>
          </form>
        )}

        <div className="mt-6">
          <button
            onClick={() => setShowForm(true)}
            disabled={principalOutstanding <= 0 && profitOutstanding <= 0}
            className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-40"
          >
            Record Collection
          </button>
          {principalOutstanding <= 0 && profitOutstanding <= 0 && <span className="ml-3 text-sm text-green-700">Fully settled</span>}
        </div>

        {showForm && (
          <form onSubmit={handleRecord} className="mt-4 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
            <h2 className="text-sm font-semibold text-slate-900">Record a collection</h2>
            <div className="mt-4 grid gap-4 sm:grid-cols-2">
              <Field label="Collection date" type="date" value={form.collection_date} onChange={(v) => setForm((f) => ({ ...f, collection_date: v }))} required />
              <Field label="Principal collected" value={form.principal_collected} onChange={(v) => setForm((f) => ({ ...f, principal_collected: v }))} />
              <Field label="Profit collected" value={form.profit_collected} onChange={(v) => setForm((f) => ({ ...f, profit_collected: v }))} />
              <div>
                <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Payment method</label>
                <select value={form.payment_method} onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                  {['cash', 'bank', 'upi', 'cheque'].map((m) => <option key={m} value={m}>{m}</option>)}
                </select>
              </div>
              {form.payment_method !== 'cash' && (
                <div>
                  <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Bank account</label>
                  <select value={form.bank_account_id} onChange={(e) => setForm((f) => ({ ...f, bank_account_id: e.target.value }))} required className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                    <option value="" disabled>Select a bank account…</option>
                    {banks.map((b) => <option key={b.id} value={b.id}>{b.account_name}</option>)}
                  </select>
                </div>
              )}
              <Field label="Narration (optional)" value={form.narration} onChange={(v) => setForm((f) => ({ ...f, narration: v }))} />
            </div>
            {error && <p className="mt-3 text-sm text-red-600">{error}</p>}
            <div className="mt-4 flex gap-2">
              <button type="submit" disabled={submitting} className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50">
                {submitting ? 'Saving…' : 'Record'}
              </button>
              <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
            </div>
          </form>
        )}

        <div className="mt-6 overflow-x-auto rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <table className="w-full text-sm">
            <thead className="border-b border-slate-200 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-400">
              <tr>
                <th className="px-4 py-2">Date</th>
                <th className="px-4 py-2">Principal</th>
                <th className="px-4 py-2">Profit</th>
                <th className="px-4 py-2">Method</th>
                <th className="px-4 py-2">Narration</th>
                <th className="px-4 py-2 text-right">Print</th>
              </tr>
            </thead>
            <tbody>
              {collections.length === 0 && <tr><td colSpan={6} className="px-4 py-6 text-center text-slate-400">No collections recorded yet.</td></tr>}
              {collections.map((c) => (
                <tr key={c.id} className="border-b border-slate-100 last:border-0 hover:bg-indigo-50/40">
                  <td className="px-4 py-2 text-slate-600">{c.collection_date}</td>
                  <td className="px-4 py-2 text-slate-900 tabular-nums">{money(c.principal_collected)}</td>
                  <td className="px-4 py-2 text-slate-900 tabular-nums">{money(c.profit_collected)}</td>
                  <td className="px-4 py-2 capitalize text-slate-600">{c.payment_method}</td>
                  <td className="px-4 py-2 text-slate-500">{c.narration || '—'}</td>
                  <td className="px-4 py-2 text-right">
                    <button
                      type="button"
                      onClick={() =>
                        setReceipt({
                          title: 'Collection Receipt',
                          rows: [
                            ['Receipt ID', c.id?.slice(0, 8).toUpperCase()],
                            ['Date', c.collection_date],
                            ['Loan No', financeDoc.document_number],
                            ['Customer', financeDoc.customer_name],
                            ['Distributed Amt', money(financeDoc.principal_amount)],
                            ['Principal Paid', money(c.principal_collected)],
                            ['Profit Paid', money(c.profit_collected)],
                            ['Method', (c.payment_method ?? 'cash').toUpperCase()],
                            ['Narration', c.narration || '—'],
                          ],
                          totalLabel: 'Total Collected',
                          total: money(Number(c.principal_collected || 0) + Number(c.profit_collected || 0)),
                        })
                      }
                      title="Print Receipt"
                      className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
                    >
                      <PrinterIcon className="h-3.5 w-3.5" />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </main>
      <ReceiptModal receipt={receipt} onClose={() => setReceipt(null)} />
    </div>
  );
}

function Stat({ label, value }) {
  return (
    <div className="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
      <p className="text-xs uppercase tracking-wide text-slate-400">{label}</p>
      <p className="mt-1 text-lg font-semibold text-slate-900">{value}</p>
    </div>
  );
}

function Field({ label, value, onChange, required, type = 'text' }) {
  return (
    <div>
      <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">{label}</label>
      <input type={type} value={value} onChange={(e) => onChange(e.target.value)} required={required} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg" />
    </div>
  );
}
