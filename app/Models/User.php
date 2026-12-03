<?php

namespace App\Models;

use App\Contracts\Reportable;
// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Enums\AccountType;
use App\Enums\Feature;
use App\Models\Scopes\HideDeactivatedAccounts;
use App\Models\Scopes\RestrictBlockedUserScope;
use App\Notifications\SendCode;
use App\Traits\HasReports;
use App\Traits\ModelCanExtend;
use BeyondCode\Comments\Contracts\Commentator;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;
use Overtrue\LaravelFollow\Traits\Followable;
use Overtrue\LaravelFollow\Traits\Follower;
use Spatie\Permission\Traits\HasRoles;
use Staudenmeir\EloquentJsonRelations\HasJsonRelationships;
use Toneflix\ApprovableNotifications\Traits\ApprovableNotifiable;
use Toneflix\LaravelFileable\Traits\Fileable;
use Toneflix\SocialInteractions\Models\SocialInteraction;
use Toneflix\SocialInteractions\Traits\CanSocialInteract;
use Valorin\Random\Random;

#[ScopedBy([
    RestrictBlockedUserScope::class,
    HideDeactivatedAccounts::class,
])]
class User extends Authenticatable implements Commentator, Reportable
{
    use ApprovableNotifiable;
    use CanSocialInteract;
    use Fileable;
    use Followable;
    use Follower;
    use HasApiTokens;
    use HasFactory;
    use HasJsonRelationships;
    use HasPushSubscriptions;
    use HasReports;
    use HasRoles;
    use ModelCanExtend;
    use Notifiable;

