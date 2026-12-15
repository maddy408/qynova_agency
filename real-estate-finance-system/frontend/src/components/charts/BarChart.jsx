// Dependency-free bar chart - plain divs sized by percentage of the max
// value, not a charting library. Keeps this app's bundle small and
// matches the master spec's "don't introduce unnecessary frameworks"
// instruction; these charts are simple bar comparisons, not something
// that needs a real charting engine.
function moneyShort(v) {
  const n = Number(v);
  if (n >= 100000) return `₹${(n / 100000).toFixed(1)}L`;
  if (n >= 1000) return `₹${(n / 1000).toFixed(1)}K`;
  return `₹${n.toFixed(0)}`;
}

export default function BarChart({ data, labelFormatter, height = 160, color = 'bg-indigo-500' }) {
  const max = Math.max(1, ...data.map((d) => Number(d.value)));

  return (
    <div className="flex items-end gap-1.5" style={{ height }}>
      {data.map((d, i) => {
        const pct = Math.max(3, (Number(d.value) / max) * 100);

        return (
          <div key={i} className="group flex flex-1 flex-col items-center justify-end" style={{ height: '100%' }}>
            <div className="relative w-full" style={{ height: '100%' }}>
              <div
                className={`absolute bottom-0 w-full rounded-t-md ${color} opacity-90 group-hover:opacity-100 transition-all duration-200`}
                style={{ height: `${pct}%` }}
                title={`${d.label}: ${moneyShort(d.value)}`}
              />
            </div>
            <span className="mt-1.5 w-full truncate text-center text-[10px] font-medium text-slate-400 group-hover:text-slate-600">
              {labelFormatter ? labelFormatter(d.label) : d.label}
            </span>
          </div>
        );
      })}
    </div>
  );
}
