const STYLES = {
  active: 'bg-green-100 text-green-700',
  suspended: 'bg-amber-100 text-amber-700',
  revoked: 'bg-red-100 text-red-700',
};

export default function StatusBadge({ status }) {
  return (
    <span className={'rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize ' + (STYLES[status] ?? 'bg-slate-100 text-slate-700')}>
      {status}
    </span>
  );
}
