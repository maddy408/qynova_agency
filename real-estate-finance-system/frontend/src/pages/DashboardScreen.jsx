import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { CashIcon, PlusIcon } from '../components/Icons';
import { dashboardApi } from '../api/dashboardApi';
import { apiErrorMessage } from '../api/client';
import { useAuthStore } from '../store/useAuthStore';
import BarChart from '../components/charts/BarChart';
import GroupedBarChart from '../components/charts/GroupedBarChart';
import { presetToRange } from '../support/dateRangePresets';
import { useT } from '../support/i18n';

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

function shortDate(d) {
  const [, m, day] = d.split('-');
  return `${day}/${m}`;
}

function shortMonth(m) {
  const [, mm] = m.split('-');
  return ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][Number(mm)];
}

function pct(part, total) {
  const t = Number(total || 0);
  if (t <= 0) return 0;
  return Math.min(100, Math.round((Number(part || 0) / t) * 100));
}

export default function DashboardScreen() {
  const t = useT();
  const user = useAuthStore((s) => s.user);
  const [summary, setSummary] = useState(null);
  const [error, setError] = useState(null);
  const [preset, setPreset] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');

  useEffect(() => {
    dashboardApi
      .summary(dateFrom, dateTo)
      .then(setSummary)
      .catch((err) => setError(apiErrorMessage(err)));
  }, [dateFrom, dateTo]);

  function handlePreset(val) {
    setPreset(val);
    if (val !== 'custom') {
      const r = presetToRange(val);
      setDateFrom(r.from);
      setDateTo(r.to);
    }
  }

  const totalBankBalance = (summary?.banks ?? []).reduce((s, b) => s + Number(b.balance || 0), 0);
  const totalLiquidity = Number(summary?.cash_in_hand || 0) + totalBankBalance;
  const collectionPct = pct(summary?.total_collection, summary?.total_distributed);
  const profitPct = pct(summary?.profit_collected, summary?.total_profit_billed);
  const netIncomeExpense = Number(summary?.total_income || 0) - Number(summary?.total_expense || 0);

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />
      <main className="flex-1 overflow-y-auto w-full space-y-4 px-4 py-4 sm:px-6">
        {/* Executive Hero Banner */}
        <section className="relative overflow-hidden rounded-2xl bg-gradient-to-r from-slate-900 via-indigo-950 to-slate-900 px-6 py-5 text-white shadow-lg">
          <div className="relative z-10 flex flex-wrap items-center justify-between gap-4">
            <div>
              <span className="inline-flex items-center gap-1.5 rounded-full bg-indigo-500/20 border border-indigo-400/30 px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-indigo-200">
                Executive Overview
              </span>
              <h1 className="mt-1.5 text-xl font-bold tracking-tight text-white">
                {t('welcome')}, {user?.full_name}
              </h1>
              <p className="mt-0.5 text-xs text-slate-300">
                {t('overviewSub')}
              </p>
            </div>

            <div className="flex flex-wrap items-center gap-2">
              <Link
                to="/collections"
                className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-500 px-3.5 py-2 text-xs font-semibold text-white shadow-sm hover:bg-emerald-600 transition-colors"
              >
                <CashIcon className="h-3.5 w-3.5" />
                {t('collectDue')}
              </Link>
              <Link
                to="/finance"
                className="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-500 transition-colors"
              >
                <PlusIcon className="h-3.5 w-3.5" />
                {t('newLoan')}
              </Link>
              <Link
                to="/lands"
                className="inline-flex items-center gap-1.5 rounded-xl bg-white/10 border border-white/15 px-3.5 py-2 text-xs font-semibold text-white hover:bg-white/20 transition-colors"
              >
                {t('lands')}
              </Link>
              <Link
                to="/reports"
                className="inline-flex items-center gap-1.5 rounded-xl bg-white/10 border border-white/15 px-3.5 py-2 text-xs font-semibold text-white hover:bg-white/20 transition-colors"
              >
                {t('reports')}
              </Link>
            </div>
          </div>
        </section>

        {error && (
          <p className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{error}</p>
        )}

        {/* Day Filter Bar */}
        <section className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200/80 bg-white px-4 py-2.5 shadow-card">
          <div className="flex flex-wrap items-center gap-1.5 text-xs">
            {[
              { id: 'all', label: 'All Time' },
              { id: 'today', label: 'Today' },
              { id: 'yesterday', label: 'Yesterday' },
              { id: 'this_week', label: '1 Week' },
              { id: 'this_month', label: '1 Month' },
              { id: 'custom', label: 'Custom Range' },
            ].map((p) => (
              <button
                key={p.id}
                type="button"
                onClick={() => handlePreset(p.id)}
                className={`rounded-lg px-3 py-1.5 font-semibold transition-colors ${
                  preset === p.id
                    ? 'bg-indigo-600 text-white shadow-sm'
                    : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                }`}
              >
                {p.label}
              </button>
            ))}
          </div>

          {preset === 'custom' && (
            <div className="flex items-center gap-2 text-xs">
              <input
                type="date"
                value={dateFrom}
                onChange={(e) => setDateFrom(e.target.value)}
                className="rounded-lg border border-slate-200 px-2.5 py-1 text-xs"
              />
              <span className="text-slate-400">to</span>
              <input
                type="date"
                value={dateTo}
                onChange={(e) => setDateTo(e.target.value)}
                className="rounded-lg border border-slate-200 px-2.5 py-1 text-xs"
              />
            </div>
          )}
        </section>

        {summary && (
          <>
            {/* Tier 1: Primary finance summary cards (Phase 4) */}
            <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
              <StatCard
                label="Total Amount Received"
                labelTa="வரவு தொகை"
                value={money(summary.total_received)}
                accent="indigo"
                footnote="Collections + other income"
              />
              <StatCard
                label="Total Amount Distributed"
                labelTa="வழங்கிய தொகை"
                value={money(summary.total_distributed)}
                accent="violet"
                footnote="Principal disbursed across all loans"
              />
              <StatCard
                label="Total Collection"
                labelTa="மொத்த வசூல்"
                value={money(summary.total_collection)}
                accent="emerald"
                badge={`${collectionPct}% of distributed`}
              />
              <StatCard
                label="Pending Collection"
                labelTa="நிலுவை வசூல்"
                value={money(summary.pending_collection)}
                accent="amber"
                footnote="Outstanding on loans already past due date"
              />
              <StatCard
                label="Total Outstanding"
                labelTa="நிலுவைத் தொகை"
                value={money(summary.total_outstanding)}
                accent="rose"
                action={<Link to="/collections" className="text-[11px] font-semibold text-indigo-600 hover:underline">Collect &rarr;</Link>}
              />
              <StatCard
                label="Total Profit"
                labelTa="மொத்த லாபம்"
                value={money(summary.total_profit)}
                accent="emerald"
                badge={`${profitPct}% of billed profit`}
              />
            </section>

            {/* Tier 2: Today's activity (Phase 4) */}
            <section className="grid gap-4 sm:grid-cols-3">
              <StatCard label="Today's Collection" labelTa="இன்றைய வசூல்" value={money(summary.todays_collection)} accent="indigo" size="sm" />
              <StatCard label="Today's Distribution" labelTa="இன்றைய வழங்கல்" value={money(summary.todays_distribution)} accent="violet" size="sm" />
              <StatCard label="Today's Profit" labelTa="இன்றைய லாபம்" value={money(summary.todays_profit)} accent="emerald" size="sm" />
            </section>

            {/* Tier 3: Secondary operational metrics */}
            <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              <div className="rounded-2xl border border-slate-200/80 bg-white px-5 py-4 shadow-card">
                <p className="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Monthly Collection</p>
                <p className="mt-1 text-xl font-bold tabular-nums text-violet-700">{money(summary.monthly_collection)}</p>
                <p className="mt-1 text-[11px] text-slate-400">Current calendar month</p>
              </div>

              <div className="rounded-2xl border border-slate-200/80 bg-white px-5 py-4 shadow-card">
                <div className="flex items-center justify-between">
                  <p className="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Income vs Expense</p>
                  <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold tabular-nums ${netIncomeExpense >= 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'}`}>
                    Net {money(netIncomeExpense)}
                  </span>
                </div>
                <div className="mt-2 flex items-baseline justify-between text-xs">
                  <span className="font-bold text-emerald-700 tabular-nums">+{money(summary.total_income)}</span>
                  <span className="font-bold text-rose-600 tabular-nums">-{money(summary.total_expense)}</span>
                </div>
              </div>

              <div className="rounded-2xl border border-slate-200/80 bg-white px-5 py-4 shadow-card">
                <div className="flex items-center justify-between">
                  <p className="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Land Portfolio</p>
                  <Link to="/lands" className="text-[11px] font-semibold text-indigo-600 hover:underline">Manage &rarr;</Link>
                </div>
                <div className="mt-2 flex items-center gap-6">
                  <div>
                    <p className="text-xl font-bold tabular-nums text-emerald-700">{summary.available_lands}</p>
                    <p className="text-[10px] uppercase tracking-wider text-slate-400">Available</p>
                  </div>
                  <div className="h-7 w-px bg-slate-200" />
                  <div>
                    <p className="text-xl font-bold tabular-nums text-indigo-700">{summary.sold_lands}</p>
                    <p className="text-[10px] uppercase tracking-wider text-slate-400">Sold</p>
                  </div>
                </div>
              </div>

              <div className="rounded-2xl border border-sky-200/70 bg-gradient-to-br from-white to-sky-50/40 p-5 shadow-card hover:shadow-card-hover transition-all">
                <div className="flex items-center justify-between">
                  <span className="text-[11px] font-semibold uppercase tracking-wider text-sky-700">Total Liquid Funds</span>
                  <span className="rounded-full bg-sky-100 px-2 py-0.5 text-[10px] font-bold text-sky-700">
                    Cash + {summary.banks.length} Banks
                  </span>
                </div>
                <p className="mt-2 text-2xl font-bold tracking-tight tabular-nums text-slate-900">
                  {money(totalLiquidity)}
                </p>
                <div className="mt-3 space-y-1 border-t border-sky-100 pt-2 text-[11px]">
                  <div className="flex justify-between">
                    <span className="text-slate-500">Cash in Hand</span>
                    <span className="font-semibold text-emerald-700 tabular-nums">{money(summary.cash_in_hand)}</span>
                  </div>
                  {summary.banks.map((b) => (
                    <div key={b.name} className="flex justify-between">
                      <span className="truncate text-slate-500 pr-2">{b.name}</span>
                      <span className="font-semibold text-sky-700 tabular-nums">{money(b.balance)}</span>
                    </div>
                  ))}
                </div>
              </div>
            </section>

            {/* Tier 3: Executive Charts */}
            <section className="grid gap-4 lg:grid-cols-2">
              <ChartCard title="Daily Collection (Last 14 Days)">
                <BarChart data={summary.charts.daily_collection} labelFormatter={shortDate} color="bg-indigo-500" />
              </ChartCard>
              <ChartCard title="Monthly Collection (Last 12 Months)">
                <BarChart data={summary.charts.monthly_collection} labelFormatter={shortMonth} color="bg-violet-500" />
              </ChartCard>
              <ChartCard title="Income vs Expense (Last 6 Months)">
                <GroupedBarChart
                  data={summary.charts.income_vs_expense}
                  seriesA={{ key: 'income', label: 'Income' }}
                  seriesB={{ key: 'expense', label: 'Expense' }}
                  labelFormatter={shortMonth}
                />
              </ChartCard>
              <div className="grid grid-cols-2 gap-4">
                <ChartCard title="Profit Summary">
                  <BarChart data={summary.charts.profit_summary} color="bg-emerald-500" />
                </ChartCard>
                <ChartCard title="Outstanding Summary">
                  <BarChart data={summary.charts.outstanding_summary} color="bg-amber-500" />
                </ChartCard>
              </div>
            </section>
          </>
        )}
      </main>
    </div>
  );
}

