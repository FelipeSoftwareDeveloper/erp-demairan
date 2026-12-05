<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/** Columns the CRM integration needs on existing tables (docs/integracao-crm.md, §8). */
return new class {
    public function up(Schema $schema): void
    {
        $schema->table('contacts', function (Blueprint $t): void {
            $t->string('source', 10)->nullable();            // crm = managed by the CRM; null = owned by the ERP
            $t->dateTime('archived_at')->nullable();         // account deleted in the CRM: archived, never deleted
            $t->string('address', 255)->nullable();
            $t->string('postal_code', 20)->nullable();
            $t->string('country', 60)->nullable();
            $t->index(['source']);
        });

        $schema->table('orders', function (Blueprint $t): void {
            $t->boolean('review_required');                  // default 0
            $t->text('review_notes')->nullable();
        });
    }

    public function down(Schema $schema): void
    {
        // migrate:fresh runs every down() even on an empty database.
        if ($schema->hasColumn('contacts', 'source')) {
            $schema->dropIndex('contacts', ['source']);
            $schema->dropColumns('contacts', 'source', 'archived_at', 'address', 'postal_code', 'country');
        }
        if ($schema->hasColumn('orders', 'review_required')) {
            $schema->dropColumns('orders', 'review_required', 'review_notes');
        }
    }
};
