<?php

namespace App\Http\Resources;

use App\Models\ProfileEntry;
use App\Services\ProfilePresentation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProfileEntry */
class ProfileEntryResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return ProfilePresentation::entry($this->resource->data(), $this->profile_id, $this->resource::SECTION);
    }
}
