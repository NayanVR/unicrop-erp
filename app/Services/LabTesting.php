<?php

namespace App\Services;

use App\Models\LabBatch;
use App\Models\LabParameter;
use App\Models\LabSample;
use App\Models\LabSpec;
use App\Models\LabTest;
use App\Models\LabTestResult;
use App\Models\RawMaterial;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Opening a test, recording what was found, and saying whether it passed.
 *
 * The judging lives here rather than in a controller because three screens
 * reach it — our own bench, an outside laboratory's report, and a supplier's
 * certificate — and a batch released on one rule and rejected on another would
 * be worse than no rule at all.
 */
class LabTesting
{
    /**
     * The specification a batch is judged against: the standing one for
     * whatever the batch is of.
     */
    public function standingSpec(?string $subjectType, ?int $subjectId): ?LabSpec
    {
        if ($subjectType === null || $subjectId === null) {
            return null;
        }

        return LabSpec::query()
            ->with('limits')
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Start a test, with a line ready for every parameter the specification
     * asks for.
     *
     * The limits are copied onto each line as they stand today. Revising the
     * specification afterwards must not change what this batch was judged
     * against.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function open(LabBatch $batch, ?LabSample $sample, array $attributes = []): LabTest
    {
        return DB::transaction(function () use ($batch, $sample, $attributes) {
            $spec = $this->standingSpec($batch->subject_type, $batch->subject_id);

            $test = LabTest::create(array_merge([
                'lab_batch_id'  => $batch->id,
                'lab_sample_id' => $sample?->id,
                'origin'        => LabTest::IN_HOUSE,
                'lab_spec_id'   => $spec?->id,
                'status'        => 'pending',
            ], $attributes));

            foreach ($spec?->limits ?? [] as $index => $limit) {
                $test->results()->create([
                    'lab_parameter_id' => $limit->lab_parameter_id,
                    'parameter_name'   => $limit->parameter_name,
                    'unit'             => $limit->unit,
                    'min_value'        => $limit->min_value,
                    'max_value'        => $limit->max_value,
                    'is_critical'      => $limit->is_critical,
                    'verdict'          => LabTest::NOT_JUDGED,
                    'sort_order'       => $index,
                ]);
            }

            return $test->load('results');
        });
    }

    /**
     * Write down what was found and judge it.
     *
     * Readings are keyed by the result row's id. A row left blank stays
     * unjudged rather than being counted as a pass.
     *
     * @param  array<int, array{value_number?: mixed, value_text?: mixed}>  $readings
     */
    public function record(LabTest $test, array $readings, ?int $userId = null, bool $complete = true): LabTest
    {
        return DB::transaction(function () use ($test, $readings, $userId, $complete) {
            $test->loadMissing('results');

            foreach ($test->results as $result) {
                if (! array_key_exists($result->id, $readings)) {
                    continue;
                }

                $reading = $readings[$result->id];
                $number = $reading['value_number'] ?? null;

                $result->value_number = ($number === '' || $number === null) ? null : (float) $number;
                $result->value_text = trim((string) ($reading['value_text'] ?? '')) ?: null;
                $result->verdict = $result->judge();
                $result->save();
            }

            $test->refresh()->load('results');

            if ($complete) {
                $test->status = 'completed';
                $test->verdict = $this->verdictFor($test->results);
                $test->tested_by ??= $userId;
                $test->completed_at ??= now();
            } else {
                $test->status = 'in_progress';
            }

            $test->save();

            if ($complete) {
                $this->applyPotency($test);
            }

            return $test;
        });
    }

    /**
     * How the test as a whole came out.
     *
     * Any reading outside its limits fails the test — a critical parameter and
     * an ordinary one both do, because a specification that is allowed to be
     * missed is not a specification. Critical is what stops a batch being
     * released at all; the rest can be released on a written decision.
     *
     * A test with nothing judged is not a pass. It says so.
     *
     * @param  Collection<int, LabTestResult>  $results
     */
    public function verdictFor(Collection $results): string
    {
        if ($results->contains(fn (LabTestResult $r) => $r->verdict === LabTest::FAIL)) {
            return LabTest::FAIL;
        }

        if ($results->contains(fn (LabTestResult $r) => $r->verdict === LabTest::PASS)) {
            return LabTest::PASS;
        }

        return LabTest::NOT_JUDGED;
    }

    /** True when a failed parameter was one that fails the batch on its own. */
    public function hasCriticalFailure(LabTest $test): bool
    {
        return $test->results->contains(
            fn (LabTestResult $r) => $r->verdict === LabTest::FAIL && $r->is_critical,
        );
    }

    /**
     * Put the measured strength back on the material, so the recipes dose
     * from what the lab found rather than from what somebody typed in months
     * ago.
     *
     * Only from our own bench, only on a pass, and only for a batch of a raw
     * material: a supplier's claim does not get to change our dosing.
     */
    public function applyPotency(LabTest $test): ?float
    {
        if ($test->origin !== LabTest::IN_HOUSE || $test->verdict !== LabTest::PASS) {
            return null;
        }

        $test->loadMissing('batch', 'results');

        if ($test->batch?->subject_type !== RawMaterial::class || $test->batch->subject_id === null) {
            return null;
        }

        $marked = LabParameter::query()
            ->withoutGlobalScopes()
            ->where('updates_potency', true)
            ->pluck('id')
            ->all();

        if ($marked === []) {
            return null;
        }

        $reading = $test->results
            ->first(fn (LabTestResult $r) => in_array($r->lab_parameter_id, $marked, true)
                && $r->value_number !== null);

        if ($reading === null) {
            return null;
        }

        $potency = (float) $reading->value_number;

        RawMaterial::withoutGlobalScopes()
            ->whereKey($test->batch->subject_id)
            ->update(['potency' => $potency]);

        return $potency;
    }

    /**
     * What the supplier claimed, set beside what we found.
     *
     * This is the whole reason a certificate is kept as a test of its own
     * rather than being typed into the batch: a supplier's COA is a claim
     * about goods they are selling us, and the only way to know what it is
     * worth is to put it next to our own reading of the same drum.
     *
     * One row per parameter the batch has any reading for, in the order the
     * specification lists them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function comparison(LabBatch $batch): array
    {
        $batch->loadMissing('tests.results');

        $completed = $batch->tests->filter(fn (LabTest $t) => $t->status === 'completed');

        if ($completed->isEmpty()) {
            return [];
        }

        $readingFrom = function (string $origin, string $parameter) use ($completed): ?LabTestResult {
            return $completed
                ->filter(fn (LabTest $t) => $t->origin === $origin)
                ->sortByDesc('id')
                ->flatMap(fn (LabTest $t) => $t->results)
                ->first(fn (LabTestResult $r) => $r->parameter_name === $parameter
                    && ($r->value_number !== null || $r->value_text !== null));
        };

        $names = $completed
            ->sortBy('id')
            ->flatMap(fn (LabTest $t) => $t->results->sortBy('sort_order')->pluck('parameter_name'))
            ->unique()
            ->values();

        $rows = [];

        foreach ($names as $parameter) {
            $claimed = $readingFrom(LabTest::VENDOR_COA, $parameter);
            $ours    = $readingFrom(LabTest::IN_HOUSE, $parameter);
            $outside = $readingFrom(LabTest::THIRD_PARTY, $parameter);

            $reference = $ours ?? $outside ?? $claimed;

            $gap = ($claimed?->value_number !== null && $ours?->value_number !== null)
                ? round((float) $ours->value_number - (float) $claimed->value_number, 4)
                : null;

            $rows[] = [
                'parameter'   => $parameter,
                'unit'        => $reference?->unit,
                'min_value'   => $reference?->min_value === null ? null : (float) $reference->min_value,
                'max_value'   => $reference?->max_value === null ? null : (float) $reference->max_value,
                'is_critical' => (bool) $reference?->is_critical,
                'claimed'     => $this->side($claimed),
                'ours'        => $this->side($ours),
                'outside'     => $this->side($outside),
                'gap'         => $gap,
                // The one that matters: they said it was fine and it is not.
                'overstated'  => $claimed?->verdict === LabTest::PASS && $ours?->verdict === LabTest::FAIL,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function side(?LabTestResult $result): ?array
    {
        if ($result === null) {
            return null;
        }

        return [
            'value'   => $result->value_number === null ? $result->value_text : (float) $result->value_number,
            'verdict' => $result->verdict,
        ];
    }

    /**
     * Parameters that are not on the specification but were measured anyway —
     * added to a test by hand.
     */
    public function addReading(LabTest $test, int|string $parameter): LabTestResult
    {
        $known = is_numeric($parameter) ? LabParameter::find((int) $parameter) : null;

        return $test->results()->create([
            'lab_parameter_id' => $known?->id,
            'parameter_name'   => $known?->name ?? trim((string) $parameter),
            'unit'             => $known?->unit,
            'verdict'          => LabTest::NOT_JUDGED,
            'sort_order'       => (int) $test->results()->max('sort_order') + 1,
        ]);
    }
}
