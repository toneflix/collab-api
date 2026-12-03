<?php

namespace App\Http\Resources;

use App\Services\Releases\StoreCheck;
use App\Services\Releases\StoreReadiness;
use Illuminate\Http\Request;
use Toneflix\ResourceModifier\Services\Json\JsonResource;

/**
 * @mixin StoreReadiness
 */
class StoreReadinessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $checks = $this->checks();

        return [
            'ready' => $this->ready(),
            'passed' => $checks
                ->where('passed', true)
                ->count(),
            'total' => $checks->count(),
            'checks' => $checks
                ->map(fn(StoreCheck $check) => $check->toArray())
                ->values()
                ->all(),
        ];
    }
}
