<?php

namespace App\Services\Admin\Studio;

use App\Enums\Media\MediaProcessingStatus;
use App\Enums\Reel\ReelStatus;
use App\Enums\Square\PostAudience;
use App\Enums\Square\PostMediaKind;
use App\Jobs\Reel\ProcessReelVideoJob;
use App\Models\Admin\AdminAuditLog;
use App\Models\Reel\Reel;
use App\Models\Reel\Series;
use App\Models\Square\Post;
use App\Models\Square\PostMedia;
use App\Models\Studio\StudioPost;
use App\Models\User;
use App\Services\Square\HashtagExtractionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class StudioPublisherService
{
    /**
     * Calcule l'horodatage effectif de publication en appliquant un décalage aléatoire (en fuseau Africa/Douala).
     */
    public function computeEffectiveSchedule(Carbon $scheduledAt, int $decalageMaxMinutes = 0): Carbon
    {
        $maxMinutes = max(0, $decalageMaxMinutes);
        if ($maxMinutes === 0) {
            return $scheduledAt->copy()->utc();
        }

        $offsetSeconds = random_int(0, $maxMinutes * 60);

        return $scheduledAt->copy()->addSeconds($offsetSeconds)->utc();
    }

    /**
     * Construit le texte complet de légende en y intégrant les hashtags non encore présents.
     *
     * @param  array<int, string>|null  $hashtags
     */
    public function buildFinalCaption(?string $caption, ?array $hashtags): string
    {
        $text = trim((string) $caption);
        if (empty($hashtags)) {
            return $text;
        }

        $normalizedTags = [];
        foreach ($hashtags as $tag) {
            $clean = ltrim(trim((string) $tag), '#');
            if ($clean !== '') {
                $formatted = '#'.$clean;
                if ($text === '' || stripos($text, $formatted) === false) {
                    $normalizedTags[] = $formatted;
                }
            }
        }

        if (! empty($normalizedTags)) {
            $suffix = implode(' ', array_unique($normalizedTags));
            $text = $text !== '' ? "{$text}\n\n{$suffix}" : $suffix;
        }

        return $text;
    }

    /**
     * Publie immédiatement un élément StudioPost sur le Square ou dans les Réels.
     */
    public function publish(StudioPost $studioPost, ?User $operator = null, ?string $ip = null, ?string $userAgent = null): StudioPost
    {
        return DB::transaction(function () use ($studioPost, $operator, $ip, $userAgent) {
            /** @var StudioPost $locked */
            $locked = StudioPost::lockForUpdate()->findOrFail($studioPost->id);

            if ($locked->status === 'published') {
                return $locked;
            }

            /** @var User|null $account */
            $account = User::find($locked->account_id);
            if (! $account || ! $account->is_house_account) {
                $locked->update([
                    'status' => 'failed',
                    'error_message' => 'Le compte sélectionné n\'est pas un compte maison Studio BANGO.',
                ]);

                throw new RuntimeException('Publication refusée : seuls les comptes maison peuvent publier via le Studio.');
            }

            if ($account->status !== 'active') {
                $locked->update([
                    'status' => 'failed',
                    'error_message' => 'Le compte maison est actuellement en pause ou inactif.',
                ]);

                throw new RuntimeException('Publication refusée : ce compte maison est en pause.');
            }

            $finalCaption = $this->buildFinalCaption($locked->caption, $locked->hashtags);
            $now = Carbon::now();
            $mediaList = $this->normalizeMediaItems($locked->media);

            if ($locked->type === 'reel') {
                $firstMedia = $mediaList[0] ?? [];
                $videoUrl = $firstMedia['url'] ?? null;
                if (empty($videoUrl)) {
                    $locked->update([
                        'status' => 'failed',
                        'error_message' => 'URL vidéo manquante pour le Réel Studio.',
                    ]);

                    throw new RuntimeException('Une URL vidéo est requise pour publier un Réel.');
                }

                $reel = Reel::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $account->id,
                    'sound_id' => $locked->sound_id,
                    'series_id' => $locked->series_id,
                    'episode_number' => $locked->episode_number,
                    'caption' => $finalCaption,
                    'language' => $account->locale ?: 'fr',
                    'video_url' => $videoUrl,
                    'thumbnail_url' => $firstMedia['thumbnail_url'] ?? $firstMedia['poster_url'] ?? null,
                    'duration' => (int) ($firstMedia['duration'] ?? 30),
                    'status' => ReelStatus::Processing,
                    'allow_download' => true,
                    'ai_generated' => (bool) $locked->ai_generated,
                    'published_at' => $now,
                ]);

                ProcessReelVideoJob::dispatch($reel)->afterCommit();

                if ($locked->series_id) {
                    Series::find($locked->series_id)?->refreshEpisodesCount();
                }

                $locked->update([
                    'status' => 'published',
                    'published_at' => $now,
                    'published_reel_id' => $reel->id,
                    'error_message' => null,
                ]);
            } else {
                $placeCity = $account->cityName();
                $placeHood = $account->neighbourhoodName();
                $placeLabel = collect([$placeCity, $placeHood])->filter()->join(', ') ?: null;

                $post = Post::create([
                    'user_id' => $account->id,
                    'body' => $finalCaption,
                    'language' => $account->locale ?: 'fr',
                    'audience' => PostAudience::Public,
                    'comments_closed' => false,
                    'allow_share' => true,
                    'hide_likes' => false,
                    'place_label' => $placeLabel,
                    'place_city' => $placeCity,
                    'place_neighbourhood' => $placeHood,
                    'ai_generated' => (bool) $locked->ai_generated,
                ]);

                foreach ($mediaList as $index => $item) {
                    if (empty($item['url'])) {
                        continue;
                    }
                    $isVideo = ($item['kind'] ?? 'photo') === 'video';
                    PostMedia::create([
                        'post_id' => $post->id,
                        'media_url' => $item['url'],
                        'poster_url' => $item['poster_url'] ?? $item['thumbnail_url'] ?? ($isVideo ? null : $item['url']),
                        'media_type' => $isVideo ? PostMediaKind::Video : PostMediaKind::Photo,
                        'mime_type' => $item['mime_type'] ?? ($isVideo ? 'video/mp4' : 'image/jpeg'),
                        'width' => $item['width'] ?? 1080,
                        'height' => $item['height'] ?? 1080,
                        'duration' => $item['duration'] ?? null,
                        'display_order' => $index,
                        'status' => MediaProcessingStatus::Completed,
                        'processed_at' => $now,
                    ]);
                }

                if ($finalCaption !== '') {
                    app(HashtagExtractionService::class)->syncPostHashtags($post, $finalCaption);
                }

                $locked->update([
                    'status' => 'published',
                    'published_at' => $now,
                    'published_post_id' => $post->id,
                    'error_message' => null,
                ]);
            }

            $auditOperator = $operator ?? ($locked->created_by_id ? User::find($locked->created_by_id) : null);

            AdminAuditLog::logChainedEvent(
                event: 'studio.post.published',
                operator: $auditOperator,
                targetType: 'StudioPost',
                targetId: (string) $locked->id,
                targetLabel: "@{$account->handle} ({$locked->type})",
                context: [
                    'studio_post_id' => $locked->id,
                    'account_id' => $account->id,
                    'account_handle' => $account->handle,
                    'created_by_id' => $locked->created_by_id,
                    'type' => $locked->type,
                    'ai_generated' => (bool) $locked->ai_generated,
                    'published_post_id' => $locked->published_post_id,
                    'published_reel_id' => $locked->published_reel_id,
                ],
                ip: $ip,
                userAgent: $userAgent
            );

            return $locked->fresh(['account', 'creator', 'publishedPost', 'publishedReel']);
        });
    }

    /**
     * Normalise le tableau de médias fourni au Studio.
     *
     * @return array<int, array<string, mixed>>
     */
    public function normalizeMediaItems(mixed $rawMedia): array
    {
        if (empty($rawMedia)) {
            return [];
        }

        if (is_string($rawMedia)) {
            return [[
                'url' => $rawMedia,
                'kind' => $this->guessMediaKind($rawMedia),
            ]];
        }

        if (! is_array($rawMedia)) {
            return [];
        }

        // Objet unique avec clé 'url' ou 'video_url'
        if (isset($rawMedia['url']) || isset($rawMedia['video_url']) || isset($rawMedia['media_url'])) {
            $url = (string) ($rawMedia['url'] ?? $rawMedia['video_url'] ?? $rawMedia['media_url']);

            return [[
                'url' => $url,
                'kind' => $rawMedia['kind'] ?? $rawMedia['type'] ?? $this->guessMediaKind($url),
                'thumbnail_url' => $rawMedia['thumbnail_url'] ?? $rawMedia['poster_url'] ?? null,
                'poster_url' => $rawMedia['poster_url'] ?? $rawMedia['thumbnail_url'] ?? null,
                'duration' => $rawMedia['duration'] ?? null,
                'mime_type' => $rawMedia['mime_type'] ?? null,
                'width' => $rawMedia['width'] ?? null,
                'height' => $rawMedia['height'] ?? null,
            ]];
        }

        $normalized = [];
        foreach ($rawMedia as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $normalized[] = [
                    'url' => trim($entry),
                    'kind' => $this->guessMediaKind($entry),
                ];
            } elseif (is_array($entry)) {
                $url = (string) ($entry['url'] ?? $entry['video_url'] ?? $entry['media_url'] ?? '');
                if ($url !== '') {
                    $normalized[] = [
                        'url' => $url,
                        'kind' => $entry['kind'] ?? $entry['type'] ?? $this->guessMediaKind($url),
                        'thumbnail_url' => $entry['thumbnail_url'] ?? $entry['poster_url'] ?? null,
                        'poster_url' => $entry['poster_url'] ?? $entry['thumbnail_url'] ?? null,
                        'duration' => $entry['duration'] ?? null,
                        'mime_type' => $entry['mime_type'] ?? null,
                        'width' => $entry['width'] ?? null,
                        'height' => $entry['height'] ?? null,
                    ];
                }
            }
        }

        return $normalized;
    }

    protected function guessMediaKind(string $url): string
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (str_ends_with($path, '.mp4') || str_ends_with($path, '.mov') || str_ends_with($path, '.m3u8') || str_ends_with($path, '.webm')) {
            return 'video';
        }

        return 'photo';
    }
}
