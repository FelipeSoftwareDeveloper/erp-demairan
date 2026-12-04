<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

return new class {
    public function up(Schema $schema): void
    {
        $schema->create('products', function (Blueprint $t): void {
            $t->id();
            $t->string('sku', 50)->unique();
            $t->string('name', 150);
            $t->string('type', 20);                  // software | saas_plan | module | service | item
            $t->text('description')->nullable();
            $t->string('unit', 20)->default('unit');
            $t->string('billing_cycle', 20)->default('once');
            $t->decimal('price')->default(0);
            $t->decimal('unit_cost')->default(0);
            $t->boolean('track_stock')->default(0);
            $t->decimal('stock_qty', 14, 2)->default(0);
            $t->decimal('min_stock', 14, 2)->default(0);
            $t->boolean('active')->default(1);
            $t->timestamps();
            $t->index(['type']);
        });

        $schema->create('stock_movements', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('product_id', 'products', 'CASCADE');
            $t->string('direction', 10);             // in | out | adjust
            $t->decimal('quantity', 14, 2);
            $t->decimal('balance_after', 14, 2);
            $t->string('reason', 190);
            $t->string('reference', 100)->nullable();
            $t->foreignId('user_id', 'users', 'SET NULL')->nullable();
            $t->dateTime('moved_at');
            $t->index(['product_id', 'moved_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('stock_movements');
        $schema->drop('products');
    }
};
