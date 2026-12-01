<?php

namespace App\Http\Resources\Square;

use App\Enums\Square\PostMediaKind;
use App\Models\Page\Page;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;

class PostResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mediaCollection = $this->relationLoaded('media') ? $this->media : collect();
        $firstMedia = $mediaCollection->first();

        // Calcul des photos pour compatibilité carrousel
        $photoUrls = $mediaCollection
            ->filter(fn ($m) => ($m->media_type === PostMediaKind::Photo || $m->media_type === 'photo'))
            ->pluck('media_url')
            ->values()
            ->all();

        // Aspect ratio calculé
        $aspect = null;
        if ($firstMedia && $firstMedia->width && $firstMedia->height && $firstMedia->height > 0) {
            $aspect = round($firstMedia->width / $firstMedia->height, 3);
        }

        // Tags normalisés
        $allTags = [];
        foreach ($mediaCollection as $mediaItem) {
            if ($mediaItem->relationLoaded('tags')) {
                foreach ($mediaItem->tags as $tag) {
                    $allTags[] = [
                        'accountId' => (string) $tag->user_id,
                        'account_id' => (string) $tag->user_id,
                        'handle' => $tag->user?->handle ?? '',
                        'name' => ($tag->user?->display_name ?: $tag->user?->name) ?? '',
                        'x' => (float) $tag->x,
                        'y' => (float) $tag->y,
                        'mediaIndex' => (int) $mediaItem->display_order,
                    ];
                }
            }
        }

        $currentUser = $request->user() ?: Auth::guard('api')->user();
        $isMine = $currentUser ? ((int) $currentUser->id === (int) $this->user_id) : false;

        $audienceVal = is_object($this->audience) ? $this->audience->value : $this->audience;
        $commentsByVal = is_object($this->comments_by) ? $this->comments_by->value : $this->comments_by;

        $page = $this->page_id ? ($this->relationLoaded('page') ? $this->page : Page::find($this->page_id)) : null;

        $isHouseAuthor = ! $page && (bool) ($this->user?->is_house_account ?? false);
        $authorName = $page ? $page->name : ($this->user?->display_name ?: ($this->user?->name ?? 'Utilisateur'));
        $authorAvatar = $page ? $page->logo_url : $this->user?->avatar_url;
        $authorBadge = $page ? ($page->isCertified() ? 'page_certified' : 'none') : ($isHouseAuthor ? 'none' : ($this->user?->badge ?? 'none'));
        $authorVerified = $page ? $page->isCertified() : (bool) (($this->user?->is_verified ?? false) && ! $isHouseAuthor && $authorBadge !== 'official');
        $authorMeta = $page ? ($page->handle ? '@'.$page->handle : null) : ($this->user?->handle ? '@'.$this->user->handle : null);

        return [
            'id' => (string) $this->id,
            'authorId' => (string) $this->user_id,
            'author_id' => (string) $this->user_id,
            'page_id' => $this->page_id ? (int) $this->page_id : null,
            'is_page_post' => $page !== null,
            'page' => $page ? [
                'id' => (int) $page->id,
                'name' => $page->name,
                'handle' => $page->handle,
                'logo_url' => $page->logo_url,
                'is_certified' => $page->isCertified(),
            ] : null,
            'authorName' => $authorName,
            'author_name' => $authorName,
            'authorAvatar' => $authorAvatar,
            'author_avatar' => $authorAvatar,
            'authorVerified' => $authorVerified,
            'author_verified' => $authorVerified,
            'authorCertified' => $page ? $page->isCertified() : (bool) ($this->user?->is_certified ?? false),
            'author_certified' => $page ? $page->isCertified() : (bool) ($this->user?->is_certified ?? false),
            'authorBadge' => $authorBadge,
            'author_badge' => $authorBadge,
            'authorIsOfficial' => $authorBadge === 'official',
            'author_is_official' => $authorBadge === 'official',
            'authorIsHouseAccount' => $isHouseAuthor,
            'author_is_house_account' => $isHouseAuthor,
            'authorStudioLabel' => $isHouseAuthor ? 'Studio BANGO' : null,
            'author_studio_label' => $isHouseAuthor ? 'Studio BANGO' : null,
            'authorMeta' => $authorMeta,

            // Sponsoring / Publicité BO
            'is_sponsored' => (bool) ($this->is_sponsored ?? false),
            'campaign_id' => $this->campaign_id ?? null,
            'sponsored_by' => $this->sponsored_by ?? null,
            'sponsor_branding' => $this->sponsor_branding ?? null,

            // Contenu
            'body' => (string) ($this->body ?? ''),
            'caption' => (string) ($this->body ?? ''),
            'language' => (string) ($this->language ?? 'fr'),

            // Médias
            'media' => $firstMedia?->media_url,
            'mediaType' => $firstMedia ? (is_object($firstMedia->media_type) ? $firstMedia->media_type->value : $firstMedia->media_type) : null,
            'poster_url' => $firstMedia?->poster_url,
            'posterUrl' => $firstMedia?->poster_url,
            'photo' => ! empty($photoUrls) ? $photoUrls[0] : null,
            'photos' => $photoUrls,
            'aspect' => $aspect,
            'media_items' => PostMediaResource::collection($mediaCollection),

            // Lieu
            'place' => $this->place_label,
            'place_details' => [
                'label' => $this->place_label,
                'detail' => $this->place_detail,
                'city' => $this->place_city,
                'neighbourhood' => $this->place_neighbourhood,
            ],

            // Compteurs & Statuts
            'likes' => (int) $this->likes_count,
            'likes_count' => (int) $this->likes_count,
            'comments' => (int) $this->comments_count,
            'comments_count' => (int) $this->comments_count,
            'shares' => (int) $this->shares_count,
            'shares_count' => (int) $this->shares_count,
            'saves' => (int) ($this->saves_count ?? 0),
            'saves_count' => (int) ($this->saves_count ?? 0),
            'views' => (int) $this->views_count,
            'views_count' => (int) $this->views_count,
            'liked' => $currentUser ? $this->isLikedBy($currentUser) : false,
            'saved' => $currentUser ? $this->isSavedBy($currentUser) : false,
            'is_saved' => $currentUser ? $this->isSavedBy($currentUser) : false,

            // Paramètres de publication
            'audience' => $audienceVal,
            'commentsBy' => $commentsByVal,
            'comments_by' => $commentsByVal,
            'commentsClosed' => (bool) $this->comments_closed,
            'comments_closed' => (bool) $this->comments_closed,
            'shareable' => (bool) $this->allow_share,
            'allow_share' => (bool) $this->allow_share,
            'hideLikes' => (bool) $this->hide_likes,
            'hide_likes' => (bool) $this->hide_likes,
            'ai_generated' => (bool) ($this->ai_generated ?? false),
            'aiGenerated' => (bool) ($this->ai_generated ?? false),

            // Flags d'état
            'mine' => $isMine,
            'edited' => (bool) $this->is_edited,
            'is_edited' => (bool) $this->is_edited,
            'is_archived' => (bool) $this->is_archived,
            'pinned_comment_id' => $this->pinned_comment_id,
            'pinnedCommentId' => $this->pinned_comment_id,
            'pinned_comment' => $this->pinned_comment_id && $this->relationLoaded('pinnedComment') && $this->pinnedComment
                ? new PostCommentResource($this->pinnedComment)
                : null,

            // Horodatage
            'at' => $this->created_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),

            // Relations
            'tags' => $allTags,
            'tagged' => collect($allTags)->pluck('handle')->filter()->values()->all(),
            'hashtags' => $this->relationLoaded('hashtags') ? $this->hashtags->pluck('name')->all() : [],
        ];
    }
}
