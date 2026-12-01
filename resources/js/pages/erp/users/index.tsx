import { ALL_NAV_ITEMS } from '@/layouts/erp-layout';
import { destroy, store, update } from '@/routes/users';
import type { Role, User } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ModalPortal } from '@/components/modal-portal';

type Props = {
    pageTitle: string;
    users: User[];
    roles: Role[];
    companies: { id: number; name: string }[];
    canManageUsers: boolean;
    manageableRoleSlug: string | null;
};

type UserFormData = {
    name: string;
    email: string;
    password: string;
    roles: number[];
    status: 'active' | 'inactive';
    phone: string;
    notes: string;
    permissions: string[];
    hidden_nav_items: string[];
    company_access: string[];
    company_ids: number[];
    cost_access: boolean;
};

const stagePermissions = [
    { id: 'processing', label: 'Processing' },
    { id: 'filling', label: 'Filling' },
    { id: 'labeling', label: 'Labeling' },
    { id: 'ready', label: 'Mark Ready' },
    { id: 'dispatched', label: 'Dispatch' },
    { id: 'confirm', label: 'Confirm Orders' },
];

const bomPermissions = [
    { id: 'stock_in', label: 'Inventory: Stock In (factory only)' },
    { id: 'stock_out', label: 'Inventory: Stock Out (factory only)' },
    { id: 'assets_view', label: 'Assets: View Register' },
    { id: 'assets_manage', label: 'Assets: Add / Edit / Delete' },
    { id: 'bom_delete', label: 'Delete BOM & Run History' },
    { id: 'low_stock_alerts', label: 'Low Stock Alerts on Dashboard' },
    { id: 'manage_users', label: 'User Management (Add / Edit / Delete)' },
];

const userStatusLabel = (isActive?: boolean) =>
    isActive ? 'Active' : 'Inactive';

