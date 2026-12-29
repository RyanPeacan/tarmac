<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PullRequestState;
use App\Exceptions\InvalidLinkException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $card_id
 * @property PullRequestState|null $pull_request_state Null when nobody has said, and on other links. Read it with pullRequestState().
 * @property-read Card $card
 */
#[Fillable(['url', 'title'])]
class CardLink extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'card_id' => 'integer',
            'pull_request_state' => PullRequestState::class,
        ];
    }

    /**
     * @return Attribute<string, string>
     *
     * @throws InvalidLinkException when set to anything but an http or https address, or to one with a sign-in
     */
    protected function url(): Attribute
    {
        return Attribute::make(set: function (string $value): string {
            $url = trim($value);

            $parts = parse_url($url) ?: [];

            $isPage = in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                && ($parts['host'] ?? '') !== ''
                && ! isset($parts['user'])
                && preg_match('/[\s\p{C}]/u', $url) === 0;

            return $isPage ? $url : throw new InvalidLinkException;
        });
    }

    /**
     * Null for a link that isn't a pull request. One is open until someone says otherwise.
     */
    public function pullRequestState(): ?PullRequestState
    {
        return $this->pullRequestName() === null ? null : $this->pull_request_state ?? PullRequestState::Open;
    }

    public function label(): string
    {
        return $this->title ?? $this->pullRequestName() ?? $this->url;
    }

    /**
     * Such as "tarmac #42", or null for a link that isn't a pull request on GitHub or Bitbucket.
     */
    private function pullRequestName(): ?string
    {
        // A browser follows ".." and reads "\" as "/", so these can open another page than they seem to.
        if (preg_match('~^[^?#]*(?:\\\\|/(?:\.|%2e){1,2}(?:[/?#]|\z))~i', $this->url) === 1) {
            return null;
        }

        $isPullRequest = preg_match(
            '~^(?:(?i:https://github\.com)/[\w.-]+/([\w.-]+)/pull|(?i:https://bitbucket\.org)/[\w.-]+/([\w.-]+)/pull-requests)/(\d+)(?:[/?#]|\z)~',
            $this->url,
            $match,
        );

        return $isPullRequest === 1 ? "{$match[1]}{$match[2]} #{$match[3]}" : null;
    }

    /**
     * @return BelongsTo<Card, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class)->withTrashed();
    }
}
