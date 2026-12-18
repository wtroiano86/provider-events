#!/usr/bin/env sh
set -eu
# Run in a disposable fresh Laravel 13 project. Argument is the absolute archive path.
archive=$1
unzip -p "$archive" composer.json > package.json.tmp
php -r '$p=json_decode(file_get_contents("package.json.tmp"),true,flags:JSON_THROW_ON_ERROR);$p["version"]="1.0.0";$p["dist"]=["type"=>"zip","url"=>$argv[1],"shasum"=>sha1_file($argv[1])];echo json_encode(["type"=>"package","package"=>$p],JSON_THROW_ON_ERROR);' "$archive" > repository.json
# A Laravel host replaces every Illuminate component and can hide missing dependencies.
if [ "${DB_CONNECTION:-sqlite}" = sqlite ]; then
    mkdir components
    (
        cd components
        echo '{"name":"tests/components","conflict":{"laravel/framework":"*"}}' > composer.json
        composer config repositories.provider-events "$(cat ../repository.json)"
        composer require wtroiano/provider-events:1.0.0 --no-interaction --update-no-dev
    )
    php "$(dirname "$0")/components.php"
fi
composer config repositories.provider-events "$(cat repository.json)"
composer require wtroiano/provider-events:1.0.0 --no-interaction --update-no-dev --no-cache
cp vendor/wtroiano/provider-events/examples/[A-Z]*.php app/
cp vendor/wtroiano/provider-events/examples/create_attendance.php database/migrations/2026_12_01_000001_create_attendance.php
sed -i '/return \[/a\    App\\ClassroomServiceProvider::class,' bootstrap/providers.php
sed -i "/return \\[/a\\    'classroom' => ['secret' => 'test-only']," config/services.php
php artisan vendor:publish --tag=provider-events-migrations
php artisan config:cache
php artisan migrate --force
smoke="$(dirname "$0")/consumer.php"
pids=""
for i in 1 2 3 4 5 6; do php "$smoke" send & pids="$pids $!"; done
for pid in $pids; do wait "$pid"; done
ops="$(dirname "$0")/operations.php"
php "$ops" overdue
php artisan provider-events:recover & recovery=$!
php artisan provider-events:recover
wait "$recovery"
php "$ops" reserved
# Keep deferred transactions for callback races. Laravel's SQLite queue needs
# write access before selecting a job when two workers reserve concurrently.
if [ "${DB_CONNECTION:-sqlite}" = sqlite ]; then
    sed -i.bak "s/'transaction_mode' => 'DEFERRED'/'transaction_mode' => 'IMMEDIATE'/" config/database.php
    php artisan config:cache
    mv config/database.php.bak config/database.php
fi
php artisan queue:work database --stop-when-empty --tries=1 --sleep=0 & worker=$!
php artisan queue:work database --stop-when-empty --tries=1 --sleep=0
wait "$worker"
php "$smoke" verify 6
php artisan provider-events:status
php artisan config:clear
composer config --json extra.laravel.dont-discover '["wtroiano/provider-events"]'
sed -i '/return \[/a\    WTroiano\\ProviderEvents\\ProviderEventsServiceProvider::class,' bootstrap/providers.php
php artisan package:discover
php artisan config:cache
php "$smoke" send
php "$smoke" verify 7
php "$ops" conflict
# A second open conflict must protect the parent throughout the review race.
php "$ops" conflict
php "$ops" prune & prune=$!
php "$ops" ack & ack=$!
php "$ops" resolve & resolve=$!
wait "$ack"
wait "$resolve"
wait "$prune"
php "$ops" prepare-hold
php "$ops" resume & resume=$!
php "$ops" dismiss & dismiss=$!
wait "$resume"
wait "$dismiss"
php artisan queue:work database --stop-when-empty --tries=1 --sleep=0
php "$ops" verify
# Empty batches let us check the shared rotation between separate CLI processes.
for first in payload receipt identity payload; do
    php artisan provider-events:prune --limit=1 > preview.log
    php artisan provider-events:prune --execute --limit=1 > execution.log
    head -1 preview.log | grep -q "^$first examined="
    head -1 execution.log | grep -q "^$first examined="
done
echo "Cross-process pruning rotation verified"
interrupt="$(dirname "$0")/interruption.php"
code=0
php "$interrupt" accept || code=$?
[ "$code" -eq 71 ]
code=0
php "$interrupt" work || code=$?
[ "$code" -eq 72 ]
php "$interrupt" recover
races="$(dirname "$0")/races.php"
for scenario in conflict identity review resume late reservation; do
    php "$races" "$scenario" peer & peer=$!
    php "$races" "$scenario" primary
    wait "$peer"
done
lease="$(dirname "$0")/lease.php"
php "$lease" lock & locker=$!
php "$lease" receive
wait "$locker"
php "$lease" stall
claim="$(dirname "$0")/claim.php"
php "$claim" report
php "$claim" lock & claimant=$!
php "$claim" receive
wait "$claimant"
if grep -q '\.ERROR:' storage/logs/laravel.log 2>/dev/null; then
    echo 'Unexpected application errors during consumer checks' >&2
    exit 1
fi
