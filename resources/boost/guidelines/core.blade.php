# Provider Events for Laravel

Use `WTroiano\ProviderEvents` services through Laravel's container. For signed callbacks, browser returns and handlers, use the `provider-events-integration` skill. For failed deliveries, conflict review, recovery and retention, use `provider-events-operations`.

- The application owns authentication, scope, authorization and business effects. Verify the original provider request in `Contracts\Adapter` before returning `Inbound::event`. A browser return defaults to navigation only.
- Register `Integration` in a service provider loaded by HTTP and workers. Use `Receiver` with `ReceiveRequest` outside a transaction on the package connection. Acknowledgement confirms receipt. Inspect `Result::decision` separately for business outcomes.
- Use `Delivery::eventKey` for durable host idempotency. A lease can expire after a side effect. Never dispatch internal jobs or edit package tables to replay work.
- Keep evidence and comparisons out of logs, queues, sessions and generic responses. Authorize scoped reads and mutations. An omitted scope matches only null tenant and account.
- See `vendor/wtroiano/provider-events/docs/api.md` for typed inputs and `docs/operations.md` in the same package for review and recovery.
