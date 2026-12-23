import {
    coa as batchCoa,
    decide as batchDecide,
    destroy as batchDestroy,
    incoming as batchIncoming,
    store as batchStore,
} from '@/routes/lab/batches';
import { store as sampleStore } from '@/routes/lab/samples';
import {
    report as testReport,
    store as testStore,
    thirdParty as testThirdParty,
    update as testUpdate,
    vendorCoa as testVendorCoa,
} from '@/routes/lab/tests';
import { router, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { ModalPortal } from '@/components/modal-portal';
import CollapsibleCard from '@/components/collapsible-card';
import LabTabs, { type LabTab } from '@/components/lab-tabs';
import SearchableSelect from '@/components/searchable-select';
import { rankBySearch } from '@/lib/search-rank';

type Result = {
    id: number;
    parameter_name: string;
    unit: string | null;
    value_number: number | null;
    value_text: string | null;
    min_value: number | null;
    max_value: number | null;
    is_critical: boolean;
    verdict: string;
};

type Test = {
    id: number;
    origin: string;
    origin_label: string;
    status: string;
    verdict: string | null;
    lab_sample_id: number | null;
    completed_at: string | null;
    remarks: string | null;
    lab_name: string | null;
    reference_no: string | null;
    sent_on: string | null;
    received_on: string | null;
    cost: number | null;
    report_name: string | null;
    has_report: boolean;
    is_vendor_claim: boolean;
    results: Result[];
};

type SpecParameter = {
    parameter_name: string;
    unit: string | null;
    min_value: number | null;
    max_value: number | null;
    is_critical: boolean;
};

type Side = { value: number | string | null; verdict: string } | null;

type ComparisonRow = {
    parameter: string;
    unit: string | null;
    min_value: number | null;
    max_value: number | null;
    is_critical: boolean;
    claimed: Side;
    ours: Side;
    outside: Side;
    gap: number | null;
    /** They said it was within spec and our bench says it is not. */
    overstated: boolean;
};

type Sample = {
    id: number;
    sample_code: string;
    purpose: string;
    purpose_label: string;
    drawn_at: string | null;
    location: string | null;
};

type Batch = {
    id: number;
    batch_number: string;
    subject_name: string;
    subject_type: string;
    subject_id: number | null;
    source: string;
    quantity: number | null;
    unit: string | null;
    manufactured_on: string | null;
    expires_on: string | null;
    expired: boolean;
    vendor_name: string | null;
    status: string;
    status_label: string;
    decision_note: string | null;
    decided_by: string | null;
    decided_at: string | null;
    notes: string | null;
    tested: boolean;
    verdict: string | null;
    samples: Sample[];
    tests: Test[];
    comparison: ComparisonRow[];
    spec_parameters: SpecParameter[];
    /** Why a certificate cannot be issued, or null when it can. */
    coa_refusal: string | null;
};

type Awaiting = {
    id: number;
    material_name: string;
    raw_material_id: number | null;
    qty: number;
    unit: string | null;
    vendor_name: string | null;
    bill_number: string | null;
    bill_date: string | null;
    manufactured_on: string | null;
    expires_on: string | null;
};

type Option = { value: number; label: string };

type PageProps = {
    /** The laboratory's pages this person may open, and which one this is. */
    labTabs: LabTab[];
    labTab: string;
    batches: Batch[];
    awaiting: Awaiting[];
    statuses: Record<string, string>;
    origins: Record<string, string>;
    purposes: Record<string, string>;
    subjects: Record<string, Option[]>;
    canManage: boolean;
    canRelease: boolean;
    canIssueCoa: boolean;
    summary: { quarantine: number; released: number; rejected: number; hold: number; untested: number };
    flash?: { success?: string; error?: string };
    errors: Record<string, string>;
};

const STATUS_COLOR: Record<string, { bg: string; fg: string }> = {
    quarantine: { bg: '#fef9c3', fg: '#854d0e' },
    released:   { bg: '#dcfce7', fg: '#15803d' },
    rejected:   { bg: '#fee2e2', fg: '#b91c1c' },
    hold:       { bg: '#ffedd5', fg: '#9a3412' },
};

const VERDICT_COLOR: Record<string, { bg: string; fg: string }> = {
    pass:       { bg: '#dcfce7', fg: '#15803d' },
    fail:       { bg: '#fee2e2', fg: '#b91c1c' },
    not_judged: { bg: '#f1f5f9', fg: '#475569' },
};

/** The badge colours as the style attribute wants them. */
const verdictStyle = (verdict: string | null) => {
    const colour = VERDICT_COLOR[verdict ?? 'not_judged'] ?? VERDICT_COLOR.not_judged;

    return { background: colour.bg, color: colour.fg };
};

const verdictLabel = (verdict: string | null, short = false) =>
    verdict === 'pass' ? (short ? 'Pass' : 'Passed')
        : verdict === 'fail' ? (short ? 'Fail' : 'Failed')
        : short ? '—' : 'Not judged';

const tidy = (v: number | null) =>
    v === null ? '' : v.toLocaleString('en-IN', { maximumFractionDigits: 3 });

/** "68 – 72", "min 98", "max 0.5" — the limit as a person reads it. */
const range = (r: Result) => {
    if (r.min_value !== null && r.max_value !== null) return `${tidy(r.min_value)} – ${tidy(r.max_value)}`;
    if (r.min_value !== null) return `min ${tidy(r.min_value)}`;
    if (r.max_value !== null) return `max ${tidy(r.max_value)}`;
    return '—';
};

/** One side of the comparison: the reading, coloured by how it was judged. */
function Reading({ side }: { side: Side }) {
    if (side === null) {
        return <td style={{ color: 'var(--tx-muted)' }}>not done</td>;
    }

    return (
        <td>
            <strong>{typeof side.value === 'number' ? tidy(side.value) : (side.value ?? '—')}</strong>{' '}
            <span className="badge" style={verdictStyle(side.verdict)}>
                {verdictLabel(side.verdict, true)}
            </span>
        </td>
    );
}

export default function LabBatches() {
    const { batches, awaiting, statuses, purposes, subjects, canManage, canRelease, canIssueCoa, summary, flash, errors, labTabs, labTab } =
        usePage<PageProps>().props;

    const [coaFor, setCoaFor] = useState<Batch | null>(null);
    const [sendingOut, setSendingOut] = useState<Batch | null>(null);
    const [certifying, setCertifying] = useState<Batch | null>(null);

    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');

    const [showAdd, setShowAdd] = useState(false);
    const [raising, setRaising] = useState<Awaiting | null>(null);
    const [deciding, setDeciding] = useState<Batch | null>(null);
    const [sampling, setSampling] = useState<Batch | null>(null);

    /** Readings being typed, keyed by result id, per open test. */
    const [readings, setReadings] = useState<Record<number, string>>({});
    const [busy, setBusy] = useState(false);

    const visible = useMemo(() => {
        const inScope = status ? batches.filter((b) => b.status === status) : batches;

        return rankBySearch(inScope, search, (b) => [
            b.batch_number, b.subject_name, b.vendor_name, b.source,
        ]);
    }, [batches, search, status]);

    const post = (url: string, data: Record<string, string | number | null>, done?: () => void) => {
        setBusy(true);
        router.post(url, data, {
            preserveScroll: true,
            onSuccess: () => done?.(),
            onFinish: () => setBusy(false),
        });
    };

    const drawSample = (batch: Batch, purpose: string) =>
        post(sampleStore(batch.id).url, { purpose });

    const openTest = (batch: Batch, sampleId: number | null) =>
        post(testStore(batch.id).url, { lab_sample_id: sampleId });

    const saveTest = (test: Test, complete: boolean) => {
        const payload: Record<number, { value_number: string | null }> = {};

        test.results.forEach((r) => {
            const typed = readings[r.id];
            if (typed !== undefined) payload[r.id] = { value_number: typed === '' ? null : typed };
        });

        setBusy(true);
        router.patch(
            testUpdate(test.id).url,
            { readings: payload, complete },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    const removeBatch = (batch: Batch) => {
        if (!confirm(`Remove batch ${batch.batch_number}? Its samples and tests go with it.`)) return;
        router.delete(batchDestroy(batch.id).url, { preserveScroll: true });
    };

    return (
        <>
            <LabTabs tabs={labTabs} current={labTab} />

            <div className="page-header">
                <h1 className="page-title">Batches</h1>
                {canManage && (
                    <button className="btn-primary" style={{ marginLeft: 'auto' }} onClick={() => setShowAdd(true)}>
                        + Raise Batch
                    </button>
                )}
            </div>

            {flash?.success && <div className="alert-success">{flash.success}</div>}
            {flash?.error && <div className="alert-error">{flash.error}</div>}

            <div className="stats-grid" style={{ marginBottom: 16 }}>
                {([
                    ['quarantine', 'In quarantine'],
                    ['released', 'Released'],
                    ['hold', 'On hold'],
                    ['rejected', 'Rejected'],
                ] as const).map(([key, label]) => (
                    <div
                        key={key}
                        className="stat-card"
                        onClick={() => setStatus(status === key ? '' : key)}
                        style={{ cursor: 'pointer', outline: status === key ? '2px solid var(--accent)' : undefined }}
                    >
                        <div className="stat-value">{summary[key]}</div>
                        <div className="stat-label">{label}</div>
                    </div>
                ))}
            </div>

            {summary.untested > 0 && (
                <div className="alert-error" style={{ marginBottom: 14 }}>
                    {summary.untested} batch{summary.untested === 1 ? ' has' : 'es have'} no test on record yet.
                </div>
            )}

            {canManage && awaiting.length > 0 && (
                <div style={{ marginBottom: 14 }}>
                    <CollapsibleCard
                        id="lab-awaiting-incoming"
                        icon="📦"
                        title="Material in, no batch raised"
                        count={awaiting.length}
                        accent="#b45309"
                    >
                        <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginBottom: 10 }}>
                            The batch number is the supplier's, printed on the drum, and no part of the bill
                            carries it — so raise these with the number in front of you.
                        </p>
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Material</th>
                                    <th>Quantity</th>
                                    <th>Supplier</th>
                                    <th>Bill</th>
                                    <th style={{ width: 130 }}></th>
                                </tr>
                            </thead>
                            <tbody>
                                {awaiting.map((item) => (
                                    <tr key={item.id}>
                                        <td><strong>{item.material_name}</strong></td>
                                        <td>{tidy(item.qty)} {item.unit}</td>
                                        <td>{item.vendor_name || '—'}</td>
                                        <td style={{ fontSize: 13 }}>
                                            {item.bill_number || '—'}
                                            {item.bill_date && <div style={{ color: 'var(--tx-muted)' }}>{item.bill_date}</div>}
                                        </td>
                                        <td>
                                            <button className="btn-xs btn-teal" onClick={() => setRaising(item)}>
                                                Raise batch
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </CollapsibleCard>
                </div>
            )}

            <div className="card">
                <div className="card-toolbar" style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
                    <input
                        type="search"
                        className="search-input"
                        placeholder="Search batch number, material, supplier…"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                    <select value={status} onChange={(e) => setStatus(e.target.value)}>
                        <option value="">Any status</option>
                        {Object.entries(statuses).map(([key, label]) => (
                            <option key={key} value={key}>{label}</option>
                        ))}
                    </select>
                    <span style={{ marginLeft: 'auto', fontSize: 13, color: 'var(--tx-muted)' }}>
                        {visible.length} of {batches.length}
                    </span>
                </div>
            </div>

            <div style={{ display: 'grid', gap: 12, marginTop: 14 }}>
                {visible.map((batch) => {
                    const colour = STATUS_COLOR[batch.status] ?? STATUS_COLOR.quarantine;

                    return (
                        <CollapsibleCard
                            key={batch.id}
                            id={`lab-batch-${batch.id}`}
                            icon={batch.status === 'released' ? '✅' : batch.status === 'rejected' ? '⛔' : '🔬'}
                            title={`${batch.batch_number} · ${batch.subject_name}`}
                            count={batch.tests.length}
                            accent={colour.fg}
                            headerExtra={
                                <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                    {batch.expired && (
                                        <span className="badge" style={{ background: '#fee2e2', color: '#b91c1c' }}>Expired</span>
                                    )}
                                    {!batch.tested && (
                                        <span className="badge" style={{ background: '#f1f5f9', color: '#475569' }}>No test</span>
                                    )}
                                    {batch.verdict && (
                                        <span className="badge" style={verdictStyle(batch.verdict)}>
                                            {verdictLabel(batch.verdict)}
                                        </span>
                                    )}
                                    <span className="badge" style={{ background: colour.bg, color: colour.fg }}>
                                        {batch.status_label}
                                    </span>
                                </span>
                            }
                        >
                            <div style={{ display: 'flex', gap: 24, flexWrap: 'wrap', fontSize: 13, marginBottom: 14 }}>
                                <span><strong>From:</strong> {batch.source}</span>
                                {batch.quantity !== null && <span><strong>Quantity:</strong> {tidy(batch.quantity)} {batch.unit}</span>}
                                {batch.vendor_name && <span><strong>Supplier:</strong> {batch.vendor_name}</span>}
                                {batch.manufactured_on && <span><strong>Made:</strong> {batch.manufactured_on}</span>}
                                {batch.expires_on && <span><strong>Expires:</strong> {batch.expires_on}</span>}
                            </div>

                            {batch.decision_note && (
                                <div className="alert-success" style={{ marginBottom: 14 }}>
                                    <strong>{batch.status_label}</strong>
                                    {batch.decided_by && ` by ${batch.decided_by}`}
                                    {batch.decided_at && ` on ${batch.decided_at}`} — {batch.decision_note}
                                </div>
                            )}

                            {/* Samples */}
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 8 }}>
                                <strong style={{ fontSize: 14 }}>Samples</strong>
                                {canManage && (
                                    <button className="btn-xs" disabled={busy} onClick={() => setSampling(batch)}>
                                        + Draw sample
                                    </button>
                                )}
                            </div>

                            {batch.samples.length === 0 ? (
                                <p style={{ fontSize: 13, color: 'var(--tx-muted)' }}>Nothing drawn from this batch yet.</p>
                            ) : (
                                <table className="data-table" style={{ marginBottom: 14 }}>
                                    <thead>
                                        <tr>
                                            <th>Sample</th>
                                            <th>Purpose</th>
                                            <th>Drawn</th>
                                            <th>Kept at</th>
                                            <th style={{ width: 120 }}></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {batch.samples.map((sample) => (
                                            <tr key={sample.id}>
                                                <td><strong>{sample.sample_code}</strong></td>
                                                <td>{sample.purpose_label}</td>
                                                <td>{sample.drawn_at || '—'}</td>
                                                <td>{sample.location || '—'}</td>
                                                <td>
                                                    {canManage && (
                                                        <button
                                                            className="btn-xs btn-teal"
                                                            disabled={busy}
                                                            onClick={() => openTest(batch, sample.id)}
                                                        >
                                                            Open test
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}

                            {batch.comparison.length > 0 && (
                                <>
                                    <strong style={{ fontSize: 14, display: 'block', margin: '18px 0 8px' }}>
                                        What they said, and what we found
                                    </strong>
                                    <table className="data-table">
                                        <thead>
                                            <tr>
                                                <th>Parameter</th>
                                                <th>Specification</th>
                                                <th>Supplier's COA</th>
                                                <th>Our lab</th>
                                                <th>Outside lab</th>
                                                <th style={{ width: 90 }}>Difference</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {batch.comparison.map((row) => (
                                                <tr
                                                    key={row.parameter}
                                                    style={row.overstated ? { background: '#fff1f2' } : undefined}
                                                >
                                                    <td>
                                                        <strong>{row.parameter}</strong>
                                                        {row.is_critical && (
                                                            <span className="badge" style={{ background: '#fee2e2', color: '#b91c1c', marginLeft: 6 }}>
                                                                Critical
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td style={{ color: 'var(--tx-muted)' }}>
                                                        {row.min_value !== null && row.max_value !== null
                                                            ? `${tidy(row.min_value)} – ${tidy(row.max_value)}`
                                                            : row.min_value !== null ? `min ${tidy(row.min_value)}`
                                                            : row.max_value !== null ? `max ${tidy(row.max_value)}`
                                                            : '—'} {row.unit}
                                                    </td>
                                                    <Reading side={row.claimed} />
                                                    <Reading side={row.ours} />
                                                    <Reading side={row.outside} />
                                                    <td>
                                                        {row.gap === null ? '—' : (
                                                            <strong style={{ color: row.overstated ? '#b91c1c' : undefined }}>
                                                                {row.gap > 0 ? '+' : ''}{tidy(row.gap)}
                                                            </strong>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>

                                    {batch.comparison.some((r) => r.overstated) && (
                                        <div className="alert-error" style={{ marginTop: 10 }}>
                                            The supplier's certificate says this is within specification where our
                                            own bench says it is not. Worth taking up with them.
                                        </div>
                                    )}
                                </>
                            )}

                            {/* Tests */}
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10, margin: '14px 0 8px' }}>
                                <strong style={{ fontSize: 14 }}>Tests</strong>
                                {canManage && (
                                    <>
                                        <button className="btn-xs" disabled={busy} onClick={() => openTest(batch, null)}>
                                            + Test the batch
                                        </button>
                                        <button className="btn-xs" disabled={busy} onClick={() => setCoaFor(batch)}>
                                            + Supplier's COA
                                        </button>
                                        <button className="btn-xs" disabled={busy} onClick={() => setSendingOut(batch)}>
                                            + Send to outside lab
                                        </button>
                                    </>
                                )}
                            </div>

                            {batch.tests.length === 0 ? (
                                <p style={{ fontSize: 13, color: 'var(--tx-muted)' }}>
                                    No test on this batch yet.
                                </p>
                            ) : (
                                batch.tests.map((test) => {
                                    const open = test.status !== 'completed';

                                    return (
                                        <div
                                            key={test.id}
                                            style={{
                                                border: '1px solid var(--border)',
                                                borderRadius: 8,
                                                padding: 12,
                                                marginBottom: 10,
                                            }}
                                        >
                                            <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 10, flexWrap: 'wrap' }}>
                                                <strong style={{ fontSize: 13 }}>
                                                    {test.lab_name || test.origin_label}
                                                </strong>
                                                {test.is_vendor_claim && (
                                                    <span
                                                        className="badge"
                                                        style={{ background: '#ffedd5', color: '#9a3412' }}
                                                        title="What the supplier says about goods they are selling us — not a finding of ours"
                                                    >
                                                        Their claim
                                                    </span>
                                                )}
                                                {test.origin === 'third_party' && (
                                                    <span className="badge" style={{ background: '#e0e7ff', color: '#4338ca' }}>
                                                        Outside lab
                                                    </span>
                                                )}
                                                {test.reference_no && (
                                                    <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                                        ref {test.reference_no}
                                                    </span>
                                                )}
                                                {test.cost !== null && (
                                                    <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                                        ₹{tidy(test.cost)}
                                                    </span>
                                                )}
                                                {test.has_report && (
                                                    <a
                                                        href={testReport(test.id).url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        style={{ fontSize: 12 }}
                                                    >
                                                        📄 {test.report_name || 'report'}
                                                    </a>
                                                )}
                                                {test.verdict && (
                                                    <span className="badge" style={verdictStyle(test.verdict)}>
                                                        {verdictLabel(test.verdict)}
                                                    </span>
                                                )}
                                                {open && (
                                                    <span className="badge" style={{ background: '#fef9c3', color: '#854d0e' }}>Open</span>
                                                )}
                                                <span style={{ marginLeft: 'auto', fontSize: 12, color: 'var(--tx-muted)' }}>
                                                    {test.completed_at || 'not finished'}
                                                </span>
                                            </div>

                                            {test.results.length === 0 ? (
                                                <p style={{ fontSize: 13, color: 'var(--tx-muted)' }}>
                                                    No parameters — there was no standing specification when this was opened.
                                                </p>
                                            ) : (
                                                <table className="data-table">
                                                    <thead>
                                                        <tr>
                                                            <th>Parameter</th>
                                                            <th>Limits</th>
                                                            <th style={{ width: 150 }}>Reading</th>
                                                            <th style={{ width: 110 }}>Verdict</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {test.results.map((r) => (
                                                            <tr key={r.id}>
                                                                <td>
                                                                    <strong>{r.parameter_name}</strong>
                                                                    {r.is_critical && (
                                                                        <span className="badge" style={{ background: '#fee2e2', color: '#b91c1c', marginLeft: 6 }}>
                                                                            Critical
                                                                        </span>
                                                                    )}
                                                                </td>
                                                                <td>{range(r)} {r.unit}</td>
                                                                <td>
                                                                    {open && canManage ? (
                                                                        <input
                                                                            type="number"
                                                                            step="any"
                                                                            style={{ width: '100%' }}
                                                                            value={readings[r.id] ?? (r.value_number ?? '')}
                                                                            onChange={(e) =>
                                                                                setReadings((prev) => ({ ...prev, [r.id]: e.target.value }))
                                                                            }
                                                                        />
                                                                    ) : (
                                                                        <span>{r.value_number ?? r.value_text ?? '—'} {r.unit}</span>
                                                                    )}
                                                                </td>
                                                                <td>
                                                                    <span className="badge" style={verdictStyle(r.verdict)}>
                                                                        {verdictLabel(r.verdict, true)}
                                                                    </span>
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            )}

                                            {open && canManage && test.results.length > 0 && (
                                                <div style={{ display: 'flex', gap: 8, marginTop: 10 }}>
                                                    <button className="btn-xs" disabled={busy} onClick={() => saveTest(test, false)}>
                                                        Save draft
                                                    </button>
                                                    <button className="btn-xs btn-teal" disabled={busy} onClick={() => saveTest(test, true)}>
                                                        Finish and judge
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })
                            )}

                            <div style={{ display: 'flex', gap: 8, marginTop: 14, flexWrap: 'wrap', alignItems: 'center' }}>
                                {canRelease && (
                                    <button className="btn-xs btn-teal" onClick={() => setDeciding(batch)}>
                                        Release / reject / hold
                                    </button>
                                )}
                                {canIssueCoa && (
                                    batch.coa_refusal === null ? (
                                        <button className="btn-xs" onClick={() => setCertifying(batch)}>
                                            📄 Certificate of Analysis
                                        </button>
                                    ) : (
                                        <span
                                            style={{ fontSize: 12, color: 'var(--tx-muted)', maxWidth: 420 }}
                                            title={batch.coa_refusal}
                                        >
                                            No certificate: {batch.coa_refusal}
                                        </span>
                                    )
                                )}
                                {canManage && (
                                    <button
                                        className="btn-icon btn-danger-icon"
                                        style={{ marginLeft: 'auto' }}
                                        onClick={() => removeBatch(batch)}
                                        title="Remove this batch"
                                    >
                                        🗑️
                                    </button>
                                )}
                            </div>
                        </CollapsibleCard>
                    );
                })}

                {visible.length === 0 && (
                    <div className="card" style={{ textAlign: 'center', padding: 32, color: 'var(--tx-muted)' }}>
                        {batches.length === 0
                            ? 'No batches yet. Production and filling runs raise their own; incoming material is listed above once a bill is entered.'
                            : 'Nothing matches that search.'}
                    </div>
                )}
            </div>

            {showAdd && (
                <RaiseByHand
                    subjects={subjects}
                    errors={errors}
                    onClose={() => setShowAdd(false)}
                />
            )}

            {raising && (
                <RaiseIncoming item={raising} errors={errors} onClose={() => setRaising(null)} />
            )}

            {sampling && (
                <DrawSample
                    purposes={purposes}
                    onClose={() => setSampling(null)}
                    onDraw={(purpose) => { drawSample(sampling, purpose); setSampling(null); }}
                />
            )}

            {deciding && (
                <Decide batch={deciding} statuses={statuses} errors={errors} onClose={() => setDeciding(null)} />
            )}

            {coaFor && (
                <VendorCoa batch={coaFor} errors={errors} onClose={() => setCoaFor(null)} />
            )}

            {sendingOut && (
                <SendOut batch={sendingOut} errors={errors} onClose={() => setSendingOut(null)} />
            )}

            {certifying && (
                <IssueCoa batch={certifying} onClose={() => setCertifying(null)} />
            )}
        </>
    );
}

function RaiseByHand({
    subjects, errors, onClose,
}: { subjects: Record<string, Option[]>; errors: Record<string, string>; onClose: () => void }) {
    const [form, setForm] = useState({
        batch_number: '', subject_type: 'material', subject_id: '', subject_name: '',
        quantity: '', unit: '', manufactured_on: '', expires_on: '', vendor_name: '', notes: '',
    });
    const [busy, setBusy] = useState(false);

    const set = (patch: Partial<typeof form>) => setForm((f) => ({ ...f, ...patch }));

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post(batchStore().url, {
            ...form,
            subject_id: form.subject_id ? Number(form.subject_id) : null,
            subject_type: form.subject_id ? form.subject_type : null,
            quantity: form.quantity === '' ? null : Number(form.quantity),
        }, { preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) });
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()}>
                    <div className="modal-header">
                        <h2>Raise a Batch</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        <div className="form-group">
                            <label>Batch number *</label>
                            <input type="text" autoFocus required value={form.batch_number}
                                onChange={(e) => set({ batch_number: e.target.value })} />
                            {errors.batch_number && <span className="field-error">{errors.batch_number}</span>}
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Of what</label>
                                <select value={form.subject_type}
                                    onChange={(e) => set({ subject_type: e.target.value, subject_id: '' })}>
                                    <option value="material">Material</option>
                                    <option value="finished_good">Finished Good</option>
                                </select>
                            </div>
                            <div className="form-group">
                                <label>Which one</label>
                                <SearchableSelect
                                    options={subjects[form.subject_type] ?? []}
                                    value={form.subject_id}
                                    onChange={(value) => set({ subject_id: value })}
                                    placeholder="Search…"
                                />
                            </div>
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Quantity</label>
                                <input type="number" step="any" value={form.quantity}
                                    onChange={(e) => set({ quantity: e.target.value })} />
                            </div>
                            <div className="form-group">
                                <label>Unit</label>
                                <input type="text" value={form.unit} onChange={(e) => set({ unit: e.target.value })} />
                            </div>
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Made on</label>
                                <input type="date" value={form.manufactured_on}
                                    onChange={(e) => set({ manufactured_on: e.target.value })} />
                            </div>
                            <div className="form-group">
                                <label>Expires on</label>
                                <input type="date" value={form.expires_on}
                                    onChange={(e) => set({ expires_on: e.target.value })} />
                                {errors.expires_on && <span className="field-error">{errors.expires_on}</span>}
                            </div>
                        </div>

                        <div className="form-group">
                            <label>Supplier</label>
                            <input type="text" value={form.vendor_name}
                                onChange={(e) => set({ vendor_name: e.target.value })} />
                        </div>

                        <div className="form-group">
                            <label>Notes</label>
                            <textarea rows={2} value={form.notes} onChange={(e) => set({ notes: e.target.value })} />
                        </div>

                        <p style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                            It starts in quarantine. Testing and release come after.
                        </p>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : 'Raise'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

function RaiseIncoming({
    item, errors, onClose,
}: { item: Awaiting; errors: Record<string, string>; onClose: () => void }) {
    const [form, setForm] = useState({
        batch_number: '',
        manufactured_on: item.manufactured_on ?? '',
        expires_on: item.expires_on ?? '',
        notes: '',
    });
    const [busy, setBusy] = useState(false);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post(batchIncoming().url, { item_id: item.id, ...form }, {
            preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false),
        });
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()}>
                    <div className="modal-header">
                        <h2>{item.material_name}</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginBottom: 12 }}>
                            {tidy(item.qty)} {item.unit}
                            {item.vendor_name && ` from ${item.vendor_name}`}
                            {item.bill_number && ` · bill ${item.bill_number}`}
                        </p>

                        <div className="form-group">
                            <label>Supplier's batch number *</label>
                            <input type="text" autoFocus required value={form.batch_number}
                                onChange={(e) => setForm((f) => ({ ...f, batch_number: e.target.value }))}
                                placeholder="As printed on the drum" />
                            {errors.batch_number && <span className="field-error">{errors.batch_number}</span>}
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Made on</label>
                                <input type="date" value={form.manufactured_on}
                                    onChange={(e) => setForm((f) => ({ ...f, manufactured_on: e.target.value }))} />
                            </div>
                            <div className="form-group">
                                <label>Expires on</label>
                                <input type="date" value={form.expires_on}
                                    onChange={(e) => setForm((f) => ({ ...f, expires_on: e.target.value }))} />
                                {errors.expires_on && <span className="field-error">{errors.expires_on}</span>}
                            </div>
                        </div>

                        <div className="form-group">
                            <label>Notes</label>
                            <textarea rows={2} value={form.notes}
                                onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} />
                        </div>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : 'Raise batch'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

function DrawSample({
    purposes, onClose, onDraw,
}: { purposes: Record<string, string>; onClose: () => void; onDraw: (purpose: string) => void }) {
    const [purpose, setPurpose] = useState('routine');

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 420 }}>
                    <div className="modal-header">
                        <h2>Draw a Sample</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={(e) => { e.preventDefault(); onDraw(purpose); }} className="modal-form">
                        <div className="form-group">
                            <label>What for</label>
                            <select value={purpose} onChange={(e) => setPurpose(e.target.value)}>
                                {Object.entries(purposes).map(([key, label]) => (
                                    <option key={key} value={key}>{label}</option>
                                ))}
                            </select>
                        </div>

                        <p style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                            It is numbered from the batch, so the sample says where it came from.
                        </p>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary">Draw</button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

function Decide({
    batch, statuses, errors, onClose,
}: { batch: Batch; statuses: Record<string, string>; errors: Record<string, string>; onClose: () => void }) {
    const [status, setStatus] = useState(batch.status === 'quarantine' ? 'released' : batch.status);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);

    const failed = batch.tests.some((t) => t.verdict === 'fail');

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post(batchDecide(batch.id).url, { status, note }, {
            preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false),
        });
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 520 }}>
                    <div className="modal-header">
                        <h2>{batch.batch_number} — {batch.subject_name}</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        {failed && status === 'released' && (
                            <div className="alert-error" style={{ marginBottom: 12 }}>
                                A test on this batch failed. You may still release it — your reason goes on
                                the record beside it.
                            </div>
                        )}

                        {!batch.tested && status === 'released' && (
                            <div className="alert-error" style={{ marginBottom: 12 }}>
                                Nothing has been tested on this batch yet.
                            </div>
                        )}

                        <div className="form-group">
                            <label>Decision</label>
                            <select value={status} onChange={(e) => setStatus(e.target.value)}>
                                {Object.entries(statuses).map(([key, label]) => (
                                    <option key={key} value={key}>{label}</option>
                                ))}
                            </select>
                        </div>

                        <div className="form-group">
                            <label>Why *</label>
                            <textarea rows={3} required value={note} onChange={(e) => setNote(e.target.value)}
                                placeholder="The part somebody will want to read in six months." />
                            {errors.note && <span className="field-error">{errors.note}</span>}
                        </div>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : 'Record it'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

/**
 * The supplier's certificate.
 *
 * Filled in against our own specification, because that is what the batch will
 * be judged by — not against whatever limits the certificate prints.
 */
function VendorCoa({
    batch, errors, onClose,
}: { batch: Batch; errors: Record<string, string>; onClose: () => void }) {
    const [labName, setLabName] = useState(batch.vendor_name ?? '');
    const [reference, setReference] = useState('');
    const [receivedOn, setReceivedOn] = useState('');
    const [remarks, setRemarks] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [values, setValues] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);

        const readings: Record<string, { value_number: string | null }> = {};
        Object.entries(values).forEach(([name, v]) => {
            if (v !== '') readings[name] = { value_number: v };
        });

        router.post(
            testVendorCoa(batch.id).url,
            {
                lab_name: labName,
                reference_no: reference,
                received_on: receivedOn,
                remarks,
                report: file,
                readings,
            },
            { forceFormData: true, preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) },
        );
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal modal-lg" onClick={(e) => e.stopPropagation()}>
                    <div className="modal-header">
                        <h2>Supplier's COA — {batch.batch_number}</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        <div className="alert-error" style={{ marginBottom: 12 }}>
                            This is what the supplier says about goods they are selling us. It is kept as
                            their claim, judged against <strong>our</strong> specification, and never
                            changes the material's assay.
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Issued by</label>
                                <input type="text" value={labName} onChange={(e) => setLabName(e.target.value)}
                                    placeholder="The supplier, or their lab" />
                            </div>
                            <div className="form-group">
                                <label>Their reference</label>
                                <input type="text" value={reference} onChange={(e) => setReference(e.target.value)} />
                            </div>
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Dated</label>
                                <input type="date" value={receivedOn} onChange={(e) => setReceivedOn(e.target.value)} />
                            </div>
                            <div className="form-group">
                                <label>The certificate</label>
                                <input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp"
                                    onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                                {errors.report && <span className="field-error">{errors.report}</span>}
                            </div>
                        </div>

                        <strong style={{ fontSize: 14, display: 'block', margin: '8px 0' }}>
                            What the certificate says
                        </strong>

                        {batch.spec_parameters.length === 0 ? (
                            <p style={{ fontSize: 13, color: 'var(--tx-muted)' }}>
                                There is no standing specification for {batch.subject_name}, so there is
                                nothing to fill in against. The certificate can still be attached.
                            </p>
                        ) : (
                            <div style={{ display: 'grid', gap: 10 }}>
                                {batch.spec_parameters.map((p) => (
                                    <div
                                        key={p.parameter_name}
                                        style={{ display: 'grid', gridTemplateColumns: '1fr 140px 150px', gap: 10, alignItems: 'end' }}
                                    >
                                        <div style={{ fontSize: 13, paddingBottom: 10 }}>
                                            <strong>{p.parameter_name}</strong>
                                            {p.is_critical && (
                                                <span className="badge" style={{ background: '#fee2e2', color: '#b91c1c', marginLeft: 6 }}>
                                                    Critical
                                                </span>
                                            )}
                                        </div>
                                        <div style={{ fontSize: 12, color: 'var(--tx-muted)', paddingBottom: 12 }}>
                                            {p.min_value !== null && p.max_value !== null
                                                ? `${tidy(p.min_value)} – ${tidy(p.max_value)}`
                                                : p.min_value !== null ? `min ${tidy(p.min_value)}`
                                                : p.max_value !== null ? `max ${tidy(p.max_value)}` : '—'} {p.unit}
                                        </div>
                                        <div className="form-group" style={{ marginBottom: 0 }}>
                                            <input
                                                type="number"
                                                step="any"
                                                value={values[p.parameter_name] ?? ''}
                                                onChange={(e) =>
                                                    setValues((prev) => ({ ...prev, [p.parameter_name]: e.target.value }))
                                                }
                                                placeholder="They say"
                                            />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}

                        <div className="form-group" style={{ marginTop: 12 }}>
                            <label>Notes</label>
                            <textarea rows={2} value={remarks} onChange={(e) => setRemarks(e.target.value)} />
                        </div>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : 'Record it'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

/** A sample going out to somebody else's laboratory. */
function SendOut({
    batch, errors, onClose,
}: { batch: Batch; errors: Record<string, string>; onClose: () => void }) {
    const [form, setForm] = useState({
        lab_name: '', lab_sample_id: '', reference_no: '',
        sent_on: new Date().toISOString().slice(0, 10), cost: '', remarks: '',
    });
    const [busy, setBusy] = useState(false);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post(testThirdParty(batch.id).url, {
            ...form,
            lab_sample_id: form.lab_sample_id ? Number(form.lab_sample_id) : null,
            cost: form.cost === '' ? null : Number(form.cost),
        }, { preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) });
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()}>
                    <div className="modal-header">
                        <h2>Send out — {batch.batch_number}</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        <div className="form-group">
                            <label>Which laboratory *</label>
                            <input type="text" autoFocus required value={form.lab_name}
                                onChange={(e) => setForm((f) => ({ ...f, lab_name: e.target.value }))} />
                            {errors.lab_name && <span className="field-error">{errors.lab_name}</span>}
                        </div>

                        <div className="form-group">
                            <label>Which sample</label>
                            <select value={form.lab_sample_id}
                                onChange={(e) => setForm((f) => ({ ...f, lab_sample_id: e.target.value }))}>
                                <option value="">The batch, no particular sample</option>
                                {batch.samples.map((sample) => (
                                    <option key={sample.id} value={sample.id}>{sample.sample_code}</option>
                                ))}
                            </select>
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Sent on</label>
                                <input type="date" value={form.sent_on}
                                    onChange={(e) => setForm((f) => ({ ...f, sent_on: e.target.value }))} />
                            </div>
                            <div className="form-group">
                                <label>Their reference</label>
                                <input type="text" value={form.reference_no}
                                    onChange={(e) => setForm((f) => ({ ...f, reference_no: e.target.value }))} />
                            </div>
                        </div>

                        <div className="form-group">
                            <label>What it costs (₹)</label>
                            <input type="number" step="any" min={0} value={form.cost}
                                onChange={(e) => setForm((f) => ({ ...f, cost: e.target.value }))} />
                        </div>

                        <p style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                            The test is opened against the standing specification and left waiting. Fill the
                            readings in when their report comes back.
                        </p>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : 'Record it'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

/**
 * Who the certificate is being issued to.
 *
 * Asked for rather than assumed: the same batch goes to several customers, and
 * each wants their own name on the paper.
 */
function IssueCoa({ batch, onClose }: { batch: Batch; onClose: () => void }) {
    const [issuedTo, setIssuedTo] = useState('');

    const url = issuedTo.trim()
        ? `${batchCoa(batch.id).url}?for=${encodeURIComponent(issuedTo.trim())}`
        : batchCoa(batch.id).url;

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 460 }}>
                    <div className="modal-header">
                        <h2>Certificate of Analysis</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form
                        className="modal-form"
                        onSubmit={(e) => { e.preventDefault(); window.location.href = url; onClose(); }}
                    >
                        <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginBottom: 12 }}>
                            For batch <strong>{batch.batch_number}</strong> of {batch.subject_name}, from our
                            own bench. A supplier's certificate and an outside lab's report are not printed
                            on it.
                        </p>

                        <div className="form-group">
                            <label>Issued to</label>
                            <input
                                type="text"
                                autoFocus
                                value={issuedTo}
                                onChange={(e) => setIssuedTo(e.target.value)}
                                placeholder="The customer's name — leave blank for a general copy"
                            />
                        </div>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary">Download</button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}
