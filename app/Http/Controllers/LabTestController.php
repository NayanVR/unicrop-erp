<?php

namespace App\Http\Controllers;

use App\Models\LabBatch;
use App\Models\LabSample;
use App\Models\LabTest;
use App\Services\LabTesting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Drawing a sample, opening a test on it, and writing down what was found.
 *
 * The verdict is not typed in. It comes from the readings against the limits
 * the specification had when the test was opened, so nobody has to decide
 * under pressure whether 72.4 against a maximum of 72 is close enough.
 */
class LabTestController extends Controller
{
    private function authorise(Request $request): void
    {
        abort_unless(LabBatchController::canManage($request->user()), 403);
    }

    /** Draw a sample from a batch. */
    public function storeSample(Request $request, LabBatch $batch): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'sample_code' => ['nullable', 'string', 'max:100'],
            'purpose'     => ['required', Rule::in(array_keys(LabSample::PURPOSES))],
            'quantity'    => ['nullable', 'numeric', 'min:0'],
            'unit'        => ['nullable', 'string', 'max:20'],
            'location'    => ['nullable', 'string', 'max:255'],
            'notes'       => ['nullable', 'string', 'max:2000'],
        ]);

        $sample = $batch->samples()->create([
            'sample_code' => ($data['sample_code'] ?? '') ?: $this->nextSampleCode($batch),
            'purpose'     => $data['purpose'],
            'quantity'    => $data['quantity'] ?? null,
            'unit'        => $data['unit'] ?? $batch->unit,
            'location'    => $data['location'] ?? null,
            'notes'       => $data['notes'] ?? null,
            'drawn_by'    => $request->user()->id,
            'drawn_at'    => now(),
        ]);

        return redirect()->back()->with('success', "Sample {$sample->sample_code} drawn.");
    }

    public function destroySample(Request $request, LabSample $sample): RedirectResponse
    {
        $this->authorise($request);

        $code = $sample->sample_code;
        $sample->delete();

        return redirect()->back()->with('success', "Sample {$code} removed.");
    }

    /**
     * Open a test, with a line waiting for every parameter the standing
     * specification asks for.
     */
    public function store(Request $request, LabBatch $batch, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'lab_sample_id' => ['nullable', 'integer', 'exists:lab_samples,id'],
            'remarks'       => ['nullable', 'string', 'max:2000'],
        ]);

        $sample = ($data['lab_sample_id'] ?? null)
            ? LabSample::where('lab_batch_id', $batch->id)->find($data['lab_sample_id'])
            : null;

        $test = $testing->open($batch, $sample, array_filter([
            'remarks'   => $data['remarks'] ?? null,
            'tested_by' => $request->user()->id,
        ], fn ($v) => $v !== null));

        if ($test->results->isEmpty()) {
            return redirect()->back()->with(
                'error',
                "There is no standing specification for {$batch->subject_name}, so the test has no "
                .'parameters to fill in. Set one up first, or add readings to the test by hand.',
            )->with('opened_test', $test->id);
        }

        return redirect()->back()->with(
            'success',
            'Test opened with '.$test->results->count().' parameter'
            .($test->results->count() === 1 ? '' : 's').' to fill in.',
        );
    }

    /**
     * Write down the readings and judge them.
     *
     * Saved as a draft while the bench is still working, judged when it says
     * it is finished.
     */
    public function update(Request $request, LabTest $test, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'readings'                 => ['present', 'array'],
            'readings.*.value_number'  => ['nullable', 'numeric'],
            'readings.*.value_text'    => ['nullable', 'string', 'max:255'],
            'remarks'                  => ['nullable', 'string', 'max:2000'],
            'complete'                 => ['boolean'],
        ]);

        if (array_key_exists('remarks', $data)) {
            $test->remarks = $data['remarks'];
        }

        $complete = (bool) ($data['complete'] ?? false);

        $test = $testing->record($test, $data['readings'], $request->user()->id, $complete);

        if (! $complete) {
            return redirect()->back()->with('success', 'Readings saved. The test is still open.');
        }

        $test->loadMissing('results', 'batch');

        $failed = $test->results->where('verdict', LabTest::FAIL);

        $message = match ($test->verdict) {
            LabTest::PASS => "Test passed. Batch {$test->batch?->batch_number} still needs releasing by somebody who may release it.",
            LabTest::FAIL => 'Test failed on '.$failed->pluck('parameter_name')->join(', ')
                .($testing->hasCriticalFailure($test) ? ' — critical.' : '.'),
            default => 'Test saved, but nothing could be judged: no reading had limits to judge it against.',
        };

        if ($test->verdict === LabTest::PASS) {
            $potency = $testing->applyPotency($test);

            if ($potency !== null) {
                $message .= " The material's assay is now {$potency}, so the recipes dose from this.";
            }
        }

        return redirect()->back()->with($test->verdict === LabTest::FAIL ? 'error' : 'success', $message);
    }

    /** Measure something the specification does not ask for. */
    public function addReading(Request $request, LabTest $test, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'parameter' => ['required'],
        ]);

        $result = $testing->addReading($test, $data['parameter']);

        return redirect()->back()->with('success', "Added {$result->parameter_name} to the test.");
    }

    public function destroy(Request $request, LabTest $test): RedirectResponse
    {
        $this->authorise($request);

        $test->delete();

        return redirect()->back()->with('success', 'Test removed.');
    }

    /** B-2412-0007 / 1, / 2 — the batch number with the draw on the end. */
    private function nextSampleCode(LabBatch $batch): string
    {
        return $batch->batch_number.' / '.($batch->samples()->count() + 1);
    }
}
