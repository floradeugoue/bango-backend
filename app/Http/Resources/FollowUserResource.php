<?php

namespace App\Http\Resources;

use App\Models\Profile\Follow;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FollowUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var User|null $currentUser */
        $currentUser = $request->user();

        $place = collect([$this->neighbourhood, $this->city])->filter()->join(', ');

        $activePage = $request->attributes->get('active_page');
        $isFollowing = false;
        $hasRequested = false;

        if ($activePage) {
            $isFollowing = Follow::where('follower_page_id', $activePage->id)
                ->where('following_id', $this->id)
                ->exists();
        } elseif ($currentUser) {
            $isFollowing = $currentUser->isFollowing($this->resource);
            $hasRequested = $currentUser->hasRequestedToFollow($this->resource);
        }

        $badge = $this->is_house_account ? 'none' : ($this->badge ?? 'none');

        return [
            'id' => $this->id,
            'name' => $this->display_name ?: $this->name,
            'handle' => $this->handle,
            'avatarUrl' => $this->avatar_url,
            'badge' => $badge,
            'verified' => (bool) ($badge && ! in_array($badge, ['none', 'official'], true) && ! $this->verification_lapsed && ! $this->is_house_account),
            'is_official' => $badge === 'official',
            'isOfficial' => $badge === 'official',
            'is_house_account' => (bool) ($this->is_house_account ?? false),
            'isHouseAccount' => (bool) ($this->is_house_account ?? false),
            'studio_label' => $this->is_house_account ? 'Studio BANGO' : null,
            'studioLabel' => $this->is_house_account ? 'Studio BANGO' : null,
            'certified' => (bool) (($this->is_certified ?? false) && ! $this->is_house_account),
            'is_certified' => (bool) (($this->is_certified ?? false) && ! $this->is_house_account),
            'place' => $place,
            'bio' => $this->bio ?? '',
            'isFollowing' => $isFollowing,
            'hasRequested' => $hasRequested,
        ];
    }
}
