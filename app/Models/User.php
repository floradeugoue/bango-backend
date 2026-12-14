<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\Admin\AdminPermission;
use App\Enums\Delegation\DelegationStatus;
use App\Enums\Gender;
use App\Enums\Listing\ListingStatus;
use App\Enums\Reel\ReelStatus;
use App\Models\Auth\OAuthAccount;
use App\Models\Auth\Otp;
use App\Models\Auth\Role;
use App\Models\Boost\Campaign;
use App\Models\Boost\CreditTransaction;
use App\Models\Boost\CreditWallet;
use App\Models\Delegation\Delegation;
use App\Models\Geo\City;
use App\Models\Geo\Country;
use App\Models\Geo\Neighbourhood;
use App\Models\Housing\HousingSearch;
use App\Models\Kyc\KycSubmission;
use App\Models\Legal\TermsAcceptance;
use App\Models\Listing\Listing;
use App\Models\Listing\ListingAlert;
use App\Models\Message\Conversation;
use App\Models\Message\ConversationMember;
use App\Models\Message\Message;
use App\Models\Notification\DeviceToken;
use App\Models\Page\Page;
use App\Models\Page\PageMember;
use App\Models\Payment\PaymentTransaction;
use App\Models\Profile\FollowRequest;
use App\Models\Profile\Interest;
use App\Models\Profile\UserMute;
use App\Models\Reel\Reel;
use App\Models\Reel\ReelComment;
use App\Models\Reel\ReelReaction;
use App\Models\Reel\Sound;
use App\Models\Square\Post;
use App\Models\Square\PostComment;
use App\Models\Square\PostCommentReaction;
use App\Models\Square\PostLike;
use App\Models\Square\PostShare;
use App\Models\Square\PostTag;
use App\Models\Story\Story;
use App\Models\Story\StoryHighlight;
use App\Models\Story\StoryReply;
use App\Models\Story\StoryView;
use App\Models\Subscription\BadgeHistory;
use App\Models\Subscription\Subscription;
use App\Models\Support\Report;
use App\Models\Support\SupportTicket;
use App\Models\Support\UserAccountSanction;
use App\Models\Support\UserAnonymizationRequest;
use App\Models\Visit\VisitReservation;
use App\Notifications\Auth\WelcomeEmailVerificationNotification;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'handle',
        'display_name',
        'avatar_url',
        'bio',
        'website',
        'birth_date',
        'birthday_visibility',
        'gender',
        'gender_hidden',
        'phone',
        'phone_verified_at',
        'country_code',
        'country_id',
        'city',
        'city_id',
        'neighbourhood',
        'neighbourhood_id',
        'neighbourhood_verified_at',
        'locale',
        'account_type',
        'is_verified',
        'status',
        'locked_until',
        'suspension_reason',
        'suspended_from',
        'suspended_until',
        'onboarding_progress',
        'onboarding_completed_at',
        'two_factor_method',
        'two_factor_secret',
        'two_factor_confirmed_at',
        'backup_codes',
        'pending_email',
        'pending_email_code',
        'pending_email_expires_at',
        'pending_email_attempts',
        'scheduled_for_deletion_at',
        'is_private',
        'privacy_settings',
        'payout_method',
        'badge',
        'is_certified',
        'certified_at',
        'verification_lapsed',
        'uses_agenda',
        'restricted_until',
        'terms_accepted_at',
        'accepted_terms_version',
        'last_seen_at',
        'allow_downloads',
        'is_system',
        'is_house_account',
        'studio_theme',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'backup_codes',
        'pending_email_code',
        'pending_email_attempts',
        'locked_until',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'birth_date' => 'date',
            'gender_hidden' => 'boolean',
            'is_verified' => 'boolean',
            'is_certified' => 'boolean',
            'is_system' => 'boolean',
            'is_house_account' => 'boolean',
            'uses_agenda' => 'boolean',
            'payout_method' => 'array',
            'certified_at' => 'datetime',
            'locked_until' => 'datetime',
            'suspended_from' => 'datetime',
            'suspended_until' => 'datetime',
            'onboarding_progress' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'backup_codes' => 'array',
            'gender' => Gender::class,
            'account_type' => AccountType::class,
            'scheduled_for_deletion_at' => 'datetime',
            'is_private' => 'boolean',
            'privacy_settings' => 'array',
            'verification_lapsed' => 'boolean',
            'restricted_until' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'neighbourhood_verified_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
            'allow_downloads' => 'boolean',
        ];
    }

    /**
     * Indique si l'utilisateur autorise le téléchargement de ses vidéos/Reels (Point 2, vrai par défaut).
     */
    public function allowsVideoDownloads(): bool
    {
        if (isset($this->attributes['allow_downloads'])) {
            return (bool) $this->attributes['allow_downloads'];
        }

        $privacy = $this->privacy_settings ?? [];

        return (bool) ($privacy['allow_downloads'] ?? $privacy['allowDownloads'] ?? true);
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->birth_date !== null && $user->terms_accepted_at !== null) {
                if ($user->onboarding_completed_at === null) {
                    $user->onboarding_completed_at = $user->terms_accepted_at ?? now();
                }
            } else {
                $user->onboarding_completed_at = null;
            }
        });
    }

    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Interest::class);
    }

    public function oauthAccounts(): HasMany
    {
        return $this->hasMany(OAuthAccount::class);
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Retourne l'URL absolue de l'avatar de l'utilisateur.
     */
    public function getAvatarUrlAttribute(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        if (str_starts_with($value, '/storage/')) {
            return url($value);
        }

        if (str_starts_with($value, 'storage/')) {
            return url('/'.$value);
        }

        $mediaDisk = config('media.disk', 'public');

        return Storage::disk($mediaDisk)->url($value);
    }

    public function assignedReports(): HasMany
    {
        return $this->hasMany(Report::class, 'assigned_to');
    }

    public function isAdmin(): bool
    {
        return $this->role?->slug === 'admin';
    }

    public function isSupportAgent(): bool
    {
        return $this->isAdmin() || in_array($this->role?->slug, ['support', 'moderator', 'agent_support'], true);
    }

    /**
     * Rôles sensibles du back-office pour lesquels la double authentification (TOTP) est obligatoire.
     *
     * @var array<int, string>
     */
    public const MANDATORY_2FA_ROLES = [
        'verification',
        'kyc',
        'support',
        'finance',
        'direction',
        'admin',
    ];

    public function isInternalOperator(): bool
    {
        return in_array($this->role?->slug, ['admin', 'direction', 'moderation', 'support', 'finance', 'verification'], true);
    }

    /**
     * Scope pour exclure les comptes d'administration / back-office de la recherche,
     * des suggestions publiques et des listes d'abonnés.
     */
    public function scopeExcludeAdmins(Builder $query): Builder
    {
        $roleCol = $this->qualifyColumn('role_id');
        $handleCol = $this->qualifyColumn('handle');
        $emailCol = $this->qualifyColumn('email');

        return $query->where(function (Builder $q) use ($roleCol) {
            $q->whereNull($roleCol)
                ->orWhereNotIn($roleCol, function ($sub) {
                    $sub->select('id')->from('roles')->whereIn('slug', [
                        'admin',
                        'direction',
                        'moderation',
                        'support',
                        'finance',
                        'verification',
                    ]);
                });
        })->where(function (Builder $q) use ($handleCol) {
            $q->whereNull($handleCol)
                ->orWhere(function (Builder $sub) use ($handleCol) {
                    $sub->whereRaw("LOWER({$handleCol}) != ?", ['bango_admin'])
                        ->whereRaw("LOWER({$handleCol}) NOT LIKE ?", ['%admin%']);
                });
        })->where(function (Builder $q) use ($emailCol) {
            $q->whereNull($emailCol)
                ->orWhere(function (Builder $sub) use ($emailCol) {
                    $sub->whereRaw("LOWER({$emailCol}) != ?", ['admin@bango.app'])
                        ->whereRaw("LOWER({$emailCol}) != ?", ['admin@bangoapp.com'])
                        ->whereRaw("LOWER({$emailCol}) NOT LIKE ?", ['%bango_admin%']);
                });
        });
    }

    /**
     * Vérifie si un slug de rôle exige obligatoirement la double authentification (TOTP).
     */
    public static function roleRequiresTwoFactor(?string $roleSlug): bool
    {
        // Décision produit (05/11 confirmée le 03/12) : la 2FA est facultative pour tous les rôles
        // et s'active librement dans Paramètres › Sécurité.
        return false;
    }

    /**
     * Indique si cet opérateur occupe un rôle exigeant obligatoirement le TOTP.
     * Toujours faux : la 2FA est optionnelle pour tous les rôles de la console.
     */
    public function requiresMandatoryTwoFactor(): bool
    {
        return false;
    }

    /**
     * Indique si l'opérateur possède un secret TOTP actif configuré.
     */
    public function hasActiveTotp(): bool
    {
        return ! empty($this->two_factor_secret)
            && ! in_array($this->two_factor_method, ['off', 'none'], true);
    }

    /**
     * @return array<string>
     */
    public function getEffectivePermissions(): array
    {
        if ($this->isAdmin() || $this->role?->slug === 'direction') {
            return AdminPermission::all();
        }

        if (! empty($this->role?->permissions) && is_array($this->role->permissions)) {
            return $this->role->permissions;
        }

        if ($this->role?->slug) {
            return AdminPermission::defaultForRole($this->role->slug);
        }

        return [];
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->getEffectivePermissions(), true);
    }

    public function isSuspended(): bool
    {
        if ($this->suspended_until !== null) {
            return $this->suspended_until->isFuture();
        }

        return ($this->status ?? null) === 'suspended';
    }

    /**
     * Lève la suspension si la date de fin (suspended_until) est passée.
     * Remet le statut à 'active' et nettoie les métadonnées de suspension.
     */
    public function liftExpiredSuspension(): bool
    {
        if ($this->suspended_until !== null && $this->suspended_until->isPast()) {
            $this->update([
                'status' => 'active',
                'suspension_reason' => null,
                'suspended_from' => null,
                'suspended_until' => null,
            ]);

            UserAccountSanction::where('user_id', $this->id)
                ->where('type', 'suspension')
                ->where('is_active', true)
                ->where(function ($query) {
                    $query->whereNull('ends_at')
                        ->orWhere('ends_at', '<=', now());
                })
                ->update([
                    'is_active' => false,
                    'lifted_at' => now(),
                    'lift_reason' => 'Fin de suspension temporaire échue.',
                ]);

            return true;
        }

        return false;
    }

    public function isBlocked(): bool
    {
        return ($this->status ?? null) === 'blocked';
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function hasRole(string $roleSlug): bool
    {
        return $this->role?->slug === $roleSlug;
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function assignedSupportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'assigned_to');
    }

    public function housingSearch(): HasOne
    {
        return $this->hasOne(HousingSearch::class);
    }

    public function termsAcceptances(): HasMany
    {
        return $this->hasMany(TermsAcceptance::class);
    }

    public function country()
    {
        return $this->belongsTo(Country::class);
    }

    public function city()
    {
        return $this->belongsTo(City::class);
    }

    public function neighbourhood()
    {
        return $this->belongsTo(Neighbourhood::class);
    }

    /**
     * Retourne le libellé texte brut de la ville sans déclencher la relation city().
     */
    public function cityName(): ?string
    {
        $raw = $this->attributes['city'] ?? null;

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        return trim($raw);
    }

    /**
     * Retourne le libellé texte brut du quartier sans déclencher la relation neighbourhood().
     */
    public function neighbourhoodName(): ?string
    {
        $raw = $this->attributes['neighbourhood'] ?? null;

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        return trim($raw);
    }

    /**
     * Indique si le quartier du compte a été prouvé par la position.
     */
    public function hasVerifiedNeighbourhood(): bool
    {
        return $this->neighbourhoodName() !== null && $this->neighbourhood_verified_at !== null;
    }

    /**
     * Indique si le compte a déclaré un quartier qui reste à confirmer par sa position.
     */
    public function needsNeighbourhoodVerification(): bool
    {
        return $this->neighbourhoodName() !== null && $this->neighbourhood_verified_at === null;
    }

    /**
     * Filtre uniquement les comptes dont le quartier a été prouvé par la position.
     */
    public function scopeWithVerifiedNeighbourhood(Builder $query): Builder
    {
        return $query->whereNotNull('neighbourhood_verified_at')
            ->whereNotNull('neighbourhood')
            ->where('neighbourhood', '!=', '');
    }

    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    /**
     * Users who follow this user.
     */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'following_id', 'follower_id')
            ->withTimestamps();
    }

    /**
     * Users whom this user follows.
     */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'follower_id', 'following_id')
            ->withTimestamps();
    }

    /**
     * Abonnés réciproques (utilisateurs suivis qui suivent également ce compte).
     */
    public function mutualFollowers(): BelongsToMany
    {
        return $this->following()
            ->whereIn('users.id', function ($query): void {
                $query->select('follower_id')
                    ->from('follows')
                    ->where('following_id', $this->id);
            });
    }

    /**
     * Vérifie si un utilisateur est un abonné réciproque.
     */
    public function isMutualWith(User|int|string $user): bool
    {
        $targetId = $user instanceof User ? $user->id : (int) $user;

        return $this->isFollowing($targetId) && $this->followers()->where('users.id', $targetId)->exists();
    }

    /**
     * Retourne le prénom de l'utilisateur (premier mot du display_name ou name).
     */
    public function firstName(): string
    {
        $fullName = trim((string) ($this->display_name ?: $this->name));
        if ($fullName === '') {
            return 'ami·e';
        }

        $parts = preg_split('/\s+/', $fullName);

        return $parts[0] ?? $fullName;
    }

    /**
     * Détermine si la date donnée correspond à l'anniversaire de l'utilisateur,
     * en prenant en compte la règle du 29 février (célébré le 28 février les années non bissextiles).
     */
    public function isBirthdayOnDate(CarbonInterface $date): bool
    {
        if (! $this->birth_date) {
            return false;
        }

        $birthMonth = (int) $this->birth_date->month;
        $birthDay = (int) $this->birth_date->day;

        $targetMonth = (int) $date->month;
        $targetDay = (int) $date->day;

        if ($birthMonth === 2 && $birthDay === 29) {
            $celebrationMonth = 2;
            $celebrationDay = $date->isLeapYear() ? 29 : 28;

            return $targetMonth === $celebrationMonth && $targetDay === $celebrationDay;
        }

        return $targetMonth === $birthMonth && $targetDay === $birthDay;
    }

    /**
     * Follow requests received by this user.
     */
    public function receivedFollowRequests(): HasMany
    {
        return $this->hasMany(FollowRequest::class, 'to_id');
    }

    /**
     * Follow requests sent by this user.
     */
    public function sentFollowRequests(): HasMany
    {
        return $this->hasMany(FollowRequest::class, 'from_id');
    }

    /**
     * Users blocked by this user.
     */
    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocker_id', 'blocked_id')
            ->withPivot(['page_id'])
            ->withTimestamps();
    }

    /**
     * Users who have blocked this user.
     */
    public function blockedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocked_id', 'blocker_id')
            ->withPivot(['page_id'])
            ->withTimestamps();
    }

    /**
     * Masquages (mutes) initiés par cet utilisateur.
     */
    public function mutes(): HasMany
    {
        return $this->hasMany(UserMute::class, 'user_id');
    }

    /**
     * Utilisateurs masqués par cet utilisateur.
     */
    public function mutedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_mutes', 'user_id', 'muted_user_id')
            ->withPivot('expires_at')
            ->withTimestamps();
    }

    /**
     * Identifiants des utilisateurs actuellement masqués par cet utilisateur (délai actif ou permanent).
     *
     * @return array<int>
     */
    public function activeMutedUserIds(): array
    {
        return $this->mutes()
            ->active()
            ->pluck('muted_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Check if this user is following another user.
     */
    public function isFollowing(int|string|User $user): bool
    {
        $id = $user instanceof User ? $user->id : (int) $user;

        return $this->following()->where('following_id', $id)->exists();
    }

    /**
     * Check if this user sent a pending follow request to another user.
     */
    public function hasRequestedToFollow(int|string|User $user): bool
    {
        $id = $user instanceof User ? $user->id : (int) $user;

        return $this->sentFollowRequests()->where('to_id', $id)->where('status', 'pending')->exists();
    }

    /**
     * Check if this user has blocked another user.
     */
    public function hasBlocked(int|string|User $user): bool
    {
        $id = $user instanceof User ? $user->id : (int) $user;

        return $this->blockedUsers()->where('blocked_id', $id)->exists();
    }

    /**
     * Check if this user is blocked by another user.
     */
    public function isBlockedBy(int|string|User $user): bool
    {
        $id = $user instanceof User ? $user->id : (int) $user;

        return $this->blockedByUsers()->where('blocker_id', $id)->exists();
    }

    /**
     * Activités quotidiennes enregistrées pour cet utilisateur.
     */
    public function dailyActivities(): HasMany
    {
        return $this->hasMany(UserDailyActivity::class);
    }

    /**
     * Likes effectués par cet utilisateur sur les publications Square.
     */
    public function postLikes(): HasMany
    {
        return $this->hasMany(PostLike::class);
    }

    /**
     * Publications Square aimées par cet utilisateur.
     */
    public function likedPosts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'post_likes', 'user_id', 'post_id')
            ->withTimestamps();
    }

    /**
     * Commentaires rédigés par cet utilisateur sur Square.
     */
    public function postComments(): HasMany
    {
        return $this->hasMany(PostComment::class);
    }

    /**
     * Réactions (likes / dislikes) sur les commentaires de Square.
     */
    public function postCommentReactions(): HasMany
    {
        return $this->hasMany(PostCommentReaction::class);
    }

    /**
     * Partages effectués par cet utilisateur sur les publications Square.
     */
    public function postShares(): HasMany
    {
        return $this->hasMany(PostShare::class);
    }

    /**
     * Check if this user can view the full content of another user.
     */
    public function canViewContentOf(User $target): bool
    {
        return $target->canPostsBeSeenBy($this);
    }

    /**
     * Vérifie si le viewer est autorisé à voir les publications de cet utilisateur.
     */
    public function canPostsBeSeenBy(?User $viewer): bool
    {
        if ($viewer && (int) $viewer->id === (int) $this->id) {
            return true;
        }

        if ($viewer && ($this->hasBlocked($viewer) || $this->isBlockedBy($viewer))) {
            return false;
        }

        if ($this->is_private && (! $viewer || ! $viewer->isFollowing($this))) {
            return false;
        }

        $setting = $this->privacy_settings['seePosts'] ?? 'everyone';

        if ($setting === 'nobody') {
            return false;
        }

        if ($setting === 'followers') {
            return $viewer ? $viewer->isFollowing($this) : false;
        }

        return true;
    }

    /**
     * Vérifie si le viewer est autorisé à commenter les publications ou Reels de cet utilisateur.
     */
    public function canBeCommentedBy(?User $viewer): bool
    {
        if (! $viewer) {
            return false;
        }

        if ((int) $viewer->id === (int) $this->id) {
            return true;
        }

        if ($this->hasBlocked($viewer) || $this->isBlockedBy($viewer)) {
            return false;
        }

        $setting = $this->privacy_settings['commentPosts'] ?? 'everyone';

        if ($setting === 'nobody') {
            return false;
        }

        if ($setting === 'followers') {
            return $viewer->isFollowing($this);
        }

        return true;
    }

    /**
     * Vérifie si le viewer est autorisé à ouvrir une conversation ou envoyer un message à cet utilisateur.
     */
    public function canBeMessagedBy(?User $viewer): bool
    {
        if (! $viewer) {
            return false;
        }

        if ((int) $viewer->id === (int) $this->id) {
            return true;
        }

        $setting = $this->privacy_settings['messageMe'] ?? 'everyone';

        if ($setting === 'nobody') {
            return false;
        }

        if ($setting === 'followers') {
            return $viewer->isFollowing($this);
        }

        return true;
    }

    /**
     * Vérifie si le viewer est autorisé à identifier ou mentionner cet utilisateur.
     */
    public function canBeTaggedBy(?User $viewer): bool
    {
        if (! $viewer) {
            return false;
        }

        if ((int) $viewer->id === (int) $this->id) {
            return true;
        }

        if ($this->hasBlocked($viewer) || $this->isBlockedBy($viewer)) {
            return false;
        }

        $setting = $this->privacy_settings['tagMe'] ?? 'everyone';

        if ($setting === 'nobody') {
            return false;
        }

        if ($setting === 'followers') {
            return $viewer->isFollowing($this);
        }

        return true;
    }

    /**
     * Détermine si l'utilisateur a activé les accusés de lecture.
     */
    public function hasReadReceiptsEnabled(): bool
    {
        return (bool) ($this->privacy_settings['readReceipts'] ?? true);
    }

    /**
     * All subscriptions of this user.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class)->orderByDesc('created_at');
    }

    /**
     * Active or usable subscriptions (including grace period).
     */
    public function activeSubscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class)
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('state', 'active')
                        ->where('current_period_end', '>', now());
                })->orWhere(function ($q) {
                    $q->where('state', 'grace')
                        ->where('grace_until', '>', now());
                });
            });
    }

    /**
     * Badge history entries for this user.
     */
    public function badgeHistories(): HasMany
    {
        return $this->hasMany(BadgeHistory::class)->orderByDesc('created_at');
    }

    /**
     * Check if user has an active or usable subscription for a badge.
     */
    public function hasActiveSubscription(string $badge): bool
    {
        return $this->activeSubscriptions()->where('badge_type', $badge)->exists();
    }

    /**
     * Financial transactions belonging to this user.
     */
    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class)->orderByDesc('created_at');
    }

    /**
     * Sanctions et avertissements formels appliqués à cet utilisateur.
     */
    public function sanctions(): HasMany
    {
        return $this->hasMany(UserAccountSanction::class)->orderByDesc('created_at');
    }

    /**
     * Demandes d'anonymisation RGPD associées à ce compte.
     */
    public function anonymizationRequests(): HasMany
    {
        return $this->hasMany(UserAnonymizationRequest::class)->orderByDesc('created_at');
    }

    /**
     * Détermine si l'utilisateur a été actif au cours des 30 derniers jours.
     */
    public function isActiveLast30Days(): bool
    {
        $cutoff = now()->subDays(30);

        if ($this->updated_at && $this->updated_at->gte($cutoff)) {
            return true;
        }

        if ($this->relationLoaded('listings')) {
            if ($this->listings->where('updated_at', '>=', $cutoff)->isNotEmpty()) {
                return true;
            }
        } elseif ($this->listings()->where('updated_at', '>=', $cutoff)->exists()) {
            return true;
        }

        if ($this->relationLoaded('delegationsAsAgent')) {
            if ($this->delegationsAsAgent->where('updated_at', '>=', $cutoff)->isNotEmpty()) {
                return true;
            }
        } elseif ($this->delegationsAsAgent()->where('updated_at', '>=', $cutoff)->exists()) {
            return true;
        }

        return false;
    }

    /**
     * Publications Square créées par cet utilisateur.
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class)->orderByDesc('created_at');
    }

    /**
     * Identifications de cet utilisateur sur des médias photos Square.
     */
    public function taggedInMedia(): HasMany
    {
        return $this->hasMany(PostTag::class);
    }

    /**
     * Reels créés par cet utilisateur (publiés et brouillons).
     */
    public function reels(): HasMany
    {
        return $this->hasMany(Reel::class)->orderByDesc('created_at');
    }

    /**
     * Compte total des publications visibles du compte :
     * posts Square actifs (non archivés et non supprimés) + Reels publiés (status ready et non supprimés).
     */
    public function publishedPostsAndReelsCount(): int
    {
        $postsCount = $this->posts()->where('is_archived', false)->count();
        $reelsCount = $this->reels()->where('status', ReelStatus::Ready)->count();

        return $postsCount + $reelsCount;
    }

    /**
     * Réactions (likes et dislikes) de cet utilisateur sur des Reels.
     */
    public function reelReactions(): HasMany
    {
        return $this->hasMany(ReelReaction::class);
    }

    /**
     * Commentaires émis par cet utilisateur sur des Reels.
     */
    public function reelComments(): HasMany
    {
        return $this->hasMany(ReelComment::class);
    }

    /**
     * Sons ajoutés aux favoris par cet utilisateur.
     */
    public function favouriteSounds(): BelongsToMany
    {
        return $this->belongsToMany(Sound::class, 'user_favourite_sounds', 'user_id', 'sound_id')
            ->withTimestamps();
    }

    /**
     * Reels sauvegardés par cet utilisateur.
     */
    public function savedReels(): BelongsToMany
    {
        return $this->belongsToMany(Reel::class, 'user_saved_reels', 'user_id', 'reel_id')
            ->wherePivotNull('page_id')
            ->withTimestamps();
    }

    /**
     * Reels aimés par cet utilisateur (réaction de type 'like').
     */
    public function likedReels(): BelongsToMany
    {
        return $this->belongsToMany(Reel::class, 'reel_reactions', 'user_id', 'reel_id')
            ->wherePivot('type', '=', 'like')
            ->wherePivotNull('page_id')
            ->withTimestamps();
    }

    /**
     * Reels marqués "Ça ne m'intéresse pas" par cet utilisateur.
     */
    public function notInterestedReels(): BelongsToMany
    {
        return $this->belongsToMany(Reel::class, 'user_not_interested_reels', 'user_id', 'reel_id')
            ->withTimestamps();
    }

    /**
     * Stories publiées par cet utilisateur.
     */
    public function stories(): HasMany
    {
        return $this->hasMany(Story::class)->orderByDesc('created_at');
    }

    /**
     * Stories actives (non expirées) de cet utilisateur.
     */
    public function activeStories(): HasMany
    {
        return $this->stories()->active();
    }

    /**
     * Stories archivées de cet utilisateur.
     */
    public function archivedStories(): HasMany
    {
        return $this->stories()->archived();
    }

    /**
     * Utilisateurs faisant partie de la liste choisie (close friends) de cet utilisateur.
     */
    public function closeFriends(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_close_friends', 'user_id', 'friend_id')
            ->withTimestamps();
    }

    /**
     * Vérifie si un utilisateur est dans la liste choisie de cet utilisateur.
     */
    public function isInCloseFriends(int|string|User $user): bool
    {
        $id = $user instanceof User ? $user->id : (int) $user;

        return $this->closeFriends()->where('friend_id', $id)->exists();
    }

    /**
     * Collections « À la une » de cet utilisateur.
     */
    public function storyHighlights(): HasMany
    {
        return $this->hasMany(StoryHighlight::class)->orderBy('order', 'asc');
    }

    /**
     * Vues enregistrées par cet utilisateur sur des Stories.
     */
    public function storyViews(): HasMany
    {
        return $this->hasMany(StoryView::class, 'viewer_id');
    }

    /**
     * Réponses et réactions envoyées par cet utilisateur sur des Stories.
     */
    public function storyReplies(): HasMany
    {
        return $this->hasMany(StoryReply::class);
    }

    /**
     * Annonces immobilières dont cet utilisateur est propriétaire.
     */
    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class, 'owner_id')->orderByDesc('created_at');
    }

    /**
     * Annonces immobilières gérées par cet utilisateur en tant qu'agent professionnel.
     */
    public function managedListings(): HasMany
    {
        return $this->hasMany(Listing::class, 'agent_id')->orderByDesc('created_at');
    }

    /**
     * Annonces immobilières sauvegardées par cet utilisateur.
     */
    public function savedListings(): BelongsToMany
    {
        return $this->belongsToMany(Listing::class, 'listing_saves', 'user_id', 'listing_id')
            ->withTimestamps();
    }

    /**
     * Annonces immobilières aimées par cet utilisateur.
     */
    public function likedListings(): BelongsToMany
    {
        return $this->belongsToMany(Listing::class, 'listing_likes', 'user_id', 'listing_id')
            ->withTimestamps();
    }

    /**
     * Alertes de recherche immobilière personnalisées de l'utilisateur.
     */
    public function listingAlerts(): HasMany
    {
        return $this->hasMany(ListingAlert::class);
    }

    /**
     * Visites demandées par cet utilisateur en tant que prospect.
     */
    public function prospectVisits(): HasMany
    {
        return $this->hasMany(VisitReservation::class, 'prospect_id')->orderByDesc('created_at');
    }

    /**
     * Demandes de visite reçues par cet utilisateur en tant que bailleur.
     */
    public function landlordVisits(): HasMany
    {
        return $this->hasMany(VisitReservation::class, 'owner_id')->orderByDesc('created_at');
    }

    /**
     * Visites assignées à cet utilisateur en tant qu'agent mandaté.
     */
    public function agentVisits(): HasMany
    {
        return $this->hasMany(VisitReservation::class, 'agent_id')->orderByDesc('created_at');
    }

    /**
     * Délégations de mandat émises par cet utilisateur en tant que bailleur.
     */
    public function delegationsAsLandlord(): HasMany
    {
        return $this->hasMany(Delegation::class, 'bailleur_id')->orderByDesc('created_at');
    }

    /**
     * Délégations et mandats reçus par cet utilisateur en tant qu'agent.
     */
    public function delegationsAsAgent(): HasMany
    {
        return $this->hasMany(Delegation::class, 'agent_id')->orderByDesc('created_at');
    }

    /**
     * Mandats actuellement actifs de l'agent.
     */
    public function activeDelegationsAsAgent(): HasMany
    {
        return $this->hasMany(Delegation::class, 'agent_id')
            ->where('status', DelegationStatus::Active->value)
            ->whereNull('revoked_at')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Nombre de biens distincts publiés sous délégation active gérés par l'agent.
     */
    public function managedListingsCount(): int
    {
        return Listing::query()
            ->where('status', ListingStatus::Published->value)
            ->whereHas('delegations', function ($q) {
                $q->where('agent_id', $this->id)
                    ->where('status', DelegationStatus::Active->value)
                    ->whereNull('revoked_at')
                    ->where(function ($sub) {
                        $sub->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    });
            })
            ->distinct('id')
            ->count('id');
    }

    /**
     * Dossiers et soumissions KYC de l'utilisateur.
     */
    public function kycSubmissions(): HasMany
    {
        return $this->hasMany(KycSubmission::class, 'user_id')->orderByDesc('created_at');
    }

    /**
     * Dernière soumission KYC de l'utilisateur.
     */
    public function latestKycSubmission(): HasOne
    {
        return $this->hasOne(KycSubmission::class, 'user_id')->latestOfMany('created_at');
    }

    /**
     * Conversations auxquelles participe cet utilisateur.
     */
    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(Conversation::class, 'conversation_members', 'user_id', 'conversation_id')
            ->withPivot(['role', 'is_muted', 'last_read_message_id', 'last_read_at', 'last_delivered_at', 'joined_at', 'left_at'])
            ->withTimestamps();
    }

    /**
     * Adhésions de l'utilisateur aux conversations.
     */
    public function conversationMembers(): HasMany
    {
        return $this->hasMany(ConversationMember::class, 'user_id');
    }

    /**
     * Messages envoyés par cet utilisateur.
     */
    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    /**
     * Portefeuille de crédits BANGO de cet utilisateur.
     */
    public function creditWallet(): HasOne
    {
        return $this->hasOne(CreditWallet::class, 'user_id');
    }

    /**
     * Campagnes publicitaires initiées par cet utilisateur.
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class, 'user_id')->orderByDesc('created_at');
    }

    /**
     * Pages Professionnelles dont l'utilisateur est le propriétaire principal.
     */
    public function ownedPages(): HasMany
    {
        return $this->hasMany(Page::class, 'owner_id');
    }

    /**
     * Adhésions de l'utilisateur aux équipes de Pages Professionnelles.
     */
    public function pageMemberships(): HasMany
    {
        return $this->hasMany(PageMember::class, 'user_id');
    }

    /**
     * Pages Professionnelles auxquelles appartient cet utilisateur.
     */
    public function pages(): BelongsToMany
    {
        return $this->belongsToMany(Page::class, 'page_members')
            ->withPivot(['id', 'role', 'status', 'invited_by_id', 'invited_at', 'accepted_at', 'revoked_at'])
            ->withTimestamps();
    }

    /**
     * Tokens d'appareils pour les notifications push (FCM / APNs).
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * Alias d'accès pour username retournant handle.
     */
    public function getUsernameAttribute(): ?string
    {
        return $this->handle;
    }

    /**
     * Valide le mot de passe pour le Password Grant OAuth2 Passport.
     * Empêche l'émission de tokens directs pour les comptes ayant la 2FA activée.
     */
    public function validateForPassportPasswordGrant(string $password): bool
    {
        if (! Hash::check($password, $this->password)) {
            return false;
        }

        if (! empty($this->two_factor_method) && $this->two_factor_method !== 'off') {
            return false;
        }

        return true;
    }

    /**
     * Seuil automatique d'attribution/retrait de la certification officielle à 600 000 abonnés.
     * Si l'utilisateur atteint ou dépasse 600 000 abonnés, il devient certifié (certified_at renseigné).
     * S'il passe sous ce seuil (et que la certification était liée à ce palier d'audience), elle est retirée.
     */
    public function syncFollowerCertificationThreshold(?int $overrideCount = null): void
    {
        $followersCount = $overrideCount ?? $this->followers()->count();

        if ($followersCount >= 600000 && ! $this->is_certified) {
            $this->is_certified = true;
            $this->certified_at = now();
            $this->save();
        } elseif ($followersCount < 600000 && $this->is_certified) {
            $this->is_certified = false;
            $this->certified_at = null;
            $this->save();
        }
    }

    /**
     * Résout le fuseau horaire du compte utilisateur (par défaut Africa/Douala).
     */
    public function resolveTimezone(): string
    {
        $city = mb_strtolower((string) ($this->cityName() ?? ''));
        if (in_array($city, ['douala', 'yaounde', 'yaoundé', 'bafoussam', 'garoua', 'bamenda', 'maroua', 'kribi', 'limbe', 'buea'], true)) {
            return 'Africa/Douala';
        }
        if (in_array($city, ['abidjan', 'yamoussoukro', 'bouake', 'bouaké', 'san-pedro', 'san pedro'], true)) {
            return 'Africa/Abidjan';
        }
        if (in_array($city, ['dakar', 'thies', 'thiès', 'saint-louis', 'touba'], true)) {
            return 'Africa/Dakar';
        }
        if (in_array($city, ['libreville', 'port-gentil'], true)) {
            return 'Africa/Libreville';
        }
        if (in_array($city, ['brazzaville', 'pointe-noire'], true)) {
            return 'Africa/Brazzaville';
        }
        if (in_array($city, ['kinshasa', 'lubumbashi', 'goma'], true)) {
            return 'Africa/Kinshasa';
        }
        if (in_array($city, ['paris', 'lyon', 'marseille'], true)) {
            return 'Europe/Paris';
        }

        $countryCode = strtoupper((string) ($this->country_code ?? ''));

        return match ($countryCode) {
            'CM' => 'Africa/Douala',
            'CI' => 'Africa/Abidjan',
            'SN' => 'Africa/Dakar',
            'GA' => 'Africa/Libreville',
            'CG' => 'Africa/Brazzaville',
            'CD' => 'Africa/Kinshasa',
            'FR' => 'Europe/Paris',
            default => 'Africa/Douala',
        };
    }

    /**
     * Envoie l'e-mail de bienvenue et de confirmation d'adresse e-mail.
     */
    public function sendWelcomeEmailVerificationNotification(?string $code = null): void
    {
        $code = $code ?: (string) random_int(100000, 999999);

        Otp::updateOrCreate(
            [
                'identifier' => $this->email,
                'channel' => 'email',
                'context' => 'email_verification',
            ],
            [
                'code' => Hash::make($code),
                'attempts' => 0,
                'locked_until' => null,
                'expires_at' => Carbon::now()->addHours(24),
            ]
        );

        $this->notify(new WelcomeEmailVerificationNotification($code));
    }

    /**
     * Implémentation du contrat MustVerifyEmail.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->sendWelcomeEmailVerificationNotification();
    }

    /**
     * Vérifie si le compte est un compte système.
     */
    public function isSystem(): bool
    {
        return (bool) $this->is_system;
    }

    /**
     * Vérifie si le compte est un compte maison du Studio BANGO.
     */
    public function isHouseAccount(): bool
    {
        return (bool) $this->is_house_account;
    }

    /**
     * Vérifie si le compte porte le badge officiel BANGO (distinct de la vérification).
     */
    public function isOfficial(): bool
    {
        return ($this->badge ?? 'none') === 'official';
    }

    /**
     * Scope excluant les comptes maison et les comptes système de toutes les statistiques.
     */
    public function scopeRealUsers(Builder $query): Builder
    {
        return $query->where('is_house_account', false)
            ->where('is_system', false);
    }

    /**
     * Récupère ou crée le compte officiel BANGO avec le badge « official » (distinct de la vérification).
     */
    public static function getOfficialAccount(): self
    {
        $account = static::firstOrCreate(
            ['email' => 'official@bangoapp.com'],
            [
                'name' => 'BANGO',
                'display_name' => 'BANGO',
                'handle' => 'bango',
                'password' => Hash::make(Str::random(64)),
                'is_system' => true,
                'is_house_account' => false,
                'is_verified' => false,
                'is_certified' => false,
                'certified_at' => null,
                'badge' => 'official',
                'account_type' => AccountType::Personal,
                'avatar_url' => 'https://api.bangoapp.com/images/bango-official.png',
                'bio' => 'Compte officiel BANGO — Square, Réels et Messages.',
                'birth_date' => '2000-01-01',
                'terms_accepted_at' => now(),
                'onboarding_completed_at' => now(),
                'onboarding_progress' => ['terms' => true, 'profile' => true],
            ]
        );

        if ($account->badge !== 'official' || $account->is_verified) {
            $account->update([
                'badge' => 'official',
                'is_system' => true,
                'is_verified' => false,
                'is_certified' => false,
            ]);
        }

        return $account;
    }

    /**
     * Récupère ou crée le compte système officiel « Assistant Bango ».
     */
    public static function getAssistant(): self
    {
        return static::firstOrCreate(
            ['email' => 'assistant@bangoapp.com'],
            [
                'name' => 'Assistant Bango',
                'display_name' => 'Assistant Bango',
                'handle' => 'assistant',
                'password' => Hash::make(Str::random(32)),
                'is_system' => true,
                'is_verified' => true,
                'is_certified' => true,
                'certified_at' => now(),
                'badge' => 'certified',
                'account_type' => AccountType::Personal,
                'avatar_url' => 'https://api.bangoapp.com/images/assistant-bango.png',
                'bio' => 'Assistant officiel BANGO. Disponible 24h/24 pour vous accompagner dans votre expérience !',
                'birth_date' => '2000-01-01',
                'terms_accepted_at' => now(),
                'onboarding_completed_at' => now(),
                'onboarding_progress' => ['terms' => true, 'profile' => true],
            ]
        );
    }
}
