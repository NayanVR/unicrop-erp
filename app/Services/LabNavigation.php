<?php

namespace App\Services;

use App\Models\User;

/**
 * The laboratory's own tabs.
 *
 * Four pages behind one entry in the sidebar: the lab is one place to the
 * people who work in it, and four lines in a list that is already long is not
 * how it should announce itself.
 *
 * Built in one place so every page in the set offers the same tabs, and shows
 * only the ones the person looking may actually open — a tab that leads to a
 * 403 is worse than no tab.
 *
 * @phpstan-type Tab array{id: string, label: string, href: string}
 */
class LabNavigation
{
    /**
     * @return array<int, array{id: string, label: string, href: string}>
     */
    public static function tabsFor(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $tabs = [];

        if ($user->can('lab.view') || $user->can('lab.manage')) {
            $tabs[] = ['id' => 'batches', 'label' => 'Batches', 'href' => route('lab.batches.index')];
            $tabs[] = ['id' => 'parameters', 'label' => 'Test Parameters', 'href' => route('lab.parameters.index')];
            $tabs[] = ['id' => 'specs', 'label' => 'Specifications', 'href' => route('lab.specs.index')];
        }

        // R&D is its own authority: somebody may run the lab without running
        // experiments, and the other way round.
        if ($user->can('rnd.manage')) {
            $tabs[] = ['id' => 'trials', 'label' => 'R&D Trials', 'href' => route('rnd.trials.index')];
        }

        return $tabs;
    }

    /** Where the Laboratory entry in the sidebar should land this person. */
    public static function homeFor(?User $user): ?string
    {
        return self::tabsFor($user)[0]['href'] ?? null;
    }
}
