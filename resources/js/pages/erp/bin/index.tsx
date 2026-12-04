import { destroy as binDestroy, restore as binRestore } from '@/routes/bin';
import { router, usePage } from '@inertiajs/react';
import { Fragment, useMemo, useState } from 'react';
import { rankBySearch } from '@/lib/search-rank';

type Record = {
    id: number;
    kind: string;
    label: string;
    summary: string | null;
    deleted_by: string | null;
    deleted_at: string | null;
    restored_at: string | null;
    restorable: boolean;
    data: Record_Data;
};

type Record_Data = { [field: string]: string };

type PageProps = {
    records: Record[];
    kinds: string[];
    canManage: boolean;
    showDays: number;
    /** True when the bin's table has not been created yet. */
    notReady: boolean;
    flash?: { success?: string; error?: string };
};

const when = (iso: string | null) => {
    if (!iso) return '—';

    return new Date(iso).toLocaleString('en-IN', {
        day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
};

export default function BinIndex() {
    const { records, kinds, canManage, showDays, notReady, flash } = usePage<PageProps>().props;

    const [search, setSearch] = useState('');
    const [kind, setKind] = useState('');
    const [expanded, setExpanded] = useState<Set<number>>(new Set());

    const visible = useMemo(
        () => rankBySearch(
            records.filter((r) => !kind || r.kind === kind),
            search,
            (r) => [r.label, r.summary, r.kind, r.deleted_by],
        ),
        [records, search, kind],
    );

    const toggle = (id: number) =>
        setExpanded((cur) => {
            const next = new Set(cur);

            if (next.has(id)) next.delete(id);
            else next.add(id);

            return next;
        });

    const restore = (r: Record) => {
        if (!confirm(`Put "${r.label}" back?`)) return;

        router.post(binRestore(r.id).url, {}, { preserveScroll: true });
    };

    const clear = (r: Record) => {
        if (!confirm(`Clear "${r.label}" from the bin for good? This cannot be undone.`)) return;

        router.delete(binDestroy(r.id).url, { preserveScroll: true });
    };

    return (
        <>
            <div className="page-header">
                <h1 className="page-title">Bin</h1>
                <span style={{ fontSize: 13, color: 'var(--tx-muted)' }}>
                    Everything deleted in the last {showDays} days
                </span>
            </div>

            {flash?.success && <div className="alert-success">{flash.success}</div>}
            {flash?.error && <div className="alert-error">{flash.error}</div>}

            {notReady && (
                <div className="alert-error">
                    The bin is not set up on this server yet — its database update has not run.
                    Run <code>php artisan migrate --force</code> on the server, then reload.
                </div>
            )}

            <div className="card">
                <div className="card-toolbar" style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
                    <input
                        type="search"
                        className="search-input"
                        placeholder="Search what was deleted…"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                    <select value={kind} onChange={(e) => setKind(e.target.value)}>
                        <option value="">Everything</option>
                        {kinds.map((k) => <option key={k} value={k}>{k}</option>)}
                    </select>
                    <span style={{ marginLeft: 'auto', fontSize: 13, color: 'var(--tx-muted)' }}>
                        {visible.length} of {records.length}
                    </span>
                </div>

                {records.length === 0 ? (
                    <div className="empty-state" style={{ padding: 32, textAlign: 'center', color: 'var(--tx-muted)' }}>
                        Nothing has been deleted. The bin fills itself from here on.
                    </div>
                ) : (
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th style={{ width: 40 }}></th>
                                <th>What</th>
                                <th style={{ width: 150 }}>Kind</th>
                                <th style={{ width: 150 }}>Deleted by</th>
                                <th style={{ width: 180 }}>When</th>
                                {canManage && <th style={{ width: 150 }}></th>}
                            </tr>
                        </thead>
                        <tbody>
                            {visible.length === 0 && (
                                <tr><td colSpan={canManage ? 6 : 5} className="empty-row">Nothing matches that.</td></tr>
                            )}
                            {visible.map((r) => (
                                <Fragment key={r.id}>
                                    <tr style={{ opacity: r.restored_at ? 0.55 : 1 }}>
                                        <td style={{ textAlign: 'center' }}>
                                            <button
                                                type="button"
                                                className="btn-icon"
                                                onClick={() => toggle(r.id)}
                                                aria-expanded={expanded.has(r.id)}
                                                title={expanded.has(r.id) ? 'Hide the details' : 'Show what it held'}
                                            >
                                                {expanded.has(r.id) ? '▾' : '▸'}
                                            </button>
                                        </td>
                                        <td className="font-medium">
                                            {r.label}
                                            {r.restored_at && (
                                                <span style={{ marginLeft: 6, fontSize: 10, fontWeight: 700, color: '#15803d', background: '#dcfce7', borderRadius: 4, padding: '0 5px' }}>
                                                    put back
                                                </span>
                                            )}
                                            {r.summary && (
                                                <div className="prod-detail" style={{ color: 'var(--tx-muted)' }}>{r.summary}</div>
                                            )}
                                        </td>
                                        <td>{r.kind}</td>
                                        <td>{r.deleted_by ?? <span className="text-muted">—</span>}</td>
                                        <td style={{ whiteSpace: 'nowrap' }}>{when(r.deleted_at)}</td>
                                        {canManage && (
                                            <td className="action-cell">
                                                {r.restorable && (
                                                    <button type="button" className="btn-secondary" onClick={() => restore(r)}>
                                                        ↩ Restore
                                                    </button>
                                                )}
                                                <button className="btn-icon btn-danger-icon" onClick={() => clear(r)} title="Clear from the bin">
                                                    🗑️
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                    {expanded.has(r.id) && (
                                        <tr>
                                            <td colSpan={canManage ? 6 : 5} style={{ background: 'var(--bg-paper)' }}>
                                                {Object.keys(r.data).length === 0 ? (
                                                    <span className="text-muted">Nothing else was stored.</span>
                                                ) : (
                                                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(240px, 1fr))', gap: '4px 18px', fontSize: 13 }}>
                                                        {Object.entries(r.data).map(([field, value]) => (
                                                            <div key={field}>
                                                                <span style={{ color: 'var(--tx-muted)' }}>{field}: </span>
                                                                <span style={{ fontWeight: 600 }}>{value}</span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                                {!r.restorable && !r.restored_at && (
                                                    <div style={{ marginTop: 8, fontSize: 12, color: 'var(--tx-muted)' }}>
                                                        This one is kept as a record only — its contents went with it, so
                                                        putting it back would bring it half empty.
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    )}
                                </Fragment>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </>
    );
}
