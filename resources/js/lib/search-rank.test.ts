import { describe, expect, it } from 'vitest';
import { matchScore, rankBySearch } from './search-rank';

/** Rank a plain list of names by one query. */
const order = (names: string[], query: string) => rankBySearch(names, query, (n) => [n]);

describe('search ranking', () => {
    it('puts the exact name first, then the ones starting with it', () => {
        const products = [
            'Unicorp Gold', 'Uni Enzyme', 'Unik Gold', 'Unik', 'Ultra Gold',
            'Uni Flower', 'Unik Enzyme Plus', 'Unimol', 'Josh',
        ];

        expect(order(products, 'unik')).toEqual([
            'Unik',              // exact
            'Unik Gold',         // starts with it, shorter
            'Unik Enzyme Plus',  // starts with it, longer
            'Uni Enzyme',        // one letter off
            'Uni Flower',
        ]);
    });

    it('prefers the shorter name when two sit in the same tier', () => {
        expect(order(['Unik Enzyme Plus', 'Unik Gold'], 'unik')[0]).toBe('Unik Gold');
    });

    it('lets an exact match beat a shorter name that merely starts with it', () => {
        expect(order(['Ribo', 'Ribophyll'], 'ribophyll')[0]).toBe('Ribophyll');
    });

    it('prefers a word that starts with the query over a hit inside a word', () => {
        expect(order(['Maunikx', 'Super Unik Blend'], 'unik')[0]).toBe('Super Unik Blend');
    });

    it('treats the name before a bracket as the real name', () => {
        expect(matchScore('Atonic (Sodium O-Nitro Phenolate)', 'atonic')).toBeGreaterThan(
            matchScore('Atonic Plus Gold', 'atonic')!,
        );
    });

    it('still finds a typo, but ranks it below the real match', () => {
        expect(order(['Amono Gold', 'Amino Gold'], 'amino')[0]).toBe('Amino Gold');
        expect(matchScore('Atonic', 'atonik')).not.toBeNull();
    });

    it('does not let a short query match everything', () => {
        expect(matchScore('Josh', 'uni')).toBeNull();
    });

    it('ignores case and punctuation', () => {
        expect(matchScore('UNIK', 'unik')).toBe(matchScore('unik', 'UNIK'));
        expect(matchScore('19:19:19', '191919')).not.toBeNull();
    });

    it('finds the words in any order, below a straight match', () => {
        expect(matchScore('Amino Gold', 'gold amino')).not.toBeNull();
        expect(matchScore('Amino Gold', 'amino gold')).toBeGreaterThan(
            matchScore('Amino Super Gold', 'amino gold')!,
        );
        expect(matchScore('Amino Gold', 'amino silver')).toBeNull();
    });

    it('leaves the list alone when nothing is typed', () => {
        expect(order(['b', 'a', 'c'], '')).toEqual(['b', 'a', 'c']);
        expect(order(['b', 'a', 'c'], '   ')).toEqual(['b', 'a', 'c']);
    });

    it('returns nothing when nothing matches', () => {
        expect(order(['Unik', 'Josh'], 'zzzz')).toEqual([]);
    });

    it('ranks a hit on the first field above the same hit on a later one', () => {
        const rows = [
            { name: 'Spiral', notes: 'contains unik extract' },
            { name: 'Unik', notes: '' },
        ];

        expect(rankBySearch(rows, 'unik', (r) => [r.name, r.notes])[0].name).toBe('Unik');
    });
});
