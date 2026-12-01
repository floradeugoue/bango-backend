<?php

namespace App\Http\Controllers\Assistant;

use App\Enums\Message\MessageType;
use App\Http\Controllers\Controller;
use App\Http\Resources\Message\ConversationResource;
use App\Models\User;
use App\Services\Message\MessageThreadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssistantController extends Controller
{
    public function __construct(
        protected MessageThreadService $threadService
    ) {}

    /**
     * Récupère ou initialise la conversation synchronisée avec l'Assistant Bango.
     *
     * GET /api/assistant/thread
     * GET /api/messages/assistant
     */
    public function thread(Request $request): JsonResponse
    {
        $user = $request->user();
        $assistant = User::getAssistant();

        $conversation = $this->threadService->getOrCreateDirectConversation(
            user: $user,
            peerId: $assistant->id,
            metadata: ['is_assistant' => true, 'channel' => 'system_assistant']
        );

        // Si la conversation est neuve et n'a pas encore de messages, créer le message d'accueil initial (tutoiement, FR/EN selon locale)
        if ($conversation->messages()->count() === 0) {
            $displayName = trim((string) ($user->display_name ?: ($user->name ?: '')));
            $locale = strtolower((string) ($user->locale ?? 'fr'));

            if (str_starts_with($locale, 'en')) {
                $greeting = $displayName !== '' ? "Hi {$displayName}! " : 'Hi! ';
                $body = "{$greeting}I'm the BANGO Assistant. I'm here to help you find your way around the app, answer your questions, and show you its features.";
            } else {
                $greeting = $displayName !== '' ? "Salut {$displayName} ! " : 'Salut ! ';
                $body = "{$greeting}Je suis l'Assistant BANGO. Je suis là pour t'aider à naviguer dans l'appli, répondre à tes questions et te faire découvrir ses fonctionnalités.";
            }

            $conversation->messages()->create([
                'sender_id' => $assistant->id,
                'body' => $body,
                'type' => MessageType::Text,
                'metadata' => [
                    'automated' => true,
                    'system_assistant' => true,
                    'locale' => str_starts_with($locale, 'en') ? 'en' : 'fr',
                ],
            ]);
            $conversation->touch();
        }

        $conversation->load(['members.user', 'messages' => fn ($q) => $q->latest()->limit(30)]);

        return (new ConversationResource($conversation))
            ->response()
            ->setStatusCode(200);
    }
}
