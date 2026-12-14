<?php

namespace App\Http\Controllers\Support;

use App\Http\Controllers\Controller;
use App\Mail\Support\PublicFormSubmissionMail;
use App\Models\Support\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class ContactMessageController extends Controller
{
    /**
     * Formulaire public « Écris-nous » de la page Aide du site bangoapp.com.
     *
     * POST /api/contact/public
     */
    public function storePublic(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'topic' => ['required', 'string', 'in:general,partner,privacy,security,bug'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'locale' => ['nullable', 'string', 'in:fr,en'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok' => false,
                'message' => 'Les informations fournies sont incomplètes ou invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $topic = strtolower(trim((string) $validated['topic']));
        $name = trim((string) $validated['name']);
        $email = strtolower(trim((string) $validated['email']));
        $body = trim((string) $validated['message']);
        $locale = strtolower((string) ($validated['locale'] ?? 'fr'));
        $recipient = $this->resolveRecipientEmail($topic);

        $contactMessage = ContactMessage::create([
            'topic' => $topic,
            'name' => $name,
            'email' => $email,
            'message' => $body,
            'locale' => $locale,
            'recipient_email' => $recipient,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        try {
            Mail::to($recipient)->queue(new PublicFormSubmissionMail(
                mailSubject: "[BANGO Contact · {$topic}] {$name}",
                heading: "Nouveau message depuis le site bangoapp.com (#{$contactMessage->id})",
                fields: [
                    'Sujet' => $topic,
                    'Nom' => $name,
                    'E-mail' => $email,
                    'Langue' => $locale,
                    'Message' => $body,
                ],
                replyToEmail: $email,
                replyToName: $name,
            ));
        } catch (\Throwable $e) {
            Log::warning("ContactMessageController: échec mise en file e-mail #{$contactMessage->id}: ".$e->getMessage());
        }

        return response()->json(['ok' => true], 201);
    }

    protected function resolveRecipientEmail(string $topic): string
    {
        return match ($topic) {
            'privacy' => (string) config('services.contact.privacy_email', 'confidentialite@bangoapp.com'),
            'security' => (string) config('services.contact.security_email', 'securite@bangoapp.com'),
            default => (string) config('services.contact.general_email', 'contact@bangoapp.com'),
        };
    }
}
