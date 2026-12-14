<?php

use App\Models\User;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\Token;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    Artisan::call('passport:client', ['--personal' => true, '--name' => 'Test', '--no-interaction' => true]);
    RateLimiter::clear('signup_phone:rate:237690000000');
    RateLimiter::clear('signup_phone:ip:127.0.0.1');
    RateLimiter::clear('signin_phone:rate:237690000000');
    RateLimiter::clear('signin_phone:ip:127.0.0.1');
});

it('starts phone signup and returns a 600s challenge', function () {
    $response = postJson('/api/auth/signup/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['challenge', 'expires_in'])
        ->assertJsonPath('expires_in', 600);

    $challenge = $response->json('challenge');
    expect(Cache::has('signup_challenge:'.$challenge))->toBeTrue();
});

it('rejects phone signup if phone number is already registered with 409 phone-taken', function () {
    User::factory()->create([
        'phone' => '+237690000000',
    ]);

    $response = postJson('/api/auth/signup/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ]);

    $response->assertStatus(409)
        ->assertJsonPath('kind', 'phone-taken');
});

it('rate limits phone signup requests to 3 per hour with 429', function () {
    for ($i = 0; $i < 3; $i++) {
        postJson('/api/auth/signup/phone/start', [
            'phone' => '+237690000000',
            'channel' => 'whatsapp',
        ])->assertOk();
    }

    $response = postJson('/api/auth/signup/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ]);

    $response->assertStatus(429)
        ->assertJsonPath('kind', 'rate_limited')
        ->assertJsonStructure(['kind', 'retry_after']);
});

it('rejects invalid phone number formats with 422', function () {
    $response = postJson('/api/auth/signup/phone/start', [
        'phone' => '123',
    ]);

    $response->assertStatus(422);
});

it('rejects verification if challenge is expired or invalid with 422 expired', function () {
    $response = postJson('/api/auth/signup/phone/verify', [
        'challenge' => 'non-existent-challenge',
        'code' => '123456',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('kind', 'expired');
});

it('rejects verification with wrong code and decrements attemptsLeft', function () {
    $challenge = 'test-challenge-attempts';
    Cache::put('signup_challenge:'.$challenge, [
        'phone' => '+237690000000',
        'code_hash' => Hash::make('123456'),
        'attempts_left' => 5,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    $response = postJson('/api/auth/signup/phone/verify', [
        'challenge' => $challenge,
        'code' => '999999',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('kind', 'invalid')
        ->assertJsonPath('attemptsLeft', 4);

    $updated = Cache::get('signup_challenge:'.$challenge);
    expect($updated['attempts_left'])->toBe(4);
});

it('invalidates challenge when 5 attempts are exhausted', function () {
    $challenge = 'test-challenge-exhausted';
    Cache::put('signup_challenge:'.$challenge, [
        'phone' => '+237690000000',
        'code_hash' => Hash::make('123456'),
        'attempts_left' => 1,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    $response = postJson('/api/auth/signup/phone/verify', [
        'challenge' => $challenge,
        'code' => '000000',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('kind', 'invalid')
        ->assertJsonPath('attemptsLeft', 0);

    expect(Cache::has('signup_challenge:'.$challenge))->toBeFalse();
});

it('verifies code successfully and creates user with passport token and verified phone', function () {
    $challenge = 'test-challenge-success';
    Cache::put('signup_challenge:'.$challenge, [
        'phone' => '+237690000000',
        'code_hash' => Hash::make('654321'),
        'attempts_left' => 5,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    $response = postJson('/api/auth/signup/phone/verify', [
        'challenge' => $challenge,
        'code' => '654321',
        'device_name' => 'Test Phone',
        'persistent' => true,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('created', true)
        ->assertJsonPath('user.phone', '+237690000000')
        ->assertJsonPath('user.phone_verified', true)
        ->assertJsonPath('user.displayName', '')
        ->assertJsonPath('user.email', null)
        ->assertJsonStructure([
            'token',
            'user' => [
                'id',
                'phone',
                'handle',
                'phone_verified',
                'displayName',
                'termsAcceptedAt',
                'birthDate',
                'onboardingCompletedAt',
            ],
            'created',
        ]);

    expect(Cache::has('signup_challenge:'.$challenge))->toBeFalse();

    $this->assertDatabaseHas('users', [
        'phone' => '+237690000000',
        'name' => '',
    ]);

    $user = User::where('phone', '+237690000000')->first();
    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('')
        ->and($user->display_name)->toBe('')
        ->and($user->phone_verified_at)->not->toBeNull();

    $token = Token::where('user_id', $user->id)->latest('created_at')->first();
    expect($token)->not->toBeNull()
        ->and($token->expires_at->greaterThan(now()->addMonths(11)))->toBeTrue();
});

it('honors persistent false on phone signup verify with 7-day token expiry', function () {
    $challenge = 'test-challenge-non-persistent';
    Cache::put('signup_challenge:'.$challenge, [
        'phone' => '+237692222222',
        'code_hash' => Hash::make('654321'),
        'attempts_left' => 5,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    postJson('/api/auth/signup/phone/verify', [
        'challenge' => $challenge,
        'code' => '654321',
        'persistent' => false,
    ])->assertStatus(201);

    $user = User::where('phone', '+237692222222')->firstOrFail();
    $token = Token::where('user_id', $user->id)->latest('created_at')->first();
    expect($token)->not->toBeNull()
        ->and($token->expires_at->lessThanOrEqualTo(now()->addDays(8)))->toBeTrue();
});

it('returns 502 send_failed on whatsapp failure during signup without counting against rate limit', function () {
    $mock = Mockery::mock(WhatsAppCloudService::class);
    $mock->shouldReceive('sendOtp')->times(4)->andReturn(false, true, true, true);
    $this->app->instance(WhatsAppCloudService::class, $mock);

    $response = postJson('/api/auth/signup/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ]);

    $response->assertStatus(502)
        ->assertJsonPath('kind', 'send_failed');

    expect(RateLimiter::attempts('signup_phone:rate:237690000000'))->toBe(0);

    // Subsequent 3 successful sends must still be allowed
    for ($i = 0; $i < 3; $i++) {
        postJson('/api/auth/signup/phone/start', [
            'phone' => '+237690000000',
            'channel' => 'whatsapp',
        ])->assertOk();
    }
});

it('cannot reuse the same challenge once verified', function () {
    $challenge = 'test-challenge-onetime';
    Cache::put('signup_challenge:'.$challenge, [
        'phone' => '+237691111111',
        'code_hash' => Hash::make('654321'),
        'attempts_left' => 5,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    postJson('/api/auth/signup/phone/verify', [
        'challenge' => $challenge,
        'code' => '654321',
    ])->assertStatus(201);

    // Second attempt should fail with expired
    $response = postJson('/api/auth/signup/phone/verify', [
        'challenge' => $challenge,
        'code' => '654321',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('kind', 'expired');
});

it('rejects phone signin start with 404 phone-unknown for unknown or house accounts', function () {
    postJson('/api/auth/signin/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ])->assertStatus(404)
        ->assertJsonPath('kind', 'phone-unknown');

    User::factory()->create([
        'phone' => '+237690000000',
        'is_house_account' => true,
    ]);

    postJson('/api/auth/signin/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ])->assertStatus(404)
        ->assertJsonPath('kind', 'phone-unknown');
});

it('starts phone signin, enforces rate limit, and returns 502 send_failed without counting on error', function () {
    User::factory()->create([
        'phone' => '+237690000000',
    ]);

    $mock = Mockery::mock(WhatsAppCloudService::class);
    $mock->shouldReceive('sendOtp')->times(4)->andReturn(false, true, true, true);
    $this->app->instance(WhatsAppCloudService::class, $mock);

    postJson('/api/auth/signin/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ])->assertStatus(502)
        ->assertJsonPath('kind', 'send_failed');

    expect(RateLimiter::attempts('signin_phone:rate:237690000000'))->toBe(0);

    for ($i = 0; $i < 3; $i++) {
        $resp = postJson('/api/auth/signin/phone/start', [
            'phone' => '+237690000000',
            'channel' => 'whatsapp',
        ]);
        $resp->assertOk()
            ->assertJsonStructure(['challenge', 'expires_in'])
            ->assertJsonPath('expires_in', 600);
        expect(Cache::has('signin_challenge:'.$resp->json('challenge')))->toBeTrue();
    }

    postJson('/api/auth/signin/phone/start', [
        'phone' => '+237690000000',
        'channel' => 'whatsapp',
    ])->assertStatus(429)
        ->assertJsonPath('kind', 'rate_limited');
});

it('verifies phone signin code, returns UserResource and honors persistent', function () {
    $user = User::factory()->create([
        'phone' => '+237690000000',
        'birth_date' => '1996-03-14',
        'terms_accepted_at' => now(),
        'onboarding_completed_at' => now(),
    ]);

    $challenge = 'signin-challenge-ok';
    Cache::put('signin_challenge:'.$challenge, [
        'user_id' => $user->id,
        'phone' => '+237690000000',
        'code_hash' => Hash::make('246810'),
        'attempts_left' => 5,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    // Wrong code first -> decrements attemptsLeft
    postJson('/api/auth/signin/phone/verify', [
        'challenge' => $challenge,
        'code' => '000000',
    ])->assertStatus(422)
        ->assertJsonPath('kind', 'invalid')
        ->assertJsonPath('attemptsLeft', 4);

    // Correct code -> 200 with UserResource and 1-year token
    $response = postJson('/api/auth/signin/phone/verify', [
        'challenge' => $challenge,
        'code' => '246810',
        'device_name' => 'Pixel 8',
        'persistent' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('user.phone', '+237690000000')
        ->assertJsonPath('user.birthDate', '1996-03-14')
        ->assertJsonStructure([
            'token',
            'user' => ['id', 'handle', 'termsAcceptedAt', 'birthDate', 'onboardingCompletedAt'],
        ]);

    expect(Cache::has('signin_challenge:'.$challenge))->toBeFalse();

    $token = Token::where('user_id', $user->id)->latest('created_at')->first();
    expect($token)->not->toBeNull()
        ->and($token->expires_at->greaterThan(now()->addMonths(11)))->toBeTrue();
});

it('returns second-factor challenge on phone signin verify when 2FA is enabled', function () {
    $user = User::factory()->create([
        'phone' => '+237690000000',
        'two_factor_method' => 'app',
    ]);

    $challenge = 'signin-challenge-2fa';
    Cache::put('signin_challenge:'.$challenge, [
        'user_id' => $user->id,
        'phone' => '+237690000000',
        'code_hash' => Hash::make('135790'),
        'attempts_left' => 5,
        'expires_at' => now()->addMinutes(10)->timestamp,
    ], 600);

    $response = postJson('/api/auth/signin/phone/verify', [
        'challenge' => $challenge,
        'code' => '135790',
        'persistent' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('kind', 'second-factor')
        ->assertJsonStructure(['kind', 'destination', 'challenge']);

    expect(Cache::has('2fa.challenge.'.$response->json('challenge')))->toBeTrue();
});
