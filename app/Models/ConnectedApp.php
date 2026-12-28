<?php

declare(strict_types=1);

namespace App\Models;

use App\Access\ProjectAccess;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * A chat app that someone lets use Tarmac as them. Passport's tokens only work while
 * this exists, so deleting it stops the app at once.
 *
 * @property bool $is_read_only
 * @property string $redirect_uri
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 * @property-read string $name
 * @property-read Client $client
 * @property-read User $user
 */
#[Fillable(['client_id', 'is_read_only', 'redirect_uri'])]
class ConnectedApp extends Model implements AuthenticatableContract
{
    use Authenticatable;

    public const int DAYS_WITHOUT_USE = 30;

    protected $with = ['client'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_read_only' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * What the app calls itself.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::make(get: fn (): string => $this->client->name);
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereRaw('coalesce(connected_apps.last_used_at, connected_apps.created_at) > ?', [now()->subDays(self::DAYS_WITHOUT_USE)]);
    }

    public function projectAccess(): ProjectAccess
    {
        return $this->user->projectAccess();
    }

    public function accessLabel(): string
    {
        return $this->is_read_only ? 'Read-only' : 'Full access';
    }

    public function disconnect(): void
    {
        $issued = ['user_id' => $this->user_id, 'client_id' => $this->client_id];

        AuthCode::query()->where($issued)->update(['revoked' => true]);
        RefreshToken::query()
            ->whereIn('access_token_id', Token::query()->where($issued)->select('id'))
            ->update(['revoked' => true]);
        Token::query()->where($issued)->update(['revoked' => true]);

        $this->delete();
    }
}
