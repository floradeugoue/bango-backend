<?php

namespace App\Services\Reel;

use App\Enums\Reel\ReelStatus;
use App\Jobs\Reel\GenerateBrandedReelVideoJob;
use App\Models\Reel\Reel;
use App\Models\User;
use App\Services\Media\MediaStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReelBrandingService
{
    public function __construct(
        protected MediaStorageService $mediaStorage,
        protected ReelFeedService $feedService
    ) {}

    /**
     * Génère la version marquée d'un Reel via le script marquer.sh (animation « Éclat »).
     * En cas d'échec (script absent, ffmpeg en erreur, code de sortie non nul ou fichier vide) :
     * marque branded_status = 'failed' et ne copie jamais la vidéo d'origine sans marque.
     */
    public function generateBrandedVideo(Reel $reel): ?string
    {
        $reel->refresh();
        $reel->loadMissing('user');

        $sourceVideoUrl = $reel->video_url ?? $reel->original_video_url;
        if (empty($sourceVideoUrl)) {
            $reel->update([
                'branded_status' => 'failed',
                'branded_video_url' => null,
            ]);

            return null;
        }

        $scriptPath = $this->resolveBrandingScriptPath();
        if (! $scriptPath || ! is_file($scriptPath)) {
            Log::error("ReelBrandingService: Script marquer.sh introuvable pour le Reel {$reel->id}.");
            $reel->update([
                'branded_status' => 'failed',
                'branded_video_url' => null,
            ]);

            return null;
        }

        $reel->update(['branded_status' => 'processing']);

        $disk = config('media.disk', 'public');
        $diskInstance = Storage::disk($disk);

        $driver = config("filesystems.disks.{$disk}.driver", 'local');
        $isRemoteDisk = in_array($driver, ['s3', 'r2', 'ftp', 'sftp'], true) || in_array($disk, ['r2', 'r2_private'], true);
        $isLocalDisk = ! $isRemoteDisk;

        $uniqueId = (string) Str::uuid();
        $tempLocalDir = storage_path('app/temp/branded_'.$uniqueId);
        if (! is_dir($tempLocalDir)) {
            @mkdir($tempLocalDir, 0755, true);
        }

        $relativeBrandedPath = "reels/branded/{$reel->id}/branded.mp4";
        $absoluteBrandedPath = $isLocalDisk ? $diskInstance->path($relativeBrandedPath) : "{$tempLocalDir}/branded.mp4";

        $outputDir = dirname($absoluteBrandedPath);
        if (! is_dir($outputDir)) {
            @mkdir($outputDir, 0755, true);
        }

        try {
            $localSourceFile = $this->resolveLocalInputFile($sourceVideoUrl, $disk, $tempLocalDir);
            if (! $localSourceFile || ! is_file($localSourceFile)) {
                Log::error("ReelBrandingService: Fichier source introuvable pour le Reel {$reel->id}.");
                $reel->update([
                    'branded_status' => 'failed',
                    'branded_video_url' => null,
                ]);

                return null;
            }

            $rawHandle = (string) ($reel->user?->handle ?? 'bango');
            $cleanHandle = ltrim(trim($rawHandle), '@') ?: 'bango';
            $locale = strtolower((string) ($reel->language ?: ($reel->user?->locale ?: 'fr')));
            $locale = str_starts_with($locale, 'en') ? 'en' : 'fr';

            $process = Process::timeout(240)->run([
                'bash',
                $scriptPath,
                $localSourceFile,
                $absoluteBrandedPath,
                $cleanHandle,
                $locale,
            ]);

            if (! $process->successful() || ! is_file($absoluteBrandedPath) || filesize($absoluteBrandedPath) <= 0) {
                Log::error("ReelBrandingService: Échec marquer.sh pour le Reel {$reel->id} (exit={$process->exitCode()}): ".$process->errorOutput());
                if (is_file($absoluteBrandedPath)) {
                    @unlink($absoluteBrandedPath);
                }
                $reel->update([
                    'branded_status' => 'failed',
                    'branded_video_url' => null,
                ]);

                return null;
            }

            if (! $isLocalDisk) {
                $fh = fopen($absoluteBrandedPath, 'r');
                $diskInstance->put($relativeBrandedPath, $fh);
                if (is_resource($fh)) {
                    fclose($fh);
                }
            }

            $reel->update([
                'branded_video_url' => $relativeBrandedPath,
                'branded_status' => 'ready',
            ]);

            Log::info("ReelBrandingService: Version marquée générée avec succès pour le Reel {$reel->id}.");

            return $relativeBrandedPath;
        } catch (\Throwable $e) {
            Log::error("ReelBrandingService: Exception lors du marquage du Reel {$reel->id}: ".$e->getMessage());
            $reel->update([
                'branded_status' => 'failed',
                'branded_video_url' => null,
            ]);

            return null;
        } finally {
            if (is_dir($tempLocalDir)) {
                $tempFiles = glob("{$tempLocalDir}/*");
                if (is_array($tempFiles)) {
                    foreach ($tempFiles as $tFile) {
                        if (is_file($tFile)) {
                            @unlink($tFile);
                        }
                    }
                }
                @rmdir($tempLocalDir);
            }
        }
    }

    /**
     * Traite et répond à la requête GET /api/reels/{id}/branded.
     * Applique les mêmes droits que GET /api/reels/{id} (visibilité, blocages, modération, suppression).
     * 200 si prêt, 202 si en fabrication, 404 si inaccessible/interdit, 503 si branding_failed.
     */
    public function serveBrandedVideo(string $id, ?User $viewer = null): JsonResponse
    {
        if (! Str::isUuid($id)) {
            return response()->json([
                'success' => false,
                'message' => 'Reel introuvable.',
            ], 404);
        }

        // Même contrôle de visibilité, compte privé, blocages, modération et suppression que GET /api/reels/{id}
        $reel = $this->feedService->getReel($id, $viewer);

        if (! $reel) {
            return response()->json([
                'success' => false,
                'message' => 'Reel introuvable ou indisponible.',
            ], 404);
        }

        // 1. Contrôle de l'autorisation de téléchargement
        if ($reel->allow_download === false) {
            return response()->json([
                'success' => false,
                'message' => 'Le téléchargement de cette vidéo n\'est pas autorisé par l\'auteur.',
            ], 404);
        }

        if ($reel->user && ! $reel->user->allowsVideoDownloads()) {
            return response()->json([
                'success' => false,
                'message' => 'Le créateur n\'autorise pas le téléchargement de ses vidéos.',
            ], 404);
        }

        // 2. En cas d'échec de fabrication : 503 { "kind": "branding_failed" }
        if ($reel->branded_status === 'failed') {
            return response()->json([
                'kind' => 'branding_failed',
            ], 503);
        }

        // 3. Si la version marquée est déjà prête
        if (in_array($reel->branded_status, ['ready', 'completed'], true) && ! empty($reel->branded_video_url)) {
            $url = $this->mediaStorage->getUrl($reel->branded_video_url);

            return response()->json([
                'url' => $url,
                'ready' => true,
            ], 200);
        }

        // 4. Fabrication en file d'attente (ShouldQueue) uniquement, jamais dans la requête
        if ($reel->status === ReelStatus::Ready && $reel->branded_status !== 'processing') {
            $reel->update(['branded_status' => 'processing']);
            GenerateBrandedReelVideoJob::dispatch($reel)->onQueue('ffmpeg');
        }

        return response()->json([
            'ready' => false,
        ], 202);
    }

    /**
     * Résout le chemin du script marquer.sh (configuration ou emplacements standards).
     */
    protected function resolveBrandingScriptPath(): ?string
    {
        $configured = config('media.branding_script_path');
        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return $configured;
        }

        $candidates = [
            base_path('docs/marque-video/marquer.sh'),
            base_path('scripts/marque-video/marquer.sh'),
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Résout un fichier vidéo source local pour marquer.sh.
     */
    protected function resolveLocalInputFile(string $urlOrPath, string $disk, string $tempDir): ?string
    {
        $diskInstance = Storage::disk($disk);
        $cleanPath = $urlOrPath;
        $cleanPath = preg_replace('#^https?://[^/]+/#', '', $cleanPath);
        $cleanPath = preg_replace('#^/?storage/#', '', $cleanPath);
        $cleanPath = ltrim((string) $cleanPath, '/');

        try {
            if ($diskInstance->exists($cleanPath)) {
                $driver = config("filesystems.disks.{$disk}.driver", 'local');
                if (in_array($driver, ['local', 'public'], true)) {
                    return $diskInstance->path($cleanPath);
                }

                $localFile = $tempDir.'/source_'.basename($cleanPath);
                $stream = $diskInstance->readStream($cleanPath);
                if ($stream) {
                    $dest = fopen($localFile, 'w');
                    stream_copy_to_stream($stream, $dest);
                    fclose($dest);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    return $localFile;
                }
            }
        } catch (\Throwable $e) {
            Log::debug("ReelBrandingService: Exception résolution fichier: {$e->getMessage()}");
        }

        if (is_file($urlOrPath)) {
            return $urlOrPath;
        }

        return null;
    }
}
