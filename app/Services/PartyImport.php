<?php

namespace App\Services;

use App\Models\Party;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;

/**
 * Brings a party list in from a spreadsheet.
 *
 * These lists come out of Tally and out of whatever each office keeps, so the
 * columns are matched by what their headings say rather than by position: a
 * file with the columns in a different order, or with "Mobile" where another
 * had "Mobile No", still reads correctly.
 *
 * Nothing already on file is overwritten. A party that is already there has
 * only its empty fields filled in, and its credit terms are never touched —
 * those are somebody's decision, not a spreadsheet's.
 */
class PartyImport
{
    /**
     * What each column may be called. First match wins, so the more specific
     * spellings come first.
     *
     * @var array<string, array<int, string>>
     */
    private const COLUMNS = [
        'name'     => ['party name', 'ledger name', 'customer name', 'party', 'name'],
        'address'  => ['address', 'full address', 'billing address'],
        'group'    => ['group', 'ledger group', 'under'],
        'pincode'  => ['pincode', 'pin code', 'pin', 'postal code', 'zip'],
        'state'    => ['state name', 'state'],
        'contact'  => ['contact person', 'contact name', 'contact'],
        'phone'    => ['phone no', 'phone number', 'phone', 'landline', 'tel'],
        'mobile'   => ['mobile no', 'mobile number', 'mobile', 'cell'],
        'email'    => ['email id', 'e-mail', 'email'],
        'website'  => ['website', 'web site', 'url'],
        'pan'      => ['pan no', 'pan number', 'pan card', 'pan'],
        'gstin'    => ['gstin', 'gst no', 'gst number', 'gst in', 'gst'],
        'regtype'  => ['reg type', 'registration type', 'gst registration type'],
        'city'     => ['city', 'town', 'district'],
    ];

    /** How many rows one file may carry, so a wrong file cannot run away. */
    public const MAX_ROWS = 20000;

    /**
     * Read the file into plain rows, keyed by the names above.
     *
     * @return array{rows: array<int, array<string, string>>, headings: array<int, string>, sheet: string}
     */
    public function read(string $path, ?string $extension = null): array
    {
        $reader = $this->readerFor($path, $extension);
        $reader->setReadDataOnly(true);

        $sheet = $reader->load($path)->getActiveSheet();
        $grid  = $sheet->toArray(null, true, false, false);

        [$headerIndex, $map] = $this->findHeader($grid);

        if ($map === []) {
            return ['rows' => [], 'headings' => [], 'sheet' => $sheet->getTitle()];
        }

        $rows = [];

        foreach (array_slice($grid, $headerIndex + 1) as $line) {
            $row = [];

            foreach ($map as $field => $column) {
                $row[$field] = $this->clean($line[$column] ?? null);
            }

            // A line with no name is a spacer, a total, or the end of the list.
            if (($row['name'] ?? '') === '') {
                continue;
            }

            $rows[] = $row;

            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
        }

        return [
            'rows'     => $rows,
            'headings' => array_keys($map),
            'sheet'    => $sheet->getTitle(),
        ];
    }

