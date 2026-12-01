<?php

namespace App\Http\Resources\Search;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PersonSuggestionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $city = $this->getRawOriginal('city');
        if (! $city && $this->relationLoaded('city') && $this->city) {
            $city = $this->city->name;
        }

        $neighbourhood = $this->getRawOriginal('neighbourhood');
        if (! $neighbourhood && $this->relationLoaded('neighbourhood') && $this->neighbourhood) {
            $neighbourhood = $this->neighbourhood->name;
        }

        $badge = $this->is_house_account ? 'none' : ($this->badge ?? 'none');

        return [
            'id' => (string) $this->id,
            'name' => $this->display_name ?: $this->name,
            'handle' => $this->handle ?? '',
            'avatar_url' => $this->avatar_url,
            'is_verified' => (bool) (($this->is_verified ?? false) && ! $this->is_house_account && $badge !== 'official'),
            'badge' => $badge,
            'is_official' => $badge === 'official',
            'is_house_account' => (bool) ($this->is_house_account ?? false),
            'studio_label' => $this->is_house_account ? 'Studio BANGO' : null,
            'city' => $city,
            'neighbourhood' => $neighbourhood,
            'reason' => (string) ($this->reason ?? 'city'),
            'mutual_followers_count' => (int) ($this->mutual_followers_count ?? 0),
            'mutual_names' => (array) ($this->mutual_names ?? []),
        ];
    }
}
