<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookEvent: string
{
    case CardLanded = 'card.landed';
    case Test = 'webhook.test';
}
