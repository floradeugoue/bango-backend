<?php

namespace App\Console\Commands\Square;

use App\Enums\Media\MediaProcessingStatus;
use App\Enums\Square\PostAudience;
use App\Enums\Square\PostMediaKind;
use App\Models\Square\Post;
use App\Models\Square\PostMedia;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;

class InjectSquarePostsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'square:inject
                            {--count=5 : Nombre de posts à injecter dans le Square}
                            {--all : Injecter tous les posts restants du réservoir}';

    /**
     * @var string
     */
    protected $description = '[LOCAL UNIQUEMENT] Injecte des posts de démonstration uniquement depuis des comptes maison Studio BANGO (sans engagement automatique)';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('square:inject est désactivé en production. Utilisez le Studio BANGO (/admin/studio/posts et studio:publish).');

            return self::FAILURE;
        }

        $postsFile = database_path('data/bango_square_posts.json');
        if (! file_exists($postsFile)) {
            $this->error("Fichier de posts introuvable : {$postsFile}");

            return self::FAILURE;
        }

        $allPosts = json_decode((string) file_get_contents($postsFile), true);
        if (empty($allPosts)) {
            $this->error('Aucun post disponible dans le fichier.');

            return self::FAILURE;
        }

        // Strictement limité aux comptes maison actifs : aucun repli sur les vrais comptes
        $houseAccounts = User::query()
            ->where('is_house_account', true)
            ->where('status', 'active')
            ->get();

        if ($houseAccounts->isEmpty()) {
            $this->error('Aucun compte maison actif trouvé. Aucun repli sur de vrais utilisateurs n\'est autorisé.');

            return self::FAILURE;
        }

        $existingKeys = Post::whereIn('idempotency_key', array_column($allPosts, 'id'))
            ->pluck('idempotency_key')
            ->flip()
            ->all();

        $pendingPosts = array_filter($allPosts, fn ($p) => ! isset($existingKeys[$p['id']]));
        $pendingCount = count($pendingPosts);

        if ($pendingCount === 0) {
            $this->warn('Tous les posts du réservoir ont déjà été publiés.');

            return self::SUCCESS;
        }

        $countToInject = $this->option('all') ? $pendingCount : (int) $this->option('count');
        $countToInject = min($countToInject, $pendingCount);
        $postsToProcess = array_slice($pendingPosts, 0, $countToInject);

        $now = Carbon::now();
        $injected = 0;

        foreach ($postsToProcess as $idx => $postData) {
            $author = $houseAccounts->random();
            $createdAt = (clone $now)->subMinutes(($countToInject - $idx - 1) * random_int(2, 6));

            $post = Post::create([
                'user_id' => $author->id,
                'body' => $postData['body'],
                'language' => $postData['language'] ?? 'fr',
                'audience' => PostAudience::Public,
                'comments_closed' => false,
                'allow_share' => true,
                'hide_likes' => false,
                'place_label' => $postData['place_label'] ?? null,
                'place_city' => $author->city,
                'place_neighbourhood' => $author->neighbourhood,
                'idempotency_key' => $postData['id'],
                'likes_count' => 0,
                'comments_count' => 0,
                'views_count' => 0,
                'ai_generated' => (bool) ($postData['ai_generated'] ?? false),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            if (! empty($postData['photo_url'])) {
                PostMedia::create([
                    'post_id' => $post->id,
                    'media_url' => $postData['photo_url'],
                    'poster_url' => $postData['photo_url'],
                    'media_type' => PostMediaKind::Photo,
                    'mime_type' => 'image/jpeg',
                    'file_size' => 245000,
                    'width' => 1080,
                    'height' => 1080,
                    'display_order' => 0,
                    'status' => MediaProcessingStatus::Completed,
                    'processed_at' => $createdAt,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            $injected++;
        }

        $this->info("{$injected} post(s) publié(s) depuis les comptes maison (sans faux J'aime ni faux commentaires).");

        return self::SUCCESS;
    }
}
