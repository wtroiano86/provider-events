<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Config::get('provider-events.connection') === null ? null : Config::string('provider-events.connection');
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() === 'sqlite' && ! $db->scalar('PRAGMA foreign_keys', [], false)) {
            throw new LogicException('Enable SQLite foreign keys before migrating Provider Events.');
        }
        $schema = Schema::connection($this->getConnection());
        $schema->create('provider_events', static function (Blueprint $t): void {
            $t->engine('InnoDB');
            $t->char('id', 26)->primary();
            $t->char('event_key', 64)->unique();
            $t->string('integration', 100);
            foreach (['tenant', 'account', 'reason', 'dismissal_reason'] as $field) {
                $t->string($field, 100)->nullable();
            }
            $t->char('scope_key', 64);
            $t->char('activity_key', 64)->nullable();
            $t->char('fingerprint', 64);
            $t->string('kind', 150);
            $t->integer('version');
            $t->integer('storage_version');
            $t->longText('payload')->nullable();
            $t->string('status', 16);
            $t->string('decision', 16)->nullable();
            $t->string('reference', 255)->nullable();
            foreach (['attempts', 'cycle_attempts', 'revision'] as $field) {
                $t->integer($field)->default(0);
            }
            $t->char('lease_token', 32)->nullable();
            $t->bigInteger('received_at');
            foreach (['available', 'recover', 'lease_expires', 'occurred', 'completed', 'dismissed', 'payload_expires', 'expires'] as $field) {
                $t->bigInteger($field.'_at')->nullable();
            }
            foreach (['scope_key', 'activity_key'] as $field) {
                $t->index([$field, 'received_at', 'id'], 'pe_'.$field);
            }
            foreach (['recover_at', 'lease_expires_at'] as $field) {
                $t->index(['status', $field, 'id'], 'pe_'.$field);
            }
            foreach (['payload_expires_at', 'expires_at'] as $field) {
                $t->index([$field, 'id'], 'pe_'.$field);
            }
        });
        $schema->create('provider_event_receipts', static function (Blueprint $t): void {
            $t->engine('InnoDB');
            $t->char('id', 26)->primary();
            $t->char('provider_event_id', 26);
            $t->foreign('provider_event_id', 'per_event')->references('id')->on('provider_events')->restrictOnDelete();
            $t->string('channel', 16);
            $t->string('disposition', 16);
            $t->char('fingerprint', 64);
            $t->integer('version');
            $t->string('reason', 100)->nullable();
            $t->longText('payload')->nullable();
            $t->string('conflict_status', 16)->nullable();
            $t->string('resolution_reason', 100)->nullable();
            $t->string('reviewer_reference', 255)->nullable();
            $t->bigInteger('received_at');
            foreach (['acknowledged', 'resolved', 'expires'] as $field) {
                $t->bigInteger($field.'_at')->nullable();
            }
            foreach (['provider_event_id', 'conflict_status'] as $field) {
                $t->index([$field, 'received_at', 'id'], 'per_'.$field);
            }
            $t->index(['expires_at', 'id'], 'per_expiry');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('provider_event_receipts');
        $schema->dropIfExists('provider_events');
    }
};
