function moneyShort(v) {
  const n = Number(v);
  if (n >= 100000) return `₹${(n / 100000).toFixed(1)}L`;
  if (n >= 1000) return `₹${(n / 1000).toFixed(1)}K`;
  return `₹${n.toFixed(0)}`;
}

// Two-series grouped bar chart (e.g. Income vs Expense per month) - same
// dependency-free div-based approach as BarChart.jsx.
export default function GroupedBarChart({ data, seriesA, seriesB, labelFormatter, height = 160 }) {
  const max = Math.max(1, ...data.flatMap((d) => [Number(d[seriesA.key]), Number(d[seriesB.key])]));

  return (
    <div>
      <div className="flex items-end gap-2" style={{ height }}>
        {data.map((d, i) => (
          <div key={i} className="flex flex-1 flex-col items-center justify-end" style={{ height: '100%' }}>
            <div className="flex w-full items-end gap-0.5" style={{ height: '100%' }}>
              <div className="relative h-full w-1/2">
                <div
                  className="absolute bottom-0 w-full rounded-t bg-emerald-500"
                  style={{ height: `${Math.max(2, (Number(d[seriesA.key]) / max) * 100)}%` }}
                  title={`${seriesA.label}: ${moneyShort(d[seriesA.key])}`}
                />
              </div>
              <div className="relative h-full w-1/2">
                <div
                  className="absolute bottom-0 w-full rounded-t bg-red-400"
                  style={{ height: `${Math.max(2, (Number(d[seriesB.key]) / max) * 100)}%` }}
                  title={`${seriesB.label}: ${moneyShort(d[seriesB.key])}`}
                />
              </div>
            </div>
            <span className="mt-1 w-full truncate text-center text-[10px] text-slate-400">{labelFormatter ? labelFormatter(d.label) : d.label}</span>
          </div>
        ))}
      </div>
      <div className="mt-2 flex justify-center gap-4 text-xs text-slate-500">
        <span className="flex items-center gap-1"><span className="h-2 w-2 rounded-full bg-emerald-500" /> {seriesA.label}</span>
        <span className="flex items-center gap-1"><span className="h-2 w-2 rounded-full bg-red-400" /> {seriesB.label}</span>
      </div>
    </div>
  );
}
