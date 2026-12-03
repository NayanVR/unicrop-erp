// Ranking for the search boxes. Filtering alone is not enough: typing
// "unik" has to put "Unik" at the top, then the names that begin with it,
// then the ones that merely contain it, and only then the near-misses.
//
// Pair with fuzzyMatch() from similar-name.ts, which decides *whether*
// something matches; this decides *how well*.

import { levenshtein } from './similar-name';

/** Everything that is not a letter or a digit is noise for matching. */
const normalize = (s: string) => s.toLowerCase().replace(/[^a-z0-9]/g, '');

/** "Atonic (Sodium O-Nitro Phenolate)" -> "atonic" */
const baseName = (s: string) => normalize(s.toLowerCase().split(/[({[\-–—,/]/)[0]);

const words = (s: string) => s.toLowerCase().split(/[\s,/()[\]{}\-–—_]+/).filter(Boolean);

/** Tiers, far enough apart that a longer name can never jump a tier. */
const EXACT = 1000;
const EXACT_BASE = 900;
const STARTS_WITH = 800;
const WORD_STARTS = 700;
const CONTAINS = 600;
const LOOSE_CONTAINS = 500;
const ALL_WORDS = 450;
const FUZZY = 400;

/**
 * How well `text` answers `query`, or null when it does not answer it at all.
 * Bigger is better. An empty query matches everything equally.
 */
export function matchScore(text: string | null | undefined, query: string): number | null {
    const raw = (text ?? '').trim();
    const q = query.trim();

    if (q === '') return 0;
    if (raw === '') return null;

    const lower = raw.toLowerCase();
    const ql = q.toLowerCase();
    const nt = normalize(raw);
    const nq = normalize(q);

    if (!nq) return null;

    // Shorter matches are the more specific ones: "Unik" beats "Unik Gold"
    // when both sit in the same tier. Never enough to cross a tier.
    const brevity = Math.max(0, 99 - nt.length);

    if (nt === nq) return EXACT + brevity;
    if (baseName(raw) === nq) return EXACT_BASE + brevity;
    if (lower.startsWith(ql) || nt.startsWith(nq)) return STARTS_WITH + brevity;
    if (words(raw).some((w) => normalize(w).startsWith(nq))) return WORD_STARTS + brevity;
    if (lower.includes(ql)) return CONTAINS + brevity;
    if (nt.includes(nq)) return LOOSE_CONTAINS + brevity;

    // Every word of the query is in there somewhere, just not together:
    // "gold amino" still finds "Amino Gold".
    const queryWords = words(q);
    if (queryWords.length > 1 && queryWords.every((qw) => nt.includes(normalize(qw)))) {
        return ALL_WORDS + brevity;
    }

    // Below here it is a guess at a typo, so keep it tight: a short query
    // would otherwise match half the list.
    if (nq.length < 4) return null;

    const budget = Math.max(1, Math.floor(nq.length * 0.2));

    const whole = levenshtein(nt, nq);
    if (whole <= budget) return FUZZY + brevity - whole * 10;

    // One wrong word should still find the row.
    let best: number | null = null;
    for (const word of words(raw)) {
        const nw = normalize(word);
        if (nw.length < 3) continue;

        const distance = levenshtein(nw, nq);
        if (distance <= budget) {
            const score = FUZZY + brevity - distance * 10 - 5;
            if (best === null || score > best) best = score;
        }
    }

    return best;
}

/**
 * The best score across several fields — a row is as relevant as its
 * strongest field. Put the field people actually search by first; ties
 * between fields are broken in that order.
 */
export function bestScore(fields: (string | null | undefined)[], query: string): number | null {
    let best: number | null = null;

    fields.forEach((field, i) => {
        const score = matchScore(field, query);
        if (score === null) return;

        // A hit on a later field is worth slightly less than the same hit on
        // the name, so searching "unik" prefers the product called Unik over
        // one whose *notes* mention it.
        const adjusted = score - i;
        if (best === null || adjusted > best) best = adjusted;
    });

    return best;
}

/**
 * Filter a list to what matches, best first. With an empty query the list
 * comes back untouched, so a page keeps whatever order it chose.
 */
export function rankBySearch<T>(
    items: T[],
    query: string,
    fieldsOf: (item: T) => (string | null | undefined)[],
): T[] {
    if (query.trim() === '') return items;

    return items
        .map((item, index) => ({ item, index, score: bestScore(fieldsOf(item), query) }))
        .filter((row): row is { item: T; index: number; score: number } => row.score !== null)
        .sort((a, b) => b.score - a.score || a.index - b.index)
        .map((row) => row.item);
}
