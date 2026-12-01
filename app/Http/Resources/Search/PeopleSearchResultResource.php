<?php

namespace App\Http\Resources\Search;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PeopleSearchResultResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $badge = $this->is_house_account ? 'none' : ($this->badge ?? 'none');

        return [
            'id' => (string) $this->id,
            'name' => $this->display_name ?: $this->name,
            'handle' => $this->handle ?? '',
            'avatar' => $this->avatar_url,
            'avatar_url' => $this->avatar_url,
            'verified' => (bool) (($this->is_verified ?? false) && ! $this->is_house_account && $badge !== 'official'),
            'certified' => (bool) (($this->is_certified ?? false) && ! $this->is_house_account),
            'is_certified' => (bool) (($this->is_certified ?? false) && ! $this->is_house_account),
            'badge' => $badge,
            'is_official' => $badge === 'official',
            'isOfficial' => $badge === 'official',
            'is_house_account' => (bool) ($this->is_house_account ?? false),
            'isHouseAccount' => (bool) ($this->is_house_account ?? false),
            'studio_label' => $this->is_house_account ? 'Studio BANGO' : null,
            'studioLabel' => $this->is_house_account ? 'Studio BANGO' : null,
        ];
    }
}
