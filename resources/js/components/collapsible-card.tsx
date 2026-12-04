import type { ReactNode } from 'react';
import { useState } from 'react';

/**
 * A card whose contents stay folded away until someone asks for them.
 *
 * Alert panels list everything they find, and "Out of Stock: 220" filled the
 * screen before anyone could reach the page below it. The count is the part
 * people read; the list is what they open when they want to act on it.
 *
 * Whether a card is open is remembered per browser, so acting on something
 * inside it does not fold it shut again on the reload.
 */
export default function CollapsibleCard({
    id,
    icon,
    title,
    count,
    accent,
    defaultOpen = false,
    headerExtra,
    children,
}: {
    /** Stable key for remembering the open state. */
    id: string;
    icon?: string;
    title: string;
    count?: number;
    accent?: string;
    defaultOpen?: boolean;
    /** Shown on the right of the header; clicking it does not toggle. */
    headerExtra?: ReactNode;
    children: ReactNode;
}) {
    const storageKey = `erp.panel.${id}`;

    const [open, setOpen] = useState(() => {
        // A blocked or cleared store must not stop the card working, and
        // there is no window at all if this is ever rendered on a server.
        try {
            const saved = globalThis.localStorage?.getItem(storageKey);

            return saved === null || saved === undefined ? defaultOpen : saved === '1';
        } catch {
            return defaultOpen;
        }
    });

    const toggle = () => {
        setOpen((wasOpen) => {
            const next = !wasOpen;

            try {
                globalThis.localStorage?.setItem(storageKey, next ? '1' : '0');
            } catch {
                // Not remembering it is survivable.
            }

            return next;
        });
    };

    return (
        <div className="card" style={accent ? { borderLeft: `4px solid ${accent}` } : undefined}>
            <div
                className="card-title"
                style={{ marginBottom: open ? 10 : 0, color: accent, display: 'flex', alignItems: 'center', gap: 8 }}
            >
                <button
                    type="button"
                    onClick={toggle}
                    aria-expanded={open}
                    title={open ? 'Hide the list' : 'Show the list'}
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 8,
                        flex: 1,
                        minWidth: 0,
                        background: 'none',
                        border: 'none',
                        padding: 0,
                        font: 'inherit',
                        color: 'inherit',
                        cursor: 'pointer',
                        textAlign: 'left',
                    }}
                >
                    <span
                        aria-hidden="true"
                        style={{
                            display: 'inline-block',
                            width: 12,
                            transition: 'transform .15s',
                            transform: open ? 'rotate(90deg)' : 'none',
                            opacity: 0.7,
                        }}
                    >
                        ▶
                    </span>
                    {icon && <span>{icon}</span>}
                    <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{title}</span>
                    {count !== undefined && (
                        <span
                            className="ct-badge"
                            style={accent ? { background: accent, color: '#fff' } : undefined}
                        >
                            {count}
                        </span>
                    )}
                </button>

                {headerExtra && (
                    <span onClick={(e) => e.stopPropagation()} style={{ flexShrink: 0 }}>
                        {headerExtra}
                    </span>
                )}
            </div>

            {open && children}
        </div>
    );
}
