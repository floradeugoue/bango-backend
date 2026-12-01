<?php

namespace Database\Seeders;

use App\Models\Auth\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            InterestSeeder::class,
            GeoSeeder::class,
            NeighbourhoodSeeder::class,
            SubscriptionCatalogSeeder::class,
            SoundSeeder::class,
            HelpArticleSeeder::class,
            LegalDocumentSeeder::class,
            ModerationRuleSeeder::class,
        ]);

        if (is_string(config('services.reviewer.password')) && trim(config('services.reviewer.password')) !== '') {
            $this->call(ReviewerAccountSeeder::class);
        }

        if (app()->environment('local', 'testing')) {
            $adminRole = Role::where('slug', 'admin')->first();

            User::firstOrCreate(
                ['email' => 'test@example.com'],
                [
                    'name' => 'Test User',
                    'password' => bcrypt('password'),
                    'role_id' => $adminRole?->id,
                ]
            );
        }
    }
}
