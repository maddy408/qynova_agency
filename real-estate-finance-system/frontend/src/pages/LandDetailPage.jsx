import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { landSalesApi, landsApi } from '../api/landsApi';
import { apiErrorMessage } from '../api/client';

function money(v) {
  return `₹${Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

export default function LandDetailPage() {
  const { id } = useParams();
  const [land, setLand] = useState(null);
  const [offerSummary, setOfferSummary] = useState(null);
  const [sellers, setSellers] = useState([]);
  const [buyers, setBuyers] = useState([]);
  const [sale, setSale] = useState(null);
  const [payments, setPayments] = useState([]);
  const [error, setError] = useState(null);

  function reload() {
    landsApi.get(id).then(setLand);
    landsApi.listRateOffers(id).then(setOfferSummary);
    landsApi.listSellers(id).then(setSellers);
    landsApi.listBuyers(id).then(setBuyers);
    landSalesApi.listForLand(id).then((sales) => {
      const confirmed = sales[0] ?? null;
      setSale(confirmed);
      if (confirmed) {
        landSalesApi.listPayments(confirmed.id).then(setPayments);
      }
    });
  }

  useEffect(reload, [id]);

  if (!land) {
    return <div className="p-8 text-slate-500">Loading…</div>;
  }

  return (
    <div className="min-h-screen bg-[#f4f6fb]">
      <AppHeader />
      <main className="w-full px-4 py-6 sm:px-6">
        <Link to="/lands" className="text-sm text-slate-500 hover:underline">← Back to lands</Link>

        <div className="mt-2 flex items-center justify-between">
          <h1 className="text-lg font-semibold text-slate-900">
            {land.land_name} <span className="font-normal text-slate-500">· {land.survey_number || 'no survey number'}</span>
          </h1>
          <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold capitalize text-slate-700">{land.status.replaceAll('_', ' ')}</span>
        </div>

        <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
          <Stat label="Total cent" value={land.total_cent} />
          <Stat label="Rate / cent" value={money(land.rate_per_cent)} />
          <Stat label="Total value" value={money(land.total_land_value)} />
          <Stat label="Owner" value={land.owner_name || '—'} />
        </div>

        {error && <p className="mt-3 text-sm text-red-600">{error}</p>}

        <RateOffers landId={id} summary={offerSummary} onChanged={reload} />
        <Sellers landId={id} sellers={sellers} onChanged={reload} />
        <Buyers landId={id} buyers={buyers} onChanged={reload} />

        {land.status !== 'sold' && (
          <ConfirmSale landId={id} sellers={sellers} buyers={buyers} onError={setError} onConfirmed={reload} />
        )}

        {sale && <SaleAndPayments sale={sale} payments={payments} onError={setError} onChanged={reload} />}
      </main>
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

function Section({ title, children }) {
  return (
    <div className="mt-6 rounded-2xl border border-slate-200/80 bg-white p-6 shadow-card">
      <h2 className="text-sm font-semibold text-slate-900">{title}</h2>
      {children}
    </div>
  );
}

function RateOffers({ landId, summary, onChanged }) {
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState({ person_name: '', mobile: '', cent: '', rate_per_cent: '', profit_interest: '', remarks: '' });
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await landsApi.addRateOffer(landId, form);
      setShowForm(false);
      setForm({ person_name: '', mobile: '', cent: '', rate_per_cent: '', profit_interest: '', remarks: '' });
      onChanged();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not record the offer.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Section title="Person-wise rate comparison">
      {summary && (
        <div className="mt-2 flex gap-6 text-sm text-slate-600">
          <span>Highest: <strong className="text-slate-900">{summary.highest_rate ? money(summary.highest_rate) : '—'}</strong></span>
          <span>Lowest: <strong className="text-slate-900">{summary.lowest_rate ? money(summary.lowest_rate) : '—'}</strong></span>
          <span>Average: <strong className="text-slate-900">{summary.average_rate ? money(summary.average_rate) : '—'}</strong></span>
        </div>
      )}
      <button onClick={() => setShowForm(true)} className="mt-3 rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700">
        + Add Offer
      </button>

      {showForm && (
        <form onSubmit={handleSubmit} className="mt-3 rounded-lg border border-slate-200 p-4">
          <div className="grid gap-3 sm:grid-cols-3">
            <Field label="Person name" value={form.person_name} onChange={(v) => setForm((f) => ({ ...f, person_name: v }))} required />
            <Field label="Mobile" value={form.mobile} onChange={(v) => setForm((f) => ({ ...f, mobile: v }))} />
            <Field label="Cent" value={form.cent} onChange={(v) => setForm((f) => ({ ...f, cent: v }))} required />
            <Field label="Rate per cent" value={form.rate_per_cent} onChange={(v) => setForm((f) => ({ ...f, rate_per_cent: v }))} required />
            <Field label="Profit" value={form.profit_interest} onChange={(v) => setForm((f) => ({ ...f, profit_interest: v }))} />
            <Field label="Remarks" value={form.remarks} onChange={(v) => setForm((f) => ({ ...f, remarks: v }))} />
          </div>
          {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
          <div className="mt-3 flex gap-2">
            <button type="submit" disabled={submitting} className="rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700 disabled:opacity-50">
              {submitting ? 'Saving…' : 'Save'}
            </button>
            <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
          </div>
        </form>
      )}

      <table className="mt-3 w-full text-sm">
        <thead className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-400">
          <tr>
            <th className="py-1.5">Person</th>
            <th className="py-1.5">Cent</th>
            <th className="py-1.5">Rate</th>
            <th className="py-1.5">Total</th>
            <th className="py-1.5">Remarks</th>
          </tr>
        </thead>
        <tbody>
          {(summary?.offers ?? []).length === 0 && <tr><td colSpan={5} className="py-3 text-center text-slate-400">No offers recorded yet.</td></tr>}
          {(summary?.offers ?? []).map((o) => (
            <tr key={o.id} className="border-b border-slate-100 last:border-0">
              <td className="py-1.5 font-medium text-slate-900">{o.person_name}</td>
              <td className="py-1.5 text-slate-600">{o.total_cent}</td>
              <td className="py-1.5 text-slate-600">{money(o.rate_per_cent)}</td>
              <td className="py-1.5 text-slate-900">{money(o.total_value)}</td>
              <td className="py-1.5 text-slate-500">{o.remarks || '—'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </Section>
  );
}

function Sellers({ landId, sellers, onChanged }) {
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState({ seller_name: '', contact: '', address: '', expected_amount: '', purchase_rate: '' });
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await landsApi.addSeller(landId, form);
      setShowForm(false);
      setForm({ seller_name: '', contact: '', address: '', expected_amount: '', purchase_rate: '' });
      onChanged();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not add the seller.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Section title="Sellers">
      <button onClick={() => setShowForm(true)} className="mt-3 rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700">
        + Add Seller
      </button>
      {showForm && (
        <form onSubmit={handleSubmit} className="mt-3 rounded-lg border border-slate-200 p-4">
          <div className="grid gap-3 sm:grid-cols-3">
            <Field label="Seller name" value={form.seller_name} onChange={(v) => setForm((f) => ({ ...f, seller_name: v }))} required />
            <Field label="Contact" value={form.contact} onChange={(v) => setForm((f) => ({ ...f, contact: v }))} />
            <Field label="Address" value={form.address} onChange={(v) => setForm((f) => ({ ...f, address: v }))} />
            <Field label="Expected amount" value={form.expected_amount} onChange={(v) => setForm((f) => ({ ...f, expected_amount: v }))} />
            <Field label="Purchase rate (per cent)" value={form.purchase_rate} onChange={(v) => setForm((f) => ({ ...f, purchase_rate: v }))} />
          </div>
          {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
          <div className="mt-3 flex gap-2">
            <button type="submit" disabled={submitting} className="rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700 disabled:opacity-50">
              {submitting ? 'Saving…' : 'Save'}
            </button>
            <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
          </div>
        </form>
      )}
      <table className="mt-3 w-full text-sm">
        <thead className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-400">
          <tr><th className="py-1.5">Name</th><th className="py-1.5">Contact</th><th className="py-1.5">Expected</th><th className="py-1.5">Purchase rate</th></tr>
        </thead>
        <tbody>
          {sellers.length === 0 && <tr><td colSpan={4} className="py-3 text-center text-slate-400">No sellers yet.</td></tr>}
          {sellers.map((s) => (
            <tr key={s.id} className="border-b border-slate-100 last:border-0">
              <td className="py-1.5 font-medium text-slate-900">{s.seller_name}</td>
              <td className="py-1.5 text-slate-600">{s.contact || '—'}</td>
              <td className="py-1.5 text-slate-600">{money(s.expected_amount)}</td>
              <td className="py-1.5 text-slate-600">{money(s.purchase_rate)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </Section>
  );
}

function Buyers({ landId, buyers, onChanged }) {
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState({ buyer_name: '', contact: '', address: '', offer_amount: '', advance: '0' });
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await landsApi.addBuyer(landId, form);
      setShowForm(false);
      setForm({ buyer_name: '', contact: '', address: '', offer_amount: '', advance: '0' });
      onChanged();
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not add the buyer offer.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Section title="Buyer offers">
      <button onClick={() => setShowForm(true)} className="mt-3 rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700">
        + Add Buyer Offer
      </button>
      {showForm && (
        <form onSubmit={handleSubmit} className="mt-3 rounded-lg border border-slate-200 p-4">
          <div className="grid gap-3 sm:grid-cols-3">
            <Field label="Buyer name" value={form.buyer_name} onChange={(v) => setForm((f) => ({ ...f, buyer_name: v }))} required />
            <Field label="Contact" value={form.contact} onChange={(v) => setForm((f) => ({ ...f, contact: v }))} />
            <Field label="Address" value={form.address} onChange={(v) => setForm((f) => ({ ...f, address: v }))} />
            <Field label="Offer amount" value={form.offer_amount} onChange={(v) => setForm((f) => ({ ...f, offer_amount: v }))} required />
            <Field label="Advance" value={form.advance} onChange={(v) => setForm((f) => ({ ...f, advance: v }))} />
          </div>
          {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
          <div className="mt-3 flex gap-2">
            <button type="submit" disabled={submitting} className="rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-700 disabled:opacity-50">
              {submitting ? 'Saving…' : 'Save'}
            </button>
            <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
          </div>
        </form>
      )}
      <table className="mt-3 w-full text-sm">
        <thead className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-400">
          <tr><th className="py-1.5">Name</th><th className="py-1.5">Contact</th><th className="py-1.5">Offer</th><th className="py-1.5">Advance</th><th className="py-1.5">Balance</th></tr>
        </thead>
        <tbody>
          {buyers.length === 0 && <tr><td colSpan={5} className="py-3 text-center text-slate-400">No buyer offers yet.</td></tr>}
          {buyers.map((b) => (
            <tr key={b.id} className="border-b border-slate-100 last:border-0">
              <td className="py-1.5 font-medium text-slate-900">{b.buyer_name}</td>
              <td className="py-1.5 text-slate-600">{b.contact || '—'}</td>
              <td className="py-1.5 text-slate-900">{money(b.offer_amount)}</td>
              <td className="py-1.5 text-slate-600">{money(b.advance)}</td>
              <td className="py-1.5 text-slate-600">{money(b.balance)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </Section>
  );
}

function ConfirmSale({ landId, sellers, buyers, onError, onConfirmed }) {
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState(() => ({ seller_id: '', buyer_id: '', sale_amount: '', sale_date: new Date().toISOString().slice(0, 10), agreement_details: '' }));
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    onError(null);
    try {
      await landSalesApi.confirm(landId, { ...form, seller_id: form.seller_id || null });
      setShowForm(false);
      onConfirmed();
    } catch (err) {
      onError(apiErrorMessage(err, 'Could not confirm the sale.'));
    } finally {
      setSubmitting(false);
    }
  }

  if (buyers.length === 0) {
    return null;
  }

  return (
    <Section title="Confirm Sale">
      {!showForm && (
        <button onClick={() => setShowForm(true)} className="mt-3 rounded-md bg-green-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-500">
          Confirm a Sale
        </button>
      )}
      {showForm && (
        <form onSubmit={handleSubmit} className="mt-3 rounded-lg border border-slate-200 p-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Buyer</label>
              <select value={form.buyer_id} onChange={(e) => setForm((f) => ({ ...f, buyer_id: e.target.value }))} required className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                <option value="" disabled>Select a buyer…</option>
                {buyers.map((b) => <option key={b.id} value={b.id}>{b.buyer_name} ({money(b.offer_amount)})</option>)}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Seller (optional)</label>
              <select value={form.seller_id} onChange={(e) => setForm((f) => ({ ...f, seller_id: e.target.value }))} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                <option value="">None</option>
                {sellers.map((s) => <option key={s.id} value={s.id}>{s.seller_name}</option>)}
              </select>
            </div>
            <Field label="Sale amount" value={form.sale_amount} onChange={(v) => setForm((f) => ({ ...f, sale_amount: v }))} required />
            <Field label="Sale date" type="date" value={form.sale_date} onChange={(v) => setForm((f) => ({ ...f, sale_date: v }))} required />
          </div>
          <div className="mt-3">
            <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Agreement details</label>
            <textarea value={form.agreement_details} onChange={(e) => setForm((f) => ({ ...f, agreement_details: e.target.value }))} rows={2} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg" />
          </div>
          <div className="mt-3 flex gap-2">
            <button type="submit" disabled={submitting} className="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50">
              {submitting ? 'Confirming…' : 'Confirm Sale'}
            </button>
            <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
          </div>
        </form>
      )}
    </Section>
  );
}

function SaleAndPayments({ sale, payments, onError, onChanged }) {
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState(() => ({ payment_type: 'advance', amount: '', payment_date: new Date().toISOString().slice(0, 10), payment_method: 'cash', bank_account_id: '', narration: '' }));
  const [submitting, setSubmitting] = useState(false);

  const outstanding = Number(sale.sale_amount) - Number(sale.amount_collected);

  async function handleSubmit(e) {
    e.preventDefault();
    setSubmitting(true);
    onError(null);
    try {
      await landSalesApi.recordPayment(sale.id, { ...form, bank_account_id: form.payment_method === 'cash' ? null : form.bank_account_id || null });
      setShowForm(false);
      setForm((f) => ({ ...f, amount: '', narration: '' }));
      onChanged();
    } catch (err) {
      onError(apiErrorMessage(err, 'Could not record the payment.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Section title="Land Sale">
      <div className="mt-2 grid grid-cols-2 gap-4 sm:grid-cols-4">
        <Stat label="Sale amount" value={money(sale.sale_amount)} />
        <Stat label="Collected" value={money(sale.amount_collected)} />
        <Stat label="Outstanding" value={money(outstanding)} />
        <Stat label="Profit" value={money(sale.profit_amount)} />
      </div>

      <button
        onClick={() => setShowForm(true)}
        disabled={outstanding <= 0}
        className="mt-4 rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-40"
      >
        Record Payment
      </button>
      {outstanding <= 0 && <span className="ml-3 text-sm text-green-700">Fully settled</span>}

      {showForm && (
        <form onSubmit={handleSubmit} className="mt-3 rounded-lg border border-slate-200 p-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Payment type</label>
              <select value={form.payment_type} onChange={(e) => setForm((f) => ({ ...f, payment_type: e.target.value }))} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                {['advance', 'balance', 'installment'].map((t) => <option key={t} value={t}>{t}</option>)}
              </select>
            </div>
            <Field label="Amount" value={form.amount} onChange={(v) => setForm((f) => ({ ...f, amount: v }))} required />
            <Field label="Payment date" type="date" value={form.payment_date} onChange={(v) => setForm((f) => ({ ...f, payment_date: v }))} required />
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Payment method</label>
              <select value={form.payment_method} onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))} className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm rounded-lg">
                {['cash', 'bank', 'upi', 'cheque'].map((m) => <option key={m} value={m}>{m}</option>)}
              </select>
            </div>
          </div>
          <div className="mt-3 flex gap-2">
            <button type="submit" disabled={submitting} className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 transition-colors disabled:opacity-50">
              {submitting ? 'Saving…' : 'Record'}
            </button>
            <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
          </div>
        </form>
      )}

      <table className="mt-4 w-full text-sm">
        <thead className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-400">
          <tr><th className="py-1.5">Date</th><th className="py-1.5">Type</th><th className="py-1.5">Amount</th><th className="py-1.5">Method</th></tr>
        </thead>
        <tbody>
          {payments.length === 0 && <tr><td colSpan={4} className="py-3 text-center text-slate-400">No payments recorded yet.</td></tr>}
          {payments.map((p) => (
            <tr key={p.id} className="border-b border-slate-100 last:border-0">
              <td className="py-1.5 text-slate-600">{p.payment_date}</td>
              <td className="py-1.5 capitalize text-slate-600">{p.payment_type}</td>
              <td className="py-1.5 text-slate-900">{money(p.amount)}</td>
              <td className="py-1.5 capitalize text-slate-600">{p.payment_method}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </Section>
  );
}
