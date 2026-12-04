<?php

namespace App\Models\Concerns;

use App\Models\RawMaterial;

/**
 * Keeps the material's name on the row that uses it.
 *
 * A BOM line, a recipe line, a stock movement and a reorder are all records
 * of something that happened with a particular material. When that material
 * is later deleted the row is left pointing at nothing, and the screen could
 * only say "Material #9" — which tells nobody what it was. The name is
 * written down at the time, so the record still reads properly afterwards.
 */
trait RemembersMaterialName
{
    public static function bootRemembersMaterialName(): void
    {
        static::saving(function ($model) {
            if (! $model->raw_material_id) {
                return;
            }

            // Only when it is blank or the material has been pointed
            // somewhere else, so a rename does not rewrite old history.
            if ($model->material_name && ! $model->isDirty('raw_material_id')) {
                return;
            }

            // Without the global scope: a material shared across companies
            // still has a name worth recording.
            $name = RawMaterial::withoutGlobalScopes()
                ->whereKey($model->raw_material_id)
                ->value('name');

            if ($name) {
                $model->material_name = $name;
            }
        });
    }

    /**
     * What to call the material on screen: what it is called now, or what it
     * was called when this row was written.
     */
    public function materialLabel(): string
    {
        return $this->rawMaterial?->display_name
            ?: $this->rawMaterial?->name
            ?: (string) ($this->material_name ?? '');
    }

    /** True once the material behind this row is no longer in inventory. */
    public function materialIsGone(): bool
    {
        return $this->raw_material_id === null && $this->material_name !== null;
    }
}
