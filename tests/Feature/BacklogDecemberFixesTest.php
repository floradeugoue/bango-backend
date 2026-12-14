<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Reel\ReelStatus;
use App\Enums\Square\PostAudience;
use App\Enums\Square\PostMediaKind;
use App\Mail\Support\PublicFormSubmissionMail;
use App\Models\Admin\AdminAuditLog;
use App\Models\Auth\Role;
use App\Models\Geo\City;
use App\Models\Geo\Country;
use App\Models\Geo\Currency;
use App\Models\Reel\Reel;
use App\Models\Reel\Series;
use App\Models\Square\Post;
use App\Models\Square\PostLike;
use App\Models\Square\PostMedia;
use App\Models\Studio\StudioPost;
use App\Models\Support\ContactMessage;
use App\Models\Support\ContactRequest;
use App\Models\Support\WaitlistEntry;
use App\Models\User;
use App\Services\Reel\ReelBrandingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Artisan::call('passport:client', ['--personal' => true, '--name' => 'Test', '--no-interaction' => true]);

    $adminRole = Role::firstOrCreate(
        ['slug' => 'admin'],
        ['name' => 'Administrateur', 'permissions' => AdminPermission::all(), 'is_active' => true]
    );
    Role::firstOrCreate(
        ['slug' => 'user'],
        ['name' => 'Utilisateur', 'permissions' => [], 'is_active' => true]
    );

    $this->admin = User::factory()->create([
        'name' => 'Admin Console',
        'email' => 'admin.console@bangoapp.com',
        'role_id' => $adminRole->id,
    ]);
});

it('ships marquer.sh and all required branding assets in docs/marque-video', function (): void {
    $expected = [
        'docs/marque-video/marquer.sh',
        'docs/marque-video/assets/filigrane.png',
        'docs/marque-video/assets/mot.png',
        'docs/marque-video/assets/fond-lueur.png',
        'docs/marque-video/assets/fin-gabarit.mp4',
        'docs/marque-video/assets/son-fin.wav',
        'docs/marque-video/assets/Manrope_600SemiBold.ttf',
        'docs/marque-video/assets/Manrope_700Bold.ttf',
    ];

    foreach ($expected as $rel) {
        expect(is_file(base_path($rel)))->toBeTrue("Missing file: {$rel}");
    }

    $service = app(ReelBrandingService::class);
    $method = new ReflectionMethod($service, 'resolveBrandingScriptPath');
    $resolved = $method->invoke($service);
    expect($resolved)->toBe(base_path('docs/marque-video/marquer.sh'));
});

it('creates house account with email, password, null avatar (no DiceBear), onboarding completed, supports password reset and deletion', function (): void {
    Passport::actingAs($this->admin);

    $createRes = $this->postJson('/api/admin/studio/accounts', [
        'name' => 'Tonton Bassa',
        'pseudo' => 'tonton_bassa_team',
        'email' => 'tonton.bassa@bangoapp.com',
        'password' => 'StudioTeam2026!',
        'bio' => 'Humour de quartier',
        'theme' => 'humour',
    ]);

    $createRes->assertStatus(201)
        ->assertJsonPath('data.email', 'tonton.bassa@bangoapp.com')
        ->assertJsonPath('data.avatar_url', null)
        ->assertJsonPath('data.photo', null);

    $accountId = $createRes->json('data.id');
    $account = User::findOrFail($accountId);

    expect($account->is_house_account)->toBeTrue()
        ->and($account->avatar_url)->toBeNull()
        ->and($account->onboarding_completed_at)->not->toBeNull()
        ->and($account->terms_accepted_at)->not->toBeNull()
        ->and(Hash::check('StudioTeam2026!', $account->password))->toBeTrue();

    // Redéfinir le mot de passe avec ligne d'audit
    $pwRes = $this->postJson("/api/admin/studio/accounts/{$accountId}/password", [
        'password' => 'NouveauMdp2026!',
    ]);
    $pwRes->assertOk()->assertJsonPath('success', true);

    $account->refresh();
    expect(Hash::check('NouveauMdp2026!', $account->password))->toBeTrue();
    expect(AdminAuditLog::where('event', 'studio.account.password_updated')
        ->where('target_id', (string) $accountId)->exists())->toBeTrue();

    // Créer un StudioPost puis supprimer le compte maison
    StudioPost::create([
        'account_id' => $account->id,
        'created_by_id' => $this->admin->id,
        'type' => 'post',
        'caption' => 'Test suppression',
        'status' => 'scheduled',
    ]);

    $delRes = $this->deleteJson("/api/admin/studio/accounts/{$accountId}");
    $delRes->assertStatus(204);

    expect(User::withTrashed()->find($accountId))->toBeNull()
        ->and(StudioPost::where('account_id', $accountId)->count())->toBe(0)
        ->and(AdminAuditLog::where('event', 'studio.account.deleted')
            ->where('target_id', (string) $accountId)->exists())->toBeTrue();
});

