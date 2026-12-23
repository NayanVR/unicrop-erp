import {
    consume as trialConsume,
    destroy as trialDestroy,
    items as trialItems,
    promote as trialPromote,
    store as trialStore,
    update as trialUpdate,
} from '@/routes/rnd/trials';
import { store as observationStore } from '@/routes/rnd/observations';
import { destroy as observationDestroy, file as observationFile } from '@/routes/rnd/observations';
import { router, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { ModalPortal } from '@/components/modal-portal';
import CollapsibleCard from '@/components/collapsible-card';
import LabTabs, { type LabTab } from '@/components/lab-tabs';
import SearchableSelect from '@/components/searchable-select';
import { rankBySearch } from '@/lib/search-rank';

type Item = {
    id: number;
    raw_material_id: number | null;
    material_name: string;
    gone: boolean;
    quantity: number;
    unit: string | null;
    rate: number | null;
    amount: number | null;
    notes: string | null;
};

type Observation = {
    id: number;
    note: string;
    observed_at: string | null;
    by: string | null;
    file_name: string | null;
    has_file: boolean;
};

type Trial = {
    id: number;
    trial_number: string;
    title: string;
    objective: string | null;
    status: string;
    status_label: string;
    outcome: string | null;
    conclusion: string | null;
    batch_size: number | null;
    batch_unit: string | null;
    started_on: string | null;
    ended_on: string | null;
    owner: string | null;
    stock_consumed: boolean;
    promoted_bom_id: number | null;
    promoted_bom: string | null;
    material_cost: number;
    notes: string | null;
    items: Item[];
    observations: Observation[];
};

type Material = {
    value: number;
    label: string;
    unit: string | null;
    cost_per_unit: number;
    stock_qty: number;
};

type PageProps = {
    /** The laboratory's pages this person may open, and which one this is. */
    labTabs: LabTab[];
    labTab: string;
    trials: Trial[];
    statuses: Record<string, string>;
    outcomes: Record<string, string>;
    materials: Material[];
    summary: { running: number; completed: number; succeeded: number; promoted: number };
    flash?: { success?: string; error?: string };
    errors: Record<string, string>;
};

const STATUS_COLOR: Record<string, { bg: string; fg: string }> = {
    planned:   { bg: '#f1f5f9', fg: '#475569' },
    running:   { bg: '#fef9c3', fg: '#854d0e' },
    completed: { bg: '#dcfce7', fg: '#15803d' },
    abandoned: { bg: '#fee2e2', fg: '#b91c1c' },
};

const OUTCOME_COLOR: Record<string, { bg: string; fg: string }> = {
    succeeded:    { bg: '#dcfce7', fg: '#15803d' },
    failed:       { bg: '#fee2e2', fg: '#b91c1c' },
    inconclusive: { bg: '#ffedd5', fg: '#9a3412' },
};

const tidy = (v: number | null) =>
    v === null ? '—' : v.toLocaleString('en-IN', { maximumFractionDigits: 4 });

const money = (v: number) => '₹' + v.toLocaleString('en-IN', { maximumFractionDigits: 2 });

type Draft = { raw_material_id: string; material_name: string; quantity: string; unit: string; notes: string };

const blankLine = (): Draft => ({ raw_material_id: '', material_name: '', quantity: '', unit: '', notes: '' });

export default function RndTrials() {
    const { trials, statuses, outcomes, materials, summary, flash, errors, labTabs, labTab } = usePage<PageProps>().props;

    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [showNew, setShowNew] = useState(false);
    const [editing, setEditing] = useState<Trial | null>(null);
    const [promoting, setPromoting] = useState<Trial | null>(null);
    const [observing, setObserving] = useState<Trial | null>(null);

    /** Recipe lines being edited, per trial. Absent means "not editing". */
    const [drafts, setDrafts] = useState<Record<number, Draft[]>>({});
    const [busy, setBusy] = useState(false);

    const visible = useMemo(() => {
        const inScope = status ? trials.filter((t) => t.status === status) : trials;

        return rankBySearch(inScope, search, (t) => [
            t.trial_number, t.title, t.objective, t.conclusion,
            ...t.items.map((i) => i.material_name),
        ]);
    }, [trials, search, status]);

    const startEditing = (trial: Trial) =>
        setDrafts((prev) => ({
            ...prev,
            [trial.id]: trial.items.length === 0
                ? [blankLine()]
                : trial.items.map((i) => ({
                      raw_material_id: i.raw_material_id ? String(i.raw_material_id) : '',
                      material_name: i.material_name,
                      quantity: String(i.quantity),
                      unit: i.unit ?? '',
                      notes: i.notes ?? '',
                  })),
        }));

    const stopEditing = (trial: Trial) =>
        setDrafts((prev) => {
            const next = { ...prev };
            delete next[trial.id];
            return next;
        });

    const setLine = (trialId: number, index: number, patch: Partial<Draft>) =>
        setDrafts((prev) => ({
            ...prev,
            [trialId]: (prev[trialId] ?? []).map((row, i) => (i === index ? { ...row, ...patch } : row)),
        }));

    /** Picking a material brings its unit along, so it is not retyped. */
    const chooseMaterial = (trialId: number, index: number, value: string) => {
        const material = materials.find((m) => String(m.value) === value);

        setLine(trialId, index, {
            raw_material_id: value,
            material_name: material?.label ?? '',
            unit: material?.unit ?? '',
        });
    };

    const saveRecipe = (trial: Trial) => {
        const lines = (drafts[trial.id] ?? []).filter(
            (l) => (l.raw_material_id || l.material_name.trim()) && l.quantity !== '',
        );

        setBusy(true);
        router.post(
            trialItems(trial.id).url,
            {
                items: lines.map((l) => ({
                    raw_material_id: l.raw_material_id ? Number(l.raw_material_id) : null,
                    material_name: l.material_name || null,
                    quantity: Number(l.quantity),
                    unit: l.unit || null,
                    notes: l.notes || null,
                })),
            },
            {
                preserveScroll: true,
                onSuccess: () => stopEditing(trial),
                onFinish: () => setBusy(false),
            },
        );
    };

    const consume = (trial: Trial) => {
        if (!confirm(
            `Take the recipe for ${trial.trial_number} out of stock?\n\n` +
            'The recipe is fixed after this, and the trial cannot be removed — it becomes a record ' +
            'of material that left the store.',
        )) return;

        setBusy(true);
        router.post(trialConsume(trial.id).url, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    const remove = (trial: Trial) => {
        if (!confirm(`Remove ${trial.trial_number}?`)) return;
        router.delete(trialDestroy(trial.id).url, { preserveScroll: true });
    };

    const removeObservation = (observation: Observation) => {
        if (!confirm('Remove this observation?')) return;
        router.delete(observationDestroy(observation.id).url, { preserveScroll: true });
    };

    return (
        <>
            <LabTabs tabs={labTabs} current={labTab} />

            <div className="page-header">
                <h1 className="page-title">R&amp;D Trials</h1>
                <button className="btn-primary" style={{ marginLeft: 'auto' }} onClick={() => setShowNew(true)}>
                    + New Trial
                </button>
            </div>

            {flash?.success && <div className="alert-success">{flash.success}</div>}
            {flash?.error && <div className="alert-error">{flash.error}</div>}

            <p style={{ color: 'var(--tx-muted)', fontSize: 13, marginTop: -6, marginBottom: 16, maxWidth: 720 }}>
                Kept apart from the production recipes so an experiment is never mistaken for something
                the factory should make — but what a trial consumes is real stock, so the cost of trying
                is not invisible. A trial that fails stays on file with its reason.
            </p>

            <div className="stats-grid" style={{ marginBottom: 16 }}>
                {([
                    ['running', 'Running'],
                    ['completed', 'Completed'],
                    ['succeeded', 'Succeeded'],
                    ['promoted', 'Made into a BOM'],
                ] as const).map(([key, label]) => (
                    <div key={key} className="stat-card">
                        <div className="stat-value">{summary[key]}</div>
                        <div className="stat-label">{label}</div>
                    </div>
                ))}
            </div>

            <div className="card">
                <div className="card-toolbar" style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
                    <input
                        type="search"
                        className="search-input"
                        placeholder="Search trial, title, material, conclusion…"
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
                        {visible.length} of {trials.length}
                    </span>
                </div>
            </div>

            <div style={{ display: 'grid', gap: 12, marginTop: 14 }}>
                {visible.map((trial) => {
                    const colour = STATUS_COLOR[trial.status] ?? STATUS_COLOR.planned;
                    const draft = drafts[trial.id];

                    return (
                        <CollapsibleCard
                            key={trial.id}
                            id={`rnd-trial-${trial.id}`}
                            icon={trial.outcome === 'succeeded' ? '🏆' : trial.outcome === 'failed' ? '🧯' : '⚗️'}
                            title={`${trial.trial_number} · ${trial.title}`}
                            count={trial.observations.length}
                            accent={colour.fg}
                            headerExtra={
                                <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                    {trial.material_cost > 0 && (
                                        <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                            {money(trial.material_cost)}
                                        </span>
                                    )}
                                    {trial.promoted_bom_id && (
                                        <span className="badge" style={{ background: '#e0e7ff', color: '#4338ca' }}>
                                            Made into a BOM
                                        </span>
                                    )}
                                    {trial.outcome && (
                                        <span className="badge" style={{
                                            background: (OUTCOME_COLOR[trial.outcome] ?? {}).bg,
                                            color: (OUTCOME_COLOR[trial.outcome] ?? {}).fg,
                                        }}>
                                            {outcomes[trial.outcome] ?? trial.outcome}
                                        </span>
                                    )}
                                    <span className="badge" style={{ background: colour.bg, color: colour.fg }}>
                                        {trial.status_label}
                                    </span>
                                </span>
                            }
                        >
                            {trial.objective && (
                                <p style={{ fontSize: 13, marginBottom: 12 }}>
                                    <strong>What it is trying to find out:</strong> {trial.objective}
                                </p>
                            )}

                            <div style={{ display: 'flex', gap: 24, flexWrap: 'wrap', fontSize: 13, marginBottom: 14 }}>
                                {trial.batch_size !== null && (
                                    <span><strong>Batch:</strong> {tidy(trial.batch_size)} {trial.batch_unit}</span>
                                )}
                                {trial.owner && <span><strong>By:</strong> {trial.owner}</span>}
                                {trial.started_on && <span><strong>Started:</strong> {trial.started_on}</span>}
                                {trial.ended_on && <span><strong>Ended:</strong> {trial.ended_on}</span>}
                                <span>
                                    <strong>Stock:</strong>{' '}
                                    {trial.stock_consumed ? 'taken out' : 'not taken out yet'}
                                </span>
                            </div>

                            {/* Recipe */}
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 8 }}>
                                <strong style={{ fontSize: 14 }}>What goes in</strong>
                                {!trial.stock_consumed && !draft && (
                                    <button className="btn-xs" onClick={() => startEditing(trial)}>
                                        {trial.items.length === 0 ? '+ Write the recipe' : 'Edit'}
                                    </button>
                                )}
                                {trial.stock_consumed && (
                                    <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                        Fixed — this is what left the store.
                                    </span>
                                )}
                            </div>

                            {draft ? (
                                <>
                                    <div style={{ display: 'grid', gap: 8 }}>
                                        {draft.map((line, index) => (
                                            <div
                                                key={index}
                                                style={{
                                                    display: 'grid',
                                                    gridTemplateColumns: 'minmax(0, 2fr) 110px 90px minmax(0, 1.2fr) auto',
                                                    gap: 8,
                                                    alignItems: 'end',
                                                }}
                                            >
                                                <div className="form-group" style={{ marginBottom: 0 }}>
                                                    {index === 0 && <label>Material</label>}
                                                    <SearchableSelect
                                                        options={materials.map((m) => ({
                                                            value: m.value,
                                                            label: `${m.label} — ${tidy(m.stock_qty)} ${m.unit ?? ''} in stock`,
                                                        }))}
                                                        value={line.raw_material_id}
                                                        onChange={(value) => chooseMaterial(trial.id, index, value)}
                                                        placeholder="Choose a material…"
                                                    />
                                                </div>
                                                <div className="form-group" style={{ marginBottom: 0 }}>
                                                    {index === 0 && <label>Quantity</label>}
                                                    <input
                                                        type="number"
                                                        step="any"
                                                        min={0}
                                                        value={line.quantity}
                                                        onChange={(e) => setLine(trial.id, index, { quantity: e.target.value })}
                                                    />
                                                </div>
                                                <div className="form-group" style={{ marginBottom: 0 }}>
                                                    {index === 0 && <label>Unit</label>}
                                                    <input
                                                        type="text"
                                                        value={line.unit}
                                                        onChange={(e) => setLine(trial.id, index, { unit: e.target.value })}
                                                    />
                                                </div>
                                                <div className="form-group" style={{ marginBottom: 0 }}>
                                                    {index === 0 && <label>Note</label>}
                                                    <input
                                                        type="text"
                                                        value={line.notes}
                                                        onChange={(e) => setLine(trial.id, index, { notes: e.target.value })}
                                                    />
                                                </div>
                                                <button
                                                    type="button"
                                                    className="btn-icon btn-danger-icon"
                                                    style={{ marginBottom: 4 }}
                                                    onClick={() =>
                                                        setDrafts((prev) => ({
                                                            ...prev,
                                                            [trial.id]: (prev[trial.id] ?? []).filter((_, i) => i !== index),
                                                        }))
                                                    }
                                                >
                                                    ✕
                                                </button>
                                            </div>
                                        ))}
                                    </div>

                                    <div style={{ display: 'flex', gap: 8, marginTop: 10 }}>
                                        <button
                                            className="btn-xs"
                                            onClick={() =>
                                                setDrafts((prev) => ({ ...prev, [trial.id]: [...(prev[trial.id] ?? []), blankLine()] }))
                                            }
                                        >
                                            + Add line
                                        </button>
                                        <button className="btn-xs btn-teal" disabled={busy} onClick={() => saveRecipe(trial)}>
                                            Save recipe
                                        </button>
                                        <button className="btn-xs" onClick={() => stopEditing(trial)}>Cancel</button>
                                    </div>
                                </>
                            ) : trial.items.length === 0 ? (
                                <p style={{ fontSize: 13, color: 'var(--tx-muted)' }}>Nothing written down yet.</p>
                            ) : (
                                <table className="data-table">
                                    <thead>
                                        <tr>
                                            <th>Material</th>
                                            <th>Quantity</th>
                                            <th>Rate then</th>
                                            <th>Cost</th>
                                            <th>Note</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {trial.items.map((item) => (
                                            <tr key={item.id}>
                                                <td>
                                                    <strong>{item.material_name}</strong>
                                                    {item.gone && (
                                                        <span className="badge" style={{ background: '#f1f5f9', color: '#475569', marginLeft: 6 }}>
                                                            not in stock
                                                        </span>
                                                    )}
                                                </td>
                                                <td>{tidy(item.quantity)} {item.unit}</td>
                                                <td>{item.rate === null ? '—' : money(item.rate)}</td>
                                                <td>{item.amount === null ? '—' : money(item.amount)}</td>
                                                <td style={{ fontSize: 12, color: 'var(--tx-muted)' }}>{item.notes || '—'}</td>
                                            </tr>
                                        ))}
                                        <tr>
                                            <td colSpan={3} style={{ textAlign: 'right' }}><strong>Material cost</strong></td>
                                            <td><strong>{money(trial.material_cost)}</strong></td>
                                            <td></td>
                                        </tr>
                                    </tbody>
                                </table>
                            )}

                            {/* Observations */}
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10, margin: '18px 0 8px' }}>
                                <strong style={{ fontSize: 14 }}>What was seen</strong>
                                <button className="btn-xs" onClick={() => setObserving(trial)}>+ Note something</button>
                            </div>

                            {trial.observations.length === 0 ? (
                                <p style={{ fontSize: 13, color: 'var(--tx-muted)' }}>Nothing noted yet.</p>
                            ) : (
                                <div style={{ display: 'grid', gap: 8 }}>
                                    {trial.observations.map((o) => (
                                        <div
                                            key={o.id}
                                            style={{
                                                borderLeft: '3px solid var(--border)',
                                                paddingLeft: 10,
                                                display: 'flex',
                                                gap: 10,
                                                alignItems: 'flex-start',
                                            }}
                                        >
                                            <div style={{ flex: 1 }}>
                                                <div style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                                    {o.observed_at}{o.by && ` · ${o.by}`}
                                                </div>
                                                <div style={{ fontSize: 13, whiteSpace: 'pre-wrap' }}>{o.note}</div>
                                                {o.has_file && (
                                                    <a href={observationFile(o.id).url} target="_blank" rel="noreferrer" style={{ fontSize: 12 }}>
                                                        📎 {o.file_name}
                                                    </a>
                                                )}
                                            </div>
                                            <button
                                                className="btn-icon btn-danger-icon"
                                                onClick={() => removeObservation(o)}
                                                title="Remove"
                                            >
                                                🗑️
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {trial.conclusion && (
                                <p style={{ fontSize: 13, marginTop: 14 }}>
                                    <strong>What came of it:</strong> {trial.conclusion}
                                </p>
                            )}

                            {trial.promoted_bom && (
                                <div className="alert-success" style={{ marginTop: 12 }}>
                                    Carried over into the bill of materials <strong>{trial.promoted_bom}</strong>.
                                </div>
                            )}

                            <div style={{ display: 'flex', gap: 8, marginTop: 16, flexWrap: 'wrap', alignItems: 'center' }}>
                                <button className="btn-xs" onClick={() => setEditing(trial)}>Edit trial</button>

                                {!trial.stock_consumed && trial.items.length > 0 && (
                                    <button className="btn-xs btn-teal" disabled={busy} onClick={() => consume(trial)}>
                                        Take out of stock
                                    </button>
                                )}

                                {!trial.promoted_bom_id && (
                                    <button className="btn-xs btn-teal" onClick={() => setPromoting(trial)}>
                                        Make it a BOM
                                    </button>
                                )}

                                {!trial.stock_consumed && (
                                    <button
                                        className="btn-icon btn-danger-icon"
                                        style={{ marginLeft: 'auto' }}
                                        onClick={() => remove(trial)}
                                        title="Remove this trial"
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
                        {trials.length === 0
                            ? 'No trials yet. Open one with what you are trying to find out, write the recipe, and note what happens.'
                            : 'Nothing matches that search.'}
                    </div>
                )}
            </div>

            {(showNew || editing) && (
                <TrialForm
                    trial={editing}
                    statuses={statuses}
                    outcomes={outcomes}
                    errors={errors}
                    onClose={() => { setShowNew(false); setEditing(null); }}
                />
            )}

            {observing && (
                <AddObservation trial={observing} errors={errors} onClose={() => setObserving(null)} />
            )}

            {promoting && (
                <Promote trial={promoting} materials={materials} errors={errors} onClose={() => setPromoting(null)} />
            )}
        </>
    );
}

function TrialForm({
    trial, statuses, outcomes, errors, onClose,
}: {
    trial: Trial | null;
    statuses: Record<string, string>;
    outcomes: Record<string, string>;
    errors: Record<string, string>;
    onClose: () => void;
}) {
    const [form, setForm] = useState({
        title: trial?.title ?? '',
        objective: trial?.objective ?? '',
        status: trial?.status ?? 'planned',
        outcome: trial?.outcome ?? '',
        conclusion: trial?.conclusion ?? '',
        batch_size: trial?.batch_size != null ? String(trial.batch_size) : '',
        batch_unit: trial?.batch_unit ?? 'kg',
        started_on: trial?.started_on ?? '',
        ended_on: trial?.ended_on ?? '',
        notes: trial?.notes ?? '',
    });
    const [busy, setBusy] = useState(false);

    const set = (patch: Partial<typeof form>) => setForm((f) => ({ ...f, ...patch }));

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);

        const payload = {
            ...form,
            outcome: form.outcome || null,
            batch_size: form.batch_size === '' ? null : Number(form.batch_size),
        };

        const done = { preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) };

        if (trial) {
            router.patch(trialUpdate(trial.id).url, payload, done);
        } else {
            router.post(trialStore().url, payload, done);
        }
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal modal-lg" onClick={(e) => e.stopPropagation()}>
                    <div className="modal-header">
                        <h2>{trial ? `${trial.trial_number} — ${trial.title}` : 'New Trial'}</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        <div className="form-group">
                            <label>Title *</label>
                            <input type="text" autoFocus required value={form.title}
                                onChange={(e) => set({ title: e.target.value })}
                                placeholder="What is being tried" />
                            {errors.title && <span className="field-error">{errors.title}</span>}
                        </div>

                        <div className="form-group">
                            <label>What it is trying to find out</label>
                            <textarea rows={2} value={form.objective}
                                onChange={(e) => set({ objective: e.target.value })} />
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Batch size</label>
                                <input type="number" step="any" min={0} value={form.batch_size}
                                    onChange={(e) => set({ batch_size: e.target.value })} />
                            </div>
                            <div className="form-group">
                                <label>Unit</label>
                                <input type="text" value={form.batch_unit}
                                    onChange={(e) => set({ batch_unit: e.target.value })} />
                            </div>
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Started</label>
                                <input type="date" value={form.started_on}
                                    onChange={(e) => set({ started_on: e.target.value })} />
                            </div>
                            <div className="form-group">
                                <label>Ended</label>
                                <input type="date" value={form.ended_on}
                                    onChange={(e) => set({ ended_on: e.target.value })} />
                                {errors.ended_on && <span className="field-error">{errors.ended_on}</span>}
                            </div>
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>Where it has got to</label>
                                <select value={form.status} onChange={(e) => set({ status: e.target.value })}>
                                    {Object.entries(statuses).map(([key, label]) => (
                                        <option key={key} value={key}>{label}</option>
                                    ))}
                                </select>
                            </div>
                            <div className="form-group">
                                <label>How it came out</label>
                                <select value={form.outcome} onChange={(e) => set({ outcome: e.target.value })}>
                                    <option value="">Not decided yet</option>
                                    {Object.entries(outcomes).map(([key, label]) => (
                                        <option key={key} value={key}>{label}</option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <p style={{ fontSize: 12, color: 'var(--tx-muted)', marginTop: -4 }}>
                            Finished and failed are different things. A trial can be complete and have
                            failed — that is a result, not an error.
                        </p>

                        <div className="form-group" style={{ marginTop: 12 }}>
                            <label>What came of it</label>
                            <textarea rows={3} value={form.conclusion}
                                onChange={(e) => set({ conclusion: e.target.value })}
                                placeholder="Including why, if it did not work — that is the part worth keeping." />
                        </div>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : trial ? 'Save' : 'Open the trial'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

function AddObservation({
    trial, errors, onClose,
}: { trial: Trial; errors: Record<string, string>; onClose: () => void }) {
    const [note, setNote] = useState('');
    const [observedAt, setObservedAt] = useState('');
    const [photo, setPhoto] = useState<File | null>(null);
    const [busy, setBusy] = useState(false);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post(
            observationStore(trial.id).url,
            { note, observed_at: observedAt, photo },
            { forceFormData: true, preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) },
        );
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 520 }}>
                    <div className="modal-header">
                        <h2>{trial.trial_number} — note something</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        <div className="form-group">
                            <label>What was seen *</label>
                            <textarea rows={4} autoFocus required value={note}
                                onChange={(e) => setNote(e.target.value)}
                                placeholder="Clear at 24 hours, slight haze at 48…" />
                            {errors.note && <span className="field-error">{errors.note}</span>}
                        </div>

                        <div className="form-row">
                            <div className="form-group">
                                <label>When</label>
                                <input type="datetime-local" value={observedAt}
                                    onChange={(e) => setObservedAt(e.target.value)} />
                            </div>
                            <div className="form-group">
                                <label>Photo</label>
                                <input type="file" accept=".jpg,.jpeg,.png,.webp,.pdf"
                                    onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} />
                                {errors.photo && <span className="field-error">{errors.photo}</span>}
                            </div>
                        </div>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy}>
                                {busy ? 'Saving…' : 'Note it'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}

function Promote({
    trial, materials, errors, onClose,
}: { trial: Trial; materials: Material[]; errors: Record<string, string>; onClose: () => void }) {
    const [name, setName] = useState(trial.title);
    const [category, setCategory] = useState('');
    const [output, setOutput] = useState('');
    const [busy, setBusy] = useState(false);

    const ready = trial.outcome === 'succeeded';

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setBusy(true);
        router.post(
            trialPromote(trial.id).url,
            { name, category, output_raw_material_id: output ? Number(output) : null },
            { preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) },
        );
    };

    return (
        <ModalPortal>
            <div className="modal-overlay open" onClick={onClose}>
                <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 520 }}>
                    <div className="modal-header">
                        <h2>Make {trial.trial_number} a BOM</h2>
                        <button className="modal-close" onClick={onClose}>✕</button>
                    </div>

                    <form onSubmit={submit} className="modal-form">
                        {!ready && (
                            <div className="alert-error" style={{ marginBottom: 12 }}>
                                Mark the trial as <strong>succeeded</strong> first. A bill of materials tells
                                the factory to make something, and an experiment that did not work is not an
                                instruction.
                            </div>
                        )}

                        <div className="form-group">
                            <label>Name it</label>
                            <input type="text" value={name} onChange={(e) => setName(e.target.value)} />
                            {errors.name && <span className="field-error">{errors.name}</span>}
                        </div>

                        <div className="form-group">
                            <label>Category</label>
                            <input type="text" value={category} onChange={(e) => setCategory(e.target.value)} />
                        </div>

                        <div className="form-group">
                            <label>What it makes</label>
                            <SearchableSelect
                                options={materials.map((m) => ({ value: m.value, label: m.label }))}
                                value={output}
                                onChange={setOutput}
                                placeholder="The finished material, if there is one"
                            />
                        </div>

                        <p style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                            The {trial.items.length} line{trial.items.length === 1 ? '' : 's'} of the trial
                            recipe carry over at a batch size of {tidy(trial.batch_size)} {trial.batch_unit}.
                            Check the batch size and charges before the factory runs it.
                        </p>

                        <div className="modal-actions">
                            <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                            <button type="submit" className="btn-primary" disabled={busy || !ready}>
                                {busy ? 'Saving…' : 'Make the BOM'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </ModalPortal>
    );
}
