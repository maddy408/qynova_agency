import { useState } from 'react';
import { View, Text, TextInput, TouchableOpacity, FlatList, ScrollView, Alert, StyleSheet, Linking } from 'react-native';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { pick, types } from '@react-native-documents/picker';
import { gstApi } from '../../api/gst';
import { friendlyErrorMessage } from '../../api/client';
import { FormModal, formStyles } from '../../components/FormModal';
import { Icon } from '../../components/Icon';
import { usePermission } from '../../hooks/useAuth';
import { colors } from '../../theme/colors';

const GST_STATUS_COLOR = { not_generated: colors.inkMuted, generated: colors.success, failed: colors.danger, cancelled: colors.danger };
const GST_STATUS_LABEL = { not_generated: 'Not Generated', generated: 'Generated', failed: 'Failed', cancelled: 'Cancelled' };
const PORTAL_URL = { einvoice: 'https://einvoice6.gst.gov.in/', ewaybill: 'https://ewaybillgst.gov.in/' };
const PORTAL_LABEL = { einvoice: 'E-Invoice Portal', ewaybill: 'E-Way Bill Portal' };

const UPLOAD_STEPS = [
  'Select the invoices you want to file.',
  'Validate — fix anything flagged before exporting.',
  'Download the official-format JSON file.',
  'Open the GST portal and log in with the authorized account for this shop.',
  'Upload the JSON file using the official bulk upload option.',
  'Generate the E-Invoice / E-Way Bill on the portal.',
  'Download the result file the portal gives you.',
  'Come back here and import that result file.',
];

function PreviewModal({ invoiceId, type, onClose }) {
  const { data } = useQuery({
    queryKey: ['gst-preview', type, invoiceId],
    queryFn: () => (type === 'einvoice' ? gstApi.previewEinvoice(invoiceId) : gstApi.previewEwaybill(invoiceId)),
  });
  return (
    <FormModal visible title="JSON Preview" onClose={onClose} footer={<TouchableOpacity style={formStyles.secondaryBtn} onPress={onClose}><Text style={formStyles.secondaryBtnText}>Close</Text></TouchableOpacity>}>
      {!data && <Text style={styles.muted}>Loading…</Text>}
      {data?.errors?.length > 0 && (
        <View style={styles.errorBox}>
          <Text style={styles.errorTitle}>This invoice is not ready to export:</Text>
          {data.errors.map((e, i) => <Text key={i} style={styles.errorLine}>• {e}</Text>)}
        </View>
      )}
      {data?.json && (
        <ScrollView horizontal style={styles.codeBox}>
          <Text style={styles.codeText}>{JSON.stringify(data.json, null, 2)}</Text>
        </ScrollView>
      )}
    </FormModal>
  );
}

function ImportResultModal({ result, onClose }) {
  const failedRows = (result.rows || []).filter((r) => r.result !== 'success');
  return (
    <FormModal visible title="Import Result" onClose={onClose} footer={<TouchableOpacity style={formStyles.secondaryBtn} onPress={onClose}><Text style={formStyles.secondaryBtnText}>Close</Text></TouchableOpacity>}>
      <View style={styles.summaryRow}>
        <View style={styles.summaryCell}><Text style={styles.summaryNum}>{result.total}</Text><Text style={styles.summaryLabel}>Total</Text></View>
        <View style={styles.summaryCell}><Text style={[styles.summaryNum, { color: colors.success }]}>{result.success}</Text><Text style={styles.summaryLabel}>Success</Text></View>
        <View style={styles.summaryCell}><Text style={[styles.summaryNum, { color: colors.warning }]}>{result.duplicate}</Text><Text style={styles.summaryLabel}>Duplicate</Text></View>
        <View style={styles.summaryCell}><Text style={[styles.summaryNum, { color: colors.danger }]}>{result.failed}</Text><Text style={styles.summaryLabel}>Failed</Text></View>
      </View>
      {failedRows.map((r, i) => (
        <View key={i} style={styles.errorBox}>
          <Text style={styles.errorTitle}>{r.invoice_no || `Row ${r.row}`} — {r.result.replace('_', ' ')}</Text>
          <Text style={styles.errorLine}>{r.reason}</Text>
        </View>
      ))}
      {result.log_id ? (
        <TouchableOpacity style={[formStyles.secondaryBtn, { marginTop: 10 }]} onPress={() => gstApi.downloadImportErrorReport(result.log_id).catch((e) => Alert.alert('Error', friendlyErrorMessage(e)))}>
          <Text style={formStyles.secondaryBtnText}>Download Error Report</Text>
        </TouchableOpacity>
      ) : null}
    </FormModal>
  );
}

