import { useState } from 'react';
import { Link, NavLink, useNavigate } from 'react-router-dom';
import { authApi } from '../api/authApi';
import { useAppStore } from '../store/useAppStore';
import { useAuthStore } from '../store/useAuthStore';
import SwitchModeDialog from './SwitchModeDialog';

export default function AppHeader() {
  const navigate = useNavigate();
  const mode = useAppStore((s) => s.mode);
  const user = useAuthStore((s) => s.user);
  const clearSession = useAuthStore((s) => s.clearSession);
  const [showSwitchDialog, setShowSwitchDialog] = useState(false);

  const isAdmin = user?.role_name === 'admin';
  const initial = (user?.full_name || user?.username || 'U').charAt(0).toUpperCase();

  async function handleLogout() {
    try {
      await authApi.logout();
    } catch {
      // Token may already be invalid/expired - logging out client-side
      // still succeeds either way.
    }
    clearSession();
    navigate('/login', { replace: true });
  }

  function confirmSwitchMode() {
    setShowSwitchDialog(false);
    window.location.reload();
  }

  return (
    <>
      <header className="sticky top-0 z-40 shrink-0 border-b border-slate-800/90 bg-slate-900/95 text-slate-100 backdrop-blur-md shadow-sm print:hidden">
        <div className="flex w-full items-center justify-between gap-2 px-3 py-1.5">
          <div className="flex min-w-0 flex-1 items-center gap-2">
            <Link to="/" className="flex shrink-0 items-center gap-1.5 group" title="Real Estate & Finance Management">
              <span className="flex h-6 w-6 items-center justify-center rounded-lg bg-gradient-to-br from-indigo-500 to-violet-600 text-[10px] font-bold tracking-tight text-white shadow-sm">
                RF
              </span>
              <span className="hidden 2xl:inline text-xs font-semibold tracking-tight text-white group-hover:text-indigo-200 transition-colors">
                Real Estate &amp; Finance
              </span>
            </Link>
            <ModeBadge mode={mode} />

            <nav className="no-scrollbar flex min-w-0 flex-1 items-center gap-0.5 overflow-x-auto pl-1">
              <NavItem to="/">Dashboard</NavItem>
              <NavItem to="/customers">Customers</NavItem>
              <NavItem to="/finance">Finance</NavItem>
              <NavItem to="/collections">Collections</NavItem>
              <NavItem to="/pending-dues">Pending</NavItem>
              <NavItem to="/banks">Banks</NavItem>
              <NavItem to="/cash">Cash</NavItem>
              <NavItem to="/lands">Lands</NavItem>
              <NavItem to="/income">Income</NavItem>
              <NavItem to="/expense">Expense</NavItem>
              <NavItem to="/ledger">Ledger</NavItem>
              <NavItem to="/reports">Reports</NavItem>
              <NavItem to="/data-transfer">Transfer</NavItem>
              {isAdmin && <NavItem to="/backup">Backup</NavItem>}
              {isAdmin && <NavItem to="/settings">Settings</NavItem>}
              <NavItem to="/license">License</NavItem>
            </nav>
          </div>

          <div className="flex shrink-0 items-center gap-1.5 text-[11px]">
            {user && (
              <div className="hidden lg:flex items-center gap-1 rounded-full bg-slate-800/90 border border-slate-700/70 pl-1 pr-2 py-0.5">
                <span className="flex h-4 w-4 items-center justify-center rounded-full bg-indigo-500/20 text-[9px] font-bold text-indigo-300">
                  {initial}
                </span>
                <span className="max-w-[90px] truncate text-[11px] font-medium text-slate-200">{user.full_name}</span>
              </div>
            )}
            {isAdmin && (
              <button
                onClick={() => setShowSwitchDialog(true)}
                className="rounded-md bg-amber-500/10 border border-amber-500/30 px-2 py-1 text-[11px] font-medium text-amber-300 hover:bg-amber-500/20 transition-colors whitespace-nowrap"
              >
                Mode
              </button>
            )}
            <button
              onClick={handleLogout}
              className="rounded-md bg-slate-800 px-2 py-1 text-[11px] font-medium text-slate-200 hover:bg-rose-600 hover:text-white transition-colors whitespace-nowrap"
            >
              Logout
            </button>
          </div>
        </div>
      </header>

      {showSwitchDialog && (
        <SwitchModeDialog currentMode={mode} onConfirm={confirmSwitchMode} onCancel={() => setShowSwitchDialog(false)} />
      )}
    </>
  );
}

function NavItem({ to, children }) {
  return (
    <NavLink
      to={to}
      end={to === '/'}
      className={({ isActive }) =>
        'whitespace-nowrap rounded-md px-2 py-1 text-[11px] font-medium transition-all duration-150 ' +
        (isActive
          ? 'bg-indigo-600 text-white shadow-sm'
          : 'text-slate-300 hover:bg-slate-800 hover:text-white')
      }
    >
      {children}
    </NavLink>
  );
}

function ModeBadge({ mode }) {
  if (!mode) return null;

  const isOffline = mode === 'offline';
  return (
    <span
      className={
        'shrink-0 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-semibold tracking-wide border ' +
        (isOffline
          ? 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30'
          : 'bg-sky-500/10 text-sky-300 border-sky-500/30')
      }
    >
      {isOffline ? 'Offline' : 'Online'}
    </span>
  );
}
