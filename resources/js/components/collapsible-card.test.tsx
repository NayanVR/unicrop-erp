import { renderToString } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import CollapsibleCard from './collapsible-card';

const body = <div>THE-HIDDEN-LIST</div>;

describe('CollapsibleCard', () => {
    it('shows the heading and the count, but not the list', () => {
        const html = renderToString(
            <CollapsibleCard id="t1" icon="🔴" title="Out of Stock" count={220} accent="#dc2626">
                {body}
            </CollapsibleCard>,
        );

        expect(html).toContain('Out of Stock');
        expect(html).toContain('220');
        expect(html).not.toContain('THE-HIDDEN-LIST');
    });

    it('offers the heading as a button that says it is collapsed', () => {
        const html = renderToString(
            <CollapsibleCard id="t2" title="Out of Stock" count={220}>{body}</CollapsibleCard>,
        );

        expect(html).toContain('<button');
        expect(html).toContain('aria-expanded="false"');
    });

    it('opens from the start when the panel needs acting on', () => {
        const html = renderToString(
            <CollapsibleCard id="t3" title="Pending Approval" count={3} defaultOpen>{body}</CollapsibleCard>,
        );

        expect(html).toContain('THE-HIDDEN-LIST');
        expect(html).toContain('aria-expanded="true"');
    });

    it('keeps the header link reachable while the card is shut', () => {
        const html = renderToString(
            <CollapsibleCard
                id="t4"
                title="Low Stock"
                count={0}
                headerExtra={<a href="/inventory">View Inventory</a>}
            >
                {body}
            </CollapsibleCard>,
        );

        expect(html).toContain('View Inventory');
        // A count of zero is still worth showing — it means "all clear".
        expect(html).toContain('>0<');
        expect(html).not.toContain('THE-HIDDEN-LIST');
    });
});
