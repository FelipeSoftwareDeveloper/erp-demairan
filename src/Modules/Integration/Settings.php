<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Crypto;
use App\Core\Database;

/**
 * Key/value settings of the integration (table integration_settings).
 *   enabled          "1" when the integration is on (routes answer 503 otherwise)
 *   crm_base_url     base URL of the CRM, e.g. https://crm.example.com
 *   sync_leads       "1" to accept lead.* events
 *   antibot_cookie   HostGator anti-bot cookie sent to the CRM (encrypted)
 */
final class Settings
{
    /** @var array<string, ?string>|null */
    private ?array $cache = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $this->cache ??= $this->db->pairs('SELECT setting_key, value FROM integration_settings');
        return $this->cache[$key] ?? $default;
    }

    public function bool(string $key): bool
    {
        return $this->get($key) === '1';
    }

    public function set(string $key, ?string $value): void
    {
        $now = date('Y-m-d H:i:s');
        $exists = (int) $this->db->value('SELECT COUNT(*) FROM integration_settings WHERE setting_key = ?', [$key]);
        if ($exists > 0) {
            $this->db->update('integration_settings', ['value' => $value, 'updated_at' => $now], 'setting_key = ?', [$key]);
        } else {
            $this->db->insert('integration_settings', ['setting_key' => $key, 'value' => $value, 'updated_at' => $now]);
        }
        $this->cache = null;
    }

    public function enabled(): bool
    {
        return $this->bool('enabled');
    }

    public function crmBaseUrl(): string
    {
        return rtrim((string) $this->get('crm_base_url', ''), '/');
    }

    public function antibotCookie(Crypto $crypto): string
    {
        $enc = (string) $this->get('antibot_cookie', '');
        return $enc === '' ? '' : $crypto->decrypt($enc, 'antibot_cookie');
    }

    public function setAntibotCookie(Crypto $crypto, string $cookie): void
    {
        $cookie = trim(preg_replace('/[\r\n]/', '', $cookie) ?? '');
        $this->set('antibot_cookie', $cookie === '' ? null : $crypto->encrypt($cookie, 'antibot_cookie'));
    }
}
