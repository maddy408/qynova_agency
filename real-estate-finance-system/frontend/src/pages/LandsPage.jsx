import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import AppHeader from '../components/AppHeader';
import { CheckIcon, EditIcon, EyeIcon, PowerIcon, TrashIcon } from '../components/Icons';
import Pagination, { usePagination } from '../components/Pagination';
import { landsApi, landSalesApi } from '../api/landsApi';
import { apiErrorMessage } from '../api/client';

const BLANK_LAND = {
  land_name: '', location: '', survey_number: '', patta_number: '', owner_name: '', owner_mobile: '',
  total_cent: '', rate_per_cent: '', notes: '',
};

const BLANK_BUYER = {
  land_id: '', buyer_name: '', contact: '', address: '', desired_cent: '', desired_rate_per_cent: '', advance: '0',
};

const STATUS_STYLES = {
  available: 'bg-emerald-100 text-emerald-700',
  reserved: 'bg-amber-100 text-amber-700',
  under_negotiation: 'bg-sky-100 text-sky-700',
  sold: 'bg-indigo-100 text-indigo-700',
  closed: 'bg-slate-200 text-slate-600',
};

function money(v) {
  return `₹${Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
}

export default function LandsPage() {
  const [lands, setLands] = useState([]);
  const [buyers, setBuyers] = useState([]);
  const [query, setQuery] = useState('');
  const [status, setStatus] = useState('');
  const [buyerStateFilter, setBuyerStateFilter] = useState('all'); // 'all' | 'waiting' | 'assigned'
  const [editingLandId, setEditingLandId] = useState(null);
  const [loading, setLoading] = useState(true);
  const [leftTab, setLeftTab] = useState('land'); // 'land' | 'buyer'
  const [rightTab, setRightTab] = useState('lands'); // 'lands' | 'buyers' | 'paired'
  const [landForm, setLandForm] = useState(BLANK_LAND);
  const [buyerForm, setBuyerForm] = useState(BLANK_BUYER);
  const [pairTarget, setPairTarget] = useState(null);
  const [error, setError] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);

  function loadAll(q, s) {
    setLoading(true);
    Promise.all([
      landsApi.search(q || undefined, s || undefined),
      landsApi.listAllBuyers(),
    ])
      .then(([landRows, buyerRows]) => {
        setLands(landRows);
        setBuyers(buyerRows);
      })
      .catch((err) => setError(apiErrorMessage(err)))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    loadAll(undefined, undefined);
  }, []);

  // Build Matrimony-style Seller (Land) <-> Buyer pairs based on Cent & Rate/Cent
  const pairedMatches = useMemo(() => {
    const openLands = lands.filter((l) => l.status !== 'sold' && l.status !== 'closed');
    const pairs = [];

    for (const land of openLands) {
      const landCent = Number(land.total_cent || 0);
      const landRate = Number(land.rate_per_cent || 0);
      const landTotal = Number(land.total_land_value || 0);

      for (const buyer of buyers) {
        // Skip buyers already assigned to a DIFFERENT land
        if (buyer.land_id && buyer.land_id !== land.id) continue;

        const buyerCent = buyer.desired_cent ? Number(buyer.desired_cent) : landCent;
        const buyerRate = buyer.desired_rate_per_cent
          ? Number(buyer.desired_rate_per_cent)
          : landCent > 0
            ? Number(buyer.offer_amount || 0) / landCent
            : 0;
        const buyerOffer = Number(buyer.offer_amount || 0) || buyerCent * buyerRate;

        const rateRatio = landRate > 0 ? buyerRate / landRate : 0;
        const centDiff = landCent > 0 ? Math.abs(buyerCent - landCent) / landCent : 0;
        const isLinked = buyer.land_id === land.id;

        if (isLinked || (rateRatio >= 0.85 && centDiff <= 0.35)) {
          const matchPct = Math.min(100, Math.round(rateRatio * 100));
          pairs.push({
            id: `${land.id}_${buyer.id}`,
            land,
            buyer,
            buyerCent,
            buyerRate,
            buyerOffer,
            matchPct,
            landTotal,
          });
        }
      }
    }

    return pairs.sort((a, b) => b.matchPct - a.matchPct);
  }, [lands, buyers]);

  const filteredBuyers = useMemo(() => {
    const q = query.trim().toLowerCase();
    return buyers.filter((b) => {
      if (buyerStateFilter === 'waiting' && b.land_id) return false;
      if (buyerStateFilter === 'assigned' && !b.land_id) return false;
      if (!q) return true;
      return [b.buyer_name, b.contact, b.address]
        .filter(Boolean)
        .some((v) => String(v).toLowerCase().includes(q));
    });
  }, [buyers, query, buyerStateFilter]);

  const activeRows = rightTab === 'lands' ? lands : rightTab === 'buyers' ? filteredBuyers : pairedMatches;
  const paged = usePagination(activeRows, page, pageSize);

  function handleSearch(e) {
    e.preventDefault();
    setPage(1);
    loadAll(query, status);
  }

  function startEditLand(land) {
    setLeftTab('land');
    setEditingLandId(land.id);
    setLandForm({
      land_name: land.land_name ?? '',
      location: land.location ?? '',
      survey_number: land.survey_number ?? '',
      patta_number: land.patta_number ?? '',
      owner_name: land.owner_name ?? '',
      owner_mobile: land.owner_mobile ?? '',
      total_cent: land.total_cent ?? '',
      rate_per_cent: land.rate_per_cent ?? '',
      notes: land.notes ?? '',
    });
    setError(null);
  }

  async function handleCreateLand(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      if (editingLandId) {
        await landsApi.update(editingLandId, landForm);
        setEditingLandId(null);
      } else {
        await landsApi.create(landForm);
      }
      setLandForm(BLANK_LAND);
      setRightTab('lands');
      loadAll(query, status);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not save the land record.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleDeleteLand(land) {
    if (!window.confirm(`Delete land "${land.land_name}"?`)) return;
    try {
      await landsApi.delete(land.id);
      if (editingLandId === land.id) {
        setEditingLandId(null);
        setLandForm(BLANK_LAND);
      }
      loadAll(query, status);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not delete land.'));
    }
  }

  async function handleCreateBuyer(e) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      if (buyerForm.land_id) {
        const offerTotal = Number(buyerForm.desired_cent || 0) * Number(buyerForm.desired_rate_per_cent || 0);
        await landsApi.addBuyer(buyerForm.land_id, {
          buyer_name: buyerForm.buyer_name,
          contact: buyerForm.contact,
          address: buyerForm.address,
          offer_amount: String(offerTotal),
          advance: buyerForm.advance || '0',
        });
      } else {
        await landsApi.createBuyer(buyerForm);
      }
      setBuyerForm(BLANK_BUYER);
      setRightTab(buyerForm.land_id ? 'paired' : 'buyers');
      loadAll(query, status);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not create buyer requirement.'));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleToggleLandStatus(land) {
    setError(null);
    try {
      const nextStatus = land.status === 'closed' ? 'available' : 'closed';
      await landsApi.setStatus(land.id, nextStatus);
      loadAll(query, status);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not update land status.'));
    }
  }

  async function handleConfirmPair() {
    if (!pairTarget) return;
    setSubmitting(true);
    setError(null);
    try {
      await landSalesApi.confirm(pairTarget.land.id, {
        seller_id: pairTarget.land.seller_id || null,
        buyer_id: pairTarget.buyer.id,
        sale_amount: String(pairTarget.buyerOffer),
        sale_date: new Date().toISOString().slice(0, 10),
        agreement_details: 'Paired via Seller-Buyer match',
      });
      setPairTarget(null);
      setRightTab('lands');
      loadAll(query, status);
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not confirm pairing.'));
    } finally {
      setSubmitting(false);
    }
  }

  const buyerEstimatedBudget = (Number(buyerForm.desired_cent || 0) * Number(buyerForm.desired_rate_per_cent || 0));

  const openLands = useMemo(
    () => lands.filter((l) => l.status !== 'sold' && l.status !== 'closed'),
    [lands],
  );

  const suggestedSellingPlaces = useMemo(() => {
    const reqCent = Number(buyerForm.desired_cent || 0);
    const reqRate = Number(buyerForm.desired_rate_per_cent || 0);
    if (reqCent <= 0 && reqRate <= 0) return [];

    return openLands
      .filter((l) => {
        const lCent = Number(l.total_cent || 0);
        const lRate = Number(l.rate_per_cent || 0);
        const centOk = reqCent <= 0 || (lCent > 0 && Math.abs(lCent - reqCent) / lCent <= 0.35);
        const rateOk = reqRate <= 0 || (lRate > 0 && reqRate / lRate >= 0.85);
        return centOk && rateOk;
      })
      .slice(0, 3);
  }, [openLands, buyerForm.desired_cent, buyerForm.desired_rate_per_cent]);

  return (
    <div className="flex h-screen flex-col overflow-hidden bg-[#f4f6fb]">
      <AppHeader />

      <main className="flex flex-1 gap-4 overflow-hidden p-4">
        {/* LEFT: Compact non-scrolling Land (Seller) / Buyer Form */}
        <section className="flex w-[340px] shrink-0 flex-col justify-between rounded-2xl border border-slate-200/80 bg-white p-4 shadow-card">
          <div>
            <div className="flex rounded-lg bg-slate-100 p-0.5 text-xs">
              <button
                type="button"
                onClick={() => { setLeftTab('land'); setError(null); }}
                className={`flex-1 rounded-md py-1.5 font-semibold transition-colors ${leftTab === 'land' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                + Add Land (Seller)
              </button>
              <button
                type="button"
                onClick={() => { setLeftTab('buyer'); setError(null); }}
                className={`flex-1 rounded-md py-1.5 font-semibold transition-colors ${leftTab === 'buyer' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                + Add Buyer
              </button>
            </div>

            {leftTab === 'land' ? (
              <form id="land-form" onSubmit={handleCreateLand} className="mt-3 space-y-2 text-xs">
                <Field label="Land Name *" value={landForm.land_name} onChange={(v) => setLandForm((f) => ({ ...f, land_name: v }))} required />
                <Field label="Place / Location" value={landForm.location} onChange={(v) => setLandForm((f) => ({ ...f, location: v }))} />
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Survey No" value={landForm.survey_number} onChange={(v) => setLandForm((f) => ({ ...f, survey_number: v }))} />
                  <Field label="Patta No" value={landForm.patta_number} onChange={(v) => setLandForm((f) => ({ ...f, patta_number: v }))} />
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Owner / Seller" value={landForm.owner_name} onChange={(v) => setLandForm((f) => ({ ...f, owner_name: v }))} />
                  <Field label="Owner Mobile" value={landForm.owner_mobile} onChange={(v) => setLandForm((f) => ({ ...f, owner_mobile: v }))} />
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Total Cent *" type="number" step="0.01" min="0" value={landForm.total_cent} onChange={(v) => setLandForm((f) => ({ ...f, total_cent: v }))} required />
                  <Field label="Rate / Cent *" type="number" step="0.01" min="0" value={landForm.rate_per_cent} onChange={(v) => setLandForm((f) => ({ ...f, rate_per_cent: v }))} required />
                </div>
              </form>
            ) : (
              <form id="buyer-form" onSubmit={handleCreateBuyer} className="mt-3 space-y-2 text-xs">
                <div>
                  <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">Link Selling Place (Optional)</label>
                  <select
                    value={buyerForm.land_id}
                    onChange={(e) => setBuyerForm((b) => ({ ...b, land_id: e.target.value }))}
                    className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                  >
                    <option value="">None (General Buyer Interest)</option>
                    {openLands.map((l) => (
                      <option key={l.id} value={l.id}>
                        {l.land_name} ({l.total_cent}c @ {money(l.rate_per_cent)})
                      </option>
                    ))}
                  </select>
                </div>
                <Field label="Buyer Name *" value={buyerForm.buyer_name} onChange={(v) => setBuyerForm((b) => ({ ...b, buyer_name: v }))} required />
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Mobile / Contact" value={buyerForm.contact} onChange={(v) => setBuyerForm((b) => ({ ...b, contact: v }))} />
                  <Field label="Preferred Place" value={buyerForm.address} onChange={(v) => setBuyerForm((b) => ({ ...b, address: v }))} />
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <Field label="Required Cent *" type="number" step="0.01" min="0" value={buyerForm.desired_cent} onChange={(v) => setBuyerForm((b) => ({ ...b, desired_cent: v }))} required />
                  <Field label="Rate / Cent *" type="number" step="0.01" min="0" value={buyerForm.desired_rate_per_cent} onChange={(v) => setBuyerForm((b) => ({ ...b, desired_rate_per_cent: v }))} required />
                </div>
                <div className="grid grid-cols-2 gap-2 items-end">
                  <Field label="Advance (optional)" type="number" step="0.01" min="0" value={buyerForm.advance} onChange={(v) => setBuyerForm((b) => ({ ...b, advance: v }))} />
                  {buyerEstimatedBudget > 0 && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-800 tabular-nums">
                      Total: {money(buyerEstimatedBudget)}
                    </div>
                  )}
                </div>

                {suggestedSellingPlaces.length > 0 && (
                  <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 p-2.5">
                    <p className="text-[10px] font-bold uppercase tracking-wider text-indigo-700">
                      Auto-Suggested Selling Places
                    </p>
                    <div className="mt-1.5 space-y-1">
                      {suggestedSellingPlaces.map((s) => (
                        <button
                          key={s.id}
                          type="button"
                          onClick={() => setBuyerForm((b) => ({ ...b, land_id: s.id }))}
                          className={`flex w-full items-center justify-between rounded-lg border px-2 py-1 text-left text-[11px] transition-colors ${buyerForm.land_id === s.id ? 'border-emerald-500 bg-emerald-50 text-emerald-900' : 'border-indigo-100 bg-white hover:bg-indigo-50'}`}
                        >
                          <span className="font-semibold truncate">{s.land_name} {s.location && `(${s.location})`}</span>
                          <span className="shrink-0 font-mono text-[10px] text-slate-600">{s.total_cent}c @ {money(s.rate_per_cent)}</span>
                        </button>
                      ))}
                    </div>
                  </div>
                )}
              </form>
            )}

            {error && <p className="mt-2 rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs text-rose-700">{error}</p>}
          </div>

          <button
            type="submit"
            form={leftTab === 'land' ? 'land-form' : 'buyer-form'}
            disabled={submitting}
            className="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50 transition-colors"
          >
            {submitting ? 'Saving…' : leftTab === 'land' ? 'Save Land' : 'Save Buyer Requirement'}
          </button>
        </section>

        {/* RIGHT: 3 Tabs (Lands | Buyers | Paired Matches) + Table + Pagination */}
        <section className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-card">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-2.5 shrink-0">
            <div className="flex rounded-lg bg-slate-100 p-0.5 text-xs">
              <button
                type="button"
                onClick={() => { setRightTab('lands'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-semibold transition-colors ${rightTab === 'lands' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                Lands ({lands.length})
              </button>
              <button
                type="button"
                onClick={() => { setRightTab('buyers'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-semibold transition-colors ${rightTab === 'buyers' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'}`}
              >
                Buyers ({buyers.length})
              </button>
              <button
                type="button"
                onClick={() => { setRightTab('paired'); setPage(1); }}
                className={`rounded-md px-3 py-1 font-semibold transition-colors ${rightTab === 'paired' ? 'bg-emerald-600 text-white shadow-sm' : 'text-emerald-700'}`}
              >
                Paired Matches ({pairedMatches.length})
              </button>
            </div>

            <form onSubmit={handleSearch} className="flex flex-wrap gap-2">
              <input
                value={query}
                onChange={(e) => { setQuery(e.target.value); setPage(1); }}
                placeholder="Search land, place, owner, buyer…"
                className="w-52 rounded-lg border border-slate-200 px-3 py-1.5 text-xs"
              />
              {rightTab === 'buyers' && (
                <select
                  value={buyerStateFilter}
                  onChange={(e) => { setBuyerStateFilter(e.target.value); setPage(1); }}
                  className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                >
                  <option value="all">All States</option>
                  <option value="waiting">Waiting Match</option>
                  <option value="assigned">Assigned</option>
                </select>
              )}
              {rightTab === 'lands' && (
                <select
                  value={status}
                  onChange={(e) => setStatus(e.target.value)}
                  className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
                >
                  <option value="">All statuses</option>
                  <option value="available">Available</option>
                  <option value="reserved">Reserved</option>
                  <option value="under_negotiation">Under negotiation</option>
                  <option value="sold">Sold</option>
                  <option value="closed">Closed</option>
                </select>
              )}
              <button type="submit" className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">
                Search
              </button>
            </form>
          </div>

          <div className="flex-1 overflow-auto">
            {loading ? (
              <p className="p-8 text-center text-xs text-slate-400">Loading…</p>
            ) : rightTab === 'lands' ? (
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="px-3 py-2.5">Land &amp; Owner</th>
                    <th className="px-3 py-2.5">Place</th>
                    <th className="px-3 py-2.5 text-right">Cent</th>
                    <th className="px-3 py-2.5 text-right">Rate / Cent</th>
                    <th className="px-3 py-2.5 text-right">Total Value</th>
                    <th className="px-3 py-2.5">Status</th>
                    <th className="px-3 py-2.5 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.length === 0 && <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-400">No lands found.</td></tr>}
                  {paged.pageItems.map((l) => {
                    const isOpen = l.status !== 'sold' && l.status !== 'closed';
                    return (
                      <tr key={l.id} className="hover:bg-indigo-50/40 transition-colors">
                        <td className="px-3 py-2.5">
                          <div className="font-semibold text-slate-900">{l.land_name}</div>
                          <div className="text-[11px] text-slate-500">Owner: {l.seller_name || l.owner_name || '—'}</div>
                        </td>
                        <td className="px-3 py-2.5 text-slate-600">{l.location || '—'}</td>
                        <td className="px-3 py-2.5 text-right tabular-nums text-slate-700">{l.total_cent}</td>
                        <td className="px-3 py-2.5 text-right tabular-nums text-slate-700">{money(l.rate_per_cent)}</td>
                        <td className="px-3 py-2.5 text-right font-semibold tabular-nums text-slate-900">{money(l.total_land_value)}</td>
                        <td className="px-3 py-2.5">
                          <span className={'rounded-full px-2 py-0.5 text-[10px] font-semibold capitalize ' + (STATUS_STYLES[l.status] ?? 'bg-slate-100 text-slate-700')}>
                            {l.status.replaceAll('_', ' ')}
                          </span>
                        </td>
                        <td className="px-3 py-2.5">
                          <div className="flex items-center justify-end gap-1">
                            {l.status !== 'sold' && (
                              <button
                                type="button"
                                onClick={() => startEditLand(l)}
                                title="Edit Land"
                                aria-label="Edit Land"
                                className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100"
                              >
                                <EditIcon className="h-3.5 w-3.5" />
                              </button>
                            )}
                            {l.status !== 'sold' && (
                              <button
                                type="button"
                                onClick={() => handleToggleLandStatus(l)}
                                title={l.status === 'closed' ? 'Activate Land' : 'Deactivate / Close Land'}
                                aria-label="Toggle Land Status"
                                className={`rounded-lg border border-slate-200 p-1.5 ${l.status === 'closed' ? 'text-emerald-600 hover:bg-emerald-50' : 'text-amber-600 hover:bg-amber-50'}`}
                              >
                                <PowerIcon className="h-3.5 w-3.5" />
                              </button>
                            )}
                            <Link
                              to={`/lands/${l.id}`}
                              title="View / Manage Land"
                              aria-label="View Land"
                              className="inline-flex rounded-lg border border-slate-200 p-1.5 text-indigo-600 hover:bg-indigo-50"
                            >
                              <EyeIcon className="h-3.5 w-3.5" />
                            </Link>
                            {l.status !== 'sold' && (
                              <button
                                type="button"
                                onClick={() => handleDeleteLand(l)}
                                title="Delete Land"
                                aria-label="Delete Land"
                                className="rounded-lg border border-slate-200 p-1.5 text-rose-600 hover:bg-rose-50"
                              >
                                <TrashIcon className="h-3.5 w-3.5" />
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            ) : rightTab === 'buyers' ? (
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="px-4 py-2.5">Buyer Name</th>
                    <th className="px-4 py-2.5">Contact</th>
                    <th className="px-4 py-2.5">Preferred Place</th>
                    <th className="px-4 py-2.5 text-right">Req. Cent</th>
                    <th className="px-4 py-2.5 text-right">Rate / Cent</th>
                    <th className="px-4 py-2.5 text-right">Budget / Offer</th>
                    <th className="px-4 py-2.5">State</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.length === 0 && <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-400">No buyers added yet.</td></tr>}
                  {paged.pageItems.map((b) => (
                    <tr key={b.id} className="hover:bg-indigo-50/40 transition-colors">
                      <td className="px-4 py-2.5 font-semibold text-slate-900">{b.buyer_name}</td>
                      <td className="px-4 py-2.5 text-slate-600">{b.contact || '—'}</td>
                      <td className="px-4 py-2.5 text-slate-600">{b.address || '—'}</td>
                      <td className="px-4 py-2.5 text-right tabular-nums text-slate-700">{b.desired_cent ?? '—'}</td>
                      <td className="px-4 py-2.5 text-right tabular-nums text-slate-700">{b.desired_rate_per_cent ? money(b.desired_rate_per_cent) : '—'}</td>
                      <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-emerald-700">{money(b.offer_amount)}</td>
                      <td className="px-4 py-2.5">
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${b.land_id ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-700'}`}>
                          {b.land_id ? 'Assigned' : 'Waiting Match'}
                        </span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            ) : (
              <table className="w-full text-left text-xs">
                <thead className="sticky top-0 z-10 border-b border-slate-200 bg-slate-50/95 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                  <tr>
                    <th className="px-3 py-2.5">Seller / Land</th>
                    <th className="px-3 py-2.5 text-right">Land Cent &amp; Rate</th>
                    <th className="px-3 py-2.5">Matched Buyer</th>
                    <th className="px-3 py-2.5 text-right">Buyer Cent &amp; Rate</th>
                    <th className="px-3 py-2.5 text-center">Match</th>
                    <th className="px-3 py-2.5 text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {paged.pageItems.length === 0 && (
                    <tr>
                      <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                        No Seller-Buyer cent/rate matches yet. Add a buyer with matching cent &amp; rate!
                      </td>
                    </tr>
                  )}
                  {paged.pageItems.map((p) => (
                    <tr key={p.id} className="hover:bg-emerald-50/40 transition-colors">
                      <td className="px-3 py-2.5">
                        <div className="font-semibold text-slate-900">{p.land.land_name}</div>
                        <div className="text-[11px] text-slate-500">
                          {p.land.owner_name || 'Seller'} {p.land.location && `· ${p.land.location}`}
                        </div>
                      </td>
                      <td className="px-3 py-2.5 text-right tabular-nums">
                        <div className="font-semibold text-slate-900">{p.land.total_cent}c @ {money(p.land.rate_per_cent)}</div>
                        <div className="text-[10px] text-slate-400">{money(p.landTotal)}</div>
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="font-semibold text-emerald-700">{p.buyer.buyer_name}</div>
                        <div className="text-[11px] text-slate-500">{p.buyer.contact || 'No contact'} {p.buyer.address && `· ${p.buyer.address}`}</div>
                      </td>
                      <td className="px-3 py-2.5 text-right tabular-nums">
                        <div className="font-semibold text-emerald-700">{p.buyerCent}c @ {money(p.buyerRate)}</div>
                        <div className="text-[10px] text-slate-400">{money(p.buyerOffer)}</div>
                      </td>
                      <td className="px-3 py-2.5 text-center">
                        <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-700">
                          {p.matchPct}% Match
                        </span>
                      </td>
                      <td className="px-3 py-2.5 text-right">
                        <button
                          type="button"
                          onClick={() => setPairTarget(p)}
                          title="Pair Seller & Buyer"
                          className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-700"
                        >
                          <CheckIcon className="h-3.5 w-3.5" />
                          Pair?
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>

          <Pagination
            total={paged.total}
            page={paged.currentPage}
            pageSize={pageSize}
            onPageChange={setPage}
            onPageSizeChange={setPageSize}
          />
        </section>
      </main>

      {pairTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4">
          <div className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
            <h2 className="text-base font-bold text-slate-900">Do you want to pair Seller &amp; Buyer?</h2>
            <p className="mt-1 text-xs text-slate-500">
              Confirming this pair will mark <strong>{pairTarget.land.land_name}</strong> as sold to <strong>{pairTarget.buyer.buyer_name}</strong>.
            </p>
            <div className="mt-4 space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs">
              <div className="flex justify-between">
                <span className="text-slate-500">Seller / Land</span>
                <span className="font-semibold text-slate-900">{pairTarget.land.land_name} ({pairTarget.land.total_cent}c)</span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">Buyer</span>
                <span className="font-semibold text-emerald-700">{pairTarget.buyer.buyer_name} ({pairTarget.buyerCent}c)</span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">Land Asking</span>
                <span className="font-semibold tabular-nums">{money(pairTarget.landTotal)}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">Paired Sale Amount</span>
                <span className="font-bold text-indigo-700 tabular-nums">{money(pairTarget.buyerOffer)}</span>
              </div>
            </div>
            <div className="mt-5 flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setPairTarget(null)}
                className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={submitting}
                onClick={handleConfirmPair}
                className="rounded-lg bg-emerald-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
              >
                {submitting ? 'Confirming…' : 'Yes, Pair & Confirm'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

function Field({ label, value, onChange, required, type = 'text', step, min }) {
  return (
    <div>
      <label className="block text-[10px] font-semibold uppercase tracking-wider text-slate-500">{label}</label>
      <input
        type={type}
        step={step}
        min={min}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        required={required}
        className="mt-1 w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs"
      />
    </div>
  );
}
