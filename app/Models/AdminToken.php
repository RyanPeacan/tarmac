<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AdminTokenLifetime;
use App\Models\Concerns\HasOneToken;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Lets an agent use /mcp/admin as the admin who made it, for as long as they are one.
 *
 * It is not an McpClient, so Sanctum refuses it on /mcp and refuses agent tokens on /mcp/admin.
 *
 * @property int $user_id
 * @property list<string> $allowed_ips Addresses and ranges. Empty means any.
 * @property-read User $user
 */
#[Fillable(['name', 'allowed_ips'])]
class AdminToken extends Model implements AuthenticatableContract
{
    use Authenticatable, HasOneToken;

    public const string PREFIX = 'tarmac_admin_';

    protected $attributes = [
        'allowed_ips' => '[]',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function worksFrom(?string $ip): bool
    {
        return $this->user->isAdmin()
            && ($this->allowed_ips === [] || ($ip !== null && IpUtils::checkIp($ip, $this->allowed_ips)));
    }

    /**
     * Makes a new secret, and stops the old one at once.
     *
     * @return string The secret, which can't be read again. Show it to the admin once.
     */
    public function issueSecret(AdminTokenLifetime $lifetime): string
    {
        return $this->replaceToken($lifetime->expiresAt());
    }

    public function generateTokenString(): string
    {
        $random = Str::random(40);

        return self::PREFIX.$random.hash('crc32b', $random);
    }

    public function revoke(): void
    {
        $this->tokens()->delete();
        $this->delete();
    }

    /**
     * @return array{allowed_ips: string}
     */
    public function describeForActivity(): array
    {
        return ['allowed_ips' => implode(', ', $this->allowed_ips)];
    }
}
