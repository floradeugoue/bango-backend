<?php

namespace App\Http\Controllers\Reel;

use App\Http\Controllers\Controller;
use App\Services\Reel\ReelBrandingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReelBrandedController extends Controller
{
    public function __construct(
        protected ReelBrandingService $brandingService
    ) {}

    /**
     * Fournit la version marquée d'une vidéo.
     * 200 { "url": "…/branded.mp4", "ready": true }
     * 202 { "ready": false } pendant la fabrication
     * 404 si le reel est introuvable, inaccessible ou interdit au téléchargement
     * 503 { "kind": "branding_failed" } en cas d'échec de fabrication
     */
    public function show(string $id, Request $request): JsonResponse
    {
        return $this->brandingService->serveBrandedVideo($id, $request->user());
    }
}