    /**
     * Write them in.
     *
     * Two parties are the same party when their names match. A shared GST
     * number is not enough on its own: these lists carry firms that were
     * renamed, so the old name and the new one sit under one GSTIN, and
     * folding them together would lose the name the office still searches by.
     * Both are kept and the overlap is reported — keeping both can be undone,
     * merging cannot.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array<string, mixed>
     */
    public function import(array $rows, ?int $userId = null): array
    {
        $added = 0;
        $filled = 0;
        $unchanged = 0;
        $repeats = 0;
        $sameNameDifferentGst = [];

        // What is already on file, looked up once: 3,000 rows would otherwise
        // be 3,000 queries.
        $existingByName = $this->existing('name');

        // GST numbers already spoken for, and by whom, so an overlap can be
        // reported without being acted on.
        $nameForGst = [];
        $sharedGst = [];

        foreach ($existingByName as $party) {
            $gst = $this->key((string) ($party->gst_no ?? ''));

            if ($gst !== '') {
                $nameForGst[$gst] ??= $party->name;
            }
        }

        // Names this file has already put in, so a repeat inside one file does
        // not become a second party.
        $seenByName = [];

        DB::transaction(function () use (
            $rows, $userId, &$added, &$filled, &$unchanged, &$repeats,
            &$sameNameDifferentGst, &$existingByName, &$seenByName,
            &$nameForGst, &$sharedGst
        ) {
            foreach ($rows as $row) {
                $fields = $this->toParty($row, $userId);
                $nameKey = $this->key($fields['name']);
                $gstKey  = $this->key($fields['gst_no'] ?? '');

                // Two firms that happen to share a name are two parties, so
                // this row must not be folded into the one already written.
                $standsApart = false;

                // The same name twice in one file. If their GST numbers
                // disagree they are two different firms, so both are kept and
                // the pair is reported.
                if (array_key_exists($nameKey, $seenByName)) {
                    $firstGst = $seenByName[$nameKey];

                    if ($gstKey === '' || $firstGst === '' || $gstKey === $firstGst) {
                        $repeats++;

                        continue;
                    }

                    $sameNameDifferentGst[] = $fields['name'];
                    $standsApart = true;
                }

                if ($gstKey !== '') {
                    $heldBy = $nameForGst[$gstKey] ?? null;

                    if ($heldBy !== null && $this->key($heldBy) !== $nameKey) {
                        $sharedGst[] = $heldBy.' / '.$fields['name'];
                    }

                    $nameForGst[$gstKey] ??= $fields['name'];
                }

                $party = $standsApart ? null : ($existingByName[$nameKey] ?? null);

                if ($party) {
                    if ($this->fillBlanks($party, $fields)) {
                        $filled++;
                    } else {
                        $unchanged++;
                    }
                } else {
                    $party = Party::create($fields);
                    $added++;

                    $existingByName[$nameKey] ??= $party;
                }

                $seenByName[$nameKey] ??= $gstKey;
            }
        });

        return [
            'read'      => count($rows),
            'added'     => $added,
            'filled'    => $filled,
            'unchanged' => $unchanged,
            'repeats'   => $repeats,
            'same_name_different_gst' => array_values(array_unique($sameNameDifferentGst)),
            'shared_gst'              => array_values(array_unique($sharedGst)),
        ];
    }

    /**
     * One spreadsheet row as a party.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    public function toParty(array $row, ?int $userId = null): array
    {
        $phones = $this->phones($row);

        return [
            'name'          => mb_substr($row['name'], 0, 255),
            'type'          => $this->type($row['group'] ?? ''),
            'customer_name' => mb_substr($row['contact'] ?? '', 0, 255) ?: null,
            'gst_no'        => $this->gstin($row['gstin'] ?? ''),
            'pan_no'        => $this->pan($row['pan'] ?? ''),
            'phone'         => $phones['phone'],
            'email'         => $this->email($row['email'] ?? ''),
            'address'       => ($row['address'] ?? '') ?: null,
            'city'          => mb_substr($row['city'] ?? '', 0, 100) ?: null,
            'state'         => mb_substr($row['state'] ?? '', 0, 100) ?: null,
            'pincode'       => $this->pincode($row['pincode'] ?? ''),
            'notes'         => $this->notes($row, $phones['spare']),
            'is_active'     => true,
            'created_by'    => $userId,

            // The same starting point as a party added by hand: pays in
            // advance until somebody with the authority says otherwise. A
            // spreadsheet does not get to grant credit.
            'credit_limit'  => 0,
            'credit_policy' => 'block',
        ];
    }

    /**
     * Fill in what is missing on a party that is already on file, and leave
     * everything that is already there alone.
     *
     * @param  array<string, mixed>  $fields
     */
    private function fillBlanks(Party $party, array $fields): bool
    {
        $touched = false;

        foreach ([
            'customer_name', 'gst_no', 'pan_no', 'phone', 'email',
            'address', 'city', 'state', 'pincode',
        ] as $field) {
            $incoming = $fields[$field] ?? null;

            if ($incoming === null || $incoming === '') {
                continue;
            }

            if (trim((string) ($party->{$field} ?? '')) !== '') {
                continue;
            }

            $party->{$field} = $incoming;
            $touched = true;
        }

        if ($touched) {
            $party->save();
        }

        return $touched;
    }

