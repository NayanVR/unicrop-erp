<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\LabBatch;
use App\Models\LabParameter;
use App\Models\LabTest;
use App\Models\LabTestResult;
use App\Models\User;
use App\Services\CurrentCompany;
use App\Services\LabTesting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;

/**
 * The certificate of analysis we hand to a customer.
 *
 * This is the one document in the module that leaves the company with our
 * name on it, so it carries only what our own bench found. A supplier's
 * certificate and an outside laboratory's report are both on file and both
 * visible inside, but neither is ours to certify.
 */
class LabCoaController extends Controller
{
    public static function canIssue(?User $user): bool
    {
        return (bool) $user?->can('lab.coa');
    }

    /**
     * Why this batch cannot be certified, or null when it can.
     *
     * Kept as one method so the screen and the download agree: a button that
     * offers a certificate the download then refuses is worse than no button.
     */
    public static function refusal(LabBatch $batch): ?string
    {
        $test = self::certifiableTest($batch);

        if ($test === null) {
            return 'Nothing has been tested on our own bench yet, so there is nothing to certify. '
                .'A supplier\'s certificate is their word, not ours.';
        }

        if ($test->verdict === LabTest::FAIL) {
            return 'Our own test on this batch failed. A certificate saying otherwise would not be true, '
                .'so it is not offered. Retest the batch, or issue nothing.';
        }

        if ($test->verdict !== LabTest::PASS) {
            return 'Our test on this batch has no judged readings, so there is nothing to certify yet.';
        }

        return null;
    }

    /** The most recent finished test of our own. */
    public static function certifiableTest(LabBatch $batch): ?LabTest
    {
        $batch->loadMissing('tests.results');

        return $batch->tests
            ->where('origin', LabTest::IN_HOUSE)
            ->where('status', 'completed')
            ->sortByDesc('id')
            ->first();
    }

    public function download(Request $request, LabBatch $batch, LabTesting $testing): HttpResponse|RedirectResponse
    {
        abort_unless(self::canIssue($request->user()), 403);

        $refusal = self::refusal($batch);

        if ($refusal !== null) {
            return redirect()->back()->with('error', $refusal);
        }

        $test = self::certifiableTest($batch);
        $test->loadMissing('results', 'testedBy');

        $data = $request->validate([
            // Who it is being issued to, printed on the certificate.
            'for' => ['nullable', 'string', 'max:160'],
        ]);

        // The method each parameter is measured by, which lives on the master
        // and not on the result. Gone from the master means it simply does not
        // print; the reading itself is already written down on the result.
        $methods = LabParameter::query()
            ->whereIn('id', $test->results->pluck('lab_parameter_id')->filter())
            ->pluck('method', 'id');

        $pdf = Pdf::loadView('pdf.coa', [
            'settings'  => $this->settings(),
            'logo'      => $this->logo(),
            'batch'     => $batch,
            'test'      => $test,
            'rows'      => $test->results->map(fn (LabTestResult $r) => [
                'parameter'     => $r->parameter_name,
                'specification' => $this->specification($r),
                'method'        => $methods[$r->lab_parameter_id] ?? null,
                'result'        => $r->reading(),
                'verdict'       => $r->verdict,
            ])->values(),
            'number'    => $this->number($batch),
            'for'       => trim($data['for'] ?? ''),
            'issuedOn'  => now()->format('d M Y'),
            'analysedOn' => $test->completed_at?->format('d M Y'),
            'analyst'   => $test->testedBy?->name,
        ])->setPaper('a4');

        return $pdf->download('COA-'.str($batch->batch_number)->slug().'-'.now()->format('Y-m-d').'.pdf');
    }

    /** "68 – 72 %", "min 98 %", "Not specified". */
    private function specification(LabTestResult $result): string
    {
        $trim = fn ($v) => $v === null ? null : rtrim(rtrim((string) (float) $v, '0'), '.');

        $min = $trim($result->min_value);
        $max = $trim($result->max_value);
        $unit = $result->unit ? ' '.$result->unit : '';

        return match (true) {
            $min !== null && $max !== null => $min.' – '.$max.$unit,
            $min !== null                  => 'min '.$min.$unit,
            $max !== null                  => 'max '.$max.$unit,
            default                        => 'Not specified',
        };
    }

    /**
     * A reference somebody can quote back at us.
     *
     * Derived from the batch and the day rather than kept in a counter: two
     * certificates for the same batch on the same day are the same document,
     * and that is what a reissue is.
     */
    private function number(LabBatch $batch): string
    {
        return 'COA/'.str($batch->batch_number)->upper()->replace(' ', '')->value()
            .'/'.now()->format('dmy');
    }

    /**
     * The letterhead, shared with the price list so the two documents look
     * like they came from the same company — because they did.
     *
     * @return array<string, string>
     */
    private function settings(): array
    {
        $out = ['company' => app(CurrentCompany::class)->model()?->name ?? config('app.name')];

        foreach ([
            'price_list_email'   => 'sales@unicropbiochem.com',
            'price_list_phone'   => '+91- 9904746467, 9574866222',
            'price_list_plants'  => '',
            'price_list_website' => 'www.unicropbiochem.com',
            'price_list_tagline' => 'Leading Innovative Pesticide & Bio Fertilizer Company',
        ] as $key => $default) {
            $out[$key] = (string) AppSetting::get($key, $default);
        }

        return $out;
    }

    private function logo(): ?string
    {
        foreach (['ubc-logo.png', 'icon-512.png'] as $file) {
            $path = public_path($file);

            if (is_file($path)) {
                return 'data:image/png;base64,'.base64_encode((string) file_get_contents($path));
            }
        }

        return null;
    }
}
