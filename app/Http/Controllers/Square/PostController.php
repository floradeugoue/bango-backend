<?php

namespace App\Http\Controllers\Square;

use App\Http\Controllers\Controller;
use App\Http\Requests\Square\CreatePostRequest;
use App\Http\Resources\Square\PostResource;
use App\Models\Square\Post;
use App\Models\Square\PostLike;
use App\Services\Square\PostCreationService;
use App\Services\Square\PostManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PostController extends Controller
{
    /**
     * Lecture groupée des compteurs du Square (jusqu'à 50 identifiants).
     *
     * GET /api/posts/counters?ids=12,15,18
     */
    public function counters(Request $request): JsonResponse
    {
        $rawIds = $request->query('ids', []);
        if (is_string($rawIds)) {
            $rawIds = explode(',', $rawIds);
        } elseif (! is_array($rawIds)) {
            $rawIds = [];
        }

        $ids = [];
        foreach ($rawIds as $value) {
            $trimmed = trim((string) $value);
            if ($trimmed !== '' && ctype_digit($trimmed) && (int) $trimmed > 0) {
                $ids[] = (int) $trimmed;
            }
        }

        $ids = array_slice(array_values(array_unique($ids)), 0, 50);

        if (empty($ids)) {
            return response()->json(['data' => []]);
        }

        $user = $request->user() ?: Auth::guard('api')->user();
        $activePage = $request->attributes->get('active_page');

        $posts = Post::query()
            ->with('user')
            ->whereIn('id', $ids)
            ->where('is_archived', false)
            ->get()
            ->filter(fn (Post $post) => Gate::forUser($user)->allows('view', $post))
            ->keyBy('id');

        if ($posts->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $visibleIds = $posts->keys()->all();
        $likedIds = [];
        $savedIds = [];

        if ($activePage) {
            $likedIds = PostLike::query()
                ->where('page_id', $activePage->id)
                ->whereIn('post_id', $visibleIds)
                ->pluck('post_id')
                ->all();

            $savedIds = DB::table('user_saved_posts')
                ->where('page_id', $activePage->id)
                ->whereIn('post_id', $visibleIds)
                ->pluck('post_id')
                ->all();
        } elseif ($user) {
            $likedIds = PostLike::query()
                ->where('user_id', $user->id)
                ->whereNull('page_id')
                ->whereIn('post_id', $visibleIds)
                ->pluck('post_id')
                ->all();

            $savedIds = DB::table('user_saved_posts')
                ->where('user_id', $user->id)
                ->whereNull('page_id')
                ->whereIn('post_id', $visibleIds)
                ->pluck('post_id')
                ->all();
        }

        $likedLookup = array_flip($likedIds);
        $savedLookup = array_flip($savedIds);

        $data = [];
        foreach ($ids as $id) {
            /** @var Post|null $post */
            $post = $posts->get($id);
            if (! $post) {
                continue;
            }

            $data[] = [
                'id' => (int) $post->id,
                'likes_count' => (int) $post->likes_count,
                'comments_count' => (int) $post->comments_count,
                'shares_count' => (int) $post->shares_count,
                'liked' => isset($likedLookup[$post->id]),
                'saved' => isset($savedLookup[$post->id]),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Crée une nouvelle publication Square (CR-01 à CR-12).
     */
    public function store(CreatePostRequest $request, PostCreationService $service): JsonResponse
    {
        $post = $service->create(
            $request->user(),
            $request->normalizedData()
        );

        $status = $post->wasRecentlyCreated ? 201 : 200;

        return (new PostResource($post))
            ->response()
            ->setStatusCode($status);
    }

    /**
     * Affiche une publication spécifique sous réserve des autorisations d'audience.
     */
    public function show(Request $request, Post $post): PostResource
    {
        $user = $request->user() ?: Auth::guard('api')->user();

        Gate::forUser($user)->authorize('view', $post);

        $post->load(['media.tags.user', 'hashtags', 'user']);

        return new PostResource($post);
    }

    /**
     * Supprime une publication (SQ-15).
     */
    public function destroy(Request $request, Post $post, PostManagementService $service): JsonResponse
    {
        Gate::authorize('delete', $post);

        $service->delete($post);

        return response()->json([
            'success' => true,
            'message' => 'Publication supprimée avec succès.',
        ]);
    }
}
