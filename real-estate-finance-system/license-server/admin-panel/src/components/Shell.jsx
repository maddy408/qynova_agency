import { NavLink, useNavigate } from 'react-router-dom';
import { adminApi } from '../api/adminApi';
import { useAuthStore } from '../store/useAuthStore';

export default function Shell({ children }) {
  const navigate = useNavigate();
  const admin = useAuthStore((s) => s.admin);
  const clearSession = useAuthStore((s) => s.clearSession);

  async function handleLogout() {
    try {
      await adminApi.logout();
    } catch {
      // token may already be stale - clearing client-side still succeeds
    }
    clearSession();
    navigate('/login', { replace: true });
  }

  const linkClass = ({ isActive }) =>
    'rounded-md px-3 py-1.5 text-sm font-medium ' + (isActive ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-200');

  return (
    <div className="min-h-screen bg-slate-50">
      <header className="flex items-center justify-between border-b border-slate-200 bg-white px-6 py-3">
        <div className="flex items-center gap-6">
          <span className="text-sm font-semibold text-slate-900">License Admin Panel</span>
          <nav className="flex gap-1">
            <NavLink to="/customers" className={linkClass}>
              Customers
            </NavLink>
            <NavLink to="/licenses" className={linkClass}>
              Licenses
            </NavLink>
          </nav>
        </div>
        <div className="flex items-center gap-4 text-sm text-slate-600">
          {admin && <span>{admin.full_name}</span>}
          <button onClick={handleLogout} className="font-medium text-slate-500 hover:underline">
            Logout
          </button>
        </div>
      </header>
      <main className="p-6">{children}</main>
    </div>
  );
}
