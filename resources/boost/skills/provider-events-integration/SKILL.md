---
name: provider-events-integration
description: Implement or change a wtroiano/provider-events Laravel integration, including signed callbacks, scoped browser returns, normalized evidence, idempotent handlers and custom acknowledgements.
---

# Integrate a provider

Start with the host's route, service provider, authentication rules and queue configuration. Consult the provider's actual signing and retry protocol. The fictional classroom example in `vendor/wtroiano/provider-events/examples` illustrates one protocol only.

1. Register `WTroiano\ProviderEvents\Integration` through `Registry::register` in a service provider available to HTTP, workers and Artisan. Bind adapter and handler dependencies in the host. Keep shared services stateless.
2. Pass the untouched request, a fixed integration key and a trusted `Scope` into `ReceiveRequest`. Call `Receiver::callback` or `browserReturn` outside any transaction on the package connection. Keep request size and rate limits at the host boundary.
3. In `Contracts\Adapter::parse`, authenticate the signed bytes, enforce freshness and validate the intended tenant, account and activity. Reject unverifiable requests with `Inbound::forbidden` and malformed verified data with `Inbound::rejected`. Use safe machine reasons. Never store the request body or credentials in facts.
4. Return `Inbound::event(new ProviderEvent(...))` for a verified event. Preserve external IDs as strings. Pick an event ID unique to the action and an optional activity ID for correlation. Before changing normalization, run the [delivery cases](references/delivery-cases.md).
5. In `Contracts\Handler::handle`, guard business effects with a durable unique `$delivery->eventKey` or pass it to an idempotent downstream service. On a repeated call return the existing result. Return `Decision::applied`, `ignored` or `rejected` for final results, `held` for manual review, and throw for transient failures.
6. Run a worker for queued delivery and schedule `provider-events:recover` every minute. Use immediate mode only for bounded work. Keep provider acknowledgements based on `Result::outcome` even if processing is pending or held.

For a browser return, verify host state against the user, scope and activity. Default to `Inbound::navigation(new NavigationContext('survey.completed'))` and map the symbolic key to an authorized route in `Contracts\RespondsToRequests`. Never redirect to a provider-supplied URL. Enable an event mode only when the return independently authenticates a durable event.

Exercise a signed request through the host route with migrations applied. Check both the response and the business effect. A queue fake proves publication only. Run a real worker or a separate synchronous test to verify handling.
