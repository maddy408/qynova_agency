import { useEffect, useState } from 'react';
import { Link, NavLink, useNavigate } from 'react-router-dom';
import { authApi } from '../api/authApi';
import { useAppStore } from '../store/useAppStore';
import { useAuthStore } from '../store/useAuthStore';

export default function AppHeader() {
  const navigate = useNavigate();
  const language = useAppStore((s) => s.language) || 'en';
  const setLanguage = useAppStore((s) => s.setLanguage);
  const user = useAuthStore((s) => s.user);
  const clearSession = useAuthStore((s) => s.clearSession);
  const [isOnline, setIsOnline] = useState(() => (typeof navigator !== 'undefined' ? navigator.onLine : true));

  useEffect(() => {
    const onOnline = () => setIsOnline(true);
    const onOffline = () => setIsOnline(false);
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    return () => {
      window.removeEventListener('online', onOnline);
      window.removeEventListener('offline', onOffline);
    };
  }, []);

  const isAdmin = user?.role_name === 'admin';
  const initial = (user?.full_name || user?.username || 'U').charAt(0).toUpperCase();
  const ta = language === 'ta';

  async function handleLogout() {
    try {
      await authApi.logout();
    } catch {
      // ignore
    }
    clearSession();
    navigate('/login', { replace: true });
  }

  return (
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
          <span
            className={
              'shrink-0 whitespace-nowrap rounded-full px-1.5 py-0.5 text-[10px] font-semibold tracking-wide border ' +
              (isOnline
                ? 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30'
                : 'bg-amber-500/10 text-amber-300 border-amber-500/30')
            }
          >
            {isOnline ? 'Online' : 'Offline'}
          </span>

          <nav className="no-scrollbar flex min-w-0 flex-1 items-center gap-0.5 overflow-x-auto pl-1">
            <NavItem to="/">{ta ? 'முகப்பு' : 'Dashboard'}</NavItem>
            <NavItem to="/customers">{ta ? 'வாடிக்கையாளர்கள்' : 'Customers'}</NavItem>
            <NavItem to="/finance">{ta ? 'கடன்' : 'Finance'}</NavItem>
            <NavItem to="/collections">{ta ? 'வசூல்' : 'Collections'}</NavItem>
            <NavItem to="/pending-dues">{ta ? 'நிலுவை' : 'Pending'}</NavItem>
            <NavItem to="/banks">{ta ? 'வங்கி' : 'Banks'}</NavItem>
            <NavItem to="/cash">{ta ? 'ரொக்கம்' : 'Cash'}</NavItem>
            <NavItem to="/lands">{ta ? 'நிலம்' : 'Lands'}</NavItem>
            <NavItem to="/income">{ta ? 'வரவு' : 'Income'}</NavItem>
            <NavItem to="/expense">{ta ? 'செலவு' : 'Expense'}</NavItem>
            <NavItem to="/ledger">{ta ? 'பேரேடு' : 'Ledger'}</NavItem>
            <NavItem to="/reports">{ta ? 'அறிக்கை' : 'Reports'}</NavItem>
            <NavItem to="/data-transfer">{ta ? 'பரிமாற்றம்' : 'Transfer'}</NavItem>
            {isAdmin && <NavItem to="/backup">{ta ? 'காப்பு' : 'Backup'}</NavItem>}
            {isAdmin && <NavItem to="/settings">{ta ? 'அமைப்புகள்' : 'Settings'}</NavItem>}
            <NavItem to="/license">{ta ? 'உரிமம்' : 'License'}</NavItem>
          </nav>
        </div>

        <div className="flex shrink-0 items-center gap-1.5 text-[11px]">
          <select
            value={language}
            onChange={(e) => setLanguage(e.target.value)}
            aria-label="Language"
            className="rounded-md border border-slate-700 bg-slate-800 px-1.5 py-0.5 text-[11px] font-medium text-slate-200 focus:border-indigo-500 focus:outline-none"
          >
            <option value="en">EN</option>
            <option value="ta">தமிழ்</option>
          </select>
          {user && (
            <div className="hidden lg:flex items-center gap-1 rounded-full bg-slate-800/90 border border-slate-700/70 pl-1 pr-2 py-0.5">
              <span className="flex h-4 w-4 items-center justify-center rounded-full bg-indigo-500/20 text-[9px] font-bold text-indigo-300">
                {initial}
              </span>
              <span className="max-w-[90px] truncate text-[11px] font-medium text-slate-200">{user.full_name}</span>
            </div>
          )}
          <button
            onClick={handleLogout}
            className="rounded-md bg-slate-800 px-2 py-1 text-[11px] font-medium text-slate-200 hover:bg-rose-600 hover:text-white transition-colors whitespace-nowrap"
          >
            {ta ? 'வெளியேறு' : 'Logout'}
          </button>
        </div>
      </div>
    </header>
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
