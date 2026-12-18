import { QRCodeSVG } from 'qrcode.react';

const fmt = (val, decimals = 2) => Number(val || 0).toFixed(decimals);
const fmtIn = (val) => Number(val || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export function A4Template({ data }) {
  const {
    invoice,
    branch = {},
    tax_slabs: taxSlabs = [],
    amount_in_words: amountInWords = '',
    customer_outstanding: outstanding,
    print_settings: printSettings = {},
  } = data;

  const isGst = invoice.bill_type !== 'non_gst';
  const einvoiceGenerated = invoice.einvoice_status === 'generated' && Boolean(invoice.irn);
  const items = invoice.items || [];

  const buyerAddress = [invoice.customer_address, invoice.customer_city].filter(Boolean).join(', ');
  const sellerName = branch.print_name || branch.name || 'AJ AGENCY';
  const sellerAddr = [branch.address_line1, branch.city, branch.state, branch.pincode].filter(Boolean).join(', ');

  // Raw total prior to round-off so GROSS TOTAL + R.OFF (+/-) = NET TOTAL.
  const grossTotal = Number(invoice.grand_total || 0) - Number(invoice.round_off || 0);
  const igstTotal = Number(invoice.igst_amount || 0);

  return (
    <div className="a4-invoice" style={{ lineHeight: 1.35 }}>
      <div style={{ textAlign: 'center', fontWeight: 'bold', fontSize: 13, letterSpacing: '0.5px', marginBottom: 6 }}>
        {isGst ? 'TAX INVOICE' : 'ESTIMATE / INVOICE (NON-GST)'}
      </div>

      <div style={{ border: '1.5px solid #000' }}>
        {/* 1. Seller Header + E-Invoice QR */}
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', padding: '8px 10px', borderBottom: '1.5px solid #000', minHeight: 74 }}>
          <div style={{ maxWidth: '76%' }}>
            <div style={{ fontWeight: 'bold', fontSize: 14, textTransform: 'uppercase' }}>{sellerName}</div>
            {sellerAddr && <div style={{ fontSize: 10, marginTop: 2 }}>{sellerAddr}</div>}
            <div style={{ fontSize: 10, marginTop: 2 }}>
              {branch.gstin ? `GSTIN: ${branch.gstin}` : ''}
              {branch.gstin && branch.phone ? '  |  ' : ''}
              {branch.phone ? `Phone: ${branch.phone}` : ''}
              {branch.support_email ? `  |  ${branch.support_email}` : ''}
            </div>
            {invoice.price_type && invoice.price_type !== 'normal' && (
              <div style={{ fontSize: 9, fontWeight: 'bold', marginTop: 2 }}>
                {String(invoice.price_type).replace(/_/g, ' ').toUpperCase()} PRICING
              </div>
            )}
          </div>
          {einvoiceGenerated && invoice.einvoice_qr_code ? (
            <div style={{ textAlign: 'center' }}>
              <QRCodeSVG value={invoice.einvoice_qr_code} size={74} level="L" />
              <div style={{ fontSize: 8, marginTop: 1 }}>e-Invoice QR</div>
            </div>
          ) : (
            <div />
          )}
        </div>

        {/* 2. Buyer Details */}
        <div style={{ display: 'flex', justifyContent: 'space-between', padding: '6px 10px', borderBottom: '1.5px solid #000', minHeight: 58 }}>
          <div style={{ width: '60%', fontSize: 10.5 }}>
            <div style={{ fontWeight: 'bold' }}>Buyer:</div>
            <div style={{ fontWeight: 'bold', textTransform: 'uppercase', marginTop: 1 }}>
              {invoice.customer_name || 'Walk-in Customer'}
            </div>
            {buyerAddress && <div style={{ fontSize: 10, textTransform: 'uppercase', marginTop: 1 }}>{buyerAddress}</div>}
          </div>
          <div style={{ width: '38%', display: 'flex', flexDirection: 'column', justifyContent: 'space-between', fontSize: 10.5 }}>
            <div><strong>GSTN:</strong> {invoice.customer_gstin || ''}</div>
            <div><strong>CELL:</strong> {invoice.customer_phone || ''}</div>
          </div>
        </div>

        {/* 3. Invoice Meta Row */}
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '5px 10px', borderBottom: '1.5px solid #000', fontSize: 10.5 }}>
          <div style={{ width: '34%' }}>
            Invoice No : <strong>{invoice.invoice_no || 'HELD'}</strong>
          </div>
          <div style={{ width: '36%' }}>
            Vehicle No : <strong>{invoice.vehicle_no || ''}</strong>
          </div>
          <div style={{ width: '30%', textAlign: 'right' }}>
            Date : <strong>{invoice.invoice_date || ''}</strong>
          </div>
        </div>

        {/* 4. E-Invoice IRN / Ack Row */}
        {isGst && (
          <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 10px', borderBottom: '1.5px solid #000', fontSize: 10, minHeight: 34 }}>
            <div style={{ width: '62%', wordBreak: 'break-all', paddingRight: 8 }}>
              <strong>IRN:</strong>{' '}
              {String(invoice.irn || '').startsWith('SANDBOX-SIM-') && <strong>[SANDBOX TEST] </strong>}
              {invoice.irn || ''}
            </div>
            <div style={{ width: '38%', display: 'flex', flexDirection: 'column', justifyContent: 'space-between' }}>
              <div><strong>Ack.No:</strong> {invoice.ack_no || ''}</div>
              <div><strong>Ack.Date:</strong> {invoice.ack_date || ''}</div>
            </div>
          </div>
        )}

        {/* 5. Items Table */}
        <table style={{ width: '100%', borderCollapse: 'collapse' }}>
          <thead>
            <tr style={{ background: '#fff' }}>
              <th style={{ borderLeft: 'none', textAlign: 'center', width: 28 }}>S.N</th>
              <th style={{ textAlign: 'left' }}>ITEM DESCRIPTION</th>
              <th style={{ textAlign: 'center', width: 58 }}>HSN</th>
              <th style={{ textAlign: 'right', width: 42 }}>QTY</th>
              <th style={{ textAlign: 'center', width: 38 }}>UNIT</th>
              <th style={{ textAlign: 'right', width: 46 }}>MRP</th>
              <th style={{ textAlign: 'right', width: 54 }}>RATE</th>
              {isGst && <th style={{ textAlign: 'right', width: 36 }}>GST%</th>}
              {isGst && <th style={{ textAlign: 'right', width: 40 }}>CESS %</th>}
              <th style={{ textAlign: 'right', width: 42 }}>DISC</th>
              <th style={{ textAlign: 'right', width: 56 }}>NET.RATE</th>
              <th style={{ borderRight: 'none', textAlign: 'right', width: 62 }}>NET AMT</th>
            </tr>
          </thead>
          <tbody>
            {items.map((item, idx) => {
              const qtyNum = Number(item.qty || 0);
              const netAmt = Number(item.net_amount ?? item.line_total ?? 0);
              const netRate = qtyNum > 0 ? netAmt / qtyNum : Number(item.rate || 0);
              const cessPct = Number(item.line_total || 0) > 0 && Number(item.cess_amount || 0) > 0
                ? (Number(item.cess_amount) / Number(item.line_total)) * 100
                : 0;
              const freeNote = Number(item.free_qty || 0) > 0 ? ` (+${Number(item.free_qty)} Free)` : '';
              return (
                <tr key={item.id || idx}>
                  <td style={{ borderLeft: 'none', borderTop: 'none', borderBottom: 'none', textAlign: 'center' }}>{idx + 1}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', fontWeight: 500 }}>{item.item_name_snapshot}{freeNote}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'center' }}>{item.hsn_snapshot || ''}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{fmt(item.qty)}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'center' }}>{item.unit_code || ''}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{item.mrp != null ? fmt(item.mrp) : ''}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{fmt(item.rate)}</td>
                  {isGst && <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{Number(item.tax_percent || 0)}</td>}
                  {isGst && <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{cessPct > 0 ? fmt(cessPct, 1) : ''}</td>}
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{fmt(item.discount_amount)}</td>
                  <td style={{ borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{fmt(netRate)}</td>
                  <td style={{ borderRight: 'none', borderTop: 'none', borderBottom: 'none', textAlign: 'right' }}>{fmt(netAmt)}</td>
                </tr>
              );
            })}
            {/* Vertical filler space so sparse invoices keep the clean boxed A4 height */}
            {items.length < 14 && (
              <tr style={{ height: Math.max(40, (14 - items.length) * 18) }}>
                <td style={{ borderLeft: 'none', borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                {isGst && <td style={{ borderTop: 'none', borderBottom: 'none' }} />}
                {isGst && <td style={{ borderTop: 'none', borderBottom: 'none' }} />}
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderTop: 'none', borderBottom: 'none' }} />
                <td style={{ borderRight: 'none', borderTop: 'none', borderBottom: 'none' }} />
              </tr>
            )}
          </tbody>
        </table>

        {/* 6. Tax Slabs + Gross / Round Off / Net Total */}
        <div style={{ display: 'flex', borderTop: '1.5px solid #000' }}>
          <div style={{ width: '72%', borderRight: '1.5px solid #000', padding: 6 }}>
            {isGst ? (
              <table>
                <thead>
                  <tr>
                    <th style={{ textAlign: 'center' }}>GST%</th>
                    <th style={{ textAlign: 'right' }}>TAXABLE</th>
                    <th style={{ textAlign: 'center' }}>SGST%</th>
                    <th style={{ textAlign: 'right' }}>SGST AMT</th>
                    <th style={{ textAlign: 'center' }}>CGST%</th>
                    <th style={{ textAlign: 'right' }}>CGST AMT</th>
                    <th style={{ textAlign: 'center' }}>CESS%</th>
                    <th style={{ textAlign: 'right' }}>CESS AMT</th>
                  </tr>
                </thead>
                <tbody>
                  {taxSlabs.map((slab) => (
                    <tr key={slab.gst_percent}>
                      <td style={{ textAlign: 'center' }}>{fmt(slab.gst_percent, 1)}</td>
                      <td style={{ textAlign: 'right' }}>{fmt(slab.taxable)}</td>
                      <td style={{ textAlign: 'center' }}>{fmt(slab.sgst_percent ?? Number(slab.gst_percent) / 2, 1)}</td>
                      <td style={{ textAlign: 'right' }}>{fmt(slab.sgst)}</td>
                      <td style={{ textAlign: 'center' }}>{fmt(slab.cgst_percent ?? Number(slab.gst_percent) / 2, 1)}</td>
                      <td style={{ textAlign: 'right' }}>{fmt(slab.cgst)}</td>
                      <td style={{ textAlign: 'center' }}>{fmt(slab.cess_percent ?? 0, 1)}</td>
                      <td style={{ textAlign: 'right' }}>{fmt(slab.cess)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            ) : (
              <div style={{ fontSize: 10, padding: 4 }}>
                <div><strong>Sub Total:</strong> {fmt(invoice.subtotal)}</div>
                <div><strong>Discount:</strong> {fmt(invoice.discount_amount)}</div>
              </div>
            )}
          </div>

          <div style={{ width: '28%', display: 'flex', flexDirection: 'column', justifyContent: 'space-between' }}>
            <div style={{ padding: '6px 10px', fontSize: 10.5 }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>GROSS TOTAL</span>
                <span>{fmt(grossTotal)}</span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                <span>R.OFF &nbsp;&nbsp; (+/-)</span>
                <span>{fmt(invoice.round_off)}</span>
              </div>
            </div>
            <div style={{ borderTop: '1.5px solid #000', padding: '5px 10px', display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontWeight: 'bold', fontSize: 12 }}>
              <span>NET TOTAL</span>
              <span style={{ fontSize: 13 }}>{fmtIn(invoice.grand_total)}</span>
            </div>
          </div>
        </div>

        {/* 7. Total SGST / CGST / Cess + Amount in Words */}
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', borderTop: '1.5px solid #000', padding: '5px 8px', fontSize: 10.5 }}>
          <div style={{ fontWeight: 'bold' }}>
            {isGst ? (
              <>
                TOT.SGST: &nbsp;{fmtIn(invoice.sgst_amount)} &nbsp;&nbsp;&nbsp;
                TOT.CGST: &nbsp;{fmtIn(invoice.cgst_amount)} &nbsp;&nbsp;&nbsp;
                {igstTotal > 0 && <>TOT.IGST: &nbsp;{fmtIn(igstTotal)} &nbsp;&nbsp;&nbsp;</>}
                TOT.CESS: &nbsp;{fmtIn(invoice.cess_amount)}
              </>
            ) : (
              <>PAYMENT: {String(invoice.payment_status || '-').toUpperCase()}</>
            )}
          </div>
          <div style={{ textAlign: 'right', fontSize: 10 }}>{amountInWords}</div>
        </div>

        {/* 8. E-Way Bill Details Box */}
        {isGst && (
          <div style={{ borderTop: '1.5px solid #000' }}>
            <div style={{ borderBottom: '1px solid #000', padding: '4px 10px', fontSize: 10.5, fontWeight: 'bold' }}>
              E-Way Bill Details
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between', padding: '7px 10px', fontSize: 10.5 }}>
              <div style={{ width: '34%' }}>
                E-Way Bill No: <strong>{invoice.eway_bill_no || ''}</strong>
              </div>
              <div style={{ width: '36%' }}>
                E-Way Bill Date&amp;Time: <strong>{invoice.eway_bill_date || ''}</strong>
              </div>
              <div style={{ width: '30%' }}>
                Valid Till Date : <strong>{invoice.eway_bill_valid_until || ''}</strong>
              </div>
            </div>
          </div>
        )}
      </div>

      {/* 9. Footer: Terms / Bank + Authorised Signatory */}
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', marginTop: 10, padding: '0 6px', fontSize: 9.5 }}>
        <div style={{ maxWidth: '64%' }}>
          {outstanding !== null && outstanding !== undefined && (
            <div style={{ marginBottom: 4 }}><strong>Customer Outstanding Balance:</strong> Rs. {fmt(outstanding)}</div>
          )}
          {(printSettings?.bank_name || printSettings?.bank_account_no || printSettings?.upi_id) && (
            <div style={{ marginBottom: 4 }}>
              <strong>Bank Details:</strong> {printSettings.bank_name || ''}{' '}
              {printSettings.bank_account_no ? `| A/C: ${printSettings.bank_account_no}` : ''}{' '}
              {printSettings.upi_id ? `| UPI: ${printSettings.upi_id}` : ''}
            </div>
          )}
          {printSettings?.terms_and_conditions && (
            <div style={{ whiteSpace: 'pre-line', color: '#333' }}>{printSettings.terms_and_conditions}</div>
          )}
          {printSettings?.invoice_footer_note && (
            <div style={{ marginTop: 4, fontStyle: 'italic', fontWeight: 'bold' }}>{printSettings.invoice_footer_note}</div>
          )}
        </div>
        <div style={{ textAlign: 'center', minWidth: 160 }}>
          <div style={{ fontWeight: 'bold', fontSize: 10.5 }}>FOR &nbsp; {String(sellerName).toUpperCase()}</div>
          <div style={{ marginTop: 34, fontWeight: 'bold', fontSize: 10.5 }}>Authorised Signatory</div>
        </div>
      </div>
    </div>
  );
}
