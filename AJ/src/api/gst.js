import { apiClient } from './client';
import { downloadAndShareFile } from '../utils/fileExportService';

export const gstApi = {
  listEligibleInvoices: async (params) => (await apiClient.get('/gst/invoices', { params })).data,

  validateEinvoice: async (invoiceIds) => (await apiClient.post('/gst/einvoice/validate', { invoice_ids: invoiceIds })).data,
  exportEinvoice: async (invoiceIds) => (await apiClient.post('/gst/einvoice/export', { invoice_ids: invoiceIds })).data,
  previewEinvoice: async (invoiceId) => (await apiClient.get(`/gst/einvoice/preview/${invoiceId}`)).data,
  importEinvoiceResponse: async (file) => {
    const form = new FormData();
    form.append('file', file);
    return (await apiClient.post('/gst/einvoice/import', form, { headers: { 'Content-Type': 'multipart/form-data' } })).data;
  },

  validateEwaybill: async (invoiceIds) => (await apiClient.post('/gst/ewaybill/validate', { invoice_ids: invoiceIds })).data,
  exportEwaybill: async (invoiceIds) => (await apiClient.post('/gst/ewaybill/export', { invoice_ids: invoiceIds })).data,
  previewEwaybill: async (invoiceId) => (await apiClient.get(`/gst/ewaybill/preview/${invoiceId}`)).data,
  importEwaybillResponse: async (file) => {
    const form = new FormData();
    form.append('file', file);
    return (await apiClient.post('/gst/ewaybill/import', form, { headers: { 'Content-Type': 'multipart/form-data' } })).data;
  },

  listExports: async (params) => (await apiClient.get('/gst/exports', { params })).data,
  downloadExport: async (id, fileName) => downloadAndShareFile(`/gst/exports/${id}/download`, fileName || `gst_export_${id}.json`),

  listImports: async (params) => (await apiClient.get('/gst/imports', { params })).data,
  downloadImportErrorReport: async (id, fileName) => downloadAndShareFile(`/gst/imports/${id}/error-report`, fileName || `gst_import_${id}_errors.csv`),
};
