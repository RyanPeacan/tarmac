<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Admin;

use App\Enums\Color;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

abstract class ListSettingsTool extends AdminTool
{
    /**
     * @return array<string, Type>
     */
    protected function settings(JsonSchema $schema): array
    {
        return [
            'color' => $schema->string()->enum(Color::class)->description('The colour on the board. The default is blue.'),
            'finished' => $schema->boolean()->description('Whether cards here are finished, so they no longer block others.'),
            'sends_landing_webhooks' => $schema->boolean()->description('Whether a card that lands here is sent to the webhooks that cover this list.'),
            'resend_minutes' => $schema->integer()->min(0)->max(10_080)->description('Send a landed card again every so many minutes, until an agent claims it. 0 means never. Needs sends_landing_webhooks.'),
            'sends_comment_webhooks' => $schema->boolean()->description('Whether comments on cards here are sent to the webhooks that cover this list.'),
        ];
    }

    protected function validateSettings(Request $request): void
    {
        $this->ignoreBlanks($request, 'color', 'finished', 'sends_landing_webhooks', 'resend_minutes', 'sends_comment_webhooks');
        $request->validate([
            'color' => ['nullable', Rule::enum(Color::class)],
            'finished' => ['nullable', 'boolean'],
            'sends_landing_webhooks' => ['nullable', 'boolean'],
            'resend_minutes' => ['nullable', 'integer', 'between:0,10080'],
            'sends_comment_webhooks' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @param  int|null  $current  What it is now, for when the caller doesn't say.
     * @return int|null Null means never.
     *
     * @throws ValidationException
     */
    protected function resendMinutes(Request $request, bool $sendsLandingWebhooks, ?int $current = null): ?int
    {
        $given = $request->get('resend_minutes');
        $minutes = $given === null ? $current : ((int) $given ?: null);

        if ($sendsLandingWebhooks) {
            return $minutes;
        }

        return $given !== null && $minutes !== null
            ? throw ValidationException::withMessages(['resend_minutes' => '"resend_minutes" only works when "sends_landing_webhooks" is on.'])
            : null;
    }
}
