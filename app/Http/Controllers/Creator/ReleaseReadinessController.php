<?php

namespace App\Http\Controllers\Creator;

use App\Enums\HttpStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\StoreReadinessResource;
use App\Services\Releases\StoreReadiness;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the creator's release still needs before music stores would take it.
 */
class ReleaseReadinessController extends Controller
{
    public function show(string $release)
    {
        $model = $this->user
            ->releases()
            ->where(fn(Builder $q) => $q
                ->where('slug', $release)
                ->when(is_numeric($release), fn(Builder $q) => $q->orWhere('releases.id', $release)))
            ->firstOrFail();

        $readiness = new StoreReadiness($model);

        return (new StoreReadinessResource($readiness))
            ->additional([
                'message' => HttpStatus::message(HttpStatus::OK),
                'status' => 'success',
                'status_code' => HttpStatus::OK,
            ]);
    }
}
