<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

return new class {
    public function up(Schema $schema): void
    {
        $schema->create('contacts', function (Blueprint $t): void {
            $t->id();
            $t->string('type', 20);                       // lead | client | supplier | partner
            $t->string('name', 150);
            $t->string('trade_name', 150)->nullable();
            $t->string('document', 30)->nullable();       // CNPJ / CPF
            $t->string('email', 190)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('website', 255)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('state', 2)->nullable();
            $t->string('contact_person', 150)->nullable();
            $t->string('funnel_stage', 20)->nullable();   // leads and clients
            $t->string('lead_source', 20)->nullable();
            $t->decimal('expected_value')->nullable();
            $t->string('supplier_category', 20)->nullable();
            $t->foreignId('owner_id', 'users', 'SET NULL')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['type']);
            $t->index(['funnel_stage']);
        });

        $schema->create('interactions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('contact_id', 'contacts', 'CASCADE');
            $t->foreignId('user_id', 'users', 'SET NULL')->nullable();
            $t->string('kind', 20);
            $t->string('subject', 190);
            $t->text('body')->nullable();
            $t->dateTime('occurred_at');
            $t->dateTime('created_at')->nullable();
            $t->index(['contact_id', 'occurred_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('interactions');
        $schema->drop('contacts');
    }
};