    /**
     * The number to call, and any others to keep as a note.
     *
     * The column is twenty characters, and these lists often hold two numbers
     * in one cell. Rather than cutting one in half, the first goes in the
     * phone field and the rest are written down beside it.
     *
     * @param  array<string, string>  $row
     * @return array{phone: ?string, spare: array<int, string>}
     */
    private function phones(array $row): array
    {
        $parts = [];

        // Mobile first: it is the number anybody actually rings.
        foreach ([$row['mobile'] ?? '', $row['phone'] ?? ''] as $cell) {
            foreach (preg_split('/[\/,;&]+|\s{2,}/', $cell) as $piece) {
                $piece = trim(preg_replace('/\s+/', ' ', (string) $piece));

                if ($piece !== '' && ! in_array($piece, $parts, true)) {
                    $parts[] = $piece;
                }
            }
        }

        $first = $parts[0] ?? null;

        // Still too long to store: keep it in the note instead of cutting it.
        if ($first !== null && mb_strlen($first) > 20) {
            return ['phone' => null, 'spare' => $parts];
        }

        return ['phone' => $first, 'spare' => array_slice($parts, 1)];
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<int, string>  $sparePhones
     */
    private function notes(array $row, array $sparePhones): ?string
    {
        $lines = [];

        if ($sparePhones !== []) {
            $lines[] = 'Also on: '.implode(', ', $sparePhones);
        }

        if (($row['website'] ?? '') !== '') {
            $lines[] = 'Website: '.$row['website'];
        }

        $regType = $row['regtype'] ?? '';

        if ($regType !== '' && mb_strtolower($regType) !== 'regular') {
            $lines[] = 'GST registration: '.$regType;
        }

        // A PAN that is not a PAN is worth keeping where someone can read it,
        // rather than dropping it or storing it in the PAN field.
        $pan = $row['pan'] ?? '';

        if ($pan !== '' && $this->pan($pan) === null) {
            $lines[] = 'PAN as given: '.$pan;
        }

        $gstin = $row['gstin'] ?? '';

        if ($gstin !== '' && $this->gstin($gstin) === null) {
            $lines[] = 'GSTIN as given: '.$gstin;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /** Sundry Creditors are people we buy from; everyone else is a customer. */
    private function type(string $group): string
    {
        $group = mb_strtolower($group);

        return str_contains($group, 'creditor') || str_contains($group, 'supplier')
            ? 'supplier'
            : 'customer';
    }

    private function pan(string $value): ?string
    {
        $value = strtoupper(preg_replace('/\s+/', '', $value));

        return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $value) ? $value : null;
    }

    private function gstin(string $value): ?string
    {
        $value = strtoupper(preg_replace('/\s+/', '', $value));

        return preg_match('/^[0-9]{2}[A-Z0-9]{13}$/', $value) ? $value : null;
    }

    private function pincode(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value);

        return $digits !== '' ? mb_substr($digits, 0, 10) : null;
    }

    private function email(string $value): ?string
    {
        $value = trim(mb_strtolower($value));

        return filter_var($value, FILTER_VALIDATE_EMAIL) ? mb_substr($value, 0, 255) : null;
    }

    /**
     * Find the heading row and work out which column is which.
     *
     * The heading is not always the first line: these exports often open with
     * a title, so the first line that names at least a party is taken.
     *
     * @param  array<int, array<int, mixed>>  $grid
     * @return array{0: int, 1: array<string, int>}
     */
    private function findHeader(array $grid): array
    {
        foreach (array_slice($grid, 0, 25, true) as $index => $line) {
            $map = [];

            foreach (self::COLUMNS as $field => $aliases) {
                foreach ($line as $column => $heading) {
                    $heading = mb_strtolower($this->clean($heading));

                    if ($heading !== '' && in_array($heading, $aliases, true) && ! in_array($column, $map, true)) {
                        $map[$field] = $column;

                        break;
                    }
                }
            }

            if (isset($map['name'])) {
                return [$index, $map];
            }
        }

        return [0, []];
    }

    /**
     * Trim, collapse runs of whitespace, and drop the control characters
     * Excel writes as `_x0004_` when a cell held one.
     */
    private function clean(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }

        $text = is_float($value) && floor($value) === $value
            ? (string) (int) $value
            : (string) $value;

        $text = preg_replace('/_x[0-9A-Fa-f]{4}_/', ' ', $text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** @return array<string, Party> */
    private function existing(string $field): array
    {
        $found = [];

        Party::query()
            ->select(['id', 'company_id', 'name', 'gst_no', 'pan_no', 'phone', 'email', 'address', 'city', 'state', 'pincode', 'customer_name'])
            ->whereNotNull($field)
            ->orderBy('id')
            ->chunk(1000, function ($parties) use (&$found, $field) {
                foreach ($parties as $party) {
                    $key = $this->key((string) $party->{$field});

                    if ($key !== '') {
                        $found[$key] ??= $party;
                    }
                }
            });

        return $found;
    }

    private function key(?string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value)));
    }

    private function readerFor(string $path, ?string $extension): IReader
    {
        $extension = mb_strtolower($extension ?? pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'csv', 'txt' => IOFactory::createReader('Csv'),
            'xls'        => IOFactory::createReader('Xls'),
            default      => IOFactory::createReader('Xlsx'),
        };
    }
}
