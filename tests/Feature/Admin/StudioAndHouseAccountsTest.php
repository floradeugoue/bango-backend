<?php

use App\Enums\Admin\AdminPermission;
use App\Models\Admin\AdminAuditLog;
use App\Models\Auth\Role;
use App\Models\Geo\City;
use App\Models\Geo\Country;
use App\Models\Geo\Currency;
use App\Models\Geo\Neighbourhood;
use App\Models\Reel\Sound;
use App\Models\Square\Post;
use App\Models\Studio\StudioPost;
use App\Models\User;
use App\Services\Admin\Stats\AdminActivityStatsService;
use App\Services\Admin\Stats\AdminStrategicStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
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

    $currency = Currency::firstOrCreate(['code' => 'XAF'], ['name' => 'Franc CFA', 'symbol' => 'FCFA']);
    $country = Country::create([
        'name' => 'Cameroun',
        'code' => 'CM',
        'iso2' => 'CM',
        'iso3' => 'CMR',
        'phone_code' => '237',
        'currency_id' => $currency->id,
        'is_active' => true,
    ]);
    $this->city = City::create(['name' => 'Douala', 'slug' => 'douala', 'country_id' => $country->id, 'is_active' => true]);
    $this->hood = Neighbourhood::create(['name' => 'Akwa', 'slug' => 'akwa', 'city_id' => $this->city->id, 'is_active' => true, 'status' => 'verified']);

    $this->admin = User::factory()->create([
        'name' => 'Admin Studio',
        'email' => 'admin.studio@bango.app',
        'role_id' => $adminRole->id,
    ]);

    $this->realUser = User::factory()->create([
        'name' => 'Vrai Utilisateur',
        'email' => 'real@example.com',
        'country_id' => $country->id,
        'country_code' => 'CM',
    ]);
});

test('studio: création et modification de personnage compte maison, mention Studio BANGO, rejet portrait Unsplash et connexion impossible', function (): void {
    Passport::actingAs($this->admin);

    // Rejet d'un portrait photo Unsplash
    $badRes = $this->postJson('/api/admin/studio/accounts', [
        'name' => 'Tonton Bassa',
        'pseudo' => 'tonton_bassa',
        'photo' => 'https://images.unsplash.com/photo-1500648767791-00dcc994a43e',
        'theme' => 'humour',
    ]);
    $badRes->assertStatus(422);

    // Création valide d'un personnage Studio
    $createRes = $this->postJson('/api/admin/studio/accounts', [
        'name' => 'Tonton Bassa',
        'pseudo' => '@tonton_bassa',
        'bio' => 'Chroniques drôles du quartier Akwa',
        'theme' => 'humour',
        'city_id' => $this->city->id,
        'neighbourhood_id' => $this->hood->id,
    ]);

    $createRes->assertStatus(201);
    $accountId = $createRes->json('data.id');
    expect($createRes->json('data.is_house_account'))->toBeTrue();
    expect($createRes->json('data.studio_label'))->toBe('Studio BANGO');
    expect($createRes->json('data.bio'))->toContain('Studio BANGO');

    $account = User::findOrFail($accountId);
    expect($account->is_house_account)->toBeTrue();
    expect($account->is_verified)->toBeFalse();
    expect($account->phone)->toBeNull();
    expect($account->avatar_url)->toContain('dicebear.com');

    // Le profil public expose « Studio BANGO » et aucune pastille vérifiée
    $pubRes = $this->getJson("/api/profiles/{$account->handle}");
    $pubRes->assertOk()
        ->assertJsonPath('data.is_house_account', true)
        ->assertJsonPath('data.studio_label', 'Studio BANGO')
        ->assertJsonPath('data.verified', false);
    expect($pubRes->json('data.badges'))->toContain('Studio BANGO');

    // Mise en pause via PATCH /admin/studio/accounts/{id}
    $patchRes = $this->patchJson("/api/admin/studio/accounts/{$accountId}", [
        'status' => 'paused',
        'theme' => 'series',
    ]);
    $patchRes->assertOk()
        ->assertJsonPath('data.status', 'paused')
        ->assertJsonPath('data.theme', 'series');

    // Connexion interactive refusée sur un compte maison
    $this->postJson('/api/auth/signin', [
        'identifier' => $account->email,
        'password' => 'Anything1234!',
    ])->assertStatus(401);

    // Journal d'audit alimenté et intègre
    expect(AdminAuditLog::where('event', 'studio.account.created')->exists())->toBeTrue();
    expect(AdminAuditLog::where('event', 'studio.account.updated')->exists())->toBeTrue();
    expect(AdminAuditLog::verifyChain()['is_valid'])->toBeTrue();
});

