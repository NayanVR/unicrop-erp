<?php

namespace App\Models\Concerns;

use App\Services\LabBatches;

/**
 * Raises a lab batch the moment the run is recorded.
 *
 * A batch somebody has to remember to enter is a batch that goes untested, so
 * anything we make gets one by itself. It is raised quietly: the production
 * run is the important record, and a problem in the lab module must never be
 * the reason a run fails to save.
 */
trait RaisesLabBatch
{
    public static function bootRaisesLabBatch(): void
    {
        static::created(function ($model) {
            app(LabBatches::class)->raiseQuietly($model);
        });
    }
}
