<?php

namespace App\Models\Concerns;

use App\Models\DeletedRecord;
use App\Services\CurrentCompany;
use Illuminate\Support\Facades\Auth;

/**
 * Writes a line to the bin whenever one of these is deleted, so there is a
 * record of what went, who took it and when — and, for the simple ones,
 * enough of the row to put it back.
 *
 * A model may say what it should be called in the bin with `binLabel()` and
 * add a line of detail with `binSummary()`.
 */
trait GoesToTheBin
{
    public static function bootGoesToTheBin(): void
    {
        static::deleted(function ($model) {
            // A soft delete is not a delete: the row is still there and the
            // page it lives on shows it. Only real removals go to the bin.
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            DeletedRecord::create([
                'company_id' => $model->company_id ?? app(CurrentCompany::class)->id(),
                'deleted_by' => Auth::id(),
                'model'      => $model::class,
                'record_id'  => $model->getKey(),
                'label'      => $model->binLabel(),
                'summary'    => $model->binSummary(),
                'data'       => $model->getAttributes(),
            ]);
        });
    }

    /** What to call this in the bin. */
    public function binLabel(): string
    {
        foreach (['display_name', 'name', 'label', 'title', 'order_number', 'bill_number'] as $field) {
            $value = trim((string) ($this->{$field} ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return class_basename($this).' #'.$this->getKey();
    }

    /** One line of detail under the name. Null for none. */
    public function binSummary(): ?string
    {
        return null;
    }
}
