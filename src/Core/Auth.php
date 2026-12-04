<?php

declare(strict_types=1);

namespace App\Core;

final class Auth
{
    /** Roles allowed for each ability. */
    private const ABILITIES = [
        'admin' => ['admin'],
        'approve' => ['admin', 'manager'],
        'finance' => ['admin', 'manager'],
        'manage' => ['admin', 'manager'],
    ];

    private const MAX_ATTEMPTS = 5;
    private const LOCK_SECONDS = 60;

    /** @var array<string, mixed>|null|false false = not loaded yet */
    private array|null|false $user = false;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function user(): ?array
    {
        if ($this->user === false) {
            $id = Session::get('user_id');
            $this->user = $id ? $this->db->one('SELECT * FROM users WHERE id = ? AND active = 1', [(int) $id]) : null;
        }
        return $this->user;
    }

    /**
     * Acts as $user for the rest of this request without touching the session
     * (OAuth bearer requests from MCP clients). Null signs out.
     *
     * @param array<string, mixed>|null $user
     */
    public function actAs(?array $user): void
    {
        $this->user = $user;
    }

    /** @return list<string> abilities the current user has */
    public function abilities(): array
    {
        return array_values(array_filter(array_keys(self::ABILITIES), fn (string $a) => $this->can($a)));
    }

    public function id(): ?int
    {
        $user = $this->user();
        return $user ? (int) $user['id'] : null;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function can(string $ability): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }
        return in_array($user['role'], self::ABILITIES[$ability] ?? [], true);
    }

    /** Seconds left on a login lock for this session, or 0. */
    public function lockedFor(): int
    {
        $until = (int) Session::get('login_locked_until', 0);
        return max(0, $until - time());
    }

    public function attempt(string $email, string $password): bool
    {
        if ($this->lockedFor() > 0) {
            return false;
        }
        $user = $this->db->one('SELECT * FROM users WHERE LOWER(email) = ? AND active = 1', [mb_strtolower($email)]);
        // Verify against a dummy hash when the user does not exist, so timing does not reveal valid emails.
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($password, $hash) || $user === null) {
            $attempts = (int) Session::get('login_attempts', 0) + 1;
            Session::set('login_attempts', $attempts);
            if ($attempts >= self::MAX_ATTEMPTS) {
                Session::set('login_locked_until', time() + self::LOCK_SECONDS);
                Session::set('login_attempts', 0);
            }
            return false;
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$user['id']]);
        }

        Session::regenerate();
        Session::forget('login_attempts');
        Session::set('user_id', (int) $user['id']);
        $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$user['id']]);
        $this->user = $user;
        return true;
    }

    public function logout(): void
    {
        Session::destroy();
        $this->user = null;
    }
}
