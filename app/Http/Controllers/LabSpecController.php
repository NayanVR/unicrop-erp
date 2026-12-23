<?php

namespace App\Http\Controllers;

use App\Models\FinishedGood;
use App\Models\LabParameter;
use App\Models\LabSpec;
use App\Models\LabSpecLimit;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\LabNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What each material or product must come out at.
 *
 * A specification is never edited into a different one. Changing the limits
 * raises a new version and retires the old, because a batch released last year
 * was judged against what the specification said then, and that has to stay
 * readable. Rewriting it in place would quietly restate history.
 */
class LabSpecController extends Controller
{
    /** @var array<string, class-string> */
    public const SUBJECTS = [
        'material'      => RawMaterial::class,
        'finished_good' => FinishedGood::class,
    ];

    /** @var array<string, string> */
    public const SUBJECT_LABELS = [
        'material'      => 'Material',
        'finished_good' => 'Finished Good',
    ];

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

        $specs = LabSpec::query()
            ->with(['limits', 'createdBy:id,name'])
            ->orderBy('subject_name')
            ->orderByDesc('version')
            ->get()
            ->map(fn (LabSpec $spec) => [
                'id'           => $spec->id,
                'subject_type' => $this->subjectKey($spec->subject_type),
                'subject_id'   => $spec->subject_id,
                'subject_name' => $spec->subject_name,
                'name'         => $spec->name,
                'version'      => $spec->version,
                'is_active'    => $spec->is_active,
                'notes'        => $spec->notes,
                'created_by'   => $spec->createdBy?->name,
                'created_at'   => $spec->created_at?->toDateString(),
                'limits'       => $spec->limits->map(fn (LabSpecLimit $limit) => [
                    'id'               => $limit->id,
                    'lab_parameter_id' => $limit->lab_parameter_id,
                    'parameter_name'   => $limit->parameter_name,
                    'unit'             => $limit->unit,
                    'min_value'        => $limit->min_value === null ? null : (float) $limit->min_value,
                    'max_value'        => $limit->max_value === null ? null : (float) $limit->max_value,
                    'target_value'     => $limit->target_value === null ? null : (float) $limit->target_value,
                    'is_critical'      => $limit->is_critical,
                    'range'            => $limit->range(),
                ])->values(),
            ]);

        return Inertia::render('erp/lab/specs', [
            'pageTitle'     => 'Specifications',
            'labTabs'       => LabNavigation::tabsFor($user),
            'labTab'        => 'specs',
            'specs'         => $specs,
            'parameters'    => LabParameter::query()
                ->where('is_active', true)
                ->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'unit']),
            'subjects'      => $this->subjectOptions(),
            'subjectLabels' => self::SUBJECT_LABELS,
            'canManage'     => self::canManage($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $data = $this->validated($request);

        $spec = DB::transaction(function () use ($data, $request) {
            $class = self::SUBJECTS[$data['subject_type']];

            // The next version for this subject, so numbering never repeats
            // even after an old specification has been retired.
            $version = 1 + (int) LabSpec::query()
                ->where('subject_type', $class)
                ->where('subject_id', $data['subject_id'])
                ->max('version');

            // Only one specification stands at a time.
            LabSpec::query()
                ->where('subject_type', $class)
                ->where('subject_id', $data['subject_id'])
                ->update(['is_active' => false]);

            $spec = LabSpec::create([
                'subject_type' => $class,
                'subject_id'   => $data['subject_id'],
                'subject_name' => $this->subjectName($class, $data['subject_id']),
                'name'         => $data['name'] ?? null,
                'version'      => $version,
                'is_active'    => true,
                'notes'        => $data['notes'] ?? null,
                'created_by'   => $request->user()->id,
            ]);

            $this->writeLimits($spec, $data['limits']);

            return $spec;
        });

        return redirect()->back()->with(
            'success',
            "Specification for {$spec->subject_name} saved as version {$spec->version}."
        );
    }

    /**
     * Revising a specification creates the next version rather than changing
     * this one, for the reason given at the top of this file.
     */
    public function update(Request $request, LabSpec $spec): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $request->merge([
            'subject_type' => $this->subjectKey($spec->subject_type),
            'subject_id'   => $spec->subject_id,
        ]);

