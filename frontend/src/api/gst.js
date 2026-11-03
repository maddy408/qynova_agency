import { apiClient } from './client';

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

export const gstApi = {
  listEligibleInvoices: async (params) => (await apiClient.get('/gst/invoices', { params })).data,

  validateEinvoice: async (invoiceIds) => (await apiClient.post('/gst/einvoice/validate', { invoice_ids: invoiceIds })).data,
  exportEinvoice: async (invoiceIds) => (await apiClient.post('/gst/einvoice/export', { invoice_ids: invoiceIds })).data,
  previewEinvoice: async (invoiceId) => (await apiClient.get(`/gst/einvoice/preview/${invoiceId}`)).data,
  importEinvoiceResponse: async (file) => {
    const form = new FormData();
    form.append('file', file);
    return (await apiClient.post('/gst/einvoice/import', form)).data;
  },

  validateEwaybill: async (invoiceIds) => (await apiClient.post('/gst/ewaybill/validate', { invoice_ids: invoiceIds })).data,
  exportEwaybill: async (invoiceIds) => (await apiClient.post('/gst/ewaybill/export', { invoice_ids: invoiceIds })).data,
  previewEwaybill: async (invoiceId) => (await apiClient.get(`/gst/ewaybill/preview/${invoiceId}`)).data,
  importEwaybillResponse: async (file) => {
    const form = new FormData();
    form.append('file', file);
    return (await apiClient.post('/gst/ewaybill/import', form)).data;
  },

  listExports: async (params) => (await apiClient.get('/gst/exports', { params })).data,
  downloadExport: async (id, fileName) => {
    const res = await apiClient.get(`/gst/exports/${id}/download`, { responseType: 'blob' });
    downloadBlob(res.data, fileName || `gst_export_${id}.json`);
  },

  listImports: async (params) => (await apiClient.get('/gst/imports', { params })).data,
  downloadImportErrorReport: async (id, fileName) => {
    const res = await apiClient.get(`/gst/imports/${id}/error-report`, { responseType: 'blob' });
    downloadBlob(res.data, fileName || `gst_import_${id}_errors.csv`);
  },
};
