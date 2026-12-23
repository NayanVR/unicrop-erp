import { Link } from '@inertiajs/react';

export type LabTab = { id: string; label: string; href: string };

/**
 * The laboratory's four pages, behind one entry in the sidebar.
 *
 * The lab is one place to the people who work in it, and four lines in a list
 * that is already long is not how it should announce itself. The tabs the
 * server sends are only the ones this person may open, so none of them leads
 * to a refusal.
 */
export default function LabTabs({ tabs, current }: { tabs: LabTab[]; current: string }) {
    if (tabs.length < 2) {
        return null;
    }

    return (
        <nav className="section-tabs" aria-label="Laboratory">
            {tabs.map((tab) => (
                <Link
                    key={tab.id}
                    href={tab.href}
                    className={`section-tab${tab.id === current ? ' active' : ''}`}
                    aria-current={tab.id === current ? 'page' : undefined}
                    // Each page is its own request; keeping the scroll makes
                    // the tab strip appear to stay put as they move.
                    preserveScroll
                >
                    {tab.label}
                </Link>
            ))}

            {/* Carries the rail on to the edge of the page. */}
            <span className="section-tabs-rail" aria-hidden="true" />
        </nav>
    );
}