const parseDevice = (ua: string | null): string => {
    if (!ua) return 'Unknown device';

    let os = 'Unknown OS';
    if (/windows/i.test(ua)) os = 'Windows';
    else if (/iphone|ipad|ipod/i.test(ua)) os = 'iOS';
    else if (/android/i.test(ua)) os = 'Android';
    else if (/macintosh|mac os x/i.test(ua)) os = 'macOS';
    else if (/linux/i.test(ua)) os = 'Linux';

    let browser = 'Unknown browser';
    if (/edg\//i.test(ua)) browser = 'Edge';
    else if (/chrome\//i.test(ua)) browser = 'Chrome';
    else if (/firefox\//i.test(ua)) browser = 'Firefox';
    else if (/safari\//i.test(ua)) browser = 'Safari';

    return `${browser} · ${os}`;
};

const formatLastActive = (timestamp: number): string => {
    const diffSec = Math.floor(Date.now() / 1000) - timestamp;
    if (diffSec < 60) return 'Just now';
    if (diffSec < 3600) return `${Math.floor(diffSec / 60)} min ago`;
    if (diffSec < 86400) return `${Math.floor(diffSec / 3600)} hr ago`;
    if (diffSec < 604800) return `${Math.floor(diffSec / 86400)} day(s) ago`;
    return new Date(timestamp * 1000).toLocaleString();
};

export default function UsersIndex({ users, roles, companies, canManageUsers, manageableRoleSlug }: Props) {
    // Shown once, straight after a password is set. Nothing stores it.
    const newPassword = usePage<{ flash?: { new_password?: { name: string; password: string } } }>()
        .props.flash?.new_password;

    const [modalOpen, setModalOpen] = useState(false);
    const [editingUser, setEditingUser] = useState<User | null>(null);

    const form = useForm<UserFormData>({
        name: '',
        email: '',
        password: '',
        roles: [],
        status: 'active',
        phone: '',
        notes: '',
        permissions: [],
        hidden_nav_items: [],
        company_access: [],
        company_ids: [],
        cost_access: false,
    });

    const resetForm = () => {
        form.reset();
        form.clearErrors();
        setEditingUser(null);
    };

    const openNewUserModal = () => {
        resetForm();
        if (manageableRoleSlug) {
            const restrictedRole = roles.find((r) => r.slug === manageableRoleSlug);
            if (restrictedRole) form.setData('roles', [restrictedRole.id]);
        }
        if (companies.length > 0) {
            form.setData('company_ids', [companies[0].id]);
        }
        setModalOpen(true);
    };

    const openEditUserModal = (user: User) => {
        form.setData({
            name: user.name ?? '',
            email: user.email ?? '',
            password: '',
            roles: user.roles?.map((role) => role.id) ?? [],
            status: user.is_active ? 'active' : 'inactive',
            phone: (user.phone as string) ?? '',
            notes: (user.notes as string) ?? '',
            permissions: (user.permissions as string[]) ?? [],
            hidden_nav_items: (user.hidden_nav_items as string[]) ?? [],
            company_access: (user.company_access as string[]) ?? [],
            company_ids: user.companies?.map((company) => company.id) ?? [],
            cost_access: Boolean(user.cost_access),
        });
        form.clearErrors();
        setEditingUser(user);
        setModalOpen(true);
    };

    const closeModal = () => {
        setModalOpen(false);
        resetForm();
    };

    const toggleArrayValue = (
        field: keyof UserFormData,
        value: string | number,
    ) => {
        const current = form.data[field] as Array<string | number>;
        const next = current.includes(value)
            ? current.filter((item) => item !== value)
            : [...current, value];

        // The field is picked at the call site, so its element type is only
        // known there; the cast is what narrows the union back down.
        form.setData(field, next as UserFormData[typeof field]);
    };

    const saveUser = () => {
        if (editingUser) {
            form.patch(update(editingUser.id).url, {
                preserveScroll: true,
                onSuccess: closeModal,
            });
            return;
        }

        form.post(store().url, {
            preserveScroll: true,
            onSuccess: closeModal,
        });
    };

    const deleteUser = (user: User) => {
        if (!confirm(`Delete ${user.name}? This cannot be undone.`)) {
            return;
        }

        form.delete(destroy(user.id).url, {
            preserveScroll: true,
        });
    };

    const forceLogout = (user: User) => {
        if (!confirm(`Log ${user.name} out of all devices?`)) return;
        router.post(`/users/${user.id}/force-logout`, {}, { preserveScroll: true });
    };

    const toggleUserStatus = (user: User) => {
        // This submits the row's own values, not the modal's, so it goes
        // through the router rather than the form helper.
        router.patch(update(user.id).url, {
                name: user.name,
                email: user.email,
                password: '',
                roles: user.roles?.map((role) => role.id) ?? [],
                status: user.is_active ? 'inactive' : 'active',
                phone: (user.phone as string) ?? '',
                notes: (user.notes as string) ?? '',
                permissions: (user.permissions as string[]) ?? [],
                hidden_nav_items: (user.hidden_nav_items as string[]) ?? [],
                company_access: (user.company_access as string[]) ?? [],
                company_ids: user.companies?.map((company) => company.id) ?? [],
                cost_access: Boolean(user.cost_access),
        }, { preserveScroll: true });
    };

    return (
        <>
            <Head title="User Management" />
            <div id="view-users" className="view active">
                {newPassword && (
                    <div className="alert-success" style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
                        <span>
                            Password for <strong>{newPassword.name}</strong>:{' '}
                            <code style={{ fontFamily: 'monospace', fontSize: 14, letterSpacing: '.5px' }}>
                                {newPassword.password}
                            </code>
                        </span>
                        <button
                            type="button"
                            className="btn-secondary"
                            onClick={() => navigator.clipboard?.writeText(newPassword.password)}
                        >
                            Copy
                        </button>
                        <span style={{ fontSize: 12, color: 'var(--tx-muted)' }}>
                            Shown once — it is not stored anywhere. Pass it on now.
                        </span>
                    </div>
                )}
                <div className="page-header">
                    <div className="page-header-left">
                        <h1>User Management</h1>
                        <p>Create and manage portal users</p>
                    </div>
                    {canManageUsers && (
                        <button className="btn primary" onClick={openNewUserModal}>
                            ＋ Add New User
                        </button>
                    )}
                </div>

                <div className="users-grid">
                    {users.length === 0 ? (
                        <div className="empty-state">
                            <div className="icon">👥</div>
                            <p>No users yet.</p>
                        </div>
                    ) : (
                        users.map((user) => (
                            <div key={user.id} className="user-card">
                                <div className="user-card-top">
                                    <div className="user-card-avatar">
                                        {user.name
                                            .split(' ')
                                            .map((part) => part[0])
                                            .join('')
                                            .slice(0, 2)
                                            .toUpperCase()}
                                    </div>
                                    <div style={{ flex: 1 }}>
                                        <div className="user-card-name">
                                            {user.name}
                                        </div>
                                        <div className="user-card-email">
                                            {user.email}
                                        </div>
                                        <div className="user-status">
                                            <span
                                                className={`user-status-dot ${
                                                    user.is_active
                                                        ? 'active'
                                                        : 'inactive'
                                                }`}
                                            />
                                            {userStatusLabel(user.is_active)}
                                            {user.roles?.length ? (
                                                <span
                                                    style={{
                                                        marginLeft: '8px',
                                                    }}
                                                >
                                                    ·{' '}
                                                    {user.roles
                                                        .map(
                                                            (role) => role.name,
                                                        )
                                                        .join(', ')}
                                                </span>
                                            ) : null}
                                        </div>
                                    </div>
                                </div>
                                {canManageUsers && user.sessions && user.sessions.length > 0 && (
                                    <div
                                        style={{
                                            marginTop: 8,
                                            padding: '8px 10px',
                                            background: 'var(--bg-paper)',
                                            border: '1px solid var(--border)',
                                            borderRadius: 'var(--radius-sm)',
                                            fontSize: 12,
                                        }}
                                    >
                                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
                                            <span style={{ fontWeight: 700, color: 'var(--tx-muted)' }}>
                                                🖥️ Login Sessions ({user.sessions.length})
                                            </span>
                                            <button
                                                className="btn danger-xs"
                                                style={{ fontSize: 11, padding: '2px 8px' }}
                                                onClick={() => forceLogout(user)}
                                            >
                                                Force Logout
                                            </button>
                                        </div>
                                        {user.sessions.map((session, idx) => (
                                            <div
                                                key={idx}
                                                style={{
                                                    display: 'flex',
                                                    justifyContent: 'space-between',
                                                    gap: 8,
                                                    padding: '3px 0',
                                                    borderTop: idx > 0 ? '1px solid var(--border)' : 'none',
                                                }}
                                            >
                                                <span>{parseDevice(session.user_agent)}</span>
                                                <span style={{ color: 'var(--tx-muted)' }}>
                                                    {session.ip_address ?? 'Unknown IP'} · {formatLastActive(session.last_activity)}
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                                {canManageUsers && (
                                    <div className="user-card-actions">
                                        <button
                                            className="btn sm"
                                            onClick={() => openEditUserModal(user)}
                                        >
                                            Edit
                                        </button>
                                        <button
                                            className="btn sm"
                                            onClick={() => toggleUserStatus(user)}
                                        >
                                            {user.is_active
                                                ? 'Deactivate'
                                                : 'Activate'}
                                        </button>
                                        <button
                                            className="btn danger-xs"
                                            onClick={() => deleteUser(user)}
                                        >
                                            Delete
                                        </button>
                                    </div>
                                )}
                            </div>
                        ))
                    )}
                </div>
            </div>

            <ModalPortal>
            <div className={`modal-overlay${modalOpen ? ' open' : ''}`}>
                <div
                    className="modal"
                    style={{
                        maxWidth: '600px',
                        maxHeight: '90vh',
                        display: 'flex',
                        flexDirection: 'column',
                    }}
                >
                    <div className="modal-header">
                        <h2>{editingUser ? 'Edit User' : 'Add New User'}</h2>
                        <button className="modal-close" onClick={closeModal}>
                            ✕
                        </button>
                    </div>
                    <div
                        className="modal-body"
                        style={{ overflowY: 'auto', flex: 1 }}
                    >
                        {form.hasErrors && (
                            <div
                                className="form-msg error"
                                style={{ marginBottom: '10px' }}
                            >
                                Please fix the highlighted fields.
                            </div>
                        )}
                        <div className="form-grid">
                            <div className="form-group">
                                <label>Full Name *</label>
                                <input
                                    type="text"
                                    className={form.errors.name ? 'error' : ''}
                                    value={form.data.name}
                                    onChange={(event) =>
                                        form.setData('name', event.target.value)
                                    }
                                    placeholder="e.g. Amit Shah"
                                />
                                {form.errors.name && <span className="field-error">{form.errors.name}</span>}
                            </div>
                            <div className="form-group">
                                <label>Email *</label>
                                <input
                                    type="email"
                                    className={form.errors.email ? 'error' : ''}
                                    value={form.data.email}
                                    onChange={(event) =>
                                        form.setData(
                                            'email',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="user@example.com"
                                />
                                {form.errors.email && <span className="field-error">{form.errors.email}</span>}
                            </div>
                            <div className="form-group">
                                <label>Password {editingUser ? '' : '*'}</label>
                                <input
                                    type="password"
                                    className={form.errors.password ? 'error' : ''}
                                    value={form.data.password}
                                    onChange={(event) =>
                                        form.setData(
                                            'password',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={
                                        editingUser
                                            ? 'Leave blank to keep'
                                            : 'Set password'
                                    }
                                />
                                {form.errors.password && <span className="field-error">{form.errors.password}</span>}
                            </div>
                            <div
                                className="form-group"
                                style={{ gridColumn: '1/-1' }}
                            >
                                <label>Role(s) *</label>
                                <div
                                    style={{
                                        display: 'grid',
                                        gridTemplateColumns: '1fr 1fr',
                                        gap: '8px',
                                        marginTop: '6px',
                                        ...(form.errors.roles ? { padding: '8px', border: '1px solid var(--danger)', borderRadius: 'var(--radius-sm)' } : {}),
                                    }}
                                >
                                    {roles.map((role) => {
                                        const isLocked = manageableRoleSlug !== null && role.slug !== manageableRoleSlug;
                                        return (
                                            <label
                                                key={role.id}
                                                style={{
                                                    display: 'flex',
                                                    alignItems: 'center',
                                                    gap: '8px',
                                                    fontSize: '13px',
                                                    cursor: isLocked ? 'not-allowed' : 'pointer',
                                                    padding: '8px 10px',
                                                    background: 'var(--bg-paper)',
                                                    border: '1px solid var(--border)',
                                                    borderRadius: 'var(--radius-sm)',
                                                    opacity: isLocked ? 0.4 : 1,
                                                }}
                                            >
                                                <input
                                                    type="checkbox"
                                                    value={role.id}
                                                    checked={form.data.roles.includes(role.id)}
                                                    disabled={isLocked}
                                                    onChange={() => !isLocked && toggleArrayValue('roles', role.id)}
                                                    style={{ width: 'auto' }}
                                                />
                                                {role.name}
                                            </label>
                                        );
                                    })}
                                </div>
                                {form.errors.roles && <span className="field-error">{form.errors.roles}</span>}
                            </div>
                            <div className="form-group">
                                <label>Phone</label>
                                <input
                                    type="tel"
                                    className={form.errors.phone ? 'error' : ''}
                                    value={form.data.phone}
                                    onChange={(event) =>
                                        form.setData(
                                            'phone',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contact number"
                                />
                                {form.errors.phone && <span className="field-error">{form.errors.phone}</span>}
                            </div>
                            <div className="form-group">
                                <label>Status</label>
                                <select
                                    className={form.errors.status ? 'error' : ''}
                                    value={form.data.status}
                                    onChange={(event) =>
                                        form.setData(
                                            'status',
                                            event.target.value as
                                                | 'active'
                                                | 'inactive',
                                        )
                                    }
                                >
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                                {form.errors.status && <span className="field-error">{form.errors.status}</span>}
                            </div>
                        </div>

                        <div
                            className="form-group"
                            style={{ marginTop: '12px' }}
                        >
                            <label>Notes</label>
                            <textarea
                                value={form.data.notes}
                                onChange={(event) =>
                                    form.setData('notes', event.target.value)
                                }
                                placeholder="Any notes about this user"
                            />
                        </div>

                        <div
                            style={{
                                marginTop: '14px',
                                padding: '14px',
                                background: 'var(--bg-paper)',
                                border: '1px solid var(--border)',
                                borderRadius: 'var(--radius-sm)',
                            }}
                        >
                            <div
                                style={{
                                    fontSize: '11px',
                                    fontWeight: 700,
                                    textTransform: 'uppercase',
                                    letterSpacing: '.6px',
                                    color: 'var(--tx-muted)',
                                    marginBottom: '10px',
                                }}
                            >
                                🏢 Company Access
                            </div>
                            <div
                                style={{
                                    display: 'grid',
                                    gridTemplateColumns: '1fr 1fr',
                                    gap: '7px',
                                }}
                            >
                                {companies.length === 0 ? (
                                    <span
                                        style={{
                                            fontSize: '12px',
                                            color: 'var(--tx-faint)',
                                        }}
                                    >
                                        No companies yet.
                                    </span>
                                ) : (
                                    companies.map((company) => (
                                        <label
                                            key={company.id}
                                            style={{
                                                display: 'flex',
                                                alignItems: 'center',
                                                gap: '8px',
                                                fontSize: '13px',
                                                cursor: 'pointer',
                                            }}
                                        >
                                            <input
                                                type="checkbox"
                                                style={{ width: 'auto' }}
                                                checked={form.data.company_ids.includes(
                                                    company.id,
                                                )}
                                                onChange={() =>
                                                    toggleArrayValue(
                                                        'company_ids',
                                                        company.id,
                                                    )
                                                }
                                            />
                                            {company.name}
                                        </label>
                                    ))
                                )}
                            </div>
                        </div>

                        <div
                            style={{
                                marginTop: '14px',
                                padding: '14px',
                                background: 'var(--bg-paper)',
                                border: '1px solid var(--border)',
                                borderRadius: 'var(--radius-sm)',
                            }}
                        >
                            <div
                                style={{
                                    fontSize: '11px',
                                    fontWeight: 700,
                                    textTransform: 'uppercase',
                                    letterSpacing: '.6px',
                                    color: 'var(--tx-muted)',
                                    marginBottom: '8px',
                                }}
                            >
                                ⚙️ Production Stage Access
                            </div>
                            <div
                                style={{
                                    display: 'grid',
                                    gridTemplateColumns: '1fr 1fr',
                                    gap: '7px',
                                    marginBottom: '14px',
                                }}
                            >
                                {stagePermissions.map((perm) => (
                                    <label
                                        key={perm.id}
                                        style={{
                                            display: 'flex',
                                            alignItems: 'center',
                                            gap: '8px',
                                            fontSize: '13px',
                                            cursor: 'pointer',
                                        }}
                                    >
                                        <input
                                            type="checkbox"
                                            style={{ width: 'auto' }}
                                            checked={form.data.permissions.includes(
                                                perm.id,
                                            )}
                                            onChange={() =>
                                                toggleArrayValue(
                                                    'permissions',
                                                    perm.id,
                                                )
                                            }
                                        />
                                        {perm.label}
                                    </label>
                                ))}
                            </div>

                            {/* BOM Permissions */}
                            <div style={{ marginTop: '12px', fontSize: '11px', fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.5px', color: 'var(--tx-muted)', marginBottom: 6 }}>BOM Permissions</div>
                            <div style={{ display: 'flex', flexDirection: 'column', gap: '8px', padding: '10px 12px', background: '#fff7ed', border: '1px solid #fed7aa', borderRadius: 'var(--radius-sm)' }}>
                                {bomPermissions.map((perm) => (
                                    <label key={perm.id} style={{ display: 'flex', alignItems: 'center', gap: '8px', fontSize: '13px', cursor: 'pointer' }}>
                                        <input
                                            type="checkbox"
                                            style={{ width: 'auto' }}
                                            checked={form.data.permissions.includes(perm.id)}
                                            onChange={() => toggleArrayValue('permissions', perm.id)}
                                        />
                                        {perm.label}
                                    </label>
                                ))}
                            </div>

                            <div
                                style={{
                                    marginTop: '12px',
                                    padding: '10px 12px',
                                    background: '#fef3c7',
                                    border: '1px solid #fde68a',
                                    borderRadius: 'var(--radius-sm)',
                                }}
                            >
                                <label
                                    style={{
                                        display: 'flex',
                                        alignItems: 'center',
                                        gap: '8px',
                                        fontSize: '13px',
                                        cursor: 'pointer',
                                        fontWeight: 600,
                                        color: '#92400e',
                                    }}
                                >
                                    <input
                                        type="checkbox"
                                        style={{ width: 'auto' }}
                                        checked={form.data.cost_access}
                                        onChange={(event) =>
                                            form.setData(
                                                'cost_access',
                                                event.target.checked,
                                            )
                                        }
                                    />
                                    💰 Cost & Value Access
                                </label>
                                <div
                                    style={{
                                        fontSize: '11px',
                                        color: '#92400e',
                                        marginTop: '3px',
                                        paddingLeft: '22px',
                                    }}
                                >
                                    Factory Manager level - sees cost values.
                                </div>
                            </div>
                        </div>

                        <div
                            style={{
                                marginTop: '14px',
                                padding: '14px',
                                background: 'var(--bg-paper)',
                                border: '1px solid var(--border)',
                                borderRadius: 'var(--radius-sm)',
                            }}
                        >
                            <div
                                style={{
                                    fontSize: '11px',
                                    fontWeight: 700,
                                    textTransform: 'uppercase',
                                    letterSpacing: '.6px',
                                    color: 'var(--tx-muted)',
                                    marginBottom: '8px',
                                }}
                            >
                                📦 Module Access / Sidebar Visibility
                            </div>
                            <div style={{ fontSize: '12px', color: 'var(--tx-muted)', marginBottom: '8px' }}>
                                Uncheck an item to hide it from this user's sidebar menu.
                            </div>
                            <div
                                style={{
                                    display: 'grid',
                                    gridTemplateColumns: '1fr 1fr',
                                    gap: '7px',
                                }}
                            >
                                {ALL_NAV_ITEMS.map((item) => (
                                    <label
                                        key={item.id}
                                        style={{
                                            display: 'flex',
                                            alignItems: 'center',
                                            gap: '8px',
                                            fontSize: '13px',
                                            cursor: 'pointer',
                                        }}
                                    >
                                        <input
                                            type="checkbox"
                                            style={{ width: 'auto' }}
                                            checked={!form.data.hidden_nav_items.includes(item.id)}
                                            onChange={() => toggleArrayValue('hidden_nav_items', item.id)}
                                        />
                                        {item.label}
                                    </label>
                                ))}
                            </div>
                        </div>
                    </div>
                    <div className="modal-footer">
                        <button className="btn" onClick={closeModal}>
                            Cancel
                        </button>
                        <button
                            className="btn primary"
                            onClick={saveUser}
                            disabled={form.processing}
                        >
                            Save User
                        </button>
                    </div>
                </div>
            </div>
            </ModalPortal>
        </>
    );
}
