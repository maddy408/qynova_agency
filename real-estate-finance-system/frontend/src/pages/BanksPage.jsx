import { useEffect, useState } from 'react';
import AppHeader from '../components/AppHeader';
import { ArrowDownIcon, ArrowUpIcon, EditIcon, PrinterIcon, TrashIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import ReceiptModal from '../components/ReceiptModal';
import { banksApi } from '../api/banksApi';
import { apiErrorMessage } from '../api/client';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

export default function BanksPage() {
  const [accounts, setAccounts] = useState([]);
  const [selectedAccountId, setSelectedAccountId] = useState(null);
  const [transactions, setTransactions] = useState([]);
  const [loading, setLoading] = useState(true);
  const [leftTab, setLeftTab] = useState('txn'); // 'txn' | 'new' | 'edit'
  const [editingBankId, setEditingBankId] = useState(null);
  const [createForm, setCreateForm] = useState({ account_name: '', bank_name: '', account_number: '', ifsc_code: '', opening_balance: '0' });
  const [txnType, setTxnType] = useState('deposit');
  const [txnAmount, setTxnAmount] = useState('');
  const [txnNarration, setTxnNarration] = useState('');
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [receipt, setReceipt] = useState(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  function loadAccounts() {
    setLoading(true);
    banksApi
      .list()
      .then((list) => {
        setAccounts(list);
        if (list.length > 0 && !selectedAccountId) {
          setSelectedAccountId(list[0].id);
        }
      })
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    loadAccounts();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!selectedAccountId) return;
    banksApi
      .listTransactions(selectedAccountId)
      .then(setTransactions)
      .catch((err) => setError(apiErrorMessage(err)));
  }, [selectedAccountId]);

  const selectedAccount = accounts.find((a) => a.id === selectedAccountId) ?? null;
  const paged = usePagination(transactions, page, pageSize);

  async function handleCreate(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      if (leftTab === 'edit' && editingBankId) {
        await banksApi.update(editingBankId, createForm);
        setEditingBankId(null);
        setLeftTab('txn');
        loadAccounts();
      } else {
        const created = await banksApi.create(createForm);
        setLeftTab('txn');
        setSelectedAccountId(created.id);
        loadAccounts();
      }
      setCreateForm({ account_name: '', bank_name: '', account_number: '', ifsc_code: '', opening_balance: '0' });
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not save the bank account.'));
    } finally {
      setSubmitting(false);
    }
  }

  function startEditBank(account) {
    setEditingBankId(account.id);
    setCreateForm({
      account_name: account.account_name ?? '',
      bank_name: account.bank_name ?? '',
      account_number: account.account_number ?? '',
      ifsc_code: account.ifsc_code ?? '',
      opening_balance: '0',
    });
    setLeftTab('edit');
    setError(null);
  }

  async function handleDeleteBank(account) {
    if (!window.confirm(`Delete bank account "${account.account_name}"?`)) return;
    try {
      await banksApi.delete(account.id);
      if (selectedAccountId === account.id) setSelectedAccountId(null);
      loadAccounts();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not delete bank account.'));
    }
  }

  async function handleTransaction(e) {
    e.preventDefault();
    if (!selectedAccountId) return;
    setSubmitting(true);
    setError(null);
    try {
      if (txnType === 'deposit') {
        await banksApi.deposit(selectedAccountId, txnAmount, txnNarration || undefined);
      } else {
        await banksApi.withdraw(selectedAccountId, txnAmount, txnNarration || undefined);
      }
      setReceipt({
        title: txnType === 'deposit' ? 'Bank Deposit Slip' : 'Bank Withdrawal Slip',
        rows: [
          ['Date', new Date().toISOString().slice(0, 10)],
          ['Account', selectedAccount?.account_name ?? '—'],
          ['Bank', selectedAccount?.bank_name ?? '—'],
          ['Type', txnType.toUpperCase()],
          ['Narration', txnNarration || '—'],
        ],
        totalLabel: 'Amount',
        total: money(txnAmount),
      });
      setTxnAmount('');
      setTxnNarration('');
      loadAccounts();
      const txns = await banksApi.listTransactions(selectedAccountId);
      setTransactions(txns);
    } catch (err) {
      setError(apiErrorMessage(err, 'Transaction failed.'));
    } finally {
      setSubmitting(false);
    }
  }

  function printTxn(t) {
    setReceipt({
      title: t.transaction_type === 'deposit' ? 'Bank Deposit Slip' : 'Bank Withdrawal Slip',
      rows: [
        ['Receipt ID', t.id?.slice(0, 8).toUpperCase()],
        ['Date', t.transaction_date],
        ['Account', selectedAccount?.account_name ?? '—'],
        ['Bank', selectedAccount?.bank_name ?? '—'],
        ['Type', (t.transaction_type ?? '').toUpperCase()],
        ['Narration', t.narration || '—'],
      ],
      totalLabel: 'Amount',
      total: money(t.amount),
    });
  }

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 gap-4 overflow-hidden p-4">
        {/* LEFT: Compact non-scrolling Bank Form */}
        <section className="flex w-[340px] shrink-0 flex-col justify-between rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="flex rounded-lg bg-slate-100 p-0.5 text-xs">
              <button
                type="button"
                onClick={() => { setLeftTab('txn'); setError(null); }}
                className={`flex-1 rounded-md py-1.5 font-semibold transition-colors ${leftTab === 'txn' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                Deposit / Withdraw
              </button>
              <button
                type="button"
                onClick={() => { setLeftTab('new'); setError(null); }}
                className={`flex-1 rounded-md py-1.5 font-semibold transition-colors ${leftTab === 'new' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                + New Bank
              </button>
            </div>

            {leftTab === 'txn' ? (
              <form id="bank-txn-form" onSubmit={handleTransaction} className="mt-3 space-y-2.5 text-xs">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Account</label>
                  <select
                    required
                    value={selectedAccountId ?? ''}
                    onChange={(e) => { setSelectedAccountId(e.target.value); setPage(1); }}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  >
                    {accounts.map((a) => (
                      <option key={a.id} value={a.id}>{a.account_name} ({money(a.current_balance)})</option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Transaction Type</label>
                  <div className="mt-1 grid grid-cols-2 gap-2">
                    <button
                      type="button"
                      onClick={() => setTxnType('deposit')}
                      className={`inline-flex items-center justify-center gap-1 rounded-lg border py-1.5 font-semibold ${txnType === 'deposit' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 text-slate-600'}`}
                    >
                      <ArrowDownIcon className="h-3.5 w-3.5" />
                      Deposit
                    </button>
                    <button
                      type="button"
                      onClick={() => setTxnType('withdraw')}
                      className={`inline-flex items-center justify-center gap-1 rounded-lg border py-1.5 font-semibold ${txnType === 'withdraw' ? 'border-amber-600 bg-amber-600 text-white' : 'border-slate-200 text-slate-600'}`}
                    >
                      <ArrowUpIcon className="h-3.5 w-3.5" />
                      Withdraw
                    </button>
                  </div>
                </div>

                <Field label="Amount *" value={txnAmount} onChange={setTxnAmount} required />
                <Field label="Narration (optional)" value={txnNarration} onChange={setTxnNarration} />
              </form>
            ) : (
              <form id="bank-create-form" onSubmit={handleCreate} className="mt-3 space-y-2.5 text-xs">
                <Field label="Account name *" value={createForm.account_name} onChange={(v) => setCreateForm((f) => ({ ...f, account_name: v }))} required />
                <Field label="Bank name" value={createForm.bank_name} onChange={(v) => setCreateForm((f) => ({ ...f, bank_name: v }))} />
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Account no" value={createForm.account_number} onChange={(v) => setCreateForm((f) => ({ ...f, account_number: v }))} />
                  <Field label="IFSC code" value={createForm.ifsc_code} onChange={(v) => setCreateForm((f) => ({ ...f, ifsc_code: v }))} />
                </div>
                {leftTab !== 'edit' && (
                  <Field label="Opening balance" value={createForm.opening_balance} onChange={(v) => setCreateForm((f) => ({ ...f, opening_balance: v }))} />
                )}
              </form>
            )}

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          <button
            type="submit"
            form={leftTab === 'txn' ? 'bank-txn-form' : 'bank-create-form'}
            disabled={submitting || (leftTab === 'txn' && !selectedAccountId)}
            className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
          >
            {submitting ? 'Saving…' : leftTab === 'txn' ? 'Confirm & Print Slip' : leftTab === 'edit' ? 'Update Bank Account' : 'Create Bank Account'}
          </button>
        </section>

        {/* RIGHT: Account Cards + Scrollable Transactions Table + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex flex-wrap items-center gap-3 border-b border-slate-200 px-4 py-3 shrink-0">
            {loading ? (
              <p className="text-xs text-slate-400">Loading accounts…</p>
            ) : (
              accounts.map((a) => {
                const active = a.id === selectedAccountId;
                return (
                  <div
                    key={a.id}
                    className={`flex items-center gap-3 rounded-xl border px-3.5 py-2 text-left transition-all ${active ? 'border-indigo-500 bg-indigo-50/70 shadow-sm' : 'border-slate-200 bg-white hover:bg-slate-50'}`}
                  >
                    <button
                      type="button"
                      onClick={() => { setSelectedAccountId(a.id); setPage(1); }}
                      className="flex items-center gap-3 text-left"
                    >
                      <div>
                        <p className="text-xs font-bold text-slate-900">{a.account_name}</p>
                        <p className="text-[10px] text-slate-400">{a.bank_name} {a.account_number && `· ${a.account_number}`}</p>
                      </div>
                      <span className="text-sm font-bold text-indigo-700 tabular-nums">{money(a.current_balance)}</span>
                    </button>
                    <div className="flex items-center gap-1 border-l border-slate-200 pl-2">
                      <button
                        type="button"
                        onClick={() => startEditBank(a)}
                        title="Edit Bank"
                        className="rounded p-1 text-slate-500 hover:bg-indigo-100 hover:text-indigo-700"
                      >
                        <EditIcon className="h-3.5 w-3.5" />
                      </button>
                      <button
                        type="button"
                        onClick={() => handleDeleteBank(a)}
                        title="Delete Bank"
                        className="rounded p-1 text-rose-500 hover:bg-rose-50"
                      >
                        <TrashIcon className="h-3.5 w-3.5" />
                      </button>
                    </div>
                  </div>
                );
              })
            )}
          </div>

          <div className="flex-1 overflow-auto">
            <table className="w-full text-left text-xs">
              <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <tr>
                  <th className="px-4 py-2.5">Date</th>
                  <th className="px-4 py-2.5">Type</th>
                  <th className="px-4 py-2.5 text-right">Amount</th>
                  <th className="px-4 py-2.5">Narration</th>
                  <th className="px-4 py-2.5 text-right">Print</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {paged.pageItems.length === 0 ? (
                  <tr>
                    <td colSpan={5} className="px-4 py-8 text-center text-slate-400">No transactions yet for this account.</td>
                  </tr>
                ) : (
                  paged.pageItems.map((t) => (
                    <tr key={t.id} className="hover:bg-indigo-50/40 transition-colors">
                      <td className="px-4 py-2.5 text-slate-600">{t.transaction_date}</td>
                      <td className="px-4 py-2.5">
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold capitalize ${t.transaction_type === 'deposit' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>
                          {t.transaction_type}
                        </span>
                      </td>
                      <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-slate-900">{money(t.amount)}</td>
                      <td className="px-4 py-2.5 text-slate-500">{t.narration || '—'}</td>
                      <td className="px-4 py-2.5 text-right">
                        <button
                          type="button"
                          onClick={() => printTxn(t)}
                          title="Print Slip"
                          aria-label="Print Slip"
                          className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
                        >
                          <PrinterIcon className="h-3.5 w-3.5" />
                        </button>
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

function Field({ label, value, onChange, required }) {
  return (
    <div>
      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">{label}</label>
      <input
        value={value}
        onChange={(e) => onChange(e.target.value)}
        required={required}
        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
      />
    </div>
  );
}
