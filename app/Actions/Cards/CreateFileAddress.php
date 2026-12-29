<?php

declare(strict_types=1);

namespace App\Actions\Cards;

use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\ConnectedApp;
use App\Models\FileAddress;
use App\Models\McpClient;
use App\Models\Project;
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
        $address->card()->associate($attachment->card);

        return $this->save($address, $client);
    }

    /**
     * @param  Agent|null  $agent  Null for a chat app, which acts as a person.
     * @return array{url: string, expires_at: string}
     */
    public function toUpload(McpClient|ConnectedApp $client, ?Agent $agent, Card $card, string $name): array
    {
        $address = new FileAddress(['name' => $name]);
        $address->agent()->associate($agent);
        $address->card()->associate($card);

        return $this->save($address, $client);
    }

    /**
     * @param  Agent|null  $agent  Null for a chat app, which acts as a person.
     * @return array{url: string, expires_at: string}
     */
    public function toUploadIcon(McpClient|ConnectedApp $client, ?Agent $agent, Project $project): array
    {
        $address = new FileAddress;
        $address->agent()->associate($agent);
        $address->project()->associate($project);

        return $this->save($address, $client);
    }

    /**
     * @return array{url: string, expires_at: string}
     */
    private function save(FileAddress $address, McpClient|ConnectedApp $client): array
    {
        $secret = 'tarmac_file_'.Str::random(40);

        $address->fill([
            'secret_hash' => FileAddress::hash($secret),
            'expires_at' => now()->addMinutes(FileAddress::MINUTES_VALID),
        ]);
        $address->client()->associate($client);
        $address->save();

        return ['url' => route('files', $secret), 'expires_at' => $address->expires_at->toIso8601ZuluString()];
    }
}
