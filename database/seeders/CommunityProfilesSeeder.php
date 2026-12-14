<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Models\Auth\Role;
use App\Models\Geo\City;
use App\Models\Geo\Country;
use App\Models\Geo\Neighbourhood;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CommunityProfilesSeeder extends Seeder
{
    /**
     * Crée uniquement en environnement local/test les personnages comptes maison du Studio BANGO (sans téléphone, sans pastille, sans mot de passe utilisable, sans faux engagement).
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('CommunityProfilesSeeder est désactivé en production. Utilisez la console Studio BANGO (/admin/studio/accounts).');

            return;
        }

        $profilesFile = database_path('data/bango_community_profiles.json');
        if (! file_exists($profilesFile)) {
            $this->command?->error("Fichier introuvable : {$profilesFile}");

            return;
        }

        $profiles = json_decode((string) file_get_contents($profilesFile), true);
        if (empty($profiles)) {
            $this->command?->error('Aucun profil à importer.');

            return;
        }

        $cameroun = Country::where('code', 'CM')->first();
        $douala = City::where('slug', 'douala')->first();
        $yaounde = City::where('slug', 'yaounde')->first();
        $userRole = Role::where('slug', 'user')->first() ?? Role::first();

        $this->command?->info('Création des personnages Studio BANGO (comptes maison)...');

        $count = 0;

        foreach ($profiles as $p) {
            $cityModel = ($p['city_slug'] === 'douala') ? $douala : $yaounde;
            $hoodModel = Neighbourhood::where('name', $p['neighbourhood'])->first()
                ?? Neighbourhood::where('city_id', $cityModel?->id)->first();

            $handle = strtolower((string) $p['handle']);
            $avatarUrl = $p['avatar_url'] ?? null;
            if (empty($avatarUrl) || str_contains((string) $avatarUrl, 'unsplash.com') || str_contains((string) $avatarUrl, 'dicebear.com')) {
                $avatarUrl = null;
            }
            $defaultPassword = (string) env('STUDIO_HOUSE_PASSWORD', '');
            $hashedPassword = Hash::make($defaultPassword !== '' ? $defaultPassword : Str::random(64));

            $bio = trim((string) ($p['bio'] ?? ''));
            if ($bio === '') {
                $bio = 'Personnage Studio BANGO';
            } elseif (stripos($bio, 'Studio BANGO') === false) {
                $bio = mb_substr($bio, 0, 470).' · Studio BANGO';
            }

            User::updateOrCreate(
                ['handle' => $handle],
                [
                    'name' => $p['name'],
                    'display_name' => $p['display_name'],
                    'email' => $p['email'],
                    'password' => $hashedPassword,
                    'email_verified_at' => Carbon::now(),
                    'phone' => null,
                    'phone_verified_at' => null,
                    'birth_date' => '2000-01-01',
                    'terms_accepted_at' => Carbon::now(),
                    'onboarding_completed_at' => Carbon::now(),
                    'onboarding_progress' => [
                        'terms' => true,
                        'profile' => true,
                        'location' => true,
                        'interests' => true,
                    ],
                    'country_id' => $cameroun?->id,
                    'country_code' => 'CM',
                    'city_id' => $cityModel?->id,
                    'city' => $p['city'],
                    'neighbourhood_id' => $hoodModel?->id,
                    'neighbourhood' => $p['neighbourhood'],
                    'role_id' => $userRole?->id,
                    'account_type' => AccountType::Personal,
                    'is_house_account' => true,
                    'studio_theme' => $p['studio_theme'] ?? 'vie_de_quartier',
                    'is_verified' => false,
                    'is_certified' => false,
                    'certified_at' => null,
                    'badge' => 'none',
                    'bio' => $bio,
                    'avatar_url' => $avatarUrl,
                    'allow_downloads' => true,
                ]
            );

            $count++;
        }

        $this->command?->info("{$count} comptes maison Studio BANGO initialisés (sans téléphone, sans pastille, sans faux engagement).");
    }
}
