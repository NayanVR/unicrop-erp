<?php

namespace App\Http\Controllers;

use App\Models\DeletedRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class BinController extends Controller
{
    /** How far back the bin reaches. Older entries stay in the table. */
    private const SHOW_DAYS = 180;

    public function index(Request $request): Response
    {
        // Migrations are allowed to fail without taking the site down, so a
        // page can outrun its own table. Say so plainly instead of throwing
        // a 500 that tells nobody what to do.
        if (! Schema::hasTable('deleted_records')) {
            return Inertia::render('erp/bin/index', [
                'pageTitle' => 'Bin',
                'records'   => [],
                'kinds'     => [],
                'canManage' => false,
                'showDays'  => self::SHOW_DAYS,
                'notReady'  => true,
            ]);
        }

        $records = DeletedRecord::query()
            ->with('deletedBy:id,name')
            ->where('created_at', '>=', now()->subDays(self::SHOW_DAYS))
            ->latest('id')
            ->limit(500)
            ->get();

        return Inertia::render('erp/bin/index', [
            'pageTitle' => 'Bin',
            'records'   => $records->map(fn ($r) => [
                'id'          => $r->id,
                'kind'        => $r->kind(),
                'label'       => $r->label,
                'summary'     => $r->summary,
                'deleted_by'  => $r->deletedBy?->name,
                'deleted_at'  => $r->created_at?->toIso8601String(),
                'restored_at' => $r->restored_at?->toIso8601String(),
                'restorable'  => $r->isRestorable(),
                // The row as it stood, for anyone who needs the detail.
                'data'        => $this->readableData($r),
            ])->values(),
            'kinds'     => $records->map->kind()->unique()->sort()->values(),
            'canManage' => $this->isAdmin($request),
            'showDays'  => self::SHOW_DAYS,
            'notReady'  => false,
        ]);
    }

    /**
     * Put a record back. Only offered for rows that stand on their own —
     * anything whose children were swept up with it would come back half
     * empty, so it stays a record rather than a restore.
     */
    public function restore(Request $request, DeletedRecord $record): RedirectResponse
    {
        abort_unless($this->isAdmin($request), 403);

        if (! $record->isRestorable()) {
            return redirect()->back()->with(
                'error',
                $record->restored_at
                    ? "\"{$record->label}\" is already back."
                    : "\"{$record->label}\" is kept as a record only — what it held went with it.",
            );
        }

        $model = $record->model;

        if (! class_exists($model)) {
            return redirect()->back()->with('error', 'That kind of record no longer exists in the system.');
        }

        if ($model::withoutGlobalScopes()->whereKey($record->record_id)->exists()) {
            return redirect()->back()->with('error', "\"{$record->label}\" is already back.");
        }

        DB::transaction(function () use ($model, $record) {
            // Written straight back as it was, id included, so anything that
            // still points at it lines up again.
            DB::table((new $model)->getTable())->insert($record->data);

            $record->update(['restored_at' => now()]);
        });

        return redirect()->back()->with('success', "\"{$record->label}\" restored.");
    }

    /** Clear an entry out of the bin for good. */
    public function destroy(Request $request, DeletedRecord $record): RedirectResponse
    {
        abort_unless($this->isAdmin($request), 403);

        $label = $record->label;
        $record->delete();

        return redirect()->back()->with('success', "\"{$label}\" cleared from the bin.");
    }

    /**
     * The saved row, with the noise dropped and the keys written the way a
     * person reads them.
     *
     * @return array<string, string>
     */
    private function readableData(DeletedRecord $record): array
    {
        $skip = ['id', 'created_at', 'updated_at', 'deleted_at', 'company_id', 'last_changes'];
        $out  = [];

        foreach ($record->data ?? [] as $key => $value) {
            if (in_array($key, $skip, true) || $value === null || $value === '') {
                continue;
            }

            if (is_array($value)) {
                $value = json_encode($value);
            }

            $out[ucfirst(str_replace('_', ' ', $key))] = (string) $value;
        }

        return $out;
    }

    private function isAdmin(Request $request): bool
    {
        $request->user()?->loadMissing('roles');

        return $request->user()?->roles->first()?->slug === 'admin';
    }
}
