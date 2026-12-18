<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use WTroiano\ProviderEvents\Contracts\EventEvidencePolicy;
use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Persistence\Store;

final class EventInspector
{
    public function inspect(EventLookup $input): ?EventEvidence
    {
        $container = Container::getInstance();
        if (! $container->bound(EventEvidencePolicy::class)) {
            throw new AuthorizationException;
        }
        $policy = $container->make(EventEvidencePolicy::class);
        $policy->authorize($input);

        $row = Record::from($container->make(Store::class)->scoped($input->integration, $input->scope)->where('id', $input->id)->first());
        if (! $row instanceof Record) {
            return null;
        }
        if ($row->payload === null) {
            $expired = $row->payload_expires_at === null && in_array($row->status, ['completed', 'dismissed'], true);

            return new EventEvidence($expired ? EvidenceAvailability::Expired : EvidenceAvailability::Unavailable);
        }
        $event = Codec::read($row);

        return $event instanceof ProviderEvent
            ? new EventEvidence(EvidenceAvailability::Available, $policy->redact($input, $event))
            : new EventEvidence(EvidenceAvailability::Unreadable);
    }
}
