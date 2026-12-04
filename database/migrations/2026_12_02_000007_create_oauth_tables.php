<?php

declare(strict_types=1);

use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * OAuth 2.1 authorization server for MCP clients (Claude Desktop, claude.ai, Claude Code…).
 * Codes and tokens are stored only as SHA-256 hashes.
 */
return new class {
    public function up(Schema $schema): void
    {
        // Clients registered through Dynamic Client Registration (RFC 7591).
        $schema->create('oauth_clients', function (Blueprint $t): void {
            $t->id();
            $t->string('client_id', 80)->unique();
            $t->string('secret_hash', 64)->nullable();       // null = public client (PKCE only)
            $t->string('name', 150);
            $t->text('redirect_uris');                        // JSON array, exact match
            $t->string('auth_method', 30)->default('none');  // none | client_secret_post | client_secret_basic
            $t->timestamps();
        });

        // Authorization codes: single use, 5 minutes, bound to PKCE challenge and redirect URI.
        $schema->create('oauth_codes', function (Blueprint $t): void {
            $t->id();
            $t->string('code_hash', 64)->unique();
            $t->foreignId('client_id', 'oauth_clients', 'CASCADE');
            $t->foreignId('user_id', 'users', 'CASCADE');
            $t->text('redirect_uri');
            $t->string('code_challenge', 128);
            $t->string('scope', 100);
            $t->string('resource', 255)->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('created_at')->nullable();
        });

        // One row per authorization (connection). Access and refresh tokens rotate in place.
        $schema->create('oauth_tokens', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('client_id', 'oauth_clients', 'CASCADE');
            $t->foreignId('user_id', 'users', 'CASCADE');
            $t->string('access_hash', 64)->unique();
            $t->dateTime('access_expires_at');
            $t->string('refresh_hash', 64)->unique();
            $t->dateTime('refresh_expires_at');
            $t->string('scope', 100);
            $t->string('resource', 255)->nullable();
            $t->dateTime('last_used_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['user_id']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('oauth_tokens');
        $schema->drop('oauth_codes');
        $schema->drop('oauth_clients');
    }
};
