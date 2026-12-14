<?php

namespace App\Http\Controllers\Admin\Studio;

use App\Enums\AccountType;
use App\Http\Controllers\Controller;
use App\Models\Admin\AdminAuditLog;
use App\Models\Auth\Role;
use App\Models\Geo\City;
use App\Models\Geo\Country;
use App\Models\Geo\Neighbourhood;
use App\Models\Reel\Sound;
use App\Models\Studio\StudioPost;
use App\Models\User;
use App\Services\Admin\Studio\StudioPublisherService;
use App\Services\Media\MediaStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminStudioController extends Controller
{
    public function __construct(
        protected StudioPublisherService $publisher,
        protected MediaStorageService $storageService
    ) {}

    /**
     * Liste les comptes maison du Studio BANGO.
     *
     * GET /admin/studio/accounts
     */
    public function listAccounts(Request $request): JsonResponse
    {
        $query = User::query()
            ->where('is_house_account', true)
            ->with(['city:id,name,slug', 'neighbourhood:id,name,slug'])
            ->withCount(['posts', 'reels']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('theme')) {
            $query->where('studio_theme', $request->query('theme'));
        }

        if ($request->filled('q')) {
            $search = mb_strtolower(trim((string) $request->query('q')), 'UTF-8');
            $query->where(function ($sub) use ($search) {
                $sub->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(display_name) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(handle) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(COALESCE(studio_theme, \'\')) LIKE ?', ["%{$search}%"]);
            });
        }

        $perPage = min(max((int) $request->query('per_page', 50), 1), 200);
        $paginator = $query->orderBy('name')->paginate($perPage);

        $scheduledCounts = StudioPost::query()
            ->whereIn('account_id', $paginator->getCollection()->pluck('id'))
            ->where('status', 'scheduled')
            ->selectRaw('account_id, count(*) as total')
            ->groupBy('account_id')
            ->pluck('total', 'account_id');

        $paginator->setCollection(
            $paginator->getCollection()->map(fn (User $account) => $this->formatHouseAccount($account, (int) ($scheduledCounts[$account->id] ?? 0)))
        );

        return response()->json($paginator);
    }

    /**
     * Crée un nouveau compte maison (personnage Studio BANGO).
     *
     * POST /admin/studio/accounts
     */
    public function storeAccount(Request $request): JsonResponse
    {
        $rawHandle = $request->input('handle') ?? $request->input('pseudo');
        if (is_string($rawHandle)) {
            $request->merge([
                'handle' => strtolower(ltrim(trim($rawHandle), '@')),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'handle' => ['required', 'string', 'min:3', 'max:24', 'regex:/^[a-z0-9._]+$/', 'unique:users,handle'],
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:8', 'max:128'],
            'photo' => ['nullable', 'string', 'max:2048'],
            'avatar_url' => ['nullable', 'string', 'max:2048'],
            'bio' => ['nullable', 'string', 'max:500'],
            'theme' => ['nullable', 'string', 'max:100'],
            'studio_theme' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:active,paused'],
            'is_active' => ['nullable', 'boolean'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'neighbourhood_id' => ['nullable', 'integer', 'exists:neighbourhoods,id'],
        ]);

        $avatarUrl = $validated['avatar_url'] ?? $validated['photo'] ?? null;
        if (is_string($avatarUrl) && trim($avatarUrl) === '') {
            $avatarUrl = null;
        }
        $this->assertNoRealPortraitUrl($avatarUrl);

        $bio = $this->ensureStudioMention($validated['bio'] ?? null);
        $theme = $validated['theme'] ?? $validated['studio_theme'] ?? null;
        $status = $validated['status'] ?? (array_key_exists('is_active', $validated) ? ($validated['is_active'] ? 'active' : 'paused') : 'active');
        $email = ! empty($validated['email'])
            ? strtolower(trim($validated['email']))
            : "studio.{$validated['handle']}.".Str::lower(Str::random(6)).'@studio.bangoapp.internal';
        $plainPassword = ! empty($validated['password']) ? $validated['password'] : Str::random(64);

        $city = ! empty($validated['city_id']) ? City::find($validated['city_id']) : City::where('slug', 'douala')->first();
        $country = ! empty($validated['country_id'])
            ? Country::find($validated['country_id'])
            : ($city?->country_id ? Country::find($city->country_id) : Country::where('code', 'CM')->first());
        $neighbourhood = ! empty($validated['neighbourhood_id']) ? Neighbourhood::find($validated['neighbourhood_id']) : null;
        $userRole = Role::where('slug', 'user')->first();

        $account = User::create([
            'name' => $validated['name'],
            'display_name' => $validated['name'],
            'handle' => $validated['handle'],
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make($plainPassword),
            'phone' => null,
            'phone_verified_at' => null,
            'is_verified' => false,
            'is_certified' => false,
            'certified_at' => null,
            'badge' => 'none',
            'is_system' => false,
            'is_house_account' => true,
            'studio_theme' => $theme,
            'status' => $status,
            'account_type' => AccountType::Personal,
            'role_id' => $userRole?->id,
            'avatar_url' => $avatarUrl,
            'bio' => $bio,
            'birth_date' => '2000-01-01',
            'terms_accepted_at' => now(),
            'onboarding_completed_at' => now(),
            'country_id' => $country?->id,
            'country_code' => $country?->code ?? 'CM',
            'city_id' => $city?->id,
            'city' => $city?->name,
            'neighbourhood_id' => $neighbourhood?->id,
            'neighbourhood' => $neighbourhood?->name,
            'allow_downloads' => true,
        ]);

        AdminAuditLog::logChainedEvent(
            event: 'studio.account.created',
            operator: $request->user(),
            targetType: 'HouseAccount',
            targetId: (string) $account->id,
            targetLabel: "@{$account->handle}",
            context: [
                'account_id' => $account->id,
                'handle' => $account->handle,
                'name' => $account->name,
                'theme' => $account->studio_theme,
                'status' => $account->status,
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json([
            'success' => true,
            'data' => $this->formatHouseAccount($account),
        ], 201);
    }

    /**
     * Met à jour un compte maison du Studio.
     *
     * PATCH /admin/studio/accounts/{id}
     */
    public function updateAccount(Request $request, int|string $id): JsonResponse
    {
        /** @var User $account */
        $account = User::where('is_house_account', true)->findOrFail($id);

        if ($request->has('pseudo') && ! $request->has('handle')) {
            $request->merge(['handle' => $request->input('pseudo')]);
        }
        if ($request->has('handle') && is_string($request->input('handle'))) {
            $request->merge(['handle' => strtolower(ltrim(trim($request->input('handle')), '@'))]);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'handle' => ['sometimes', 'required', 'string', 'min:3', 'max:24', 'regex:/^[a-z0-9._]+$/', 'unique:users,handle,'.$account->id],
            'photo' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'avatar_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:500'],
            'theme' => ['sometimes', 'nullable', 'string', 'max:100'],
            'studio_theme' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'in:active,paused'],
            'is_active' => ['sometimes', 'boolean'],
            'city_id' => ['sometimes', 'nullable', 'integer', 'exists:cities,id'],
            'neighbourhood_id' => ['sometimes', 'nullable', 'integer', 'exists:neighbourhoods,id'],
        ]);

        $updates = [
            'is_house_account' => true,
            'is_verified' => false,
            'is_certified' => false,
            'certified_at' => null,
            'badge' => 'none',
            'phone' => null,
            'phone_verified_at' => null,
        ];

        if (isset($validated['name'])) {
            $updates['name'] = $validated['name'];
            $updates['display_name'] = $validated['name'];
        }

        if (isset($validated['handle'])) {
            $updates['handle'] = $validated['handle'];
        }

        if (array_key_exists('avatar_url', $validated) || array_key_exists('photo', $validated)) {
            $avatarUrl = $validated['avatar_url'] ?? $validated['photo'] ?? null;
            $this->assertNoRealPortraitUrl($avatarUrl);
            if (! empty($avatarUrl)) {
                $updates['avatar_url'] = $avatarUrl;
            }
        }

        if (array_key_exists('bio', $validated)) {
            $updates['bio'] = $this->ensureStudioMention($validated['bio']);
        }

        if (array_key_exists('theme', $validated) || array_key_exists('studio_theme', $validated)) {
            $updates['studio_theme'] = $validated['theme'] ?? $validated['studio_theme'] ?? null;
        }

        if (isset($validated['status'])) {
            $updates['status'] = $validated['status'];
        } elseif (array_key_exists('is_active', $validated)) {
            $updates['status'] = $validated['is_active'] ? 'active' : 'paused';
        }

        if (array_key_exists('city_id', $validated)) {
            $city = $validated['city_id'] ? City::find($validated['city_id']) : null;
            $updates['city_id'] = $city?->id;
            $updates['city'] = $city?->name;
        }

        if (array_key_exists('neighbourhood_id', $validated)) {
            $hood = $validated['neighbourhood_id'] ? Neighbourhood::find($validated['neighbourhood_id']) : null;
            $updates['neighbourhood_id'] = $hood?->id;
            $updates['neighbourhood'] = $hood?->name;
        }

        $account->update($updates);

        AdminAuditLog::logChainedEvent(
            event: 'studio.account.updated',
            operator: $request->user(),
            targetType: 'HouseAccount',
            targetId: (string) $account->id,
            targetLabel: "@{$account->handle}",
            context: [
                'account_id' => $account->id,
                'handle' => $account->handle,
                'updated_fields' => array_keys($validated),
                'status' => $account->status,
                'theme' => $account->studio_theme,
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json([
            'success' => true,
            'data' => $this->formatHouseAccount($account->fresh()),
        ]);
    }

    /**
     * Redéfinit le mot de passe (et éventuellement l'email) d'un compte maison du Studio.
     *
     * POST /admin/studio/accounts/{id}/password
     */
    public function updateAccountPassword(Request $request, int|string $id): JsonResponse
    {
        /** @var User $account */
        $account = User::where('is_house_account', true)->findOrFail($id);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', 'unique:users,email,'.$account->id],
        ]);

        $updates = [
            'password' => Hash::make($validated['password']),
            'email_verified_at' => $account->email_verified_at ?? now(),
            'birth_date' => $account->birth_date ?? '2000-01-01',
            'terms_accepted_at' => $account->terms_accepted_at ?? now(),
            'onboarding_completed_at' => $account->onboarding_completed_at ?? now(),
        ];

        if (! empty($validated['email'])) {
            $updates['email'] = strtolower(trim($validated['email']));
        }

        $account->update($updates);

        AdminAuditLog::logChainedEvent(
            event: 'studio.account.password_updated',
            operator: $request->user(),
            targetType: 'HouseAccount',
            targetId: (string) $account->id,
            targetLabel: "@{$account->handle}",
            context: [
                'account_id' => $account->id,
                'handle' => $account->handle,
                'email_updated' => ! empty($validated['email']),
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json([
            'success' => true,
            'message' => 'Mot de passe du compte maison mis à jour.',
            'data' => $this->formatHouseAccount($account->fresh()),
        ]);
    }

    /**
     * Supprime définitivement un compte maison du Studio ainsi que ses contenus, programmations et abonnements.
     *
     * DELETE /admin/studio/accounts/{id}
     */
    public function destroyAccount(Request $request, int|string $id): JsonResponse
    {
        /** @var User $account */
        $account = User::where('is_house_account', true)->findOrFail($id);
        $handle = $account->handle;
        $name = $account->display_name ?: $account->name;
        $accountId = $account->id;

        DB::transaction(function () use ($account) {
            StudioPost::where('account_id', $account->id)->delete();

            $account->posts()->each(fn ($post) => $post->delete());
            $account->reels()->each(fn ($reel) => $reel->delete());

            if (DB::getSchemaBuilder()->hasTable('follows')) {
                DB::table('follows')
                    ->where('follower_id', $account->id)
                    ->orWhere('following_id', $account->id)
                    ->delete();
            }

            if (method_exists($account, 'tokens')) {
                $account->tokens()->delete();
            }

            $account->forceDelete();
        });

        AdminAuditLog::logChainedEvent(
            event: 'studio.account.deleted',
            operator: $request->user(),
            targetType: 'HouseAccount',
            targetId: (string) $accountId,
            targetLabel: "@{$handle}",
            context: [
                'account_id' => $accountId,
                'handle' => $handle,
                'name' => $name,
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json(null, 204);
    }

    /**
     * Téléverse une image ou une vidéo pour le Studio sur le stockage interne.
     *
     * POST /admin/studio/media
     */
    public function uploadMedia(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:102400', // 100 Mo max (mêmes limites que l'app)
                'mimetypes:video/mp4,video/quicktime,video/webm,video/3gpp,video/x-m4v,image/jpeg,image/png,image/webp,image/gif',
            ],
        ]);

        $file = $request->file('file');
        $mime = $file->getMimeType() ?? $file->getClientMimeType() ?? 'application/octet-stream';
        $isVideo = str_starts_with($mime, 'video/');
        $kind = $isVideo ? 'video' : 'image';

        $stored = $isVideo
            ? $this->storageService->storeReelClip($file, $request->user(), null, false)
            : $this->storageService->storeReelCover($file, $request->user());

        AdminAuditLog::logChainedEvent(
            event: 'studio.media.uploaded',
            operator: $request->user(),
            targetType: 'StudioMedia',
            targetId: (string) ($stored['path'] ?? Str::uuid()),
            targetLabel: $kind,
            context: [
                'kind' => $kind,
                'mime_type' => $mime,
                'size' => $stored['size'] ?? $file->getSize(),
                'url' => $stored['url'],
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json([
            'url' => $stored['url'],
            'kind' => $kind,
            'mime_type' => $mime,
            'size' => $stored['size'] ?? $file->getSize(),
        ], 201);
    }

    /**
     * Liste les publications programmées ou publiées du Studio.
     *
     * GET /admin/studio/posts
     */
    public function listPosts(Request $request): JsonResponse
    {
        $query = StudioPost::query()
            ->with([
                'account:id,name,display_name,handle,avatar_url,studio_theme,status',
                'creator:id,name,email',
                'series:id,title,slug',
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('account_id')) {
            $query->where('account_id', (int) $request->query('account_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->query('type'));
        }

        $perPage = min(max((int) $request->query('per_page', 30), 1), 200);
        $posts = $query->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($posts);
    }

    /**
     * Crée ou programme une publication Studio (« Publier en tant que… »).
     *
     * POST /admin/studio/posts
     */
    public function storePost(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', 'exists:users,id'],
            'type' => ['required', 'string', 'in:post,reel'],
            'media' => ['nullable'],
            'medias' => ['nullable'],
            'caption' => ['nullable', 'string', 'max:5000'],
            'legende' => ['nullable', 'string', 'max:5000'],
            'body' => ['nullable', 'string', 'max:5000'],
            'hashtags' => ['nullable'],
            'ai_generated' => ['nullable', 'boolean'],
            'sound_id' => ['nullable', 'string', 'max:100'],
            'series_id' => ['nullable', 'integer', 'exists:series,id'],
            'episode_number' => ['nullable', 'integer', 'min:1'],
            'scheduled_at' => ['nullable', 'date'],
            'decalage_max_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ]);

        /** @var User $account */
        $account = User::findOrFail($validated['account_id']);
        if (! $account->is_house_account) {
            throw ValidationException::withMessages([
                'account_id' => ['Seuls les comptes maison du Studio BANGO peuvent être sélectionnés.'],
            ]);
        }

        if ($account->status !== 'active') {
            throw ValidationException::withMessages([
                'account_id' => ['Ce compte maison est actuellement en pause. Activez-le avant de publier.'],
            ]);
        }

        if (! empty($validated['sound_id'])) {
            $this->assertRoyaltyFreeSound($validated['sound_id']);
        }

        $rawMedia = $request->input('media') ?? $request->input('medias');
        $mediaItems = $this->publisher->normalizeMediaItems($rawMedia);

        if ($validated['type'] === 'reel' && empty($mediaItems)) {
            throw ValidationException::withMessages([
                'media' => ['Un fichier ou une URL vidéo est obligatoire pour un Réel Studio.'],
            ]);
        }

        $caption = $validated['caption'] ?? $validated['legende'] ?? $validated['body'] ?? '';
        if ($validated['type'] === 'post' && trim($caption) === '' && empty($mediaItems)) {
            throw ValidationException::withMessages([
                'caption' => ['Veuillez renseigner une légende ou joindre au moins un média.'],
            ]);
        }

        $hashtags = $this->normalizeHashtags($request->input('hashtags'));
        $aiGenerated = (bool) ($validated['ai_generated'] ?? false);

        $scheduledAt = null;
        $effectiveScheduledAt = null;
        $decalageMaxMinutes = 0;

        if (! empty($validated['scheduled_at'])) {
            $scheduledAt = $this->parseDoualaDateTime((string) $validated['scheduled_at']);
            $defaultJitter = $scheduledAt->isFuture() ? 5 : 0;
            $decalageMaxMinutes = array_key_exists('decalage_max_minutes', $validated) && $validated['decalage_max_minutes'] !== null
                ? (int) $validated['decalage_max_minutes']
                : $defaultJitter;
            $effectiveScheduledAt = $this->publisher->computeEffectiveSchedule($scheduledAt, $decalageMaxMinutes);
        }

        $studioPost = StudioPost::create([
            'account_id' => $account->id,
            'created_by_id' => $request->user()?->id,
            'type' => $validated['type'],
            'caption' => $caption,
            'hashtags' => $hashtags,
            'media' => $mediaItems,
            'sound_id' => $validated['sound_id'] ?? null,
            'series_id' => $validated['series_id'] ?? null,
            'episode_number' => $validated['episode_number'] ?? null,
            'ai_generated' => $aiGenerated,
            'scheduled_at' => $scheduledAt,
            'decalage_max_minutes' => $decalageMaxMinutes,
            'effective_scheduled_at' => $effectiveScheduledAt,
            'status' => 'scheduled',
        ]);

        AdminAuditLog::logChainedEvent(
            event: 'studio.post.created',
            operator: $request->user(),
            targetType: 'StudioPost',
            targetId: (string) $studioPost->id,
            targetLabel: "@{$account->handle} ({$studioPost->type})",
            context: [
                'studio_post_id' => $studioPost->id,
                'account_id' => $account->id,
                'account_handle' => $account->handle,
                'type' => $studioPost->type,
                'ai_generated' => $aiGenerated,
                'scheduled_at' => $scheduledAt?->toIso8601String(),
                'decalage_max_minutes' => $decalageMaxMinutes,
                'effective_scheduled_at' => $effectiveScheduledAt?->toIso8601String(),
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        // Si aucune date de programmation n'est fournie, publication immédiate
        if ($scheduledAt === null) {
            $studioPost = $this->publisher->publish($studioPost, $request->user(), $request->ip(), $request->userAgent());
        } else {
            $studioPost->load(['account:id,name,display_name,handle,avatar_url,studio_theme,status', 'creator:id,name,email']);
        }

        return response()->json([
            'success' => true,
            'data' => $studioPost,
        ], 201);
    }

    /**
     * Déplace ou modifie une publication programmée du Studio.
     *
     * PATCH /admin/studio/posts/{id}
     */
    public function updatePost(Request $request, int|string $id): JsonResponse
    {
        /** @var StudioPost $studioPost */
        $studioPost = StudioPost::with('account')->findOrFail($id);

        $validated = $request->validate([
            'account_id' => ['sometimes', 'integer', 'exists:users,id'],
            'media' => ['sometimes', 'nullable'],
            'medias' => ['sometimes', 'nullable'],
            'caption' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'legende' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'hashtags' => ['sometimes', 'nullable'],
            'ai_generated' => ['sometimes', 'boolean'],
            'sound_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'series_id' => ['sometimes', 'nullable', 'integer', 'exists:series,id'],
            'episode_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'decalage_max_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
        ]);

        $updates = [];

        if (isset($validated['account_id'])) {
            $newAccount = User::findOrFail($validated['account_id']);
            if (! $newAccount->is_house_account) {
                throw ValidationException::withMessages([
                    'account_id' => ['Seuls les comptes maison du Studio BANGO peuvent être sélectionnés.'],
                ]);
            }
            if ($studioPost->status === 'published') {
                throw ValidationException::withMessages([
                    'account_id' => ['Impossible de changer le compte d\'une publication déjà diffusée.'],
                ]);
            }
            $updates['account_id'] = $newAccount->id;
        }

        if (array_key_exists('sound_id', $validated) && ! empty($validated['sound_id'])) {
            $this->assertRoyaltyFreeSound($validated['sound_id']);
            $updates['sound_id'] = $validated['sound_id'];
        }

        if ($request->has('media') || $request->has('medias')) {
            $updates['media'] = $this->publisher->normalizeMediaItems($request->input('media') ?? $request->input('medias'));
        }

        if (array_key_exists('caption', $validated) || array_key_exists('legende', $validated)) {
            $updates['caption'] = $validated['caption'] ?? $validated['legende'] ?? '';
        }

        if ($request->has('hashtags')) {
            $updates['hashtags'] = $this->normalizeHashtags($request->input('hashtags'));
        }

        if (array_key_exists('ai_generated', $validated)) {
            $updates['ai_generated'] = (bool) $validated['ai_generated'];
        }

        if (array_key_exists('series_id', $validated)) {
            $updates['series_id'] = $validated['series_id'];
        }

        if (array_key_exists('episode_number', $validated)) {
            $updates['episode_number'] = $validated['episode_number'];
        }

        if (array_key_exists('scheduled_at', $validated) || array_key_exists('decalage_max_minutes', $validated)) {
            if ($studioPost->status === 'published') {
                throw ValidationException::withMessages([
                    'scheduled_at' => ['Impossible de replanifier une publication déjà diffusée.'],
                ]);
            }

            $decalage = array_key_exists('decalage_max_minutes', $validated)
                ? (int) $validated['decalage_max_minutes']
                : (int) $studioPost->decalage_max_minutes;

            $rawScheduled = array_key_exists('scheduled_at', $validated)
                ? $validated['scheduled_at']
                : $studioPost->scheduled_at;

            $updates['decalage_max_minutes'] = $decalage;

            if ($rawScheduled) {
                $parsed = $rawScheduled instanceof Carbon ? $rawScheduled : $this->parseDoualaDateTime((string) $rawScheduled);
                $updates['scheduled_at'] = $parsed;
                $updates['effective_scheduled_at'] = $this->publisher->computeEffectiveSchedule($parsed, $decalage);
                $updates['status'] = 'scheduled';
            }
        }

        $studioPost->update($updates);

        // Si déjà publié et qu'on met à jour la légende ou ai_generated, répercuter sur le Post/Reel
        if ($studioPost->status === 'published') {
            $finalCaption = $this->publisher->buildFinalCaption($studioPost->caption, $studioPost->hashtags);
            if ($studioPost->published_post_id && $studioPost->publishedPost) {
                $studioPost->publishedPost->update([
                    'body' => $finalCaption,
                    'ai_generated' => (bool) $studioPost->ai_generated,
                ]);
            }
            if ($studioPost->published_reel_id && $studioPost->publishedReel) {
                $studioPost->publishedReel->update([
                    'caption' => $finalCaption,
                    'ai_generated' => (bool) $studioPost->ai_generated,
                ]);
            }
        }

        $accountHandle = $studioPost->fresh('account')->account?->handle ?? 'unknown';

        AdminAuditLog::logChainedEvent(
            event: 'studio.post.updated',
            operator: $request->user(),
            targetType: 'StudioPost',
            targetId: (string) $studioPost->id,
            targetLabel: "@{$accountHandle} ({$studioPost->type})",
            context: [
                'studio_post_id' => $studioPost->id,
                'account_id' => $studioPost->account_id,
                'account_handle' => $accountHandle,
                'updated_fields' => array_keys($updates),
                'scheduled_at' => $studioPost->scheduled_at?->toIso8601String(),
                'effective_scheduled_at' => $studioPost->effective_scheduled_at?->toIso8601String(),
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json([
            'success' => true,
            'data' => $studioPost->fresh(['account:id,name,display_name,handle,avatar_url,studio_theme,status', 'creator:id,name,email']),
        ]);
    }

    /**
     * Supprime une publication programmée (et retire la publication diffusée le cas échéant).
     *
     * DELETE /admin/studio/posts/{id}
     */
    public function destroyPost(Request $request, int|string $id): JsonResponse
    {
        /** @var StudioPost $studioPost */
        $studioPost = StudioPost::with(['account', 'publishedPost', 'publishedReel'])->findOrFail($id);
        $accountHandle = $studioPost->account?->handle ?? 'unknown';
        $accountId = $studioPost->account_id;
        $type = $studioPost->type;

        if ($studioPost->publishedPost) {
            $studioPost->publishedPost->delete();
        }

        if ($studioPost->publishedReel) {
            $studioPost->publishedReel->delete();
        }

        $studioPost->delete();

        AdminAuditLog::logChainedEvent(
            event: 'studio.post.deleted',
            operator: $request->user(),
            targetType: 'StudioPost',
            targetId: (string) $id,
            targetLabel: "@{$accountHandle} ({$type})",
            context: [
                'studio_post_id' => (int) $id,
                'account_id' => $accountId,
                'account_handle' => $accountHandle,
                'type' => $type,
            ],
            ip: $request->ip(),
            userAgent: $request->userAgent()
        );

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatHouseAccount(User $account, int $scheduledCount = 0): array
    {
        return [
            'id' => $account->id,
            'name' => $account->display_name ?: $account->name,
            'display_name' => $account->display_name ?: $account->name,
            'pseudo' => $account->handle,
            'handle' => $account->handle,
            'email' => $account->email,
            'photo' => $account->avatar_url,
            'avatar_url' => $account->avatar_url,
            'bio' => $account->bio,
            'theme' => $account->studio_theme,
            'studio_theme' => $account->studio_theme,
            'status' => $account->status ?? 'active',
            'is_active' => ($account->status ?? 'active') === 'active',
            'is_house_account' => true,
            'studio_label' => 'Studio BANGO',
            'city_id' => $account->city_id,
            'city' => $account->cityName(),
            'neighbourhood_id' => $account->neighbourhood_id,
            'neighbourhood' => $account->neighbourhoodName(),
            'posts_count' => (int) ($account->posts_count ?? $account->posts()->count()),
            'reels_count' => (int) ($account->reels_count ?? $account->reels()->count()),
            'scheduled_posts_count' => $scheduledCount,
            'created_at' => $account->created_at?->toIso8601String(),
        ];
    }

    protected function assertNoRealPortraitUrl(?string $url): void
    {
        if (empty($url)) {
            return;
        }

        $lower = strtolower($url);
        if (str_contains($lower, 'unsplash.com') || str_contains($lower, 'pexels.com') || str_contains($lower, 'randomuser.me')) {
            throw ValidationException::withMessages([
                'photo' => ['Un compte maison est un personnage : utilisez une illustration ou un avatar de personnage, jamais la photo d\'une vraie personne (Unsplash/banque photo).'],
            ]);
        }
    }

    protected function assertRoyaltyFreeSound(string $soundId): void
    {
        $sound = Sound::find($soundId);
        if (! $sound || $sound->is_removed || $sound->rights_status !== 'verified') {
            throw ValidationException::withMessages([
                'sound_id' => ['Le son sélectionné est introuvable ou ses droits ne sont pas vérifiés.'],
            ]);
        }

        if ($sound->license_type !== 'royalty_free' && ! in_array($sound->provenance, ['bango', 'royalty_free'], true)) {
            throw ValidationException::withMessages([
                'sound_id' => ['Seuls les sons libres de droits (royalty_free / catalogue BANGO) sont autorisés pour le Studio.'],
            ]);
        }
    }

    protected function ensureStudioMention(?string $bio): string
    {
        $clean = trim((string) $bio);
        if ($clean === '') {
            return 'Personnage Studio BANGO';
        }

        if (stripos($clean, 'Studio BANGO') === false) {
            return mb_substr($clean, 0, 480).' · Studio BANGO';
        }

        return $clean;
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeHashtags(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }

        if (is_string($raw)) {
            $parts = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } elseif (is_array($raw)) {
            $parts = $raw;
        } else {
            return [];
        }

        $tags = [];
        foreach ($parts as $part) {
            if (! is_string($part)) {
                continue;
            }
            $clean = ltrim(trim($part), '#');
            if ($clean !== '') {
                $tags[] = $clean;
            }
        }

        return array_values(array_unique($tags));
    }

    protected function parseDoualaDateTime(string $value): Carbon
    {
        // Si la chaîne ne porte pas d'offset explicite (ni Z, ni +HH:MM), l'interpréter en Africa/Douala
        if (! preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', trim($value))) {
            return Carbon::parse($value, 'Africa/Douala')->utc();
        }

        return Carbon::parse($value)->utc();
    }
}
