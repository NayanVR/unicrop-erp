import { destroy as keyDestroy, store as keyStore, update as keyUpdate } from '@/routes/ai-access';
import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

type Token = {
    id: number;
    name: string;
    hint: string;
    acts_as: string | null;
    abilities: string[];
    is_active: boolean;
    last_used_at: string | null;
    created_by: string | null;
    created_at: string | null;
};

type Activity = {
    id: number;
    token: string | null;
    action: string;
    status: number;
    result: string | null;
    created_at: string | null;
};

type PageProps = {
    tokens: Token[];
    activity: Activity[];
    users: { id: number; name: string }[];
    allAbilities: Record<string, string>;
    schemaUrl: string;
    /** True when the keys table has not been created on this server yet. */
    notReady: boolean;
    flash?: {
        success?: string;
        error?: string;
        new_ai_key?: { name: string; key: string };
    };
};

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString('en-IN', {
        day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    }) : '—';

export default function AiAccessIndex() {
    const { tokens, activity, users, allAbilities, schemaUrl, notReady, flash } = usePage<PageProps>().props;

    const [showForm, setShowForm] = useState(false);

    const form = useForm<{ name: string; user_id: string; abilities: string[] }>({
        name: '',
        user_id: '',
        abilities: ['read'],
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(keyStore().url, { onSuccess: () => { form.reset(); setShowForm(false); } });
    };

    const toggleAbility = (ability: string) =>
        form.setData('abilities', form.data.abilities.includes(ability)
            ? form.data.abilities.filter((a) => a !== ability)
            : [...form.data.abilities, ability]);

    const setActive = (t: Token, active: boolean) =>
        router.patch(keyUpdate(t.id).url, { is_active: active }, { preserveScroll: true });

    const remove = (t: Token) => {
        if (!confirm(`Delete "${t.name}"? Anything using it stops working straight away.`)) return;

        router.delete(keyDestroy(t.id).url, { preserveScroll: true });
    };

    return (
        <>
            <div className="page-header">
                <h1 className="page-title">AI Access</h1>
                <button className="btn-primary" onClick={() => setShowForm((v) => !v)}>
                    {showForm ? 'Cancel' : '+ New Key'}
                </button>
            </div>

            {flash?.success && <div className="alert-success">{flash.success}</div>}
            {flash?.error && <div className="alert-error">{flash.error}</div>}

            {notReady && (
                <div className="alert-error">
                    AI Access is not set up on this server yet — its database update has not run.
                    Run <code>php artisan migrate --force</code> on the server, then reload.
                </div>
            )}

            {flash?.new_ai_key && (
                <div className="alert-success" style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                    <strong>Key for “{flash.new_ai_key.name}” — copy it now.</strong>
                    <code style={{ fontFamily: 'monospace', fontSize: 14, wordBreak: 'break-all' }}>
                        {flash.new_ai_key.key}
                    </code>
                    <span style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                        <button
                            type="button"
                            className="btn-secondary"
                            onClick={() => navigator.clipboard?.writeText(flash.new_ai_key!.key)}
                        >
                            Copy
                        </button>
                        <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                            Shown once — only its fingerprint is stored. Lose it and you make a new one.
                        </span>
                    </span>
                </div>
            )}

            <div className="card" style={{ marginBottom: 16 }}>
                <div className="card-title" style={{ marginBottom: 8 }}>Pointing Open WebUI at this</div>
                <ol style={{ fontSize: 13, lineHeight: 1.9, paddingLeft: 20, margin: 0 }}>
                    <li>Make a key below and copy it.</li>
                    <li>In Open WebUI: <strong>Settings → Tools → Add Tool Server</strong>.</li>
                    <li>
                        URL: <code>{schemaUrl}</code>
                    </li>
                    <li>Auth: <strong>Bearer</strong>, and paste the key.</li>
                    <li>Turn the server on for your Qwen model, and ask it in plain words — it will look products up before it writes anything.</li>
                </ol>
                <p style={{ fontSize: 12, color: 'var(--tx-muted)', marginTop: 10, marginBottom: 0 }}>
                    A key acts as the user you pick, so it can never do more than that person can. Orders it
                    makes are always drafts, waiting in All Orders for someone to confirm.
                </p>
            </div>

            {showForm && (
                <form className="card" style={{ padding: 16, marginBottom: 16 }} onSubmit={submit}>
                    <div className="form-grid">
                        <div className="form-group">
                            <label>What is it for? *</label>
                            <input
                                type="text"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="Qwen on Open WebUI"
                                required
                            />
                            {form.errors.name && <span className="field-error">{form.errors.name}</span>}
                        </div>
                        <div className="form-group">
                            <label>Acts as *</label>
                            <select
                                value={form.data.user_id}
                                onChange={(e) => form.setData('user_id', e.target.value)}
                                required
                            >
                                <option value="">— pick a user —</option>
                                {users.map((u) => <option key={u.id} value={String(u.id)}>{u.name}</option>)}
                            </select>
                            <small style={{ fontSize: 11, color: 'var(--tx-muted)' }}>
                                Everything the assistant does is done as this person, under their permissions,
                                and is logged against them.
                            </small>
                            {form.errors.user_id && <span className="field-error">{form.errors.user_id}</span>}
                        </div>
                    </div>

                    <div className="form-group">
                        <label>What may it do? *</label>
                        {Object.entries(allAbilities).map(([key, description]) => (
                            <label key={key} style={{ display: 'flex', gap: 8, alignItems: 'flex-start', marginTop: 6 }}>
                                <input
                                    type="checkbox"
                                    checked={form.data.abilities.includes(key)}
                                    onChange={() => toggleAbility(key)}
                                    style={{ marginTop: 3 }}
                                />
                                <span style={{ fontSize: 13 }}>{description}</span>
                            </label>
                        ))}
                        {form.errors.abilities && <span className="field-error">{form.errors.abilities}</span>}
                    </div>

                    <button type="submit" className="btn-primary" disabled={form.processing}>
                        {form.processing ? 'Making it…' : 'Make the key'}
                    </button>
                </form>
            )}

            <div className="card" style={{ marginBottom: 16 }}>
                <div className="card-title" style={{ marginBottom: 8 }}>Keys</div>
                {tokens.length === 0 ? (
                    <div className="empty-state" style={{ padding: 24, textAlign: 'center', color: 'var(--tx-muted)' }}>
                        No keys yet. Make one above to let an assistant in.
                    </div>
                ) : (
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Acts as</th>
                                <th>May do</th>
                                <th>Last used</th>
                                <th style={{ width: 170 }}></th>
                            </tr>
                        </thead>
                        <tbody>
                            {tokens.map((t) => (
                                <tr key={t.id} style={{ opacity: t.is_active ? 1 : 0.5 }}>
                                    <td className="font-medium">
                                        {t.name}
                                        <div className="prod-detail" style={{ color: 'var(--tx-muted)' }}>{t.hint}</div>
                                    </td>
                                    <td>{t.acts_as ?? <span className="text-muted">—</span>}</td>
                                    <td style={{ fontSize: 12 }}>{t.abilities.join(', ')}</td>
                                    <td style={{ whiteSpace: 'nowrap' }}>{when(t.last_used_at)}</td>
                                    <td className="action-cell">
                                        <button className="btn-secondary" onClick={() => setActive(t, !t.is_active)}>
                                            {t.is_active ? 'Switch off' : 'Switch on'}
                                        </button>
                                        <button className="btn-icon btn-danger-icon" onClick={() => remove(t)} title="Delete">🗑️</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>

            <div className="card">
                <div className="card-title" style={{ marginBottom: 8 }}>What the assistant has been doing</div>
                {activity.length === 0 ? (
                    <div className="empty-state" style={{ padding: 24, textAlign: 'center', color: 'var(--tx-muted)' }}>
                        Nothing yet.
                    </div>
                ) : (
                    <table className="data-table">
                        <thead>
                            <tr>
                                <th style={{ width: 180 }}>When</th>
                                <th>Key</th>
                                <th>Asked for</th>
                                <th style={{ width: 70 }}>Status</th>
                                <th>Outcome</th>
                            </tr>
                        </thead>
                        <tbody>
                            {activity.map((a) => (
                                <tr key={a.id}>
                                    <td style={{ whiteSpace: 'nowrap' }}>{when(a.created_at)}</td>
                                    <td>{a.token ?? <span className="text-muted">—</span>}</td>
                                    <td style={{ fontFamily: 'monospace', fontSize: 12 }}>{a.action}</td>
                                    <td>
                                        <span style={{
                                            fontWeight: 700, fontSize: 12,
                                            color: a.status < 300 ? '#15803d' : '#b91c1c',
                                        }}>
                                            {a.status}
                                        </span>
                                    </td>
                                    <td style={{ fontSize: 12 }}>{a.result ?? <span className="text-muted">—</span>}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </>
    );
}