it('uploads image and video media via POST /api/admin/studio/media', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public', 'filesystems.default' => 'public']);
    Passport::actingAs($this->admin);

    $image = UploadedFile::fake()->image('affiche.jpg', 800, 800);
    $imgRes = $this->post('/api/admin/studio/media', ['file' => $image]);
    $imgRes->assertStatus(201)
        ->assertJsonPath('kind', 'image')
        ->assertJsonStructure(['url', 'kind']);

    $video = UploadedFile::fake()->create('clip.mp4', 512, 'video/mp4');
    $vidRes = $this->post('/api/admin/studio/media', ['file' => $video]);
    $vidRes->assertStatus(201)
        ->assertJsonPath('kind', 'video')
        ->assertJsonStructure(['url', 'kind']);
});

it('accepts mon_projet, city, and neighbourhood on waitlist/public and exports them in CSV', function (): void {
    $res = $this->postJson('/api/waitlist/public', [
        'contact' => 'awa@exemple.com',
        'topic' => 'mon_projet',
        'city' => 'Douala',
        'neighbourhood' => 'Bonapriso',
        'locale' => 'fr',
        'consent' => true,
    ]);

    $res->assertStatus(201)->assertJsonPath('ok', true);

    $entry = WaitlistEntry::where('contact', 'awa@exemple.com')->first();
    expect($entry)->not->toBeNull()
        ->and($entry->topic)->toBe('mon_projet')
        ->and($entry->city)->toBe('Douala')
        ->and($entry->neighbourhood)->toBe('Bonapriso');

    Passport::actingAs($this->admin);
    $csvRes = $this->get('/api/admin/waitlist/export');
    $csvRes->assertOk();
    $csv = $csvRes->streamedContent();
    expect($csv)->toContain('Ville')
        ->and($csv)->toContain('Quartier')
        ->and($csv)->toContain('Douala')
        ->and($csv)->toContain('Bonapriso');
});

it('accepts public contact requests and exposes admin list and CSV export', function (): void {
    $res = $this->postJson('/api/contact-requests/public', [
        'type' => 'artist',
        'name' => 'DJ Kamer',
        'contact' => '+237699112233',
        'city' => 'Douala',
        'neighbourhood' => 'Akwa',
        'links' => ['https://soundcloud.com/djkamer', 'https://youtube.com/@djkamer'],
        'message' => 'Je souhaite proposer mes sons afro-urbains.',
        'locale' => 'fr',
        'consent' => true,
    ]);

    $res->assertStatus(201)->assertJsonPath('ok', true);
    expect(ContactRequest::where('name', 'DJ Kamer')->exists())->toBeTrue();

    // Validation error when more than 3 links or missing consent
    $this->postJson('/api/contact-requests/public', [
        'type' => 'owner',
        'name' => 'Jean',
        'contact' => 'jean@exemple.com',
        'links' => ['https://a.com', 'https://b.com', 'https://c.com', 'https://d.com'],
        'consent' => false,
    ])->assertStatus(422);

    Passport::actingAs($this->admin);
    $this->getJson('/api/admin/contact-requests')
        ->assertOk()
        ->assertJsonPath('summary.total', 1)
        ->assertJsonPath('summary.counts.artist', 1);

    $csvRes = $this->get('/api/admin/contact-requests/export');
    $csvRes->assertOk();
    expect($csvRes->streamedContent())->toContain('DJ Kamer');
});

