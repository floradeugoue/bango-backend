<?php

namespace App\Http\Controllers\Support;

use App\Http\Controllers\Controller;
use App\Mail\Support\PublicFormSubmissionMail;
use App\Models\Support\ContactRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class ContactRequestController extends Controller
{
    /**
     * Formulaire public « Être recontacté » du site bangoapp.com (propriétaire, agent, artiste).
     *
     * POST /api/contact-requests/public
     */
    public function storePublic(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'type' => ['required', 'string', 'in:owner,agent,artist'],
            'name' => ['required', 'string', 'max:120'],
            'contact' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'neighbourhood' => ['nullable', 'string', 'max:100'],
            'units_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'links' => ['nullable', 'array', 'max:3'],
            'links.*' => ['required', 'string', 'url', 'max:500'],
            'message' => ['nullable', 'string', 'max:1000'],
            'locale' => ['nullable', 'string', 'in:fr,en'],
            'consent' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok' => false,
                'message' => 'Les informations fournies sont incomplètes ou invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        if (! $validated['consent']) {
            return response()->json([
                'ok' => false,
                'message' => 'Le consentement préalable est obligatoire pour être recontacté.',
                'errors' => [
                    'consent' => ['Vous devez accepter d\'être recontacté par BANGO.'],
                ],
            ], 422);
        }

        $contact = trim((string) $validated['contact']);
        $isEmail = filter_var($contact, FILTER_VALIDATE_EMAIL) !== false;
        $cleanPhone = preg_replace('/[\s\-\(\)\.]/', '', $contact);
        $isPhone = preg_match('/^\+?[0-9]{6,20}$/', (string) $cleanPhone) === 1;

        if (! $isEmail && ! $isPhone) {
            return response()->json([
                'ok' => false,
                'message' => 'Le contact fourni doit être une adresse e-mail valide ou un numéro de téléphone valide.',
                'errors' => [
                    'contact' => ['Format de contact invalide (adresse e-mail ou numéro attendu).'],
                ],
            ], 422);
        }

        $normalizedContact = $isEmail ? strtolower($contact) : (string) $cleanPhone;
        $links = isset($validated['links']) ? array_values($validated['links']) : null;

        $entry = ContactRequest::create([
            'type' => strtolower(trim((string) $validated['type'])),
            'name' => trim((string) $validated['name']),
            'contact' => $normalizedContact,
            'city' => isset($validated['city']) && trim((string) $validated['city']) !== '' ? trim((string) $validated['city']) : null,
            'neighbourhood' => isset($validated['neighbourhood']) && trim((string) $validated['neighbourhood']) !== '' ? trim((string) $validated['neighbourhood']) : null,
            'units_count' => $validated['units_count'] ?? null,
            'links' => ! empty($links) ? $links : null,
            'message' => isset($validated['message']) && trim((string) $validated['message']) !== '' ? trim((string) $validated['message']) : null,
            'locale' => strtolower((string) ($validated['locale'] ?? 'fr')),
            'consent' => true,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        try {
            $recipient = (string) config('services.contact.general_email', 'contact@bangoapp.com');
            Mail::to($recipient)->queue(new PublicFormSubmissionMail(
                mailSubject: "[BANGO Demande · {$entry->type}] {$entry->name}",
                heading: "Nouvelle demande « Être recontacté » depuis bangoapp.com (#{$entry->id})",
                fields: [
                    'Type' => $entry->type,
                    'Nom' => $entry->name,
                    'Contact' => $entry->contact,
                    'Ville' => $entry->city,
                    'Quartier' => $entry->neighbourhood,
                    'Nombre de biens' => $entry->units_count,
                    'Liens' => $entry->links,
                    'Message' => $entry->message,
                    'Langue' => $entry->locale,
                ],
                replyToEmail: $isEmail ? $normalizedContact : null,
                replyToName: $entry->name,
            ));
        } catch (\Throwable $e) {
            Log::warning("ContactRequestController: échec mise en file e-mail #{$entry->id}: ".$e->getMessage());
        }

        return response()->json(['ok' => true], 201);
    }
}
