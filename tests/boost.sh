#!/usr/bin/env sh
set -eu
# Run only in the disposable Laravel consumer after the archive smoke test.
test -f repository.json
test ! -e boost.json
package=vendor/wtroiano/provider-events
test -f "$package/resources/boost/guidelines/core.blade.php"
php artisan config:clear
composer require --dev 'laravel/boost:^2.11' --no-interaction
cat > boost.json <<'JSON'
{
    "agents": ["codex"],
    "guidelines": true,
    "packages": ["wtroiano/provider-events"],
    "skills": ["provider-events-integration", "provider-events-operations"]
}
JSON
php artisan boost:update --no-interaction --no-discover
grep -Fq 'Provider Events for Laravel' AGENTS.md
grep -Fq 'Delivery::eventKey' AGENTS.md
for skill in provider-events-integration provider-events-operations; do
    source_dir="$package/resources/boost/skills/$skill"
    target_dir=".agents/skills/$skill"
    grep -Fxq "name: $skill" "$target_dir/SKILL.md"
    grep -Eq '^description: .+' "$target_dir/SKILL.md"
    for reference in "$source_dir"/references/*.md; do
        cmp "$reference" "$target_dir/references/$(basename "$reference")"
    done
done
echo 'Boost guidelines, skills and references verified'
DB_CONNECTION=sqlite DB_DATABASE=:memory: php "$(dirname "$0")/documentation.php"
