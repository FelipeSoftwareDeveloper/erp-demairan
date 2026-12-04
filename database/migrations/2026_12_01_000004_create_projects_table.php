<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

// Projects are the cost centers: costs, orders and expense reports can point to one.
return new class {
    public function up(Schema $schema): void
    {
        $schema->create('projects', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 150);
            $t->foreignId('client_id', 'contacts', 'SET NULL')->nullable();
            $t->foreignId('product_id', 'products', 'SET NULL')->nullable();
            $t->string('status', 20)->default('active');
            $t->decimal('budget')->default(0);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('projects');
    }
};
