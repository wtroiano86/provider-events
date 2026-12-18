<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use WTroiano\ProviderEvents as P;
use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Contracts\Handler;
use WTroiano\ProviderEvents\Decision;

final readonly class VersionedSurvey implements Adapter, Handler
{
    public function __construct(private int $version) {}

    public function parse(P\AdapterRequest $input): P\Inbound
    {
        $body = $input->request->getContent();
        if (! hash_equals(hash_hmac('sha256', $body, 'fixture'), $input->request->header('Signature', ''))) {
            return P\Inbound::forbidden('bad_signature');
        }
        $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if ($input->context->channel === P\Channel::BrowserReturn
            && $input->request->attributes->get('bound') !== [$input->context->scope->account, $data['activity']]) {
            return P\Inbound::forbidden('unbound');
        }

        $facts = ['session' => $data['session']];
        if ($data['schema'] === 'extended') {
            $facts['course'] = $data['course'];
        }

        return P\Inbound::event(new P\ProviderEvent($data['id'], 'survey.finished', $data['activity'], facts: $facts, version: $this->version));
    }

    public function handle(P\Delivery $delivery): Decision
    {
        return Decision::applied();
    }
}
