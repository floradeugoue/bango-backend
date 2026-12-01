<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'is_house_account')) {
                $table->boolean('is_house_account')->default(false)->index()->after('is_system');
            }
            if (! Schema::hasColumn('users', 'studio_theme')) {
                $table->string('studio_theme', 100)->nullable()->after('is_house_account');
            }
        });

        if (! Schema::hasTable('studio_posts')) {
            Schema::create('studio_posts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('account_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('type', 20)->default('post')->index();
                $table->text('caption')->nullable();
                $table->json('hashtags')->nullable();
                $table->json('media')->nullable();
                $table->string('sound_id', 100)->nullable();
                $table->foreignId('series_id')->nullable()->constrained('series')->nullOnDelete();
                $table->unsignedInteger('episode_number')->nullable();
                $table->boolean('ai_generated')->default(false);
                $table->timestamp('scheduled_at')->nullable()->index();
                $table->unsignedInteger('decalage_max_minutes')->default(0);
                $table->timestamp('effective_scheduled_at')->nullable()->index();
                $table->string('status', 20)->default('scheduled')->index();
                $table->timestamp('published_at')->nullable();
                $table->foreignId('published_post_id')->nullable()->constrained('posts')->nullOnDelete();
                $table->uuid('published_reel_id')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();
            });
        }

        // Nettoyage immédiat des faux engagements et conversion des 100 profils en comptes maison
        $houseUsers = DB::table('users')
            ->where('email', 'like', '%_bango@bangoapp.com')
            ->get(['id', 'handle', 'bio', 'avatar_url']);

        if ($houseUsers->isNotEmpty()) {
            $houseIds = $houseUsers->pluck('id')->all();

            // 1. Suppression des J'aime et commentaires fabriqués par ces comptes
            if (Schema::hasTable('post_likes')) {
                DB::table('post_likes')->whereIn('user_id', $houseIds)->delete();
            }

            if (Schema::hasTable('post_comments')) {
                $commentIds = DB::table('post_comments')->whereIn('user_id', $houseIds)->pluck('id')->all();
                if (! empty($commentIds) && Schema::hasTable('post_comment_reactions')) {
                    DB::table('post_comment_reactions')->whereIn('comment_id', $commentIds)->delete();
                }
                if (Schema::hasTable('post_comment_reactions')) {
                    DB::table('post_comment_reactions')->whereIn('user_id', $houseIds)->delete();
                }
                DB::table('post_comments')->whereIn('user_id', $houseIds)->delete();
            }

            if (Schema::hasTable('reel_reactions')) {
                DB::table('reel_reactions')->whereIn('user_id', $houseIds)->delete();
            }

            if (Schema::hasTable('reel_comments')) {
                DB::table('reel_comments')->whereIn('user_id', $houseIds)->delete();
            }

            if (Schema::hasTable('user_daily_activity')) {
                DB::table('user_daily_activity')->whereIn('user_id', $houseIds)->delete();
            }

            // 2. Recalcul exact des compteurs sur toutes les publications
            if (Schema::hasTable('posts')) {
                $posts = DB::table('posts')->select('id')->get();
                foreach ($posts as $post) {
                    $likesCount = Schema::hasTable('post_likes')
                        ? DB::table('post_likes')->where('post_id', $post->id)->count()
                        : 0;
                    $commentsCount = Schema::hasTable('post_comments')
                        ? DB::table('post_comments')->where('post_id', $post->id)->whereNull('deleted_at')->count()
                        : 0;

                    DB::table('posts')->where('id', $post->id)->update([
                        'likes_count' => $likesCount,
                        'comments_count' => $commentsCount,
                    ]);
                }
            }

            // 3. Conversion des 100 profils en comptes maison conformes (sans téléphone, sans pastille, avatar illustré, mot de passe inutilisable)
            foreach ($houseUsers as $u) {
                $seed = urlencode($u->handle ?: 'bango-'.$u->id);
                $avatarUrl = $u->avatar_url;
                if (empty($avatarUrl) || str_contains($avatarUrl, 'unsplash.com')) {
                    $avatarUrl = "https://api.dicebear.com/9.x/adventurer/png?seed={$seed}&size=400&backgroundColor=b6e3f4,c0aede,d1d4f9,ffd5dc,ffdfbf";
                }

                $bio = trim((string) ($u->bio ?? ''));
                if ($bio === '') {
                    $bio = 'Personnage Studio BANGO';
                } elseif (! str_contains($bio, 'Studio BANGO')) {
                    $bio = mb_substr($bio, 0, 470).' · Studio BANGO';
                }

                DB::table('users')->where('id', $u->id)->update([
                    'is_house_account' => true,
                    'studio_theme' => 'vie_de_quartier',
                    'is_verified' => false,
                    'is_certified' => false,
                    'certified_at' => null,
                    'badge' => 'none',
                    'phone' => null,
                    'phone_verified_at' => null,
                    'password' => Hash::make(Str::random(64)),
                    'avatar_url' => $avatarUrl,
                    'bio' => $bio,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_posts');

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'studio_theme')) {
                $table->dropColumn('studio_theme');
            }
            if (Schema::hasColumn('users', 'is_house_account')) {
                $table->dropColumn('is_house_account');
            }
        });
    }
};
