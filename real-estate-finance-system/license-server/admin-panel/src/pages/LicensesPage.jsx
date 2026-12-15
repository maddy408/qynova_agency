import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { customersApi, licensesApi, productsApi } from '../api/adminApi';
import { apiErrorMessage } from '../api/client';
import StatusBadge from '../components/StatusBadge';

export default function LicensesPage() {
  const [searchParams] = useSearchParams();
  const [licenses, setLicenses] = useState([]);
  const [customers, setCustomers] = useState([]);
  const [products, setProducts] = useState([]);
  const [query, setQuery] = useState(searchParams.get('q') ?? '');
  const [loading, setLoading] = useState(true);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState({
    customer_id: '',
    product_id: '',
    license_type: 'perpetual',
    max_devices: 3,
    expiry_date: '',
    revalidation_grace_days: '',
  });
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [justGenerated, setJustGenerated] = useState(null);

  function load(q) {
    setLoading(true);
    licensesApi
      .search(q)
      .then(setLicenses)
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    load(query || undefined);
    customersApi.search(undefined).then(setCustomers).catch(() => {});
    productsApi.list().then((p) => {
      setProducts(p);
      setForm((f) => ({ ...f, product_id: f.product_id || p[0]?.id || '' }));
    }).catch(() => {});
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function handleSearch(e) {
    e.preventDefault();
    load(query || undefined);
  }

  function openForm() {
    setShowForm(true);
    setJustGenerated(null);
    setError(null);
    setForm((f) => ({ ...f, customer_id: customers[0]?.id ?? '' }));
  }

  async function handleGenerate(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      const payload = {
        ...form,
        max_devices: Number(form.max_devices),
        expiry_date: form.expiry_date || null,
        revalidation_grace_days: form.revalidation_grace_days ? Number(form.revalidation_grace_days) : null,
      };
      const result = await licensesApi.generate(payload);
      setJustGenerated(result);
      setShowForm(false);
      load(query || undefined);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not generate the license.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="mx-auto max-w-5xl">
      <div className="flex items-center justify-between">
        <h1 className="text-lg font-semibold text-slate-900">Licenses</h1>
        <button onClick={openForm} className="rounded-md bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-700">
          + Generate License
        </button>
      </div>

      {justGenerated && (
        <div className="mt-4 rounded-xl border border-green-200 bg-green-50 p-5">
          <p className="font-medium text-green-900">License generated for {justGenerated.license.customer_name}</p>
          <p className="mt-2 text-sm text-green-800">
            This key is shown <strong>once</strong> and is not stored in plaintext - copy it to the customer now:
          </p>
          <div className="mt-2 flex items-center gap-2">
            <code className="rounded bg-white px-3 py-2 font-mono text-lg tracking-wide text-slate-900 border border-green-300">
              {justGenerated.plaintext_key}
            </code>
            <button
              onClick={() => navigator.clipboard?.writeText(justGenerated.plaintext_key)}
              className="rounded-md border border-green-300 px-3 py-2 text-sm font-medium text-green-800 hover:bg-green-100"
            >
              Copy
            </button>
          </div>
          <button onClick={() => setJustGenerated(null)} className="mt-3 text-sm text-green-700 underline">
            Dismiss
          </button>
        </div>
      )}

      <form onSubmit={handleSearch} className="mt-4 flex gap-2">
        <input
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Search by customer name or key tail…"
          className="w-full max-w-sm rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
        />
        <button type="submit" className="rounded-md border border-slate-300 px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">
          Search
        </button>
      </form>

      {showForm && (
        <form onSubmit={handleGenerate} className="mt-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
          <h2 className="text-sm font-semibold text-slate-900">Generate a new license</h2>
          <div className="mt-4 grid gap-4 sm:grid-cols-2">
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Customer</label>
              <select
                value={form.customer_id}
                onChange={(e) => setForm((f) => ({ ...f, customer_id: e.target.value }))}
                required
                className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
              >
                <option value="" disabled>
                  Select a customer…
                </option>
                {customers.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Product</label>
              <select
                value={form.product_id}
                onChange={(e) => setForm((f) => ({ ...f, product_id: e.target.value }))}
                required
                className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
              >
                {products.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">License type</label>
              <select
                value={form.license_type}
                onChange={(e) => setForm((f) => ({ ...f, license_type: e.target.value }))}
                className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
              >
                <option value="perpetual">Perpetual</option>
                <option value="subscription">Subscription</option>
              </select>
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">Max devices</label>
              <input
                type="number"
                min={1}
                value={form.max_devices}
                onChange={(e) => setForm((f) => ({ ...f, max_devices: e.target.value }))}
                className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
              />
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">
                Expiry date {form.license_type === 'subscription' && <span className="text-red-500">*</span>}
              </label>
              <input
                type="date"
                value={form.expiry_date}
                onChange={(e) => setForm((f) => ({ ...f, expiry_date: e.target.value }))}
                required={form.license_type === 'subscription'}
                className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
              />
            </div>
            <div>
              <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">
                Require online check-in every (days)
              </label>
              <input
                type="number"
                min={1}
                placeholder="Blank = not required (offline forever)"
                value={form.revalidation_grace_days}
                onChange={(e) => setForm((f) => ({ ...f, revalidation_grace_days: e.target.value }))}
                className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
              />
            </div>
          </div>
          {error && <p className="mt-3 text-sm text-red-600">{error}</p>}
          <div className="mt-4 flex gap-2">
            <button type="submit" disabled={submitting} className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700 disabled:opacity-50">
              {submitting ? 'Generating…' : 'Generate'}
            </button>
            <button type="button" onClick={() => setShowForm(false)} className="rounded-md px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">
              Cancel
            </button>
          </div>
        </form>
      )}

      <div className="mt-4 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table className="w-full text-sm">
          <thead className="border-b border-slate-200 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-400">
            <tr>
              <th className="px-4 py-2">Customer</th>
              <th className="px-4 py-2">Key</th>
              <th className="px-4 py-2">Type</th>
              <th className="px-4 py-2">Devices</th>
              <th className="px-4 py-2">Expiry</th>
              <th className="px-4 py-2">Status</th>
              <th className="px-4 py-2"></th>
            </tr>
          </thead>
          <tbody>
            {loading && (
              <tr>
                <td colSpan={7} className="px-4 py-6 text-center text-slate-400">
                  Loading…
                </td>
              </tr>
            )}
            {!loading && licenses.length === 0 && (
              <tr>
                <td colSpan={7} className="px-4 py-6 text-center text-slate-400">
                  No licenses yet.
                </td>
              </tr>
            )}
            {licenses.map((l) => (
              <tr key={l.id} className="border-b border-slate-100 last:border-0">
                <td className="px-4 py-2 font-medium text-slate-900">{l.customer_name}</td>
                <td className="px-4 py-2 font-mono text-slate-600">…{l.license_key_last4}</td>
                <td className="px-4 py-2 text-slate-600 capitalize">{l.license_type}</td>
                <td className="px-4 py-2 text-slate-600">
                  {l.active_device_count}/{l.max_devices}
                </td>
                <td className="px-4 py-2 text-slate-600">{l.expiry_date || 'Never'}</td>
                <td className="px-4 py-2">
                  <StatusBadge status={l.status} />
                </td>
                <td className="px-4 py-2 text-right">
                  <Link to={`/licenses/${l.id}`} className="text-blue-700 hover:underline">
                    Manage
                  </Link>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
