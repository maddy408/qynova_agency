import { useEffect } from 'react';
import { PrinterIcon } from './Icons';
import { useReceiptSettingsStore } from '../store/useReceiptSettingsStore';

const SIZE_CLASSES = {
  '58mm': 'max-w-[260px]',
  '80mm': 'max-w-[340px]',
  A5: 'max-w-md',
  A4: 'max-w-xl',
};

export default function ReceiptModal({ receipt, onClose }) {
  const settings = useReceiptSettingsStore();

  useEffect(() => {
    if (receipt && settings.autoPrint) {
      const timer = setTimeout(() => window.print(), 200);
      return () => clearTimeout(timer);
    }
  }, [receipt, settings.autoPrint]);

  if (!receipt) return null;

  const isVoucher = /voucher|slip/i.test(receipt.title || '');
  const prefix = isVoucher ? (settings.voucherPrefix || 'VCH-') : (settings.invoicePrefix || 'INV-');
  const widthClass = SIZE_CLASSES[settings.paperSize] || SIZE_CLASSES['80mm'];
  const copies = settings.printCopies === 2 ? [1, 2] : [1];

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4 print:static print:bg-white print:p-0">
      <div className={`w-full ${widthClass} rounded-2xl border border-slate-200 bg-white p-5 shadow-2xl print:max-w-full print:rounded-none print:border-0 print:shadow-none`}>
        <div id="printable-receipt" className="space-y-6">
          {copies.map((copyNum) => (
            <div key={copyNum} className={copyNum === 2 ? 'border-t-2 border-dashed border-slate-300 pt-5' : ''}>
              <div className="border-b border-dashed border-slate-300 pb-3 text-center">
                <h2 className="text-sm font-bold text-slate-900">{settings.companyName}</h2>
                {settings.companyAddress && <p className="text-[11px] text-slate-500">{settings.companyAddress}</p>}
                {settings.companyPhone && <p className="text-[11px] text-slate-500">Ph: {settings.companyPhone}</p>}
                <p className="mt-2 inline-block rounded-full bg-indigo-50 px-3 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-indigo-700 print:border print:border-slate-300">
                  {receipt.title}{copies.length > 1 ? ` (Copy ${copyNum})` : ''}
                </p>
              </div>

              <dl className="mt-3 space-y-1.5 text-xs">
                {receipt.rows.map(([label, value]) => {
                  const formatted =
                    /receipt id|voucher id/i.test(label) && value && !String(value).startsWith(prefix)
                      ? `${prefix}${value}`
                      : value ?? '—';
                  return (
                    <div key={label} className="flex items-start justify-between gap-4 border-b border-slate-100 pb-1">
                      <dt className="font-medium text-slate-500">{label}</dt>
                      <dd className="text-right font-semibold text-slate-900 tabular-nums">{formatted}</dd>
                    </div>
                  );
                })}
              </dl>

              {receipt.total && (
                <div className="mt-3 flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2 border border-slate-200">
                  <span className="text-[11px] font-bold uppercase tracking-wider text-slate-600">{receipt.totalLabel ?? 'Total Amount'}</span>
                  <span className="text-sm font-bold text-indigo-700 tabular-nums">{receipt.total}</span>
                </div>
              )}

              {settings.footerNote && (
                <p className="mt-3 border-t border-dashed border-slate-300 pt-2 text-center text-[10px] text-slate-400">
                  {settings.footerNote}
                </p>
              )}
            </div>
          ))}
        </div>

        <div className="mt-4 flex items-center justify-between gap-2 print:hidden">
          <span className="text-[10px] text-slate-400">
            {settings.paperSize} &middot; {settings.printerName}
          </span>
          <div className="flex gap-2">
            <button
              type="button"
              onClick={onClose}
              className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100"
            >
              Close
            </button>
            <button
              type="button"
              onClick={() => window.print()}
              className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700"
            >
              <PrinterIcon className="h-3.5 w-3.5" />
              Print
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
