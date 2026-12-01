<?php

namespace App\Console\Commands\Studio;

use App\Models\Studio\StudioPost;
use App\Services\Admin\Studio\StudioPublisherService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishStudioPostsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'studio:publish {--limit=50 : Nombre maximum de publications dues à traiter par exécution}';

    /**
     * @var string
     */
    protected $description = 'Publie les publications et Réels programmés par le Studio BANGO arrivés à échéance (fuseau Africa/Douala)';

    public function handle(StudioPublisherService $publisher): int
    {
        $nowUtc = Carbon::now('Africa/Douala')->utc();
        $limit = max(1, (int) $this->option('limit'));

        $duePosts = StudioPost::query()
            ->where('status', 'scheduled')
            ->where(function ($query) use ($nowUtc) {
                $query->where('effective_scheduled_at', '<=', $nowUtc)
                    ->orWhere(function ($sub) use ($nowUtc) {
                        $sub->whereNull('effective_scheduled_at')
                            ->where('scheduled_at', '<=', $nowUtc);
                    });
            })
            ->orderBy('effective_scheduled_at')
            ->limit($limit)
            ->get();

        if ($duePosts->isEmpty()) {
            return self::SUCCESS;
        }

        $publishedCount = 0;

        foreach ($duePosts as $studioPost) {
            try {
                $publisher->publish($studioPost);
                $publishedCount++;
            } catch (Throwable $e) {
                Log::warning("Échec de publication StudioPost #{$studioPost->id} : {$e->getMessage()}");
            }
        }

        $this->info("Studio BANGO : {$publishedCount} publication(s) diffusée(s).");

        return self::SUCCESS;
    }
}
