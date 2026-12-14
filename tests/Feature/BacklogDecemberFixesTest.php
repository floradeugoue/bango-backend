<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Reel\ReelStatus;
use App\Models\Admin\AdminAuditLog;
use App\Models\Auth\Role;
use App\Models\Reel\Reel;
use App\Models\Reel\Series;
use App\Models\Studio\StudioPost;
use App\Models\Support\ContactRequest;
use App\Models\Support\WaitlistEntry;
use App\Models\User;
use App\Services\Reel\ReelBrandingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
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
