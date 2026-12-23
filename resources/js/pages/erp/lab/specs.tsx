import {
    activate as specActivate,
    destroy as specDestroy,
    store as specStore,
} from '@/routes/lab/specs';
import { router, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { ModalPortal } from '@/components/modal-portal';
import SearchableSelect from '@/components/searchable-select';
import CollapsibleCard from '@/components/collapsible-card';
import LabTabs, { type LabTab } from '@/components/lab-tabs';
import { rankBySearch } from '@/lib/search-rank';

type Limit = {
    id: number;
    lab_parameter_id: number | null;
    parameter_name: string;
    unit: string | null;
    min_value: number | null;
    max_value: number | null;
    target_value: number | null;
    is_critical: boolean;
    range: string;
};

type Spec = {
    id: number;
    subject_type: string | null;
    subject_id: number;
    subject_name: string;
    name: string | null;
    version: number;
    is_active: boolean;
    notes: string | null;
    created_by: string | null;
    created_at: string | null;
    limits: Limit[];
};

type Parameter = { id: number; name: string; unit: string | null };
type Option = { value: number; label: string };

type PageProps = {
    /** The laboratory's pages this person may open, and which one this is. */
    labTabs: LabTab[];
    labTab: string;
    specs: Spec[];
    /** Server-side validation messages; flashed with the redirect, not held by a form. */
    errors: Record<string, string>;
    parameters: Parameter[];
    subjects: Record<string, Option[]>;
    subjectLabels: Record<string, string>;
    canManage: boolean;
    flash?: { success?: string; error?: string };
};

type LimitDraft = {
    lab_parameter_id: string;
    parameter_name: string;
    unit: string;
    min_value: string;
    max_value: string;
    target_value: string;
    is_critical: boolean;
};

const blankLimit = (): LimitDraft => ({
    lab_parameter_id: '',
    parameter_name: '',
    unit: '',
    min_value: '',
    max_value: '',
    target_value: '',
    is_critical: false,
});

const numberOrNull = (v: string) => (v.trim() === '' ? null : Number(v));

export default function LabSpecs() {
    const { specs, parameters, subjects, subjectLabels, canManage, flash, errors, labTabs, labTab } = usePage<PageProps>().props;

    const [showModal, setShowModal] = useState(false);
    const [revising, setRevising] = useState<Spec | null>(null);
    const [search, setSearch] = useState('');
    const [showRetired, setShowRetired] = useState(false);

    const [subjectType, setSubjectType] = useState('material');
    const [subjectId, setSubjectId] = useState('');
    const [specName, setSpecName] = useState('');
    const [notes, setNotes] = useState('');
    const [limits, setLimits] = useState<LimitDraft[]>([blankLimit()]);

    const [processing, setProcessing] = useState(false);

    // What this screen catches before the request goes out. Anything the
    // server rejects arrives in `errors` instead.
    const [formError, setFormError] = useState<string | null>(null);

    const openAdd = () => {
        setFormError(null);
        setRevising(null);
        setSubjectType('material');
        setSubjectId('');
        setSpecName('');
        setNotes('');
        setLimits([blankLimit()]);
        setShowModal(true);
    };

    /** Revising starts from what the standing version says, not from blank. */
    const openRevise = (spec: Spec) => {
        setFormError(null);
        setRevising(spec);
        setSubjectType(spec.subject_type ?? 'material');
        setSubjectId(String(spec.subject_id));
        setSpecName(spec.name ?? '');
        setNotes(spec.notes ?? '');
        setLimits(
            spec.limits.length === 0
                ? [blankLimit()]
                : spec.limits.map((l) => ({
                      lab_parameter_id: l.lab_parameter_id ? String(l.lab_parameter_id) : '',
                      parameter_name: l.parameter_name,
                      unit: l.unit ?? '',
                      min_value: l.min_value === null ? '' : String(l.min_value),
                      max_value: l.max_value === null ? '' : String(l.max_value),
                      target_value: l.target_value === null ? '' : String(l.target_value),
                      is_critical: l.is_critical,
                  })),
        );
        setShowModal(true);
    };

    const setLimit = (index: number, patch: Partial<LimitDraft>) => {
        setLimits((rows) => rows.map((row, i) => (i === index ? { ...row, ...patch } : row)));
    };

    /** Picking a parameter brings its unit along, so it is not retyped. */
    const chooseParameter = (index: number, value: string) => {
        const parameter = parameters.find((p) => String(p.id) === value);

        setLimit(index, {
            lab_parameter_id: value,
            parameter_name: parameter?.name ?? '',
            unit: parameter?.unit ?? '',
        });
    };

    const addLimit = () => setLimits((rows) => [...rows, blankLimit()]);
    const removeLimit = (index: number) =>
        setLimits((rows) => (rows.length === 1 ? rows : rows.filter((_, i) => i !== index)));

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setFormError(null);

        if (!subjectId) {
            setFormError('Choose what this specification is for.');
            return;
        }

        const rows = limits.filter((l) => l.lab_parameter_id || l.parameter_name.trim());

        if (rows.length === 0) {
            setFormError('A specification needs at least one parameter.');
            return;
        }

        setProcessing(true);

        router.post(
            specStore().url,
            {
                subject_type: subjectType,
                subject_id: Number(subjectId),
                name: specName || null,
                notes: notes || null,
                limits: rows.map((l) => ({
                    lab_parameter_id: l.lab_parameter_id ? Number(l.lab_parameter_id) : null,
                    parameter_name: l.parameter_name,
                    unit: l.unit || null,
                    min_value: numberOrNull(l.min_value),
                    max_value: numberOrNull(l.max_value),
                    target_value: numberOrNull(l.target_value),
                    is_critical: l.is_critical,
                })),
            },
            {
                preserveScroll: true,
                onSuccess: () => setShowModal(false),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const makeStanding = (spec: Spec) => {
        if (!confirm(`Make version ${spec.version} the standing specification for ${spec.subject_name}?`)) return;
        router.post(specActivate(spec.id).url, {}, { preserveScroll: true });
    };

    const remove = (spec: Spec) => {
        if (!confirm(`Remove ${spec.subject_name} v${spec.version}?\n\nBatches already judged against it keep their limits, so no old verdict changes.`)) return;
        router.delete(specDestroy(spec.id).url, { preserveScroll: true });
    };

    const visible = useMemo(() => {
        const inScope = showRetired ? specs : specs.filter((s) => s.is_active);

        return rankBySearch(inScope, search, (s) => [
            s.subject_name,
            s.name,
            ...s.limits.map((l) => l.parameter_name),
        ]);
    }, [specs, search, showRetired]);

    const standingCount = specs.filter((s) => s.is_active).length;
    const options = subjects[subjectType] ?? [];

    return (
        <>
            <LabTabs tabs={labTabs} current={labTab} />

            <div className="page-header">
                <h1 className="page-title">Specifications</h1>
                {canManage && <button className="btn-primary" onClick={openAdd}>+ New Specification</button>}
            </div>

            {flash?.success && <div className="alert-success">{flash.success}</div>}
            {flash?.error && <div className="alert-error">{flash.error}</div>}

            <p style={{ color: 'var(--tx-muted)', fontSize: 13, marginTop: -6, marginBottom: 16, maxWidth: 720 }}>
                What each material or product must come out at. Changing the limits saves a new
                version rather than editing this one — a batch released last year was judged
                against what the specification said then, and that stays readable.
            </p>

            <div className="card">
                <div className="card-toolbar" style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
                    <input
                        type="search"
                        className="search-input"
                        placeholder="Search material, product, parameter…"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                    <label style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: 13 }}>
                        <input
                            type="checkbox"
                            checked={showRetired}
                            onChange={(e) => setShowRetired(e.target.checked)}
                        />
                        Show earlier versions
                    </label>
                    <span style={{ marginLeft: 'auto', fontSize: 13, color: 'var(--tx-muted)' }}>
                        {standingCount} standing · {specs.length} in all
                    </span>
                </div>
            </div>

            <div style={{ display: 'grid', gap: 12, marginTop: 14 }}>
                {visible.map((spec) => (
                    <CollapsibleCard
                        key={spec.id}
                        id={`lab-spec-${spec.id}`}
                        icon="🧪"
                        title={`${spec.subject_name} · v${spec.version}`}
                        count={spec.limits.length}
                        accent={spec.is_active ? '#15803d' : undefined}
                        headerExtra={
                            <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                {spec.subject_type && (
                                    <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                        {subjectLabels[spec.subject_type] ?? spec.subject_type}
                                    </span>
                                )}
                                {spec.is_active ? (
                                    <span className="badge" style={{ background: '#dcfce7', color: '#15803d' }}>Standing</span>
                                ) : (
                                    <span className="badge" style={{ background: '#f1f5f9', color: '#475569' }}>Earlier</span>
                                )}
                            </span>
                        }
                    >
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Parameter</th>
                                    <th>Limits</th>
                                    <th>Target</th>
                                    <th>Unit</th>
                                    <th>Critical</th>
                                </tr>
                            </thead>
                            <tbody>
                                {spec.limits.map((limit) => (
                                    <tr key={limit.id}>
                                        <td><strong>{limit.parameter_name}</strong></td>
                                        <td>{limit.range}</td>
                                        <td>{limit.target_value ?? '—'}</td>
                                        <td>{limit.unit || '—'}</td>
                                        <td>
                                            {limit.is_critical
                                                ? <span className="badge" style={{ background: '#fee2e2', color: '#b91c1c' }}>Critical</span>
                                                : <span style={{ color: 'var(--tx-muted)' }}>—</span>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        {spec.notes && (
                            <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginTop: 10 }}>{spec.notes}</p>
                        )}

                        <div style={{ display: 'flex', gap: 14, alignItems: 'center', marginTop: 12, flexWrap: 'wrap' }}>
                            <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                {spec.created_by ? `Set by ${spec.created_by}` : 'Set'}
                                {spec.created_at && ` on ${spec.created_at}`}
                            </span>

                            {canManage && (
                                <span style={{ marginLeft: 'auto', display: 'flex', gap: 8 }}>
                                    <button className="btn-xs" onClick={() => openRevise(spec)}>Revise</button>
                                    {!spec.is_active && (
                                        <button className="btn-xs btn-teal" onClick={() => makeStanding(spec)}>
                                            Make standing
                                        </button>
                                    )}
                                    <button className="btn-icon btn-danger-icon" onClick={() => remove(spec)} title="Remove">🗑️</button>
                                </span>
                            )}
                        </div>
                    </CollapsibleCard>
                ))}

                {visible.length === 0 && (
                    <div className="card" style={{ textAlign: 'center', padding: 32, color: 'var(--tx-muted)' }}>
                        {specs.length === 0
                            ? 'No specifications yet. Add one for a material or a finished good, and every batch of it will be judged against it.'
                            : 'Nothing matches that search.'}
                    </div>
                )}
            </div>

            {showModal && (
                <ModalPortal>
                    <div className="modal-overlay open" onClick={() => setShowModal(false)}>
                        <div className="modal modal-xl" onClick={(e) => e.stopPropagation()}>
                            <div className="modal-header">
                                <h2>
                                    {revising
                                        ? `Revise ${revising.subject_name} — saves as v${revising.version + 1}`
                                        : 'New Specification'}
                                </h2>
                                <button className="modal-close" onClick={() => setShowModal(false)}>✕</button>
                            </div>

                            <form onSubmit={submit} className="modal-form">
                                <div style={{ display: 'grid', gridTemplateColumns: '180px 1fr', gap: 14 }}>
                                    <div className="form-group">
                                        <label>For</label>
                                        <select
                                            value={subjectType}
                                            disabled={!!revising}
                                            onChange={(e) => { setSubjectType(e.target.value); setSubjectId(''); }}
                                        >
                                            {Object.entries(subjectLabels).map(([key, label]) => (
                                                <option key={key} value={key}>{label}</option>
                                            ))}
                                        </select>
                                    </div>

                                    <div className="form-group">
                                        <label>Which one *</label>
                                        {revising ? (
                                            <input value={revising.subject_name} disabled />
                                        ) : (
                                            <SearchableSelect
                                                options={options}
                                                value={subjectId}
                                                onChange={setSubjectId}
                                                placeholder="Search…"
                                            />
                                        )}
                                        {formError && <span className="field-error">{formError}</span>}
                                    </div>
                                </div>

                                <div className="form-group">
                                    <label>Title</label>
                                    <input
                                        value={specName}
                                        onChange={(e) => setSpecName(e.target.value)}
                                        placeholder="Optional — defaults to the name above"
                                    />
                                </div>

                                <div style={{ marginTop: 6, marginBottom: 8, display: 'flex', alignItems: 'center' }}>
                                    <strong style={{ fontSize: 14 }}>Parameters and limits</strong>
                                    <button type="button" className="btn-xs" style={{ marginLeft: 'auto' }} onClick={addLimit}>
                                        + Add row
                                    </button>
                                </div>

                                {errors.limits && <span className="field-error" style={{ display: 'block', marginBottom: 8 }}>{errors.limits}</span>}
                                {errors.subject_id && <span className="field-error" style={{ display: 'block', marginBottom: 8 }}>{errors.subject_id}</span>}

                                <div style={{ display: 'grid', gap: 10 }}>
                                    {limits.map((limit, index) => (
                                        <div
                                            key={index}
                                            style={{
                                                display: 'grid',
                                                gridTemplateColumns: 'minmax(0, 2.2fr) repeat(3, minmax(0, 1fr)) minmax(0, 0.9fr) auto auto',
                                                gap: 8,
                                                alignItems: 'end',
                                            }}
                                        >
                                            <div className="form-group" style={{ marginBottom: 0 }}>
                                                {index === 0 && <label>Parameter *</label>}
                                                <SearchableSelect
                                                    options={parameters.map((p) => ({
                                                        value: p.id,
                                                        label: p.unit ? `${p.name} (${p.unit})` : p.name,
                                                    }))}
                                                    value={limit.lab_parameter_id}
                                                    onChange={(value) => chooseParameter(index, value)}
                                                    placeholder="Choose a parameter…"
                                                />
                                            </div>

                                            <div className="form-group" style={{ marginBottom: 0 }}>
                                                {index === 0 && <label>Min</label>}
                                                <input
                                                    type="number"
                                                    step="any"
                                                    value={limit.min_value}
                                                    onChange={(e) => setLimit(index, { min_value: e.target.value })}
                                                />
                                            </div>

                                            <div className="form-group" style={{ marginBottom: 0 }}>
                                                {index === 0 && <label>Max</label>}
                                                <input
                                                    type="number"
                                                    step="any"
                                                    value={limit.max_value}
                                                    onChange={(e) => setLimit(index, { max_value: e.target.value })}
                                                />
                                            </div>

                                            <div className="form-group" style={{ marginBottom: 0 }}>
                                                {index === 0 && <label>Target</label>}
                                                <input
                                                    type="number"
                                                    step="any"
                                                    value={limit.target_value}
                                                    onChange={(e) => setLimit(index, { target_value: e.target.value })}
                                                />
                                            </div>

                                            <div className="form-group" style={{ marginBottom: 0 }}>
                                                {index === 0 && <label>Unit</label>}
                                                <input
                                                    type="text"
                                                    value={limit.unit}
                                                    onChange={(e) => setLimit(index, { unit: e.target.value })}
                                                />
                                            </div>

                                            <label
                                                title="A critical parameter fails the batch on its own"
                                                style={{
                                                    display: 'flex', alignItems: 'center', gap: 6,
                                                    fontSize: 12, paddingBottom: 10, whiteSpace: 'nowrap',
                                                }}
                                            >
                                                <input
                                                    type="checkbox"
                                                    style={{ width: 'auto' }}
                                                    checked={limit.is_critical}
                                                    onChange={(e) => setLimit(index, { is_critical: e.target.checked })}
                                                />
                                                Critical
                                            </label>

                                            <button
                                                type="button"
                                                className="btn-icon btn-danger-icon"
                                                style={{ marginBottom: 4 }}
                                                onClick={() => removeLimit(index)}
                                                disabled={limits.length === 1}
                                                title="Remove this row"
                                            >
                                                ✕
                                            </button>

                                            {errors[`limits.${index}.min_value`] && (
                                                <span className="field-error" style={{ gridColumn: '1 / -1' }}>
                                                    {errors[`limits.${index}.min_value`]}
                                                </span>
                                            )}
                                        </div>
                                    ))}
                                </div>

                                <p style={{ fontSize: 12, color: 'var(--tx-muted)', marginTop: 8 }}>
                                    Leave a side blank for a one-sided limit — a minimum only, or a maximum only.
                                    A <strong>critical</strong> parameter fails the batch on its own.
                                </p>

                                <div className="form-group" style={{ marginTop: 10 }}>
                                    <label>Notes</label>
                                    <textarea rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} />
                                </div>

                                <div className="modal-actions">
                                    <button type="button" className="btn-secondary" onClick={() => setShowModal(false)}>
                                        Cancel
                                    </button>
                                    <button type="submit" className="btn-primary" disabled={processing}>
                                        {processing ? 'Saving…' : revising ? 'Save as new version' : 'Save'}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </ModalPortal>
            )}
        </>
    );
}
