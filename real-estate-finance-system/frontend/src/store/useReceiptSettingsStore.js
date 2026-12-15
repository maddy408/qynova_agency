import { create } from 'zustand';
import { persist } from 'zustand/middleware';

export const useReceiptSettingsStore = create(
  persist(
    (set) => ({
      companyName: 'Real Estate & Finance Management',
      companyAddress: 'Main Office, Tamil Nadu',
      companyPhone: '',
      footerNote: 'Thank you for your business. Computer generated receipt.',
      invoicePrefix: 'INV-',
      voucherPrefix: 'VCH-',
      paperSize: '80mm', // '58mm' | '80mm' | 'A5' | 'A4'
      printerName: 'Default System Printer',
      printCopies: 1,
      autoPrint: false,
      updateSettings: (patch) => set((state) => ({ ...state, ...patch })),
    }),
    { name: 'rfms_receipt_settings' },
  ),
);
