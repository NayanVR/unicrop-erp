<?php

namespace App\Http\Controllers;

use App\Models\LabParameter;
use App\Models\User;
use App\Services\LabNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The master list of what the lab can measure.
 *
 * Everything else in the module leans on this: a specification is a set of
 * limits on these, and a result is a reading of one. Kept deliberately small —
 * a name, a unit and the method used — because a parameter that means two
 * different things on two different reports is worse than none.
 */
class LabParameterController extends Controller
{
    public static function canView(?User $user): bool
    {
        return (bool) $user?->can('lab.view') || self::canManage($user);
    }

    public static function canManage(?User $user): bool
    {
        return (bool) $user?->can('lab.manage');
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless(self::canView($user), 403);

        $parameters = LabParameter::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return Inertia::render('erp/lab/parameters', [
            'pageTitle'  => 'Test Parameters',
            'labTabs'    => LabNavigation::tabsFor($user),
            'labTab'     => 'parameters',
            'parameters' => $parameters,
            'inUse'      => $this->usageCounts(),
            'canManage'  => self::canManage($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $parameter = LabParameter::create($this->validated($request));

        return redirect()->back()->with('success', "\"{$parameter->name}\" added.");
    }

    public function update(Request $request, LabParameter $parameter): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $parameter->update($this->validated($request, $parameter));

        return redirect()->back()->with('success', "\"{$parameter->name}\" updated.");
    }

    /**
     * Deleting is allowed, and the specifications and results that mention it
     * keep working: each one wrote the parameter's name down at the time, so
     * an old report still reads properly afterwards.
     */
    public function destroy(Request $request, LabParameter $parameter): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $name = $parameter->name;
        $parameter->delete();

        return redirect()->back()->with('success', "\"{$name}\" removed. Reports that used it keep its name.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?LabParameter $parameter = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('lab_parameters', 'name')
                    ->where('company_id', $parameter?->company_id ?? app(\App\Services\CurrentCompany::class)->id())
                    ->ignore($parameter?->id),
            ],
            'unit'       => ['nullable', 'string', 'max:50'],
            'method'     => ['nullable', 'string', 'max:255'],
            'notes'      => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active'  => ['boolean'],
            // Which parameter is the measured strength that the recipes dose
            // from. Marked, not guessed from the name.
            'updates_potency' => ['boolean'],
        ], [
            'name.unique' => 'There is already a parameter by that name.',
        ]);
    }

    /**
     * How many specifications mention each parameter, so nobody deletes one
     * without being told what it is attached to.
     *
     * @return array<int, int>
     */
    private function usageCounts(): array
    {
        return \App\Models\LabSpecLimit::query()
            ->whereNotNull('lab_parameter_id')
            ->selectRaw('lab_parameter_id, count(*) as uses')
            ->groupBy('lab_parameter_id')
            ->pluck('uses', 'lab_parameter_id')
            ->all();
    }
}
