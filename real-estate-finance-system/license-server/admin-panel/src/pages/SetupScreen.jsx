import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { adminApi } from '../api/adminApi';
import { apiErrorMessage } from '../api/client';

export default function SetupScreen() {
  const navigate = useNavigate();
  const [form, setForm] = useState({ fullName: '', username: '', password: '', confirm: '' });
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);

  function update(field) {
    return (e) => setForm((f) => ({ ...f, [field]: e.target.value }));
  }

  async function handleSubmit(e) {
    e.preventDefault();
    setError(null);
    if (form.password !== form.confirm) {
      setError('Passwords do not match.');
      return;
    }
    setSubmitting(true);
    try {
      await adminApi.setup(form.username.trim(), form.password, form.fullName.trim());
      navigate('/login', { replace: true, state: { justCompletedSetup: true } });
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not create the admin account.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="flex min-h-screen items-center justify-center bg-slate-100 px-4">
      <form onSubmit={handleSubmit} className="w-full max-w-md rounded-xl border border-slate-200 bg-white p-8 shadow-sm">
        <h1 className="text-xl font-semibold text-slate-900">Set up the License Admin Panel</h1>
        <p className="mt-1 text-sm text-slate-500">
          This is the software provider's own internal tool - separate from any customer's login. Create the first
          provider-admin account below.
        </p>

        <div className="mt-6 space-y-4">
          <Field label="Full name" value={form.fullName} onChange={update('fullName')} autoComplete="name" />
          <Field label="Username" value={form.username} onChange={update('username')} autoComplete="username" />
          <Field label="Password" type="password" value={form.password} onChange={update('password')} autoComplete="new-password" />
          <Field label="Confirm password" type="password" value={form.confirm} onChange={update('confirm')} autoComplete="new-password" />
        </div>

        {error && <p className="mt-4 text-sm text-red-600">{error}</p>}

        <button
          type="submit"
          disabled={submitting}
          className="mt-6 w-full rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700 disabled:opacity-50"
        >
          {submitting ? 'Creating…' : 'Create account'}
        </button>
      </form>
    </div>
  );
}

function Field({ label, value, onChange, type = 'text', autoComplete }) {
  return (
    <div>
      <label className="block text-xs font-medium uppercase tracking-wide text-slate-400">{label}</label>
      <input
        type={type}
        value={value}
        onChange={onChange}
        autoComplete={autoComplete}
        required
        className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none"
      />
    </div>
  );
}
