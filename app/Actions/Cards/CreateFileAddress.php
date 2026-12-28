<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\ConnectedApp;
use App\Models\FileAddress;
use App\Models\McpClient;
use Illuminate\Support\Str;

class CreateFileAddress
{
    /**
     * @return array{url: string, expires_at: string}
     */
    public function toDownload(McpClient|ConnectedApp $client, Attachment $attachment): array
    {
        $address = new FileAddress;
        $address->attachment()->associate($attachment);

        return $this->save($address, $client, $attachment->card);
    }

    /**
     * @param  Agent|null  $agent  Null for a chat app, which acts as a person.
     * @return array{url: string, expires_at: string}
     */
    public function toUpload(McpClient|ConnectedApp $client, ?Agent $agent, Card $card, string $name): array
    {
        $address = new FileAddress(['name' => $name]);
        $address->agent()->associate($agent);

        return $this->save($address, $client, $card);
    }

    /**
     * @return array{url: string, expires_at: string}
     */
    private function save(FileAddress $address, McpClient|ConnectedApp $client, Card $card): array
    {
        $secret = 'tarmac_file_'.Str::random(40);

        $address->fill([
            'secret_hash' => FileAddress::hash($secret),
            'expires_at' => now()->addMinutes(FileAddress::MINUTES_VALID),
        ]);
        $address->client()->associate($client);
        $address->card()->associate($card);
        $address->save();

        return ['url' => route('files', $secret), 'expires_at' => $address->expires_at->toIso8601ZuluString()];
    }
}