it('applies exact CORS allowed_origins without wildcard', function (): void {
    $allowed = $this->withHeaders(['Origin' => 'https://bangoapp.com'])
        ->postJson('/api/waitlist/public', [
            'contact' => 'cors-ok@exemple.com',
            'topic' => 'immo',
            'consent' => true,
        ]);
    $allowed->assertStatus(201);
    expect($allowed->headers->get('Access-Control-Allow-Origin'))->toBe('https://bangoapp.com');

    $blocked = $this->withHeaders(['Origin' => 'https://exemple.net'])
        ->postJson('/api/waitlist/public', [
            'contact' => 'cors-other@exemple.com',
            'topic' => 'immo',
            'consent' => true,
        ]);
    $blocked->assertStatus(201);
    expect($blocked->headers->get('Access-Control-Allow-Origin'))->toBeNull();
});

it('does not require mandatory 2FA for any admin console role', function (): void {
    foreach (['direction', 'admin', 'finance', 'support', 'kyc', 'moderation'] as $slug) {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'permissions' => [], 'is_active' => true]);
        $operator = User::factory()->create(['role_id' => $role->id]);

        expect(User::roleRequiresTwoFactor($slug))->toBeFalse()
            ->and($operator->requiresMandatoryTwoFactor())->toBeFalse();
    }
});

it('exposes genre, ai_generated, poster_url and public episode 1 video_url/thumbnail_url on series endpoints', function (): void {
    $creator = User::factory()->create();

    $activeSeries = Series::create([
        'title' => 'Campus Bonamoussadi',
        'slug' => 'campus-bonamoussadi',
        'description' => 'Série originale Bango',
        'genre' => 'campus',
        'poster_url' => 'https://api.bangoapp.com/storage/series/campus-poster.jpg',
        'cover_url' => 'https://api.bangoapp.com/storage/series/campus-poster.jpg',
        'user_id' => $creator->id,
        'is_active' => true,
    ]);

    $inactiveSeries = Series::create([
        'title' => 'La Voisine',
        'slug' => 'la-voisine',
        'user_id' => $creator->id,
        'is_active' => false,
    ]);

    Reel::create([
        'id' => (string) Str::uuid(),
        'user_id' => $creator->id,
        'series_id' => $activeSeries->id,
        'episode_number' => 1,
        'caption' => 'Épisode 1',
        'video_url' => 'https://api.bangoapp.com/storage/reels/ep1.mp4',
        'thumbnail_url' => 'https://api.bangoapp.com/storage/reels/ep1.jpg',
        'duration' => 30,
        'status' => ReelStatus::Ready,
        'ai_generated' => true,
        'published_at' => now(),
    ]);

    $listRes = $this->getJson('/api/series');
    $listRes->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'campus-bonamoussadi')
        ->assertJsonPath('data.0.genre', 'campus')
        ->assertJsonPath('data.0.ai_generated', true)
        ->assertJsonPath('data.0.poster_url', 'https://api.bangoapp.com/storage/series/campus-poster.jpg');

    $showRes = $this->getJson('/api/series/campus-bonamoussadi');
    $showRes->assertOk()
        ->assertJsonPath('data.genre', 'campus')
        ->assertJsonPath('data.ai_generated', true)
        ->assertJsonPath('data.poster_url', 'https://api.bangoapp.com/storage/series/campus-poster.jpg')
        ->assertJsonPath('data.episodes.0.video_url', 'https://api.bangoapp.com/storage/reels/ep1.mp4')
        ->assertJsonPath('data.episodes.0.thumbnail_url', 'https://api.bangoapp.com/storage/reels/ep1.jpg');

    // Inactive series returns 404 publicly
    $this->getJson('/api/series/'.$inactiveSeries->slug)->assertStatus(404);
});