        return $this->store($request);
    }

    /**
     * Put an older version back in charge, for when a revision turns out to
     * have been wrong.
     */
    public function activate(Request $request, LabSpec $spec): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        DB::transaction(function () use ($spec) {
            LabSpec::query()
                ->where('subject_type', $spec->subject_type)
                ->where('subject_id', $spec->subject_id)
                ->update(['is_active' => false]);

            $spec->update(['is_active' => true]);
        });

        return redirect()->back()->with(
            'success',
            "Version {$spec->version} is now the standing specification for {$spec->subject_name}."
        );
    }

    public function destroy(Request $request, LabSpec $spec): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        // Tests record the limits they were judged against on the result
        // itself, so removing the specification cannot change an old verdict.
        $label = $spec->subject_name.' v'.$spec->version;
        $spec->delete();

        return redirect()->back()->with('success', "{$label} removed.");
    }

    /**
     * @param  array<int, array<string, mixed>>  $limits
     */
    private function writeLimits(LabSpec $spec, array $limits): void
    {
        foreach (array_values($limits) as $index => $limit) {
            // A row may name a parameter from the master list, or type one in
            // that is not on it; validation allows either, so neither key is
            // guaranteed to be present.
            $parameterId = $limit['lab_parameter_id'] ?? null;
            $parameter = $parameterId ? LabParameter::find($parameterId) : null;

            $spec->limits()->create([
                'lab_parameter_id' => $parameter?->id,
                // Written down now, so the line still reads if the parameter
                // is later deleted.
                'parameter_name'   => $parameter?->name ?? ($limit['parameter_name'] ?? ''),
                'unit'             => $limit['unit'] ?? $parameter?->unit,
                'min_value'        => $limit['min_value'] ?? null,
                'max_value'        => $limit['max_value'] ?? null,
                'target_value'     => $limit['target_value'] ?? null,
                'is_critical'      => (bool) ($limit['is_critical'] ?? false),
                'sort_order'       => $index,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'subject_type'             => ['required', Rule::in(array_keys(self::SUBJECTS))],
            'subject_id'               => ['required', 'integer'],
            'name'                     => ['nullable', 'string', 'max:255'],
            'notes'                    => ['nullable', 'string', 'max:2000'],
            'limits'                   => ['required', 'array', 'min:1'],
            'limits.*.lab_parameter_id' => ['nullable', 'integer', 'exists:lab_parameters,id'],
            'limits.*.parameter_name'  => ['required_without:limits.*.lab_parameter_id', 'nullable', 'string', 'max:255'],
            'limits.*.unit'            => ['nullable', 'string', 'max:50'],
            'limits.*.min_value'       => ['nullable', 'numeric'],
            'limits.*.max_value'       => ['nullable', 'numeric'],
            'limits.*.target_value'    => ['nullable', 'numeric'],
            'limits.*.is_critical'     => ['boolean'],
        ], [
            'limits.required' => 'A specification needs at least one parameter.',
        ]);

        // A range that cannot be met is a typo, and is worth catching here
        // rather than failing every batch that is measured against it.
        foreach ($data['limits'] as $index => $limit) {
            $min = $limit['min_value'] ?? null;
            $max = $limit['max_value'] ?? null;

            if ($min !== null && $max !== null && (float) $min > (float) $max) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "limits.{$index}.min_value" => 'The minimum cannot be above the maximum.',
                ]);
            }
        }

        $class = self::SUBJECTS[$data['subject_type']];

        abort_unless($class::query()->whereKey($data['subject_id'])->exists(), 422);

        return $data;
    }

    private function subjectName(string $class, int $id): string
    {
        $row = $class::query()->whereKey($id)->first();

        return (string) ($row?->display_name ?? $row?->name ?? 'Unknown');
    }

    /** The short key a screen uses, from the class a row stores. */
    private function subjectKey(?string $class): ?string
    {
        return array_search($class, self::SUBJECTS, true) ?: null;
    }

    /**
     * @return array<string, array<int, array{value: int, label: string}>>
     */
    private function subjectOptions(): array
    {
        return [
            'material' => RawMaterial::query()
                // display_name reads the company's own name for the material;
                // loaded up front so the list is one query, not one per row.
                ->with('companyNames')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (RawMaterial $m) => ['value' => $m->id, 'label' => $m->display_name ?? $m->name])
                ->values()
                ->all(),
            'finished_good' => FinishedGood::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (FinishedGood $g) => ['value' => $g->id, 'label' => $g->name])
                ->values()
                ->all(),
        ];
    }
}
