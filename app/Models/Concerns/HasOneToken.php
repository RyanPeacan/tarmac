<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * For a model whose secret is in Sanctum's table, so replacing the secret keeps everything else.
 */
trait HasOneToken
{
    /** @use HasApiTokens<PersonalAccessToken> */
    use HasApiTokens;

    /**
     * @return MorphOne<PersonalAccessToken, $this>
     */
    public function token(): MorphOne
    {
        return $this->morphOne(PersonalAccessToken::class, 'tokenable');
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereRelation('token', 'expires_at', '>', now());
    }

    /**
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function expired(Builder $query): void
    {
        $query->whereRelation('token', 'expires_at', '<=', now());
    }

    private function replaceToken(DateTimeInterface $expiresAt): string
    {
        $this->tokens()->delete();

        $new = $this->createToken('mcp', expiresAt: $expiresAt);
        // Sanctum puts the row's number in front, which would hide the prefix.
        $secret = Str::after($new->plainTextToken, '|');
        $new->accessToken->forceFill(['hint' => substr($secret, -4)])->save();

        return $secret;
    }
}