it('allows https://bango-site.vercel.app in CORS', function (): void {
    $res = $this->withHeaders(['Origin' => 'https://bango-site.vercel.app'])
        ->postJson('/api/waitlist/public', [
            'contact' => 'vercel@exemple.com',
            'topic' => 'mon_projet',
            'consent' => true,
        ]);
    $res->assertStatus(201);
    expect($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://bango-site.vercel.app');
});

it('exposes public account deletion API with generic error and 5-attempt rate limiting', function (): void {
    RateLimiter::clear('account.delete.attempt:127.0.0.1:ghost@exemple.com');
    RateLimiter::clear('account.delete.attempt:127.0.0.1:victim@exemple.com');

    $victim = User::factory()->create([
        'email' => 'victim@exemple.com',
        'password' => Hash::make('RealSecret2026!'),
    ]);

    // Compte inexistant et mauvais mot de passe renvoient le même message générique
    $notFound = $this->postJson('/api/public/account-deletion', [
        'identifier' => 'ghost@exemple.com',
        'auth_method' => 'password',
        'password' => 'WrongPass123!',
        'confirm_delete' => true,
        'locale' => 'fr',
    ]);
    $notFound->assertStatus(422)
        ->assertJsonPath('message', 'Identifiant ou mot de passe incorrect.');

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/public/account-deletion', [
            'identifier' => 'victim@exemple.com',
            'auth_method' => 'password',
            'password' => 'WrongPass123!',
            'confirm_delete' => true,
            'locale' => 'fr',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Identifiant ou mot de passe incorrect.');
    }

    // 6e tentative -> 429
    $this->postJson('/api/public/account-deletion', [
        'identifier' => 'victim@exemple.com',
        'auth_method' => 'password',
        'password' => 'RealSecret2026!',
        'confirm_delete' => true,
        'locale' => 'fr',
    ])->assertStatus(429)
        ->assertJsonStructure(['success', 'message', 'retry_after']);

    // Suppression partielle avec bon mot de passe après clear du rate limiter
    RateLimiter::clear('account.delete.attempt:127.0.0.1:victim@exemple.com');
    $this->postJson('/api/public/account-deletion/partial', [
        'identifier' => 'victim@exemple.com',
        'auth_method' => 'password',
        'password' => 'RealSecret2026!',
        'categories' => ['location_history'],
        'locale' => 'fr',
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('status', 'partial_data_deleted');
});

it('accepts public Help contact messages, queues emails to right team, and exposes admin list/export', function (): void {
    Mail::fake();

    $this->postJson('/api/contact/public', [
        'topic' => 'privacy',
        'name' => 'Awa Diop',
        'email' => 'awa@exemple.com',
        'message' => 'Je souhaite obtenir une copie de mes données personnelles.',
        'locale' => 'fr',
    ])->assertStatus(201)->assertJsonPath('ok', true);

    $this->postJson('/api/contact/public', [
        'topic' => 'security',
        'name' => 'Paul M.',
        'email' => 'paul@exemple.com',
        'message' => 'Signalement dune faille potentielle sur le site.',
        'locale' => 'fr',
    ])->assertStatus(201)->assertJsonPath('ok', true);

    $this->postJson('/api/contact/public', [
        'topic' => 'general',
        'name' => 'A',
        'email' => 'invalid-email',
        'message' => 'court',
    ])->assertStatus(422);

    expect(ContactMessage::count())->toBe(2);

    Mail::assertQueued(PublicFormSubmissionMail::class, fn ($m) => $m->hasTo('confidentialite@bangoapp.com'));
    Mail::assertQueued(PublicFormSubmissionMail::class, fn ($m) => $m->hasTo('securite@bangoapp.com'));

    Passport::actingAs($this->admin);
    $this->getJson('/api/admin/contact-messages')
        ->assertOk()
        ->assertJsonPath('summary.total', 2);

    $csv = $this->get('/api/admin/contact-messages/export')->assertOk()->streamedContent();
    expect($csv)->toContain('Awa Diop')->toContain('confidentialite@bangoapp.com');
});

it('includes active cities_count in GET /api/countries', function (): void {
    $currency = Currency::firstOrCreate(['code' => 'XAF'], ['name' => 'Franc CFA', 'symbol' => 'FCFA']);
    $cm = Country::create([
        'name' => 'Cameroun',
        'code' => 'CM',
        'iso2' => 'CM',
        'iso3' => 'CMR',
        'phone_code' => '237',
        'currency_id' => $currency->id,
        'is_active' => true,
    ]);
    City::create(['name' => 'Douala', 'slug' => 'douala', 'country_id' => $cm->id, 'is_active' => true]);
    City::create(['name' => 'Yaoundé', 'slug' => 'yaounde', 'country_id' => $cm->id, 'is_active' => true]);
    City::create(['name' => 'InactiveCity', 'slug' => 'inactive', 'country_id' => $cm->id, 'is_active' => false]);

    $res = $this->getJson('/api/countries');
    $res->assertOk();

    $row = collect($res->json())->firstWhere('code', 'CM');
    expect($row)->not->toBeNull()
        ->and($row['cities_count'])->toBe(2);
});

it('returns batched Square post counters on GET /api/posts/counters and omits invisible posts', function (): void {
    $author = User::factory()->create();
    $viewer = User::factory()->create();

    $publicPost = Post::create([
        'user_id' => $author->id,
        'body' => 'Post public',
        'audience' => PostAudience::Public,
        'likes_count' => 4,
        'comments_count' => 2,
        'shares_count' => 1,
    ]);
    $privatePost = Post::create([
        'user_id' => $author->id,
        'body' => 'Post réservé aux abonnés',
        'audience' => PostAudience::Followers,
        'likes_count' => 9,
        'comments_count' => 3,
        'shares_count' => 0,
    ]);

    PostLike::create(['post_id' => $publicPost->id, 'user_id' => $viewer->id]);
    DB::table('user_saved_posts')->insert([
        'post_id' => $publicPost->id,
        'user_id' => $viewer->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Passport::actingAs($viewer);

    $res = $this->getJson("/api/posts/counters?ids={$publicPost->id},{$privatePost->id},999999");
    $res->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $publicPost->id)
        ->assertJsonPath('data.0.likes_count', 4)
        ->assertJsonPath('data.0.comments_count', 2)
        ->assertJsonPath('data.0.shares_count', 1)
        ->assertJsonPath('data.0.liked', true)
        ->assertJsonPath('data.0.saved', true);
});

it('uses first post photo and accurate OG image metadata on /p/{id}', function (): void {
    $author = User::factory()->create(['avatar_url' => 'https://api.dicebear.com/9.x/adventurer/png?seed=test']);
    $post = Post::create([
        'user_id' => $author->id,
        'body' => 'Belle photo de Douala',
        'audience' => PostAudience::Public,
    ]);
    PostMedia::create([
        'post_id' => $post->id,
        'media_url' => 'https://api.bangoapp.com/storage/posts/douala.jpg',
        'media_type' => PostMediaKind::Photo,
        'width' => 1080,
        'height' => 1350,
        'display_order' => 0,
    ]);

    $res = $this->get("/p/{$post->id}");
    $res->assertOk();
    $html = $res->getContent();

    expect($html)->toContain('posts/douala.jpg"')
        ->and($html)->toContain('property="og:image:type" content="image/jpeg"')
        ->and($html)->toContain('property="og:image:width" content="1080"')
        ->and($html)->toContain('property="og:image:height" content="1350"')
        ->and($html)->not->toContain('property="og:image" content="https://api.dicebear.com');
});
