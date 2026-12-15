import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { authApi } from '../api/authApi';
import { apiErrorMessage } from '../api/client';
import { useAppStore } from '../store/useAppStore';

export default function FirstAdminScreen() {
  const navigate = useNavigate();
  const mode = useAppStore((s) => s.mode);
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
      await authApi.setup(form.username.trim(), form.password, form.fullName.trim());
      navigate('/login', { replace: true, state: { justCompletedSetup: true } });
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not create the admin account.'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="flex min-h-screen items-center justify-center bg-gradient-to-br from-slate-900 via-slate-900 to-indigo-950 px-4 py-10">
      <form onSubmit={handleSubmit} className="w-full max-w-md rounded-2xl border border-slate-200/80 bg-white p-8 shadow-2xl">
        <div className="flex items-center gap-3">
          <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-indigo-600 to-violet-600 text-sm font-bold text-white shadow-sm">
            RF
          </span>
          <div>
            <h1 className="text-lg font-bold tracking-tight text-slate-900">Create Admin Account</h1>
            <p className="text-xs text-slate-500">First-time setup ({mode === 'offline' ? 'local' : 'hosted'} database)</p>
          </div>
        </div>
        <p className="mt-3 text-xs text-slate-500">
          This database has no users yet. Set your own Admin username and password below &mdash; there is no default password.
        </p>

        <div className="mt-5 space-y-4">
          <Field label="Full name" value={form.fullName} onChange={update('fullName')} autoComplete="name" />
          <Field label="Username" value={form.username} onChange={update('username')} autoComplete="username" />
          <Field label="Password" type="password" value={form.password} onChange={update('password')} autoComplete="new-password" />
          <Field label="Confirm password" type="password" value={form.confirm} onChange={update('confirm')} autoComplete="new-password" />
        </div>

        {error && <p className="mt-4 rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700">{error}</p>}

        <button
          type="submit"
          disabled={submitting}
          className="mt-6 w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
        >
          {submitting ? 'Creating…' : 'Create Admin account'}
        </button>
      </form>
    </div>
  );
}

function Field({ label, value, onChange, type = 'text', autoComplete }) {
  return (
    <div>
      <label className="block text-[11px] font-semibold uppercase tracking-wider text-slate-500">{label}</label>
      <input
        type={type}
        value={value}
        onChange={onChange}
        autoComplete={autoComplete}
        required
        className="mt-1.5 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"
      />
    </div>
  );
}
