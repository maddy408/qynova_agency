import QRCode from 'qrcode';

const esc = (v) => String(v ?? '')
  .replace(/&/g, '&amp;')
  .replace(/</g, '&lt;')
  .replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;');

const fmt = (val, decimals = 2) => Number(val || 0).toFixed(decimals);
const fmtIn = (val) => Number(val || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// Mirrors frontend/src/print/A4Template.jsx — standard A4 Tax Invoice PDF
// including E-Invoice (IRN, Ack No/Date, QR) & E-Way Bill Details box.
export async function buildInvoiceHtml(data) {
  const {
    invoice = {},
    branch = {},
    tax_slabs: taxSlabs = [],
    amount_in_words: amountInWords = '',
    customer_outstanding: outstanding,
    print_settings: printSettings = {},
  } = data;

  const isGst = invoice.bill_type !== 'non_gst';
  const items = invoice.items || [];
  const einvoiceGenerated = invoice.einvoice_status === 'generated' && Boolean(invoice.irn);

  // qrcode's pure-JS SVG renderer (safe under Hermes) for real signed QR text.
  const qrSvg = einvoiceGenerated && invoice.einvoice_qr_code
    ? await QRCode.toString(invoice.einvoice_qr_code, { type: 'svg', margin: 1, width: 74 }).catch(() => '')
    : '';

  const sellerName = branch.print_name || branch.name || 'AJ AGENCY';
  const sellerAddr = [branch.address_line1, branch.city, branch.state, branch.pincode].filter(Boolean).join(', ');
  const buyerAddr = [invoice.customer_address, invoice.customer_city].filter(Boolean).join(', ');
  const grossTotal = Number(invoice.grand_total || 0) - Number(invoice.round_off || 0);
  const igstTotal = Number(invoice.igst_amount || 0);

  const itemRows = items.map((it, idx) => {
    const qtyNum = Number(it.qty || 0);
    const netAmt = Number(it.net_amount ?? it.line_total ?? 0);
    const netRate = qtyNum > 0 ? netAmt / qtyNum : Number(it.rate || 0);
    const cessPct = Number(it.line_total || 0) > 0 && Number(it.cess_amount || 0) > 0
      ? (Number(it.cess_amount) / Number(it.line_total)) * 100
      : 0;
    const freeNote = Number(it.free_qty || 0) > 0 ? ` (+${Number(it.free_qty)} Free)` : '';
    return `
      <tr>
        <td style="border-left:none;border-top:none;border-bottom:none;text-align:center;">${idx + 1}</td>
        <td style="border-top:none;border-bottom:none;font-weight:500;">${esc(it.item_name_snapshot)}${esc(freeNote)}</td>
        <td style="border-top:none;border-bottom:none;text-align:center;">${esc(it.hsn_snapshot || '')}</td>
        <td style="border-top:none;border-bottom:none;text-align:right;">${fmt(it.qty)}</td>
        <td style="border-top:none;border-bottom:none;text-align:center;">${esc(it.unit_code || '')}</td>
        <td style="border-top:none;border-bottom:none;text-align:right;">${it.mrp != null ? fmt(it.mrp) : ''}</td>
        <td style="border-top:none;border-bottom:none;text-align:right;">${fmt(it.rate)}</td>
        ${isGst ? `<td style="border-top:none;border-bottom:none;text-align:right;">${Number(it.tax_percent || 0)}</td>` : ''}
        ${isGst ? `<td style="border-top:none;border-bottom:none;text-align:right;">${cessPct > 0 ? fmt(cessPct, 1) : ''}</td>` : ''}
        <td style="border-top:none;border-bottom:none;text-align:right;">${fmt(it.discount_amount)}</td>
        <td style="border-top:none;border-bottom:none;text-align:right;">${fmt(netRate)}</td>
        <td style="border-right:none;border-top:none;border-bottom:none;text-align:right;">${fmt(netAmt)}</td>
      </tr>`;
  }).join('');

  const fillerHeight = items.length < 14 ? Math.max(40, (14 - items.length) * 18) : 0;
  const fillerRow = fillerHeight > 0
    ? `<tr style="height:${fillerHeight}px;">
        <td style="border-left:none;border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        ${isGst ? '<td style="border-top:none;border-bottom:none;"></td><td style="border-top:none;border-bottom:none;"></td>' : ''}
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-top:none;border-bottom:none;"></td>
        <td style="border-right:none;border-top:none;border-bottom:none;"></td>
      </tr>`
    : '';

  const taxSlabRows = isGst
    ? taxSlabs.map((s) => `
      <tr>
        <td style="text-align:center;">${fmt(s.gst_percent, 1)}</td>
        <td style="text-align:right;">${fmt(s.taxable)}</td>
        <td style="text-align:center;">${fmt(s.sgst_percent ?? Number(s.gst_percent) / 2, 1)}</td>
        <td style="text-align:right;">${fmt(s.sgst)}</td>
        <td style="text-align:center;">${fmt(s.cgst_percent ?? Number(s.gst_percent) / 2, 1)}</td>
        <td style="text-align:right;">${fmt(s.cgst)}</td>
        <td style="text-align:center;">${fmt(s.cess_percent ?? 0, 1)}</td>
        <td style="text-align:right;">${fmt(s.cess)}</td>
      </tr>`).join('')
    : '';

  const isSandboxSim = String(invoice.irn || '').startsWith('SANDBOX-SIM-');

  return `<!DOCTYPE html>
  <html>
  <head>
    <meta charset="utf-8" />
    <style>
      @page { size: A4 portrait; margin: 8mm; }
      * { box-sizing: border-box; }
      body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #000; margin: 0; padding: 8px; line-height: 1.35; }
      table { width: 100%; border-collapse: collapse; }
      th, td { border: 1px solid #000; padding: 3px 5px; font-size: 10px; }
      th { font-weight: bold; }
      .outer { border: 1.5px solid #000; }
      .row-box { display: flex; justify-content: space-between; border-bottom: 1.5px solid #000; }
    </style>
  </head>
  <body>
    <div style="text-align:center;font-weight:bold;font-size:13px;letter-spacing:0.5px;margin-bottom:6px;">
      ${isGst ? 'TAX INVOICE' : 'ESTIMATE / INVOICE (NON-GST)'}
    </div>

    <div class="outer">
      <div class="row-box" style="align-items:flex-start;padding:8px 10px;min-height:74px;">
        <div style="max-width:76%;">
          <div style="font-weight:bold;font-size:14px;text-transform:uppercase;">${esc(sellerName)}</div>
          ${sellerAddr ? `<div style="font-size:10px;margin-top:2px;">${esc(sellerAddr)}</div>` : ''}
          <div style="font-size:10px;margin-top:2px;">
            ${branch.gstin ? `GSTIN: ${esc(branch.gstin)}` : ''}
            ${branch.gstin && branch.phone ? ' &nbsp;|&nbsp; ' : ''}
            ${branch.phone ? `Phone: ${esc(branch.phone)}` : ''}
            ${branch.support_email ? ` &nbsp;|&nbsp; ${esc(branch.support_email)}` : ''}
          </div>
          ${invoice.price_type && invoice.price_type !== 'normal' ? `<div style="font-size:9px;font-weight:bold;margin-top:2px;">${esc(String(invoice.price_type).replace(/_/g, ' ').toUpperCase())} PRICING</div>` : ''}
        </div>
        ${qrSvg ? `<div style="text-align:center;">${qrSvg}<div style="font-size:8px;margin-top:1px;">e-Invoice QR</div></div>` : '<div></div>'}
      </div>

      <div class="row-box" style="padding:6px 10px;min-height:58px;">
        <div style="width:60%;font-size:10.5px;">
          <div style="font-weight:bold;">Buyer:</div>
          <div style="font-weight:bold;text-transform:uppercase;margin-top:1px;">${esc(invoice.customer_name || 'Walk-in Customer')}</div>
          ${buyerAddr ? `<div style="font-size:10px;text-transform:uppercase;margin-top:1px;">${esc(buyerAddr)}</div>` : ''}
        </div>
        <div style="width:38%;display:flex;flex-direction:column;justify-content:space-between;font-size:10.5px;">
          <div><strong>GSTN:</strong> ${esc(invoice.customer_gstin || '')}</div>
          <div><strong>CELL:</strong> ${esc(invoice.customer_phone || '')}</div>
        </div>
      </div>

      <div class="row-box" style="align-items:center;padding:5px 10px;font-size:10.5px;">
        <div style="width:34%;">Invoice No : <strong>${esc(invoice.invoice_no || 'HELD')}</strong></div>
        <div style="width:36%;">Vehicle No : <strong>${esc(invoice.vehicle_no || '')}</strong></div>
        <div style="width:30%;text-align:right;">Date : <strong>${esc(invoice.invoice_date || '')}</strong></div>
      </div>

      ${isGst ? `
      <div class="row-box" style="padding:5px 10px;font-size:10px;min-height:34px;">
        <div style="width:62%;word-break:break-all;padding-right:8px;">
          <strong>IRN:</strong> ${isSandboxSim ? '<strong>[SANDBOX TEST] </strong>' : ''}${esc(invoice.irn || '')}
        </div>
        <div style="width:38%;display:flex;flex-direction:column;justify-content:space-between;">
          <div><strong>Ack.No:</strong> ${esc(invoice.ack_no || '')}</div>
          <div><strong>Ack.Date:</strong> ${esc(invoice.ack_date || '')}</div>
        </div>
      </div>` : ''}

      <table>
        <thead>
          <tr>
            <th style="border-left:none;text-align:center;width:28px;">S.N</th>
            <th style="text-align:left;">ITEM DESCRIPTION</th>
            <th style="text-align:center;width:58px;">HSN</th>
            <th style="text-align:right;width:42px;">QTY</th>
            <th style="text-align:center;width:38px;">UNIT</th>
            <th style="text-align:right;width:46px;">MRP</th>
            <th style="text-align:right;width:54px;">RATE</th>
            ${isGst ? '<th style="text-align:right;width:36px;">GST%</th><th style="text-align:right;width:40px;">CESS %</th>' : ''}
            <th style="text-align:right;width:42px;">DISC</th>
            <th style="text-align:right;width:56px;">NET.RATE</th>
            <th style="border-right:none;text-align:right;width:62px;">NET AMT</th>
          </tr>
        </thead>
        <tbody>
          ${itemRows}
          ${fillerRow}
        </tbody>
      </table>

      <div style="display:flex;border-top:1.5px solid #000;">
        <div style="width:72%;border-right:1.5px solid #000;padding:6px;">
          ${isGst ? `
          <table>
            <thead>
              <tr>
                <th style="text-align:center;">GST%</th>
                <th style="text-align:right;">TAXABLE</th>
                <th style="text-align:center;">SGST%</th>
                <th style="text-align:right;">SGST AMT</th>
                <th style="text-align:center;">CGST%</th>
                <th style="text-align:right;">CGST AMT</th>
                <th style="text-align:center;">CESS%</th>
                <th style="text-align:right;">CESS AMT</th>
              </tr>
            </thead>
            <tbody>${taxSlabRows}</tbody>
          </table>` : `
          <div style="font-size:10px;padding:4px;">
            <div><strong>Sub Total:</strong> ${fmt(invoice.subtotal)}</div>
            <div><strong>Discount:</strong> ${fmt(invoice.discount_amount)}</div>
          </div>`}
        </div>
        <div style="width:28%;display:flex;flex-direction:column;justify-content:space-between;">
          <div style="padding:6px 10px;font-size:10.5px;">
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
              <span>GROSS TOTAL</span><span>${fmt(grossTotal)}</span>
            </div>
            <div style="display:flex;justify-content:space-between;">
              <span>R.OFF &nbsp;&nbsp; (+/-)</span><span>${fmt(invoice.round_off)}</span>
            </div>
          </div>
          <div style="border-top:1.5px solid #000;padding:5px 10px;display:flex;justify-content:space-between;align-items:center;font-weight:bold;font-size:12px;">
            <span>NET TOTAL</span><span style="font-size:13px;">${fmtIn(invoice.grand_total)}</span>
          </div>
        </div>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;border-top:1.5px solid #000;padding:5px 8px;font-size:10.5px;">
        <div style="font-weight:bold;">
          ${isGst ? `
            TOT.SGST: &nbsp;${fmtIn(invoice.sgst_amount)} &nbsp;&nbsp;&nbsp;
            TOT.CGST: &nbsp;${fmtIn(invoice.cgst_amount)} &nbsp;&nbsp;&nbsp;
            ${igstTotal > 0 ? `TOT.IGST: &nbsp;${fmtIn(igstTotal)} &nbsp;&nbsp;&nbsp;` : ''}
            TOT.CESS: &nbsp;${fmtIn(invoice.cess_amount)}
          ` : `PAYMENT: ${esc(String(invoice.payment_status || '-').toUpperCase())}`}
        </div>
        <div style="text-align:right;font-size:10px;">${esc(amountInWords)}</div>
      </div>

      ${isGst ? `
      <div style="border-top:1.5px solid #000;">
        <div style="border-bottom:1px solid #000;padding:4px 10px;font-size:10.5px;font-weight:bold;">
          E-Way Bill Details
        </div>
        <div style="display:flex;justify-content:space-between;padding:7px 10px;font-size:10.5px;">
          <div style="width:34%;">E-Way Bill No: <strong>${esc(invoice.eway_bill_no || '')}</strong></div>
          <div style="width:36%;">E-Way Bill Date&amp;Time: <strong>${esc(invoice.eway_bill_date || '')}</strong></div>
          <div style="width:30%;">Valid Till Date : <strong>${esc(invoice.eway_bill_valid_until || '')}</strong></div>
        </div>
      </div>` : ''}
    </div>

    <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-top:10px;padding:0 6px;font-size:9.5px;">
      <div style="max-width:64%;">
        ${outstanding !== null && outstanding !== undefined ? `<div style="margin-bottom:4px;"><strong>Customer Outstanding Balance:</strong> Rs. ${fmt(outstanding)}</div>` : ''}
        ${(printSettings?.bank_name || printSettings?.bank_account_no || printSettings?.upi_id) ? `<div style="margin-bottom:4px;"><strong>Bank Details:</strong> ${esc(printSettings.bank_name || '')}${printSettings.bank_account_no ? ` | A/C: ${esc(printSettings.bank_account_no)}` : ''}${printSettings.upi_id ? ` | UPI: ${esc(printSettings.upi_id)}` : ''}</div>` : ''}
        ${printSettings?.terms_and_conditions ? `<div style="white-space:pre-line;color:#333;">${esc(printSettings.terms_and_conditions)}</div>` : ''}
        ${printSettings?.invoice_footer_note ? `<div style="margin-top:4px;font-style:italic;font-weight:bold;">${esc(printSettings.invoice_footer_note)}</div>` : ''}
      </div>
      <div style="text-align:center;min-width:160px;">
        <div style="font-weight:bold;font-size:10.5px;">FOR &nbsp; ${esc(String(sellerName).toUpperCase())}</div>
        <div style="margin-top:34px;font-weight:bold;font-size:10.5px;">Authorised Signatory</div>
      </div>
    </div>
  </body>
  </html>`;
}
