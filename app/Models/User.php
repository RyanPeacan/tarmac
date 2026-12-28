<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use App\Actions\Activity\RecordActivity;
use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property Role $role
 * @property UserStatus $status
 * @property int $session_version
 * @property bool $has_project_limits
 * @property Carbon|null $invite_expires_at
 * @property array<string>|null $app_authentication_recovery_codes
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'invite_token_hash', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    private ?string $via = null;

    private bool $isActingViaAdminToken = false;

    protected $attributes = [
        'has_project_limits' => false,
        'session_version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'status' => UserStatus::class,
            'has_project_limits' => 'boolean',
            'invite_expires_at' => 'datetime',
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'session_version' => 'integer',
        ];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => Str::lower(trim($value)));
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Whether this is an admin on the website. Never true for an app or a token that acts as one.
     */
    public function isAdmin(): bool
    {
        return $this->isActive() && $this->role === Role::Admin && $this->via === null;
    }

    /**
     * Whether this is an admin, on the website or through an admin token. Use it only for what
     * a tool on /mcp/admin may do, and isAdmin() for everything else.
     */
    public function canAdministrate(): bool
    {
        return $this->isAdmin() || ($this->isActingViaAdminToken && $this->isActive() && $this->role === Role::Admin);
    }

    public function actingViaAdminToken(AdminToken $token): static
    {
        $this->isActingViaAdminToken = true;
        $this->via = $token->name;

        return $this;
    }

    /**
     * Someone acting through a chat app sees the same projects, but has no admin rights.
     *
     * @param  string  $app  The app's name, to show with what they do.
     */
    public function actingVia(string $app): static
    {
        $this->isActingViaAdminToken = false;
        $this->via = $app;

        return $this;
    }

    public function via(): ?string
    {
        return $this->via;
    }

    /**
     * @return HasMany<ConnectedApp, $this>
     */
    public function connectedApps(): HasMany
    {
        return $this->hasMany(ConnectedApp::class);
    }

    public function disconnectApps(): void
    {
        $this->connectedApps->each(fn (ConnectedApp $app) => $app->disconnect());
    }

    /**
     * @return HasMany<AdminToken, $this>
     */
    public function adminTokens(): HasMany
    {
        return $this->hasMany(AdminToken::class);
    }

    public function revokeAdminTokens(): void
    {
        $this->adminTokens->each(fn (AdminToken $token) => $token->revoke());
    }

    /**
     * The projects this person is limited to. Use projectAccess() to check what they can see.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function limitedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }

    public function projectAccess(): ProjectAccess
    {
        if (! $this->isActive()) {
            return ProjectAccess::only([]);
        }

        if ($this->role === Role::Admin || ! $this->has_project_limits) {
            return ProjectAccess::everything();
        }

        return ProjectAccess::only($this->limitedProjects()->pluck('projects.id')->all());
    }

    /**
     * Reads this person again and locks them until the transaction ends. Use it before giving
     * access that outlives the session, because the session may have ended since it was checked.
     *
     * @param  User|null  $changing  Someone else whom the transaction locks as well. Both are locked in
     *                               the order of their ids, so two people who change each other can't deadlock.
     *
     * @throws AuthorizationException
     */
    public function lockWhileSignedIn(?self $changing = null): void
    {
        $current = self::query()
            ->whereKey(array_filter([$this->id, $changing?->id]))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->findOrFail($this->id);

        throw_unless($current->isActive()
            && $current->session_version === $this->session_version
            && $current->password === $this->password, AuthorizationException::class);

        $this->setRawAttributes($current->getAttributes(), true);
    }

    public function loginRateLimitKey(): string
    {
        return "login:user:{$this->id}";
    }

    /**
     * Signs the person out everywhere once the model is saved.
     */
    public function revokeSessions(): static
    {
        return $this->forceFill([
            'session_version' => $this->session_version + 1,
            'remember_token' => Str::random(60),
        ]);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isActive();
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(?string $secret): void
    {
        DB::transaction(function () use ($secret): void {
            $this->lockWhileSignedIn();
            $this->forceFill(['app_authentication_secret' => $secret])->save();

            app(RecordActivity::class)->handle(
                $secret === null ? ActivityEvent::TwoFactorDisabled : ActivityEvent::TwoFactorEnabled,
                $this,
                $this,
            );
        });
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /**
     * @return array<string>|null
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    /**
     * @param  array<string>|null  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(?array $codes): void
    {
        DB::transaction(function () use ($codes): void {
            $this->lockWhileSignedIn();
            $previous = $this->app_authentication_recovery_codes;

            $this->forceFill(['app_authentication_recovery_codes' => $codes])->save();

            // Turning two-factor login on or off is recorded with the secret.
            if ($previous === null || $codes === null) {
                return;
            }

            app(RecordActivity::class)->handle(
                count($codes) < count($previous) ? ActivityEvent::RecoveryCodeUsed : ActivityEvent::RecoveryCodesReplaced,
                $this,
                $this,
            );
        });
    }
}