test('studio: programmation, décalage, publication via studio:publish, étiquette IA, sons libres de droits et suppression', function (): void {
    Passport::actingAs($this->admin);

    $accRes = $this->postJson('/api/admin/studio/accounts', [
        'name' => 'Mama Makèpè',
        'pseudo' => 'mama_makepe',
        'theme' => 'vie_de_quartier',
    ])->assertStatus(201);
    $houseId = $accRes->json('data.id');

    // Refus de publier au nom d'un vrai utilisateur
    $this->postJson('/api/admin/studio/posts', [
        'account_id' => $this->realUser->id,
        'type' => 'post',
        'caption' => 'Usurpation interdite',
    ])->assertStatus(422);

    // Son non libre de droits refusé
    Sound::create([
        'id' => 'snd_commercial',
        'title' => 'Hit protégé',
        'artist' => 'Artiste',
        'audio_url' => 'https://example.com/a.mp3',
        'duration_seconds' => 30,
        'provenance' => 'user',
        'license_type' => 'standard',
        'rights_status' => 'verified',
        'is_published' => true,
    ]);
    Sound::create([
        'id' => 'snd_bango_free',
        'title' => 'Makossa Libre',
        'artist' => 'BANGO',
        'audio_url' => 'https://example.com/free.mp3',
        'duration_seconds' => 30,
        'provenance' => 'bango',
        'license_type' => 'royalty_free',
        'rights_status' => 'verified',
        'is_published' => true,
    ]);

    $this->postJson('/api/admin/studio/posts', [
        'account_id' => $houseId,
        'type' => 'reel',
        'media' => ['https://example.com/video.mp4'],
        'sound_id' => 'snd_commercial',
    ])->assertStatus(422);

    // Programmation d'un post IA dans le passé récent -> dû pour studio:publish
    $scheduledRes = $this->postJson('/api/admin/studio/posts', [
        'account_id' => $houseId,
        'type' => 'post',
        'caption' => 'La vie au carrefour le matin',
        'hashtags' => ['Douala', '#Humour'],
        'media' => ['https://example.com/illustration.png'],
        'ai_generated' => true,
        'scheduled_at' => Carbon::now('Africa/Douala')->subMinutes(2)->toIso8601String(),
        'decalage_max_minutes' => 0,
    ]);

    $scheduledRes->assertStatus(201)
        ->assertJsonPath('data.status', 'scheduled')
        ->assertJsonPath('data.ai_generated', true);

    $studioPostId = $scheduledRes->json('data.id');

    // Exécution de studio:publish
    Artisan::call('studio:publish');

    $studioPost = StudioPost::findOrFail($studioPostId);
    expect($studioPost->status)->toBe('published');
    expect($studioPost->published_post_id)->not->toBeNull();

    $publishedPost = Post::findOrFail($studioPost->published_post_id);
    expect($publishedPost->ai_generated)->toBeTrue();
    expect($publishedPost->body)->toContain('#Douala');

    // Suppression depuis le Studio retire aussi la publication
    $this->deleteJson("/api/admin/studio/posts/{$studioPostId}")->assertStatus(204);
    expect(Post::find($publishedPost->id))->toBeNull();

    expect(AdminAuditLog::where('event', 'studio.post.published')->exists())->toBeTrue();
    expect(AdminAuditLog::where('event', 'studio.post.deleted')->exists())->toBeTrue();
});

test('studio: exclusion des comptes maison des statistiques et badge official du compte BANGO distinct de la vérification', function (): void {
    $official = User::getOfficialAccount();
    expect($official->badge)->toBe('official');
    expect($official->is_verified)->toBeFalse();
    expect($official->is_system)->toBeTrue();

    $officialProfile = $this->getJson("/api/profiles/{$official->handle}");
    $officialProfile->assertOk()
        ->assertJsonPath('data.badge', 'official')
        ->assertJsonPath('data.is_official', true)
        ->assertJsonPath('data.verified', false);

    // Créer un compte maison avec une publication
    $house = User::factory()->create([
        'is_house_account' => true,
        'is_verified' => false,
        'phone' => null,
        'country_id' => $this->city->country_id,
        'country_code' => 'CM',
    ]);
    Post::create([
        'user_id' => $house->id,
        'body' => 'Post du Studio',
    ]);

    $overview = app(AdminStrategicStatsService::class)->getOverviewStats();
    // Seuls admin et realUser sont comptés (ni official système, ni house account)
    expect($overview['community']['total_accounts'])->toBe(2);

    $activity = app(AdminActivityStatsService::class)->getActivityStats(now()->subDay(), now(), 'CM');
    $totalPostsCounted = array_sum(array_column($activity['days'], 'posts'));
    expect($totalPostsCounted)->toBe(0);
});
