<?php

namespace App\Http\Controllers\Auth;

use App\Enums\OtpChannel;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\SessionService;
use App\Services\Otp\OtpService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class PhoneSigninController extends Controller
{
    public function __construct(
        protected WhatsAppCloudService $whatsAppService
    ) {}

    /**
     * Démarre une connexion par numéro de téléphone via WhatsApp Cloud API.
     *
     * POST /api/auth/signin/phone/start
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

        // 1. Rechercher un compte existant (404 phone-unknown si inexistant ou compte maison/système)
        $user = User::withTrashed()
            ->where(function ($query) use ($normalizedPhone, $digits) {
                $query->where('phone', $normalizedPhone)
                    ->orWhere('phone', $digits);
            })
            ->first();

        if (! $user || $user->is_house_account || $user->is_system) {
            return response()->json([
                'kind' => 'phone-unknown',
                'message' => 'Aucun compte BANGO n\'est associé à ce numéro de téléphone.',
            ], 404);
        }

        // 2. Limite par numéro : 3 envois par heure (429)
        $phoneRateKey = 'signin_phone:rate:'.$digits;
        if (RateLimiter::tooManyAttempts($phoneRateKey, 3)) {
            $seconds = RateLimiter::availableIn($phoneRateKey);

            return response()->json([
                'kind' => 'rate_limited',
                'retry_after' => $seconds,
                'message' => "Trop de demandes d'envoi pour ce numéro. Réessaie dans {$seconds} secondes.",
            ], 429);
        }

        // 3. Limite par adresse IP : 10 requêtes par minute (429)
        $ipRateKey = 'signin_phone:ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipRateKey, 10)) {
            $seconds = RateLimiter::availableIn($ipRateKey);

            return response()->json([
                'kind' => 'rate_limited',
                'retry_after' => $seconds,
                'message' => "Trop de requêtes depuis cette adresse IP. Patiente {$seconds} secondes.",
            ], 429);
        }

        // 4. Générer et envoyer le code à 6 chiffres par WhatsApp
        $code = (string) random_int(100000, 999999);
        $sent = $this->whatsAppService->sendOtp($normalizedPhone, $code);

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

        Cache::put('signin_challenge:'.$challenge, [
            'user_id' => $user->id,
            'phone' => $normalizedPhone,
            'code_hash' => Hash::make($code),
            'attempts_left' => 5,
            'expires_at' => now()->addSeconds($ttlSeconds)->timestamp,
        ], $ttlSeconds);

        return response()->json([
            'challenge' => $challenge,
            'expires_in' => $ttlSeconds,
        ], 200);
    }

    /**
     * Vérifie le code WhatsApp et connecte l'utilisateur (avec prise en charge 2FA et persistent).
     *
     * POST /api/auth/signin/phone/verify
     */
    public function verify(Request $request, SessionService $sessionService): JsonResponse
    {
        $validated = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required', 'string', 'size:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'persistent' => ['nullable', 'boolean'],
        ]);

        $challengeKey = 'signin_challenge:'.$validated['challenge'];
        $challengeData = Cache::get($challengeKey);

        if (! $challengeData) {
            return response()->json([
                'kind' => 'expired',
                'message' => 'Le code de vérification a expiré ou est invalide. Recommence.',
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
                    'message' => 'Nombre maximal de tentatives dépassé. Demande un nouveau code.',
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

        /** @var User|null $user */
        $user = User::withTrashed()->find($challengeData['user_id']);
        if (! $user || $user->is_house_account || $user->is_system) {
            return response()->json(['kind' => 'phone-unknown'], 404);
        }

        if ($user->trashed()) {
            if ($user->scheduled_for_deletion_at && $user->scheduled_for_deletion_at->isFuture()) {
                return response()->json([
                    'kind' => 'scheduled_for_deletion',
                    'scheduled_for_deletion_at' => $user->scheduled_for_deletion_at->toIso8601String(),
                ], 403);
            }

            return response()->json(['kind' => 'deleted'], 403);
        }

        if ($user->status === 'blocked') {
            return response()->json(['kind' => 'blocked'], 403);
        }

        if ($user->status === 'suspended') {
            if ($user->suspended_until !== null && $user->suspended_until->isPast()) {
                $user->liftExpiredSuspension();
            } else {
                return response()->json(['kind' => 'suspended'], 403);
            }
        } elseif ($user->isSuspended()) {
            return response()->json(['kind' => 'suspended'], 403);
        }

        if ($user->status === 'deleted') {
            return response()->json(['kind' => 'deleted'], 403);
        }

        if ($user->status === 'paused') {
            $user->update(['status' => 'active']);
        }

        $deviceId = $request->input('device_id') ?: $request->header('X-Device-Id');
        $deviceName = $request->input('device_name') ?: $request->header('X-Device-Name') ?: 'Application mobile';
        $tokenName = $deviceId ? "{$deviceName}::{$deviceId}" : $deviceName;

        // Double authentification active : même contrat « second-factor » que POST /api/auth/signin
        if (! empty($user->two_factor_method) && $user->two_factor_method !== 'off') {
            $method = $user->two_factor_method;
            $isApp = in_array($method, ['app', 'totp'], true);
            $isEmail = $method === 'email';

            if ($isApp) {
                $channel = 'app';
                $destination = $user->email ?: 'authenticator-app';
            } elseif ($isEmail) {
                $channel = 'email';
                $destination = $user->email;
            } else {
                $channel = 'sms';
                $destination = $user->phone;

                if (empty($destination)) {
                    $destination = $user->email;
                    $channel = 'email';
                }
            }

            if (empty($destination)) {
                return response()->json([
                    'kind' => 'configuration-error',
                    'message' => 'Aucune destination valide configurée pour la double authentification.',
                ], 422);
            }

            $challengeId = Str::random(40);
            Cache::put('2fa.challenge.'.$challengeId, [
                'user_id' => $user->id,
                'persistent' => $request->boolean('persistent'),
                'device_name' => $deviceName,
                'device_id' => $deviceId,
                'destination' => $destination,
                'channel' => $channel,
            ], now()->addMinutes(10));

            Cache::put('2fa.challenge.ip.'.$request->ip(), $challengeId, now()->addMinutes(10));
            if ($user->email) {
                Cache::put('2fa.challenge.id.'.$user->email, $challengeId, now()->addMinutes(10));
            }
            if ($user->phone) {
                Cache::put('2fa.challenge.id.'.$user->phone, $challengeId, now()->addMinutes(10));
            }

            if (in_array($channel, ['sms', 'email'], true)) {
                $otpChannel = $channel === 'email' ? OtpChannel::Email : OtpChannel::Sms;
                $otpResult = app(OtpService::class)->sendOtp($destination, $otpChannel, 'second_factor');

                if (is_array($otpResult)) {
                    Cache::forget('2fa.challenge.'.$challengeId);
                    Cache::forget('2fa.challenge.ip.'.$request->ip());

                    return response()->json($otpResult['data'], $otpResult['status']);
                }
            }

            return response()->json([
                'kind' => 'second-factor',
                'destination' => $this->maskDestination($destination, $channel),
                'challenge' => $challengeId,
            ], 200);
        }

        if ($request->boolean('persistent')) {
            Passport::personalAccessTokensExpireIn(now()->addYear());
        } else {
            Passport::personalAccessTokensExpireIn(now()->addDays(7));
        }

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
        ], 200);
    }

    private function maskDestination(string $target, string $channel): string
    {
        if (in_array($channel, ['app', 'totp'], true)) {
            return 'Application d\'authentification';
        }

        if ($channel === 'email') {
            $parts = explode('@', $target);
            $name = $parts[0];
            $domain = $parts[1] ?? '';
            $len = strlen($name);
            $maskedName = $len > 2 ? substr($name, 0, 1).str_repeat('*', $len - 2).substr($name, -1) : $name.'***';

            return $maskedName.'@'.$domain;
        }

        $len = strlen($target);
        if ($len > 6) {
            return substr($target, 0, 4).' '.str_repeat('*', $len - 6).substr($target, -2);
        }

        return $target;
    }
}
