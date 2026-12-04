<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

return new class {
    public function up(Schema $schema): void
    {
        $schema->create('expense_reports', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id', 'users');
            $t->foreignId('project_id', 'projects', 'SET NULL')->nullable();
            $t->string('title', 190);
            $t->string('status', 20)->default('draft');
            $t->decimal('total')->default(0);
            $t->dateTime('submitted_at')->nullable();
            $t->foreignId('approver_id', 'users', 'SET NULL')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->text('decision_note')->nullable();
            $t->date('reimbursed_at')->nullable();
            $t->timestamps();
            $t->index(['status']);
        });

        $schema->create('expense_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('report_id', 'expense_reports', 'CASCADE');
            $t->date('spent_on');
            $t->string('category', 20);
            $t->string('description', 255);
            $t->decimal('amount');
            $t->string('receipt_path', 255)->nullable();   // file name inside storage/uploads/receipts
            $t->string('receipt_name', 255)->nullable();   // original file name
            $t->string('receipt_mime', 100)->nullable();
        });

        $schema->create('costs', function (Blueprint $t): void {
            $t->id();
            $t->string('description', 190);
            $t->string('category', 20);
            $t->string('nature', 10);                     // direct | indirect
            $t->decimal('amount');
            $t->date('incurred_on');
            $t->foreignId('supplier_id', 'contacts', 'SET NULL')->nullable();
            $t->foreignId('client_id', 'contacts', 'SET NULL')->nullable();
            $t->foreignId('project_id', 'projects', 'SET NULL')->nullable();
            $t->foreignId('product_id', 'products', 'SET NULL')->nullable();
            $t->string('source', 20)->default('manual');  // manual | expense | payroll
            $t->string('reference', 100)->nullable();
            $t->boolean('recurring')->default(0);
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['incurred_on']);
            $t->index(['category']);
            $t->index(['source', 'reference']);
        });

        $schema->create('leave_requests', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id', 'users');
            $t->string('type', 20);
            $t->date('start_date');
            $t->date('end_date');
            $t->integer('business_days')->default(0);
            $t->text('reason')->nullable();
            $t->string('status', 20)->default('pending');
            $t->foreignId('approver_id', 'users', 'SET NULL')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->text('decision_note')->nullable();
            $t->timestamps();
            $t->index(['status']);
            $t->index(['start_date', 'end_date']);
        });

        $schema->create('events', function (Blueprint $t): void {
            $t->id();
            $t->string('title', 190);
            $t->string('kind', 20);
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->boolean('all_day')->default(0);
            $t->string('location', 190)->nullable();
            $t->text('description')->nullable();
            $t->foreignId('project_id', 'projects', 'SET NULL')->nullable();
            $t->foreignId('leave_request_id', 'leave_requests', 'CASCADE')->nullable();
            $t->foreignId('created_by', 'users', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['starts_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('events');
        $schema->drop('leave_requests');
        $schema->drop('costs');
        $schema->drop('expense_items');
        $schema->drop('expense_reports');
    }
};
