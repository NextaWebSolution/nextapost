<?php

declare(strict_types=1);

namespace App\Providers;

final class PublishResult
{
    /** @param list<string> $notes things that didn't go fully to plan although the post itself went out */
    public function __construct(public string $externalId, public ?string $url = null, public array $notes = [])
    {
    }
}
