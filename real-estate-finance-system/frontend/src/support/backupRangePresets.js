// Part 14's "Quick Backup Options" presets - a different, coarser-grained
// set than Part 13's report presets (dateRangePresets.js). "all_time" and
// "custom" are handled specially by the page, not via computed dates.
function iso(date) {
  return date.toISOString().slice(0, 10);
}

function daysAgo(n) {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d;
}

function monthsAgo(n) {
  const today = new Date();
  return new Date(today.getFullYear(), today.getMonth() - n, today.getDate());
}

export const BACKUP_RANGE_PRESETS = [
  { value: 'today', label: 'Today' },
  { value: 'yesterday', label: 'Yesterday' },
  { value: 'last_7_days', label: 'Last 7 Days' },
  { value: 'last_15_days', label: 'Last 15 Days' },
  { value: 'last_30_days', label: 'Last 30 Days' },
  { value: 'last_3_months', label: 'Last 3 Months' },
  { value: 'last_6_months', label: 'Last 6 Months' },
  { value: 'current_financial_year', label: 'Current Financial Year' },
  { value: 'all_time', label: 'All Time (Full Backup)' },
  { value: 'custom', label: 'Custom Date Range' },
];

export function backupPresetToRange(preset) {
  const today = new Date();

  switch (preset) {
    case 'today':
      return { from: iso(today), to: iso(today) };
    case 'yesterday': {
      const d = daysAgo(1);
      return { from: iso(d), to: iso(d) };
    }
    case 'last_7_days':
      return { from: iso(daysAgo(6)), to: iso(today) };
    case 'last_15_days':
      return { from: iso(daysAgo(14)), to: iso(today) };
    case 'last_30_days':
      return { from: iso(daysAgo(29)), to: iso(today) };
    case 'last_3_months':
      return { from: iso(monthsAgo(3)), to: iso(today) };
    case 'last_6_months':
      return { from: iso(monthsAgo(6)), to: iso(today) };
    case 'current_financial_year': {
      // Indian financial year: April 1 - March 31.
      const fyStartYear = today.getMonth() >= 3 ? today.getFullYear() : today.getFullYear() - 1;
      return { from: iso(new Date(fyStartYear, 3, 1)), to: iso(today) };
    }
    default:
      return { from: '', to: '' };
  }
}
