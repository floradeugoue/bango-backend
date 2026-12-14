<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Auth\Role;
use App\Models\User;
use App\Services\Auth\SessionService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class PhoneSignupController extends Controller
{
    public function __construct(
        protected WhatsAppCloudService $whatsAppService
    ) {}

    /**
     * Start the phone signup flow by verifying number uniqueness, applying rate limits,
     * generating an OTP challenge, and sending the verification code via WhatsApp Cloud API.
     */
    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string'],
            'channel' => ['nullable', 'string', 'in:whatsapp'],
        ]);

        $rawPhone = trim($validated['phone']);
        $digits = preg_replace('/\D/', '', $rawPhone);
        if (empty($digits) || strlen($digits) < 8 || strlen($digits) > 16) {
            return response()->json([
                'message' => 'Le numéro de téléphone fourni est invalide.',
                'errors' => [
                    'phone' => ['Le numéro de téléphone doit être au format international valide (ex: +237690000000).'],
                ],
            ], 422);
        }

        $normalizedPhone = '+'.$digits;

        // 1. Refuser si un compte existe déjà avec ce numéro (409)
        $alreadyTaken = User::where('phone', $normalizedPhone)
            ->orWhere('phone', $digits)
            ->exists();

        if ($alreadyTaken) {
            return response()->json([
                'kind' => 'phone-taken',
                'message' => 'Un compte BANGO existe déjà avec ce numéro de téléphone.',
            ], 409);
        }

        // 2. Limite par numéro : au plus 3 envois par heure (429)
        $phoneRateKey = 'signup_phone:rate:'.$digits;
        if (RateLimiter::tooManyAttempts($phoneRateKey, 3)) {
            $seconds = RateLimiter::availableIn($phoneRateKey);

            return response()->json([
                'kind' => 'rate_limited',
                'retry_after' => $seconds,
                'message' => "Trop de demandes d'envoi pour ce numéro. Veuillez réessayer dans {$seconds} secondes.",
            ], 429);
        }

        // 3. Limite par adresse IP : 10 requêtes par minute (429)
        $ipRateKey = 'signup_phone:ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipRateKey, 10)) {
            $seconds = RateLimiter::availableIn($ipRateKey);

            return response()->json([
                'kind' => 'rate_limited',
                'retry_after' => $seconds,
                'message' => "Trop de requêtes depuis cette adresse IP. Veuillez patienter {$seconds} secondes.",
            ], 429);
        }

        // 4. Générer le code à 6 chiffres et envoyer via WhatsApp Cloud API
        $code = (string) random_int(100000, 999999);
        $sent = $this->whatsAppService->sendOtp($normalizedPhone, $code);

        // En cas d'échec d'envoi : 502 { "kind": "send_failed" } sans compter dans la limite
        if (! $sent) {
            return response()->json([
                'kind' => 'send_failed',
                'message' => 'Impossible d\'envoyer le code de vérification par WhatsApp. Réessaie dans quelques instants.',
            ], 502);
        }

        RateLimiter::hit($phoneRateKey, 3600);
        RateLimiter::hit($ipRateKey, 60);

        $challenge = Str::random(40);
        $ttlSeconds = 600;

        $challengeData = [
            'phone' => $normalizedPhone,
            'code_hash' => Hash::make($code),
            'attempts_left' => 5,
            'expires_at' => now()->addSeconds($ttlSeconds)->timestamp,
        ];

        Cache::put('signup_challenge:'.$challenge, $challengeData, $ttlSeconds);

        return response()->json([
            'challenge' => $challenge,
            'expires_in' => $ttlSeconds,
        ], 200);
    }

    /**
     * Verify the OTP challenge and create the new user account.
     */
    public function verify(Request $request, SessionService $sessionService): JsonResponse
    {
        $validated = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required', 'string', 'size:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'persistent' => ['nullable', 'boolean'],
        ]);

        $challengeKey = 'signup_challenge:'.$validated['challenge'];
        $challengeData = Cache::get($challengeKey);

        if (! $challengeData) {
            return response()->json([
                'kind' => 'expired',
                'message' => 'Le code de vérification a expiré ou est invalide. Veuillez recommencer.',
            ], 422);
        }

        $enteredCode = trim($validated['code']);

        if (! Hash::check($enteredCode, $challengeData['code_hash'])) {
            $attemptsLeft = $challengeData['attempts_left'] - 1;

            if ($attemptsLeft <= 0) {
                Cache::forget($challengeKey);

                return response()->json([
                    'kind' => 'invalid',
                    'attemptsLeft' => 0,
                    'message' => 'Nombre maximal de tentatives dépassé. Veuillez demander un nouveau code.',
                ], 422);
            }

            $challengeData['attempts_left'] = $attemptsLeft;
            $remainingSeconds = max(1, $challengeData['expires_at'] - now()->timestamp);
            Cache::put($challengeKey, $challengeData, $remainingSeconds);

            return response()->json([
                'kind' => 'invalid',
                'attemptsLeft' => $attemptsLeft,
                'message' => "Code incorrect. Il te reste {$attemptsLeft} tentative(s).",
            ], 422);
        }

        Cache::forget($challengeKey);

        $phone = $challengeData['phone'];
        $digits = preg_replace('/\D/', '', $phone);

        if (User::where('phone', $phone)->orWhere('phone', $digits)->exists()) {
            return response()->json([
                'kind' => 'phone-taken',
                'message' => 'Un compte BANGO existe déjà avec ce numéro de téléphone.',
            ], 409);
        }

        $userRole = Role::firstOrCreate(
            ['slug' => 'user'],
            ['name' => 'Utilisateur', 'description' => 'Utilisateur standard']
        );

        $handle = $this->generateAvailableHandle($phone);

        // Laisser le nom vide afin que l'utilisateur le choisisse à l'étape « Ton profil »
        $user = User::create([
            'name' => '',
            'display_name' => '',
            'phone' => $phone,
            'phone_verified_at' => now(),
            'email' => "phone_{$digits}@phone.bango.internal",
            'password' => Hash::make(Str::random(32)),
            'handle' => $handle,
            'role_id' => $userRole->id,
            'status' => 'active',
            'is_verified' => false,
        ]);

        if ($request->boolean('persistent')) {
            Passport::personalAccessTokensExpireIn(now()->addYear());
        } else {
            Passport::personalAccessTokensExpireIn(now()->addDays(7));
        }

        $deviceId = $request->input('device_id') ?: $request->header('X-Device-Id');
        $deviceName = $request->input('device_name') ?: $request->header('X-Device-Name') ?: 'Application mobile';
        $tokenName = $deviceId ? "{$deviceName}::{$deviceId}" : $deviceName;

        $sessionResult = $sessionService->issueSessionToken(
            user: $user,
            tokenName: $tokenName,
            request: $request,
            deviceId: $deviceId,
            deviceName: $deviceName,
        );

        return response()->json([
            'token' => $sessionResult['token'],
            'user' => (new UserResource($user->fresh()->load('interests')))->resolve($request),
            'created' => true,
        ], 201);
    }

    /**
     * Generate an available and unique handle for phone-registered user.
     */
    protected function generateAvailableHandle(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        $suffix = substr($digits, -4) ?: (string) random_int(1000, 9999);
        $candidate = 'user'.$suffix;

        while (User::withTrashed()->where('handle', $candidate)->exists()) {
            $candidate = 'user'.random_int(10000, 99999);
        }

        return $candidate;
    }
}
