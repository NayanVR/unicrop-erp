@php
    /**
     * Certificate of Analysis.
     *
     * Same letterhead as the price list, because both go to the same customers
     * and should look like they came from the same company.
     */
    $green  = '#1b7a4b';
    $teal   = '#0f6e63';
    $orange = '#f6b26b';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Certificate of Analysis — {{ $batch->batch_number }}</title>
    <style>
        @page { margin: 14mm 12mm 16mm 12mm; }

        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; margin: 0; }
        table { border-collapse: collapse; }

        .sheet-head { width: 100%; margin-bottom: 10px; }
        .sheet-head td { vertical-align: top; border: none; padding: 0; }
        .sheet-head .mark { width: 54px; height: 54px; }
        .sheet-head .name { font-size: 17px; font-weight: bold; color: {{ $green }}; line-height: 1.15; }
        .sheet-head .tagline { font-size: 8px; color: {{ $teal }}; }
        .sheet-head .rule { border-left: 2px solid {{ $teal }}; padding-left: 10px; }
        .sheet-head .line { font-size: 8.5px; color: #374151; line-height: 1.5; }
        .sheet-head .line b { color: {{ $teal }}; }

        .band { border-top: 2px solid {{ $orange }}; border-bottom: 2px solid {{ $orange }}; margin: 4px 0 14px 0; }
        .title {
            text-align: center; font-size: 17px; font-weight: bold; color: {{ $teal }};
            text-transform: uppercase; letter-spacing: 1.5px; padding: 7px 0;
        }

        table.facts { width: 100%; margin-bottom: 14px; }
        table.facts td { border: 1px solid #d1d5db; padding: 5px 8px; font-size: 9.5px; }
        table.facts td.k { background: #f3f4f6; font-weight: bold; color: {{ $teal }}; width: 21%; }

        table.results { width: 100%; }
        table.results th {
            background: {{ $orange }}; color: #1f2937; font-size: 9.5px;
            padding: 6px 8px; border: 1px solid #c9873f; text-align: left;
        }
        table.results td { border: 1px solid #d1d5db; padding: 6px 8px; font-size: 9.5px; }
        table.results td.num { text-align: right; }
        table.results tr:nth-child(even) td { background: #fafafa; }

        .conforms {
            margin-top: 14px; padding: 9px 12px; font-size: 11px; font-weight: bold;
            color: {{ $green }}; background: #ecfdf5; border: 1px solid {{ $green }};
        }

        .remarks { margin-top: 12px; font-size: 9px; color: #374151; line-height: 1.6; }

        table.sign { width: 100%; margin-top: 34px; }
        table.sign td { border: none; font-size: 9px; color: #374151; vertical-align: bottom; }
        table.sign .rule { border-top: 1px solid #6b7280; padding-top: 4px; width: 46%; }

        .foot {
            position: fixed; bottom: -9mm; left: 0; right: 0;
            text-align: center; font-size: 7.5px; color: #6b7280;
        }
    </style>
</head>
<body>

<table class="sheet-head">
    <tr>
        @if ($logo)
            <td style="width: 62px;"><img class="mark" src="{{ $logo }}" alt=""></td>
        @endif
        <td style="width: 210px;">
            <div class="name">{{ $settings['company'] }}</div>
            @if ($settings['price_list_tagline'] !== '')
                <div class="tagline">{{ $settings['price_list_tagline'] }}</div>
            @endif
        </td>
        <td class="rule">
            <div class="line">
                @if ($settings['price_list_email'] !== '')
                    <b>✉</b> {{ $settings['price_list_email'] }}
                @endif
                @if ($settings['price_list_phone'] !== '')
                    &nbsp;&nbsp;<b>☎</b> {{ $settings['price_list_phone'] }}
                @endif
                @if ($settings['price_list_website'] !== '')
                    &nbsp;&nbsp;<b>⌂</b> {{ $settings['price_list_website'] }}
                @endif
                @if ($settings['price_list_plants'] !== '')
                    <br>{!! nl2br(e($settings['price_list_plants'])) !!}
                @endif
            </div>
        </td>
    </tr>
</table>

<div class="band">
    <div class="title">Certificate of Analysis</div>
</div>

<table class="facts">
    <tr>
        <td class="k">Product</td>
        <td><strong>{{ $batch->subject_name }}</strong></td>
        <td class="k">Certificate No.</td>
        <td>{{ $number }}</td>
    </tr>
    <tr>
        <td class="k">Batch No.</td>
        <td><strong>{{ $batch->batch_number }}</strong></td>
        <td class="k">Date of issue</td>
        <td>{{ $issuedOn }}</td>
    </tr>
    <tr>
        <td class="k">Batch size</td>
        <td>
            @if ($batch->quantity !== null)
                {{ rtrim(rtrim(number_format((float) $batch->quantity, 3, '.', ''), '0'), '.') }} {{ $batch->unit }}
            @else
                —
            @endif
        </td>
        <td class="k">Date of analysis</td>
        <td>{{ $analysedOn ?? '—' }}</td>
    </tr>
    <tr>
        <td class="k">Date of manufacture</td>
        <td>{{ $batch->manufactured_on?->format('d M Y') ?? '—' }}</td>
        <td class="k">Use before</td>
        <td>{{ $batch->expires_on?->format('d M Y') ?? '—' }}</td>
    </tr>
    @if ($for !== '')
        <tr>
            <td class="k">Issued to</td>
            <td colspan="3"><strong>{{ $for }}</strong></td>
        </tr>
    @endif
</table>

<table class="results">
    <thead>
        <tr>
            <th style="width: 30%;">Parameter</th>
            <th style="width: 24%;">Specification</th>
            <th style="width: 26%;">Method</th>
            <th style="width: 20%;">Result</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>
                <td>{{ $row['parameter'] }}</td>
                <td>{{ $row['specification'] }}</td>
                <td>{{ $row['method'] ?: '—' }}</td>
                <td class="num"><strong>{{ $row['result'] }}</strong></td>
            </tr>
        @empty
            <tr><td colspan="4">No parameters recorded.</td></tr>
        @endforelse
    </tbody>
</table>

<div class="conforms">
    The above batch conforms to the specification.
</div>

<div class="remarks">
    @if ($test->remarks)
        <strong>Remarks:</strong> {{ $test->remarks }}<br>
    @endif
    Analysed in our own laboratory. The results above relate only to the batch stated on this
    certificate.
</div>

<table class="sign">
    <tr>
        <td class="rule">
            @if ($analyst)
                <strong>{{ $analyst }}</strong><br>
            @endif
            Analysed by
        </td>
        <td style="width: 8%;"></td>
        <td class="rule">
            For {{ $settings['company'] }}<br>
            Authorised Signatory — Quality Control
        </td>
    </tr>
</table>

<div class="foot">
    {{ $number }} · This is a computer-generated certificate.
</div>

</body>
</html>
