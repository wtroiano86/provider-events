# Laravel Boost

Provider Events ships optional guidance for AI-assisted Laravel development. The application can use the package without installing Boost. The package never writes agent files during normal discovery.

## Install in the consuming application

Require `wtroiano/provider-events` directly as shown in the [quick start](../README.md). In a development checkout, install [Laravel Boost](https://laravel.com/docs/13.x/boost) if needed.

```sh
composer require laravel/boost --dev
php artisan boost:install --guidelines --skills
```

Choose your agents and select `wtroiano/provider-events` when prompted for third-party packages. Review the generated changes before committing them. For an existing Boost setup run `php artisan boost:update` interactively to discover new packages and refresh selected guidance. If the package is missing, rerun the installer and check the third-party selection.

## Included resources

| Resource | When to use it |
| --- | --- |
| [Core guidelines](../resources/boost/guidelines/core.blade.php) | Always-loaded ownership, scope, idempotency and evidence rules |
| [provider-events-integration](../resources/boost/skills/provider-events-integration/SKILL.md) | Build an adapter, route, handler or browser return. Includes [delivery cases](../resources/boost/skills/provider-events-integration/references/delivery-cases.md) |
| [provider-events-operations](../resources/boost/skills/provider-events-operations/SKILL.md) | Diagnose a backlog, review a conflict or plan retention. Includes a [review checklist](../resources/boost/skills/provider-events-operations/references/review.md) |

Try asking the agent to “Use provider-events-integration to add a signed callback for our attendance provider and test a duplicate and conflict.” For operations, try “Use provider-events-operations to investigate our pending backlog from scoped diagnostics. Keep the investigation read-only.”

## Verify discovery

In Boost 2.11.1 with the default Codex paths, inspect `AGENTS.md` for the Provider Events section and `.agents/skills/provider-events-integration/SKILL.md` and `.agents/skills/provider-events-operations/SKILL.md` for each workflow. Each directory should include its linked `references` file. Other agents and customized paths can differ.

If content is absent, confirm that the consuming application's Composer manifest lists the package directly, the installed package contains `resources/boost`, the agent supports skills and the package is selected in Boost. Check application-local overrides before editing generated files. Keep provider credentials and real callback samples out of agent instructions.