    public $eraseOnDelete = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'firstname',
        'lastname',
        'address',
        'country',
        'state',
        'city',
        'email',
        'phone',
        'username',
        'password',
        'account_type',
        'identities',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        // 'data',
        'password',
        'remember_token',
        'access_data',
        'email_verify_code',
        'phone_verify_code',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_last_step',
    ];

    /**
     * The model's attributes.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'curator' => false,
        'verified' => false,
        'reputation' => 0,
        'data' => '{
            "settings": {
                "notifications": {
                    "email": true
                }
            },
            "eraseOnDelete": false
        }',
        'access_data' => '{}',
    ];

    /**
     * The attributes to be appended
     *
     * @var array
     */
    protected $appends = [
        'user_data',
        'fullname',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'curator' => 'boolean',
            'verified' => 'boolean',
            'content_agent' => 'boolean',
            'reputation' => 'integer',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'data' => AsCollection::class,
            'access_data' => AsCollection::class,
            'last_attempt' => 'datetime',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'suspended_at' => 'datetime',
            'account_type' => AccountType::class,
            'identities' => 'array',
            'interests_at' => 'datetime',
            'moods' => 'array',
            'referred_at' => 'datetime',
            'suspended_until' => 'datetime',
            'deactivated_at' => 'datetime',
            'deletes_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
        ];
    }

    public function registerFileable()
    {
        $this->fileableLoader([
            'image' => 'avatar',
        ], 'default', true);
    }

    public static function registerEvents()
    {
        static::creating(function (User $model) {
            $model->username ??= $model->generateUsername($model->firstname);
        });

        static::deleting(function (User $model) {
            $model
                ->projects()
                ->delete();
            $model
                ->followables()
                ->delete();
            $model
                ->followings()
                ->delete();
            $model
                ->recommendings()
                ->delete();
            $model
                ->trackPlays()
                ->delete();
            $model
                ->recommendations()
                ->delete();
            $model
                ->socialInteracts()
                ->delete();
            $model
                ->savedSocialInteracts()
                ->delete();
            // $model->collabProjects();
            $model
                ->approvableNotifications()
                ->delete();

            if (@$model->data['eraseOnDelete'] === true) {
                $model
                    ->releases()
                    ->delete();
                $model
                    ->artists()
                    ->delete();
            }
        });

        static::addGlobalScopes([
            fn(Builder $query) => $query->withCount(['projects', 'collabProjects']),
        ]);
    }

    /**
     * Retrieve the model for a bound value.
     *
     * @param  string|null  $field
     * @return Model|null
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $query = $this->where('username', $value);

        if (is_numeric($value)) {
            $query->orWhere('id', $value);
        }

        return $query->firstOrFail();
    }

    /**
     * Get the user's blocklist.
     */
    public function blocklist(): HasMany
    {
        return $this->hasMany(Block::class);
    }

    /**
     * Get the user's fullname.
     */
    protected function fullname(): Attribute
    {
        return Attribute::make(
            get: fn() => collect([$this->firstname, $this->lastname])->join(' '),
        );
    }

    /**
     * Whether an admin has suspended or banned the account right now.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null && ($this->suspended_until === null || $this->suspended_until->isFuture());
    }

    /**
     * What the account holder is told when they try to use a suspended account.
     */
    public function suspensionMessage(): string
    {
        return $this->suspended_until
            ? __('This account is suspended until :date.', ['date' => $this->suspended_until->toDayDateTimeString()])
            : __('This account has been banned.');
    }

    /**
     * Whether the owner has deactivated the account or asked to delete it.
     */
    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function scopeSuspended(Builder $query, bool $suspended = true): void
    {
        $active = fn(Builder $q) => $q->whereNotNull('suspended_at')
            ->where(fn(Builder $q) => $q->whereNull('suspended_until')->orWhere('suspended_until', '>', now()));

        $suspended ? $query->where($active) : $query->whereNot($active);
    }

    /**
     * The admin's chats with the admin assistant.
     */
    public function assistantChats(): HasMany
    {
        return $this->hasMany(AssistantChat::class);
    }

    /**
     * What admins have done to this account.
     */
    public function adminActions(): HasMany
    {
        return $this
            ->hasMany(AdminAction::class)
            ->latest('id');
    }

    public function hasVerifiedPhone()
    {
        return $this->phone_verified_at !== null;
    }

    /**
     * Send the email verification message
     */
    public function sendOtpNotification()
    {
        $this->last_attempt = now();
        $this->otp = Random::otp(6);
        $this->save();

        $this->notify(new SendCode($this->otp, 'otp'));
    }

    /**
     * Send the email verification message
     */
    public function sendEmailVerificationNotification()
    {
        $this->last_attempt = now();
        $this->email_verify_code = Random::otp(6);
        $this->save();

        $this->notify(new SendCode($this->email_verify_code, 'verify'));
    }

    /**
     * Send the phone verification message
     */
    public function sendPhoneVerificationNotification()
    {
        $this->last_attempt = now();
        $this->phone_verify_code = Random::otp(6);
        $this->save();

        $this->notify(new SendCode($this->phone_verify_code, 'verify-phone'));
    }

    public function markEmailAsVerified()
    {
        $this->email_verify_code = null;
        $this->email_verified_at = now();
        $this->save();

        if ($this->wasChanged('email_verified_at')) {
            return true;
        }

        return false;
    }

    public function markPhoneAsVerified()
    {
        $this->phone_verify_code = null;
        $this->phone_verified_at = now();
        $this->save();

        if ($this->wasChanged('phone_verified_at')) {
            return true;
        }

        return false;
    }

    /**
     * Installed apps that receive push through Firebase Cloud Messaging.
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * Get all of the artists created by the User
     */
    public function artists(): HasMany
    {
        return $this->hasMany(Artist::class);
    }

    public function collaborators()
    {
        return $this->hasManyThrough(
            User::class,
            ProjectCollaborator::class,
            'project_id',
            'id',
            'id',
            'user_id'
        )
            ->where('project_collaborators.user_id', '!=', $this->id)
            ->where('project_collaborators.accepted', true);
    }

    /**
     * Get all of the collabProjects the User is associated with
     */
    public function collabProjects(): BelongsToMany
    {
        return $this->belongsToMany(
            Project::class,
            'project_collaborators',
            'user_id',
            'project_id'
        )->wherePivot('accepted', true);
    }

    /**
     * Get the user's fullname.
     *
     * @return string
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->fullname,
        );
    }

    /**
     * Check if a comment for a specific model needs to be approved.
     *
     * @param  mixed  $model
     */
    public function needsCommentApproval($model): bool
    {
        return false;
    }

    /**
     * Get all of the interaction recieved by the User's projects
     */
    public function songs(): HasMany
    {
        return $this->hasMany(Song::class);
    }

    /**
     * The user's own lists of tracks.
     */
    public function playlists(): HasMany
    {
        return $this->hasMany(Playlist::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Genres the user picked as interests, used to curate what they hear.
     */
    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Genre::class)
            ->withTimestamps();
    }

    /**
     * Music topics the user picked as interests.
     */
    public function topics(): BelongsToMany
    {
        return $this->belongsToMany(Topic::class)
            ->withTimestamps();
    }

    /**
     * The user's own sounds, for adding to tracks.
     */
    public function sounds(): HasMany
    {
        return $this->hasMany(Sound::class);
    }

    /**
     * The Freesound account the user connected, if any.
     */
    public function freesound(): HasOne
    {
        return $this->hasOne(FreesoundConnection::class);
    }

    /**
     * Get the user's fullname.
     *
     * @return string
     */
    protected function projectsCount(): Attribute
    {
        return Attribute::make(
            get: fn($value) => $value + $this->collab_projects_count,
        );
    }

    public function projectInteractions(): HasManyThrough
    {
        return $this->hasManyThrough(
            SocialInteraction::class,
            Project::class,
            'user_id',
            'interactable_id',
            'id',
            'id'
        )->where('social_interactions.interactable_type', Project::class);
    }

    public function recommendations(): HasMany
    {
        return $this
            ->hasMany(Recommendation::class)
            ->latest();
    }

    public function recommendings(): MorphMany
    {
        return $this
            ->morphMany(Recommendation::class, 'recommendable')
            ->latest();
    }

    /**
     * Get all of the releases created by the User
     */
    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    /**
     * Match accounts whose name, username (or, for admins, email) holds every word of the search,
     * so a full name finds the account in either order.
     */
    public function scopeSearch(Builder $query, string $search, bool $private = false): void
    {
        $words = str($search)
            ->squish()
            ->explode(' ')
            ->map(fn(string $word) => ltrim($word, '@'))
            ->filter()
            ->take(5);

        $query->where(function (Builder $q) use ($words, $private) {
            foreach ($words as $word) {
                $q->where(
                    fn(Builder $q) => $q
                        ->whereLike('users.firstname', "%{$word}%")
                        ->orWhereLike('users.lastname', "%{$word}%")
                        ->orWhereLike('users.username', "%{$word}%")
                        ->when($private, fn(Builder $q) => $q->orWhereLike('users.email', "%{$word}%"))
                );
            }
        });
    }

    public function scopeCreator(Builder $query): void
    {
        $query->where(
            fn(Builder $q) => $q
                ->whereHas('projects')
                ->orWhereHas('collabProjects')
        );
    }

    public function scopeCollabing(Builder $query, User|string $user): void
    {
        $id = is_string($user) ? $user : $user->id;

        $query->whereHas('projects', function ($query) use ($id) {
            $query->whereHas('users', function ($query) use ($id) {
                $query->where('user_id', $id);
            });
        })->where('users.id', '!=', $id);
    }

    public function scopeForProject(Builder $query, Project|string $project): void
    {
        $id = is_string($project) ? $project : $project->id;

        // Only compare against the numeric id when the value is numeric (Postgres rejects slugs there)
        $scope = function (Builder $q) use ($id) {
            $q->where(function (Builder $q) use ($id) {
                $q->where('projects.slug', $id);
                if (is_numeric($id)) {
                    $q->orWhere('projects.id', $id);
                }
            });
        };

        // Group the two conditions so they don't bypass the other filters on the query
        $query->where(function (Builder $q) use ($scope) {
            $q
                ->whereHas('projects', $scope)
                ->orWhereHas('collabProjects', $scope);
        });
    }

    public function scopeGenre(Builder $query, string $genre): void
    {
        $query->whereHas('releases', function (Builder $q) use ($genre) {
            $q->whereHas('genre', function (Builder $q) use ($genre) {
                $q
                    ->where('slug', $genre)
                    ->when(is_numeric($genre), fn($q) => $q->orWhere('id', $genre));
            });
            $q->orWhereHas('tracks', function (Builder $qx) use ($genre) {
                $qx->whereHas('genre', function (Builder $q) use ($genre) {
                    $q
                        ->where('slug', $genre)
                        ->when(is_numeric($genre), fn($q) => $q->orWhere('id', $genre));
                });
            });
        });
    }

    /**
     * Rank users by the votes their projects got in the last given days, keeping users without votes after them.
     */
    public function scopeOrderByUserProjectVotesLastDays(Builder $query, int $days = 7, string $direction = 'desc')
    {
        $scope = fn(Builder $q) => $q
            ->whereBetween('social_interactions.created_at', [now()->subDays($days), now()]);

        $nulls = DB::getDriverName() === 'pgsql' ? ' nulls last' : '';

        $query
            ->withSum(['projectInteractions' => $scope], 'votes')
            ->orderByRaw("project_interactions_sum_votes {$direction}{$nulls}")
            ->latest('users.id');
    }

    public function scopeOrderByFollowersLastDays(Builder $query, int $days = 7, string $direction = 'desc')
    {
        $scope = fn(Builder $q) => $q
            ->whereBetween('followables.created_at', [now()->subDays($days), now()]);

        $query
            ->whereHas('followers', $scope)
            ->withCount(['followers' => $scope])
            ->orderBy('followers_count', $direction);
    }

    /**
     * Get all of the releases created by the User
     */
    public function tracks(): HasManyThrough
    {
        return $this->hasManyThrough(Track::class, Release::class);
    }

    /**
     * Get the user's Premium periods
     */
    public function subscriptions(): HasMany
    {
        return $this
            ->hasMany(Subscription::class)
            ->latest('ends_at');
    }

    /**
     * Whether the user has an active paid subscription.
     */
    public function isPremium(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->subscriptions()->active()->exists(),
        )->shouldCache();
    }

    /**
     * The plan the user is on: their active subscription's plan, or the default plan.
     */
    public function currentPlan(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->subscriptions()->active()->whereNotNull('plan_id')->with('planModel')->first()?->planModel
                ?? Plan::default(),
        )->shouldCache();
    }

    /**
     * Plan features admins gave this account on top of its plan.
     */
    public function featureGrants(): HasMany
    {
        return $this->hasMany(FeatureGrant::class);
    }

    /**
     * The features granted to this account now, as feature values.
     * There is at most one grant per feature.
     */
    public function grantedFeatures(): Attribute
    {
        return Attribute::make(
            get: fn() => $this
                ->featureGrants()
                ->active()
                ->pluck('feature')
                ->map(fn(Feature $feature) => $feature->value)
                ->all(),
        )->shouldCache();
    }

    /**
     * What the account gets for a feature: on when an admin granted it,
     * otherwise what the plan gives.
     */
    public function feature(Feature $feature): bool|int
    {
        if ($feature->type() === 'toggle' && in_array($feature->value, $this->granted_features, true)) {
            return true;
        }

        return $this->current_plan->feature($feature);
    }

    /**
     * Every catalogue feature with what this account gets for it.
     *
     * @return array<string, bool|int>
     */
    public function allFeatures(): array
    {
        return collect(Feature::cases())
            ->mapWithKeys(fn(Feature $f) => [$f->value => $this->feature($f)])
            ->all();
    }

    /**
     * Whether the user can run the content agent on their own account: an
     * agent account, or a plan with the content agent.
     */
    public function usesContentAgent(): bool
    {
        return $this->content_agent || (bool) $this->feature(Feature::CONTENT_AGENT);
    }

    /**
     * The bank account the creator withdraws earnings to.
     */
    public function payoutAccount(): HasOne
    {
        return $this->hasOne(PayoutAccount::class);
    }

    /**
     * The creator's withdrawals.
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    /**
     * Payments other people made that this creator earns from.
     */
    public function earnings(): HasMany
    {
        return $this
            ->hasMany(Transaction::class, 'recipient_id')
            ->where('status', 'complete');
    }

    /**
     * The user who invited this one.
     */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_id');
    }

    /**
     * The user's royalty contracts, current and ended.
     */
    public function royaltyContracts(): HasMany
    {
        return $this->hasMany(RoyaltyContract::class);
    }

    /**
     * The user's current royalty contract, if they are a royal.
     */
    public function currentRoyaltyContract(): ?RoyaltyContract
    {
        return $this
            ->royaltyContracts()
            ->active()
            ->latest('starts_at')
            ->first();
    }

    /**
     * The people this user invited.
     */
    public function referrals(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by_id');
    }

    /**
     * Get all of the transactions for the User
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get the user's fullname.
     *
     * @return string
     */
    protected function userData(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->data,
            set: fn($value) => is_array($value)
                ? json_encode($value, JSON_FORCE_OBJECT)
                : $value,
        );
    }

    /**
     * The user's plays of tracks, one row per track and day.
     */
    public function trackPlays(): HasMany
    {
        return $this->hasMany(TrackPlay::class);
    }

    public function moderationOwnerId(): ?int
    {
        return (int) $this->id;
    }

    public function moderationSummary(): array
    {
        return [
            'title' => (string) $this->fullname,
            'subtitle' => $this->username ? '@' . $this->username : null,
            'image' => $this->images['image'] ?? null,
            'link' => $this->username ? "/creator/{$this->username}" : null,
        ];
    }
}
