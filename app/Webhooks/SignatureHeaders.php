<?php

declare(strict_types=1);

namespace App\Webhooks;

use Illuminate\Support\Str;
use SensitiveParameter;

class SignatureHeaders
{
    /**
     * Signs the body twice: as Standard Webhooks describes, and the way GitHub does.
     *
     * @return array<string, string>
     */
    public static function for(#[SensitiveParameter] string $secret, string $id, int $timestamp, string $body): array
    {
        $key = base64_decode(Str::after($secret, 'whsec_'));

        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true)),
            'X-Tarmac-Signature' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ];
    }
}