function HowToUploadCard({ type }) {
  const [open, setOpen] = useState(false);
  return (
    <View style={styles.howToCard}>
      <TouchableOpacity style={styles.howToHeader} onPress={() => setOpen((v) => !v)}>
        <Text style={styles.howToTitle}>How to upload to the official GST portal</Text>
        <Text style={styles.howToToggle}>{open ? '−' : '+'}</Text>
      </TouchableOpacity>
      {open && (
        <View>
          {UPLOAD_STEPS.map((s, i) => <Text key={i} style={styles.stepText}>{i + 1}. {s}</Text>)}
          <TouchableOpacity style={[formStyles.secondaryBtn, { marginTop: 10 }]} onPress={() => Linking.openURL(PORTAL_URL[type])}>
            <Text style={formStyles.secondaryBtnText}>Open {PORTAL_LABEL[type]}</Text>
          </TouchableOpacity>
          <Text style={styles.disclaimer}>This never logs in or uploads anything automatically — you sign in and upload yourself.</Text>
        </View>
      )}
    </View>
  );
}

function InvoicePickerTab({ type }) {
  const canManage = usePermission('pos.manage_gst_filing');
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState([]);
  const [previewId, setPreviewId] = useState(null);
  const [validation, setValidation] = useState(null);
  const [importResult, setImportResult] = useState(null);
  const [busy, setBusy] = useState('');

  const statusField = type === 'einvoice' ? 'einvoice_status' : 'eway_bill_status';
  const eligibleField = type === 'einvoice' ? 'einvoice_eligible' : 'eway_eligible';

  const query = useQuery({ queryKey: ['gst-eligible', type], queryFn: () => gstApi.listEligibleInvoices() });
  const rows = (query.data || []).filter((r) => !search.trim() || (r.invoice_no || '').toLowerCase().includes(search.trim().toLowerCase()));

  const toggle = (id) => setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

  const validateMutation = useMutation({
    mutationFn: () => (type === 'einvoice' ? gstApi.validateEinvoice(selected) : gstApi.validateEwaybill(selected)),
    onSuccess: setValidation,
    onError: (e) => Alert.alert('Validation failed', friendlyErrorMessage(e)),
  });

  const exportMutation = useMutation({
    mutationFn: () => (type === 'einvoice' ? gstApi.exportEinvoice(selected) : gstApi.exportEwaybill(selected)),
    onSuccess: async (data) => {
      // Backend only returns 2xx when at least one invoice made it into the
      // file — never try to download/share an empty array.
      if (data.log_id) {
        await gstApi.downloadExport(data.log_id, data.file_name);
        Alert.alert('Export complete', `Exported ${data.summary.success_count} of ${data.summary.invoice_count} invoices.`);
        queryClient.invalidateQueries({ queryKey: ['gst-export-history'] });
      }
    },
    onError: (e) => {
      const summary = e?.response?.data?.summary;
      if (summary) {
        const reasons = (summary.per_invoice || [])
          .filter((p) => p.errors?.length > 0)
          .map((p) => `${p.invoice_no || `#${p.invoice_id}`}: ${p.errors.join('; ')}`)
          .join('\n');
        Alert.alert('Nothing was eligible to export', reasons || 'No file was created.');
      } else {
        Alert.alert('Export failed', friendlyErrorMessage(e));
      }
    },
  });

  const importMutation = useMutation({
    mutationFn: (file) => (type === 'einvoice' ? gstApi.importEinvoiceResponse(file) : gstApi.importEwaybillResponse(file)),
    onSuccess: (data) => {
      setImportResult(data);
      queryClient.invalidateQueries({ queryKey: ['gst-eligible'] });
      queryClient.invalidateQueries({ queryKey: ['gst-import-history'] });
    },
    onError: (e) => Alert.alert('Import failed', friendlyErrorMessage(e)),
  });

  const pickAndImport = async () => {
    try {
      const [file] = await pick({ type: [types.json, types.csv, types.xlsx] });
      setBusy('import');
      await importMutation.mutateAsync({ uri: file.uri, name: file.name || 'response.json', type: file.type || 'application/octet-stream' });
    } catch (e) {
      if (e?.code !== 'DOCUMENT_PICKER_CANCELED' && !String(e?.message).includes('cancel')) {
        Alert.alert('Import failed', friendlyErrorMessage(e));
      }
    } finally {
      setBusy('');
    }
  };

  return (
    <View style={{ flex: 1 }}>
      <HowToUploadCard type={type} />
      {type === 'ewaybill' && (
        <Text style={styles.hint}>Transport details (transporter, vehicle, distance) are set from each invoice's GST Filing panel in Invoices.</Text>
      )}
      <TextInput value={search} onChangeText={setSearch} placeholder="Search invoice #" style={styles.search} />
      <FlatList
        data={rows}
        keyExtractor={(r) => String(r.id)}
        refreshing={query.isFetching}
        onRefresh={query.refetch}
        ListEmptyComponent={<Text style={styles.empty}>No eligible invoices found.</Text>}
        renderItem={({ item: r }) => {
          const isSelected = selected.includes(r.id);
          return (
            <TouchableOpacity style={[styles.card, isSelected && styles.cardSelected]} onPress={() => toggle(r.id)}>
              <View style={styles.cardHeader}>
                <Text style={styles.cardTitle}>{r.invoice_no}</Text>
                <Text style={[styles.status, { color: GST_STATUS_COLOR[r[statusField]] }]}>{GST_STATUS_LABEL[r[statusField]]}{!r[eligibleField] && r[statusField] === 'not_generated' ? ' ⚠' : ''}</Text>
              </View>
              <Text style={styles.cardMeta}>{r.customer_name || 'Walk-in'} · {r.invoice_date} · {r.shop_name}</Text>
              <Text style={styles.cardMeta}>Seller GSTIN: {r.seller_gstin || '-'}</Text>
              <View style={styles.cardFooter}>
                <Text style={styles.cardTotal}>Rs. {r.grand_total}</Text>
                <TouchableOpacity onPress={() => setPreviewId(r.id)} style={styles.previewBtn}>
                  <Icon name="view" size={13} color={colors.ink} style={{ marginRight: 4 }} />
                  <Text style={styles.previewBtnText}>Preview</Text>
                </TouchableOpacity>
              </View>
            </TouchableOpacity>
          );
        }}
        contentContainerStyle={{ padding: 12, paddingBottom: 140 }}
      />

      {canManage && (
        <View style={styles.actionBar}>
          <Text style={styles.selectedCount}>{selected.length} selected</Text>
          {validation && <Text style={styles.validationSummary}>{validation.valid_count} ready · {validation.invalid_count} need fixes</Text>}
          <View style={styles.actionRow}>
            <TouchableOpacity style={[formStyles.secondaryBtn, selected.length === 0 && formStyles.disabled]} disabled={selected.length === 0 || validateMutation.isPending} onPress={() => validateMutation.mutate()}>
              <Text style={formStyles.secondaryBtnText}>{validateMutation.isPending ? 'Validating…' : 'Validate'}</Text>
            </TouchableOpacity>
            <TouchableOpacity style={[formStyles.primaryBtn, selected.length === 0 && formStyles.disabled]} disabled={selected.length === 0 || exportMutation.isPending} onPress={() => exportMutation.mutate()}>
              <Text style={formStyles.primaryBtnText}>{exportMutation.isPending ? 'Exporting…' : 'Export JSON'}</Text>
            </TouchableOpacity>
          </View>
          <TouchableOpacity style={[formStyles.secondaryBtn, { marginTop: 8 }, busy === 'import' && formStyles.disabled]} disabled={busy === 'import'} onPress={pickAndImport}>
            <Text style={formStyles.secondaryBtnText}>{busy === 'import' ? 'Importing…' : 'Import Response File'}</Text>
          </TouchableOpacity>
        </View>
      )}

      {previewId && <PreviewModal invoiceId={previewId} type={type} onClose={() => setPreviewId(null)} />}
      {importResult && <ImportResultModal result={importResult} onClose={() => setImportResult(null)} />}
    </View>
  );
}

function HistoryTab({ kind }) {
  const isExport = kind === 'export';
  const query = useQuery({
    queryKey: [isExport ? 'gst-export-history' : 'gst-import-history'],
    queryFn: () => (isExport ? gstApi.listExports() : gstApi.listImports()),
  });
  const rows = query.data || [];

  return (
    <FlatList
      data={rows}
      keyExtractor={(r) => String(r.id)}
      refreshing={query.isFetching}
      onRefresh={query.refetch}
      ListEmptyComponent={<Text style={styles.empty}>No history yet.</Text>}
      contentContainerStyle={{ padding: 12 }}
      renderItem={({ item: r }) => (
        <View style={styles.card}>
          <View style={styles.cardHeader}>
            <Text style={styles.cardTitle}>{(r.export_type || r.import_type) === 'einvoice' ? 'E-Invoice' : 'E-Way Bill'}</Text>
            <Text style={[styles.status, { color: (r.export_status || r.import_status) === 'success' ? colors.success : (r.export_status || r.import_status) === 'failed' ? colors.danger : colors.warning }]}>
              {r.export_status || r.import_status}
            </Text>
          </View>
          <Text style={styles.cardMeta}>{r.file_name}</Text>
          <Text style={styles.cardMeta}>{r.created_at} · {r.created_by_name}</Text>
          <Text style={styles.cardMeta}>
            {isExport ? `${r.invoice_count} invoices` : `${r.total_records} records`} · Success {r.success_count} · Failed {r.failed_count}{!isExport ? ` · Duplicate ${r.duplicate_count}` : ''}
          </Text>
          <View style={styles.cardFooter}>
            {isExport ? (
              <TouchableOpacity style={styles.previewBtn} onPress={() => gstApi.downloadExport(r.id, r.file_name).catch((e) => Alert.alert('Error', friendlyErrorMessage(e)))}>
                <Icon name="reports" size={13} color={colors.ink} style={{ marginRight: 4 }} />
                <Text style={styles.previewBtnText}>Download</Text>
              </TouchableOpacity>
            ) : r.failed_count > 0 ? (
              <TouchableOpacity style={styles.previewBtn} onPress={() => gstApi.downloadImportErrorReport(r.id).catch((e) => Alert.alert('Error', friendlyErrorMessage(e)))}>
                <Icon name="reports" size={13} color={colors.ink} style={{ marginRight: 4 }} />
                <Text style={styles.previewBtnText}>Error Report</Text>
              </TouchableOpacity>
            ) : null}
          </View>
        </View>
      )}
    />
  );
}

const TABS = [
  { key: 'einvoice', label: 'E-Invoice' },
  { key: 'ewaybill', label: 'E-Way Bill' },
  { key: 'exports', label: 'Export History' },
  { key: 'imports', label: 'Import History' },
];

export function GstComplianceScreen() {
  const [tab, setTab] = useState('einvoice');

  return (
    <View style={styles.screen}>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} style={styles.tabBar} contentContainerStyle={{ paddingHorizontal: 12 }}>
        {TABS.map((t) => (
          <TouchableOpacity key={t.key} onPress={() => setTab(t.key)} style={[styles.tabBtn, tab === t.key && styles.tabBtnActive]}>
            <Text style={[styles.tabBtnText, tab === t.key && styles.tabBtnTextActive]}>{t.label}</Text>
          </TouchableOpacity>
        ))}
      </ScrollView>
      {tab === 'einvoice' && <InvoicePickerTab type="einvoice" />}
      {tab === 'ewaybill' && <InvoicePickerTab type="ewaybill" />}
      {tab === 'exports' && <HistoryTab kind="export" />}
      {tab === 'imports' && <HistoryTab kind="import" />}
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.page },
  tabBar: { backgroundColor: colors.card, borderBottomWidth: 1, borderBottomColor: colors.borderSoft, maxHeight: 48 },
  tabBtn: { paddingHorizontal: 14, paddingVertical: 12, marginRight: 4 },
  tabBtnActive: { borderBottomWidth: 2, borderBottomColor: colors.gold },
  tabBtnText: { color: colors.inkMuted, fontWeight: '600', fontSize: 13 },
  tabBtnTextActive: { color: colors.ink, fontWeight: '700' },
  search: { marginHorizontal: 12, marginTop: 10, backgroundColor: colors.card, borderRadius: 10, borderWidth: 1, borderColor: colors.borderSoft, padding: 10 },
  empty: { textAlign: 'center', color: colors.inkMuted, marginTop: 40 },
  muted: { color: colors.inkMuted, fontSize: 13 },
  hint: { fontSize: 11, color: colors.inkMuted, marginHorizontal: 12, marginTop: 6 },
  howToCard: { margin: 12, marginBottom: 0, backgroundColor: colors.card, borderRadius: 10, borderWidth: 1, borderColor: colors.borderSoft, padding: 12 },
  howToHeader: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  howToTitle: { fontWeight: '700', color: colors.ink, fontSize: 13, flex: 1 },
  howToToggle: { fontSize: 16, color: colors.inkMuted },
  stepText: { fontSize: 12, color: colors.ink, marginTop: 6 },
  disclaimer: { fontSize: 11, color: colors.inkMuted, marginTop: 8 },
  card: { backgroundColor: colors.card, borderRadius: 12, padding: 14, marginBottom: 10, borderWidth: 1, borderColor: colors.borderSoft },
  cardSelected: { borderColor: colors.gold, borderWidth: 2, backgroundColor: colors.highlight },
  cardHeader: { flexDirection: 'row', justifyContent: 'space-between' },
  cardTitle: { fontWeight: '700', color: colors.ink },
  status: { fontWeight: '700', fontSize: 11, textTransform: 'uppercase' },
  cardMeta: { color: colors.inkMuted, fontSize: 12, marginTop: 4 },
  cardTotal: { fontWeight: '700', color: colors.ink },
  cardFooter: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginTop: 10, borderTopWidth: 1, borderTopColor: colors.borderSoft, paddingTop: 8 },
  previewBtn: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 10, paddingVertical: 6, borderRadius: 6, backgroundColor: colors.page, borderWidth: 1, borderColor: colors.borderSoft },
  previewBtnText: { color: colors.ink, fontWeight: '600', fontSize: 12 },
  actionBar: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.card, borderTopWidth: 1, borderTopColor: colors.borderSoft, padding: 12 },
  selectedCount: { fontSize: 12, fontWeight: '700', color: colors.ink, marginBottom: 6 },
  validationSummary: { fontSize: 12, color: colors.inkMuted, marginBottom: 6 },
  actionRow: { flexDirection: 'row', gap: 10 },
  errorBox: { backgroundColor: '#FEF2F2', borderRadius: 8, padding: 10, marginTop: 8 },
  errorTitle: { color: colors.danger, fontWeight: '700', fontSize: 12 },
  errorLine: { color: colors.danger, fontSize: 11, marginTop: 2 },
  codeBox: { backgroundColor: colors.navbar, borderRadius: 8, padding: 10, marginTop: 8, maxHeight: 400 },
  codeText: { color: colors.goldSoft, fontSize: 11, fontFamily: 'monospace' },
  summaryRow: { flexDirection: 'row', gap: 8 },
  summaryCell: { flex: 1, backgroundColor: colors.page, borderRadius: 8, padding: 10, alignItems: 'center' },
  summaryNum: { fontSize: 18, fontWeight: '800', color: colors.ink },
  summaryLabel: { fontSize: 10, color: colors.inkMuted, fontWeight: '700', textTransform: 'uppercase' },
});
