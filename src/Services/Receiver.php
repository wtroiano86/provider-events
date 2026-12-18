<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use Illuminate\Container\Container;
use Symfony\Component\HttpFoundation\Response;
use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Contracts\RespondsToRequests;

final readonly class Receiver
{
    public function __construct(private Registry $registry) {}

    public function callback(ReceiveRequest $input): Response
    {
        return $this->receive($input, Channel::Callback);
    }

    public function browserReturn(ReceiveRequest $input): Response
    {
        return $this->receive($input, Channel::BrowserReturn);
    }

    private function receive(ReceiveRequest $input, Channel $channel): Response
    {
        $integration = $this->registry->enabled($input->integration);
        if (! $integration instanceof Integration) {
            return new Response('', 404);
        }
        $mode = $channel === Channel::Callback ? $integration->callback : $integration->browserReturn;
        $context = new Context($input->integration, $input->scope ?? new Scope, $channel, $mode);
        try {
            $adapter = Container::getInstance()->make($integration->adapter);
            if (! $adapter instanceof Adapter) {
                return new Response('', 503);
            }
            $parsed = $adapter->parse(new AdapterRequest($input->request, $context));
            $result = match (true) {
                $parsed->event instanceof ProviderEvent && $mode === Mode::NavigationOnly,
                $parsed->outcome === Outcome::Navigation && $channel === Channel::Callback => new Result($context, Outcome::Forbidden, reason: 'invalid_channel'),
                $parsed->event instanceof ProviderEvent => Container::getInstance()->make(Internal\Processing\Acceptance::class)->accept($context, $integration, $parsed->event),
                default => new Result($context, $parsed->outcome, reason: $parsed->reason, navigation: $parsed->navigation),
            };
        } catch (\Throwable) {
            $result = new Result($context, Outcome::Unavailable, reason: 'unavailable');
        }
        $code = match ($result->outcome) {
            Outcome::Accepted, Outcome::Duplicate => 200,
            Outcome::Conflict => 409,
            Outcome::Navigation => 204,
            Outcome::Rejected => 400,
            Outcome::Forbidden => 403,
            Outcome::Unavailable => 503,
        };
        if (isset($adapter) && $adapter instanceof RespondsToRequests) {
            try {
                $response = $adapter->respond($result);
                if ($code < 400 || $response->getStatusCode() >= 400) {
                    return $response;
                }
            } catch (\Throwable) {
                return new Response('', 500);
            }
        }

        return new Response('', $code);
    }
}
