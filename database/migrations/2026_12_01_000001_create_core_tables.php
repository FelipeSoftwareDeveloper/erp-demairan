<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

return new class {
    public function up(Schema $schema): void
    {
        $schema->create('users', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 150);
            $t->string('email', 190)->unique();
            $t->string('password_hash', 255);
            $t->string('role', 20)->default('employee');
            $t->string('department', 100)->nullable();
            $t->string('position', 100)->nullable();
            $t->date('hire_date')->nullable();
            $t->decimal('monthly_cost')->default(0); // salary + charges, used for payroll costs
            $t->integer('vacation_days_per_year')->default(30);
            $t->boolean('active')->default(1);
            $t->dateTime('last_login_at')->nullable();
            $t->timestamps();
        });

        $schema->create('modules', function (Blueprint $t): void {
            $t->id();
            $t->string('module_key', 50)->unique();
            $t->boolean('enabled')->default(1);
            $t->dateTime('updated_at')->nullable();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('modules');
        $schema->drop('users');
    }
};
