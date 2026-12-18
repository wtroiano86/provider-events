<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use WTroiano\ProviderEvents as P;
use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Contracts\RespondsToRequests;

final class Survey implements Adapter, RespondsToRequests
{
    public array $results = [];

    public bool $fail = false;

    public function parse(P\AdapterRequest $input): P\Inbound
    {
        return app(Classroom::class)->inbound;
    }

    public function respond(P\Result $result): Response
    {
        $this->results[] = $result;
        if ($this->fail) {
            throw new RuntimeException;
        }

        return match ($result->navigation?->destination) {
            'survey.completed' => redirect('/thanks'),
            'survey.disqualified' => redirect('/ineligible'),
            'survey.terminated' => redirect('/ended'),
            default => new Response('', 204),
        };
    }
}