const ACCENTS = {
  indigo: 'text-indigo-700',
  violet: 'text-violet-700',
  emerald: 'text-emerald-700',
  amber: 'text-amber-700',
  rose: 'text-rose-700',
};

/**
 * Phase 4's cards are deliberately bilingual by design (not the Phase 6
 * language-toggle feature, which is a separate, app-wide i18n system
 * still to come) - the English label and Tamil label are shown together
 * on every card, always, regardless of any future language setting.
 */
function StatCard({ label, labelTa, value, accent = 'indigo', footnote, badge, action, size = 'md' }) {
  return (
    <div className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-card hover:shadow-card-hover transition-all">
      <div className="flex items-start justify-between gap-2">
        <div>
          <p className="text-[11px] font-semibold uppercase tracking-wider text-slate-400">{label}</p>
          <p className="text-[11px] text-slate-400">{labelTa}</p>
        </div>
        {badge && <span className="shrink-0 rounded-full bg-slate-50 px-2 py-0.5 text-[10px] font-bold text-slate-600">{badge}</span>}
        {action}
      </div>
      <p className={`mt-2 font-bold tracking-tight tabular-nums text-slate-900 ${size === 'sm' ? 'text-xl' : 'text-2xl'} ${!badge && !action ? ACCENTS[accent] : ''}`}>
        {value}
      </p>
      {footnote && <p className="mt-1 text-[11px] text-slate-400">{footnote}</p>}
    </div>
  );
}

function ChartCard({ title, children }) {
  return (
    <div className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-card">
      <p className="text-xs font-bold uppercase tracking-wider text-slate-500">{title}</p>
      <div className="mt-4">{children}</div>
    </div>
  );
}
