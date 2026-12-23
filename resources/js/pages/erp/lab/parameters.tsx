import {
    destroy as parameterDestroy,
    store as parameterStore,
    update as parameterUpdate,
} from '@/routes/lab/parameters';
import { router, useForm, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { ModalPortal } from '@/components/modal-portal';
import LabTabs, { type LabTab } from '@/components/lab-tabs';
import { rankBySearch } from '@/lib/search-rank';

type Parameter = {
    id: number;
    name: string;
    unit: string | null;
    method: string | null;
    notes: string | null;
    sort_order: number;
    is_active: boolean;
    updates_potency: boolean;
};

type PageProps = {
    /** The laboratory's pages this person may open, and which one this is. */
    labTabs: LabTab[];
    labTab: string;
    parameters: Parameter[];
    /** How many specifications mention each parameter, keyed by its id. */
    inUse: Record<number, number>;
    canManage: boolean;
    flash?: { success?: string; error?: string };
};

const emptyForm = {
    name: '',
    unit: '',
    method: '',
    notes: '',
    sort_order: '0',
    is_active: true as boolean,
    updates_potency: false as boolean,
};

export default function LabParameters() {
    const { parameters, inUse, canManage, flash, labTabs, labTab } = usePage<PageProps>().props;

    const [showModal, setShowModal] = useState(false);
    const [editing, setEditing] = useState<Parameter | null>(null);
    const [search, setSearch] = useState('');
    const [onlyActive, setOnlyActive] = useState(false);

    const { data, setData, post, patch, processing, reset, errors, clearErrors } = useForm(emptyForm);

    const openAdd = () => {
        reset();
        clearErrors();
        setEditing(null);
        setShowModal(true);
    };

    const openEdit = (p: Parameter) => {
        clearErrors();
        setEditing(p);
        setData({
            name: p.name,
            unit: p.unit ?? '',
            method: p.method ?? '',
            notes: p.notes ?? '',
            sort_order: String(p.sort_order ?? 0),
            is_active: p.is_active,
            updates_potency: p.updates_potency,
        });
        setShowModal(true);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const done = { onSuccess: () => { setShowModal(false); reset(); } };

        if (editing) {
            patch(parameterUpdate(editing.id).url, done);
        } else {
            post(parameterStore().url, done);
        }
    };

    const remove = (p: Parameter) => {
        const uses = inUse[p.id] ?? 0;
        const warning = uses > 0
            ? `"${p.name}" is used by ${uses} specification${uses === 1 ? '' : 's'}.\n\nThose keep its name and go on reading properly. Remove it?`
            : `Remove "${p.name}"?`;

        if (!confirm(warning)) return;
        router.delete(parameterDestroy(p.id).url, { preserveScroll: true });
    };

    const visible = useMemo(() => {
        const inScope = onlyActive ? parameters.filter((p) => p.is_active) : parameters;

        return rankBySearch(inScope, search, (p) => [p.name, p.unit, p.method, p.notes]);
    }, [parameters, search, onlyActive]);

    const activeCount = parameters.filter((p) => p.is_active).length;

    return (
        <>
            <LabTabs tabs={labTabs} current={labTab} />

            <div className="page-header">
                <h1 className="page-title">Test Parameters</h1>
                {canManage && <button className="btn-primary" onClick={openAdd}>+ Add Parameter</button>}
            </div>

            {flash?.success && <div className="alert-success">{flash.success}</div>}
            {flash?.error && <div className="alert-error">{flash.error}</div>}

            <p style={{ color: 'var(--tx-muted)', fontSize: 13, marginTop: -6, marginBottom: 16, maxWidth: 680 }}>
                Everything the lab can measure. A specification sets limits on these, and every
                result is a reading of one — so a parameter that means two different things on two
                reports is worse than not having it at all.
            </p>

            <div className="card">
                <div className="card-toolbar" style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
                    <input
                        type="search"
                        className="search-input"
                        placeholder="Search parameter, unit, method…"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                    <label style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: 13 }}>
                        <input
                            type="checkbox"
                            checked={onlyActive}
                            onChange={(e) => setOnlyActive(e.target.checked)}
                        />
                        In use only
                    </label>
                    <span style={{ marginLeft: 'auto', fontSize: 13, color: 'var(--tx-muted)' }}>
                        {visible.length} of {parameters.length} · {activeCount} active
                    </span>
                </div>

                <table className="data-table">
                    <thead>
                        <tr>
                            <th>Parameter</th>
                            <th>Unit</th>
                            <th>Method</th>
                            <th>Used by</th>
                            <th>Status</th>
                            {canManage && <th style={{ width: 120 }}></th>}
                        </tr>
                    </thead>
                    <tbody>
                        {visible.map((p) => {
                            const uses = inUse[p.id] ?? 0;

                            return (
                                <tr key={p.id} style={{ opacity: p.is_active ? 1 : 0.55 }}>
                                    <td>
                                        <strong>{p.name}</strong>
                                        {p.notes && (
                                            <div style={{ fontSize: 12, color: 'var(--tx-muted)' }}>{p.notes}</div>
                                        )}
                                    </td>
                                    <td>{p.unit || '—'}</td>
                                    <td style={{ fontSize: 13 }}>
                                        {p.method || '—'}
                                        {p.updates_potency && (
                                            <div>
                                                <span className="badge" style={{ background: '#e0e7ff', color: '#4338ca' }}>
                                                    Sets the assay
                                                </span>
                                            </div>
                                        )}
                                    </td>
                                    <td>
                                        {uses > 0
                                            ? `${uses} spec${uses === 1 ? '' : 's'}`
                                            : <span style={{ color: 'var(--tx-muted)' }}>—</span>}
                                    </td>
                                    <td>
                                        <span
                                            className="badge"
                                            style={{
                                                background: p.is_active ? '#dcfce7' : '#f1f5f9',
                                                color: p.is_active ? '#15803d' : '#475569',
                                            }}
                                        >
                                            {p.is_active ? 'Active' : 'Retired'}
                                        </span>
                                    </td>
                                    {canManage && (
                                        <td className="action-cell">
                                            <button className="btn-icon" onClick={() => openEdit(p)} title="Edit">✏️</button>
                                            <button className="btn-icon btn-danger-icon" onClick={() => remove(p)} title="Remove">🗑️</button>
                                        </td>
                                    )}
                                </tr>
                            );
                        })}

                        {visible.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 6 : 5} style={{ textAlign: 'center', padding: 28, color: 'var(--tx-muted)' }}>
                                    {parameters.length === 0
                                        ? 'Nothing here yet. Add what the lab measures — pH, assay, moisture, density.'
                                        : 'Nothing matches that search.'}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            {showModal && (
                <ModalPortal>
                    <div className="modal-overlay open" onClick={() => setShowModal(false)}>
                        <div className="modal" onClick={(e) => e.stopPropagation()}>
                            <div className="modal-header">
                                <h2>{editing ? 'Edit Parameter' : 'Add Parameter'}</h2>
                                <button className="modal-close" onClick={() => setShowModal(false)}>✕</button>
                            </div>

                            <form onSubmit={submit} className="modal-form">
                                <div className="form-group">
                                    <label>Name *</label>
                                    <input
                                        type="text"
                                        autoFocus
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        placeholder="Assay, pH, Moisture…"
                                        required
                                    />
                                    {errors.name && <span className="field-error">{errors.name}</span>}
                                </div>

                                <div className="form-row">
                                    <div className="form-group">
                                        <label>Unit</label>
                                        <input
                                            type="text"
                                            value={data.unit}
                                            onChange={(e) => setData('unit', e.target.value)}
                                            placeholder="%, mg/kg, g/ml"
                                        />
                                        {errors.unit && <span className="field-error">{errors.unit}</span>}
                                    </div>

                                    <div className="form-group">
                                        <label>Order</label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={data.sort_order}
                                            onChange={(e) => setData('sort_order', e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="form-group">
                                    <label>Method</label>
                                    <input
                                        type="text"
                                        value={data.method}
                                        onChange={(e) => setData('method', e.target.value)}
                                        placeholder="How it is measured — e.g. IS 6940:1982, HPLC"
                                    />
                                    {errors.method && <span className="field-error">{errors.method}</span>}
                                </div>

                                <div className="form-group">
                                    <label>Notes</label>
                                    <textarea
                                        rows={2}
                                        value={data.notes}
                                        onChange={(e) => setData('notes', e.target.value)}
                                    />
                                </div>

                                <div className="form-group">
                                    <label style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                        <input
                                            type="checkbox"
                                            style={{ width: 'auto' }}
                                            checked={data.is_active}
                                            onChange={(e) => setData('is_active', e.target.checked)}
                                        />
                                        Active — offered when building a specification
                                    </label>
                                </div>

                                <div className="form-group">
                                    <label style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                        <input
                                            type="checkbox"
                                            style={{ width: 'auto' }}
                                            checked={data.updates_potency}
                                            onChange={(e) => setData('updates_potency', e.target.checked)}
                                        />
                                        This is the measured strength
                                    </label>
                                    <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                                        When our own test passes, the reading is written onto the material as
                                        its assay, and the recipes dose from it. Mark only the one parameter
                                        that means strength.
                                    </span>
                                </div>

                                <div className="modal-actions">
                                    <button type="button" className="btn-secondary" onClick={() => setShowModal(false)}>
                                        Cancel
                                    </button>
                                    <button type="submit" className="btn-primary" disabled={processing}>
                                        {processing ? 'Saving…' : editing ? 'Save' : 'Add'}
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
