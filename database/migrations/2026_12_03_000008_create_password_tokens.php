<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/** One-time links to set a password (first admin, invited users). Only the SHA-256 of the token is stored. */
return new class {
    public function up(Schema $schema): void
    {
        $schema->create('password_tokens', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id', 'users', 'CASCADE');
            $t->string('token_hash', 64)->unique();
            $t->dateTime('expires_at');
            $t->dateTime('created_at')->nullable();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('password_tokens');
    }
};
