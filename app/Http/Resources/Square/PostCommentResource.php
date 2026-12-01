<?php

namespace App\Http\Resources\Square;

use App\Models\Page\Page;
use App\Models\Square\PostComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin PostComment
 */
class PostCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentUser = $request->user() ?: Auth::guard('api')->user();
        $author = $this->user;
        $myReaction = $currentUser ? $this->reactionOf($currentUser) : null;
        $isMine = $currentUser ? (int) $this->user_id === (int) $currentUser->id : false;

        return [
            'id' => $this->id,
            'postId' => (int) $this->post_id,
            'post_id' => (int) $this->post_id,
            'parentId' => $this->parent_id ? (int) $this->parent_id : null,
            'parent_id' => $this->parent_id ? (int) $this->parent_id : null,
            'answer_to_id' => $this->parent_id ? (int) $this->parent_id : null,
            'body' => (string) $this->body,
            'language' => (string) ($this->language ?? 'fr'),

            // Compteurs & réactions
            'likes' => (int) $this->likes_count,
            'likesCount' => (int) $this->likes_count,
            'likes_count' => (int) $this->likes_count,
            'dislikes' => (int) $this->dislikes_count,
            'dislikesCount' => (int) $this->dislikes_count,
            'dislikes_count' => (int) $this->dislikes_count,
            'repliesCount' => (int) $this->replies_count,
            'replies_count' => (int) $this->replies_count,
            'myReaction' => $myReaction,
            'my_reaction' => $myReaction,

            // Flags d'état & permissions
            'mine' => $isMine,
            'isEdited' => (bool) $this->is_edited,
            'is_edited' => (bool) $this->is_edited,
            'isPinned' => (bool) ($this->is_pinned ?? ((int) ($this->post?->pinned_comment_id ?? 0) === (int) $this->id)),
            'is_pinned' => (bool) ($this->is_pinned ?? ((int) ($this->post?->pinned_comment_id ?? 0) === (int) $this->id)),
            'canDelete' => $currentUser ? Gate::forUser($currentUser)->allows('delete', $this->resource) : false,

            // Auteur du commentaire
            'page_id' => $this->page_id ? (int) $this->page_id : null,
            'user' => $userArray = ($page = $this->page_id ? ($this->relationLoaded('page') ? $this->page : Page::find($this->page_id)) : null) ? [
                'id' => (string) $page->id,
                'name' => $page->name,
                'displayName' => $page->name,
                'handle' => $page->handle,
                'avatarUrl' => $page->logo_url,
                'badge' => $page->isCertified() ? 'page_certified' : 'none',
                'verified' => $page->isCertified(),
                'certified' => $page->isCertified(),
                'is_certified' => $page->isCertified(),
            ] : [
                'id' => $author?->id,
                'name' => $author?->display_name ?: ($author?->name ?? 'Utilisateur Bango'),
                'displayName' => $author?->display_name ?: ($author?->name ?? 'Utilisateur Bango'),
                'handle' => $author?->handle,
                'avatarUrl' => $author?->avatar_url,
                'badge' => ($author?->is_house_account ?? false) ? 'none' : ($author?->badge ?? 'none'),
                'is_official' => ! ($author?->is_house_account ?? false) && ($author?->badge ?? 'none') === 'official',
                'is_house_account' => (bool) ($author?->is_house_account ?? false),
                'studio_label' => ($author?->is_house_account ?? false) ? 'Studio BANGO' : null,
                'verified' => (bool) (($author?->is_verified ?? false) && ! ($author?->is_house_account ?? false) && ($author?->badge ?? 'none') !== 'official'),
                'certified' => (bool) (($author?->is_certified ?? false) && ! ($author?->is_house_account ?? false)),
                'is_certified' => (bool) (($author?->is_certified ?? false) && ! ($author?->is_house_account ?? false)),
            ],
            'author' => $userArray,

            // Horodatage
            'createdAt' => $this->created_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updatedAt' => $this->updated_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
