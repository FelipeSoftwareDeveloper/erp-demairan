<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/** Tables of the CRM integration (docs/integracao-crm.md, §8). */
return new class {
    public function up(Schema $schema): void
    {
        $schema->create('integration_credentials', function (Blueprint $t): void {
            $t->id();
            $t->string('key_id', 40)->unique();
            $t->text('secret_enc');                          // AES-256-GCM (App\Core\Crypto), bound to key_id
            $t->string('direction', 10);                     // inbound = CRM→ERP (verified here) | outbound = ERP→CRM (signs)
            $t->string('scopes', 190);                       // space separated
            $t->string('status', 10)->default('active');     // active | revoked
            $t->dateTime('last_used_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->foreignId('created_by', 'users', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['direction', 'status']);
        });

        $schema->create('integration_settings', function (Blueprint $t): void {
            $t->id();
            $t->string('setting_key', 60)->unique();
            $t->text('value')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        $schema->create('integration_outbox', function (Blueprint $t): void {
            $t->id();
            $t->string('event_id', 50)->unique();
            $t->string('type', 40);
            $t->string('entity_type', 30);
            $t->string('entity_id', 40);
            $t->text('payload');
            $t->string('status', 10)->default('pending');    // pending | sent | failed | dead
            $t->integer('attempts')->default(0);
            $t->dateTime('next_attempt_at')->nullable();
            $t->string('last_error', 255)->nullable();
            $t->dateTime('sent_at')->nullable();
            $t->dateTime('created_at');
            $t->index(['status', 'next_attempt_at']);
        });

        $schema->create('integration_inbox', function (Blueprint $t): void {
            $t->id();
            $t->string('event_id', 50)->unique();
            $t->string('type', 40);
            $t->string('entity_type', 30)->nullable();
            $t->string('entity_id', 40)->nullable();
            $t->string('occurred_at', 32);                   // as sent (ISO-8601 UTC), normalized to 6 decimals
            $t->text('payload');
            $t->string('status', 10)->default('pending');    // pending | processed | stale | failed | review
            $t->integer('attempts')->default(0);
            $t->string('error', 255)->nullable();
            $t->dateTime('received_at');
            $t->dateTime('processed_at')->nullable();
            $t->index(['status']);
        });

        $schema->create('integration_nonces', function (Blueprint $t): void {
            $t->id();
            $t->string('key_id', 40);
            $t->string('nonce', 40);
            $t->dateTime('created_at');
            $t->dateTime('expires_at');
            $t->uniqueIndex(['key_id', 'nonce']);
            $t->index(['key_id', 'created_at']);             // also used for the rate limit
            $t->index(['expires_at']);
        });

        $schema->create('crm_links', function (Blueprint $t): void {
            $t->id();
            $t->string('local_type', 20);                    // contact | order | proposal
            $t->integer('local_id');
            $t->string('remote_type', 20);                   // account | lead | opportunity | quote
            $t->string('remote_id', 40);
            $t->string('remote_occurred_at', 32)->nullable(); // occurred_at of the last applied event
            $t->dateTime('synced_at')->nullable();
            $t->uniqueIndex(['remote_type', 'remote_id', 'local_type']);
            $t->index(['local_type', 'local_id']);
        });

        $schema->create('integration_log', function (Blueprint $t): void {
            $t->id();
            $t->string('direction', 3);                      // in | out
            $t->string('route', 120);
            $t->string('event_type', 40)->nullable();
            $t->string('key_id', 40)->nullable();
            $t->integer('http_status')->nullable();
            $t->integer('latency_ms')->nullable();
            $t->string('error', 255)->nullable();            // internal reason; never secrets, signatures or bodies
            $t->dateTime('created_at');
            $t->index(['created_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('integration_log');
        $schema->drop('crm_links');
        $schema->drop('integration_nonces');
        $schema->drop('integration_inbox');
        $schema->drop('integration_outbox');
        $schema->drop('integration_settings');
        $schema->drop('integration_credentials');
    }
};
