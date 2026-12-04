<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

return new class {
    public function up(Schema $schema): void
    {
        $schema->create('proposals', function (Blueprint $t): void {
            $t->id();
            $t->string('number', 30)->unique();
            $t->foreignId('contact_id', 'contacts');
            $t->foreignId('project_id', 'projects', 'SET NULL')->nullable();
            $t->string('title', 190);
            $t->string('status', 20)->default('draft');
            $t->date('valid_until')->nullable();
            $t->decimal('subtotal')->default(0);
            $t->decimal('discount')->default(0);
            $t->decimal('total')->default(0);
            $t->text('scope')->nullable();
            $t->text('terms')->nullable();
            $t->foreignId('owner_id', 'users', 'SET NULL')->nullable();
            $t->dateTime('sent_at')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->timestamps();
            $t->index(['status']);
        });

        $schema->create('proposal_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('proposal_id', 'proposals', 'CASCADE');
            $t->foreignId('product_id', 'products', 'SET NULL')->nullable();
            $t->string('kind', 20);
            $t->string('description', 255);
            $t->decimal('quantity', 14, 2);
            $t->decimal('unit_price');
            $t->decimal('total');
            $t->integer('position')->default(0);
        });

        $schema->create('orders', function (Blueprint $t): void {
            $t->id();
            $t->string('number', 30)->unique();
            $t->foreignId('proposal_id', 'proposals', 'SET NULL')->nullable();
            $t->foreignId('contact_id', 'contacts');
            $t->foreignId('project_id', 'projects', 'SET NULL')->nullable();
            $t->string('title', 190);
            $t->string('status', 20)->default('open');
            $t->date('order_date');
            $t->decimal('total')->default(0);
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['status']);
        });

        $schema->create('order_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id', 'orders', 'CASCADE');
            $t->foreignId('product_id', 'products', 'SET NULL')->nullable();
            $t->string('kind', 20);
            $t->string('description', 255);
            $t->decimal('quantity', 14, 2);
            $t->decimal('unit_price');
            $t->decimal('total');
            $t->integer('position')->default(0);
        });

        $schema->create('invoices', function (Blueprint $t): void {
            $t->id();
            $t->string('number', 30)->unique();
            $t->foreignId('order_id', 'orders');
            $t->foreignId('contact_id', 'contacts');
            $t->string('description', 190)->nullable();
            $t->date('issue_date');
            $t->date('due_date');
            $t->decimal('amount');
            $t->decimal('paid_amount')->default(0);
            $t->string('status', 20)->default('pending');
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['status', 'due_date']);
        });

        $schema->create('payments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('invoice_id', 'invoices', 'CASCADE');
            $t->decimal('amount');
            $t->date('paid_at');
            $t->string('method', 20);
            $t->string('reference', 100)->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('user_id', 'users', 'SET NULL')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['paid_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('payments');
        $schema->drop('invoices');
        $schema->drop('order_items');
        $schema->drop('orders');
        $schema->drop('proposal_items');
        $schema->drop('proposals');
    }
};
