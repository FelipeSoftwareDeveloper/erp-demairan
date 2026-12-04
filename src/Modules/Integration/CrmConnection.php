<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Crypto;
use App\Core\Database;
use RuntimeException;

/** Builds the signed client for the CRM from the settings and the newest active outbound key. */
final class CrmConnection
{
    /**
     * @param array<string, mixed> $config app config (app_key, env)
     * @throws RuntimeException with a message for the administrator when something is missing
     */
    public static function client(Database $db, array $config): HttpClient
    {
        $settings = new Settings($db);
        $baseUrl = $settings->crmBaseUrl();
        if ($baseUrl === '') {
            throw new RuntimeException('Informe a URL do CRM.');
        }
        $crypto = Crypto::fromKey((string) $config['app_key']);
        $key = (new Credentials($db, $crypto))->currentOutbound();
        if ($key === null) {
            throw new RuntimeException('Cadastre a chave ERP → CRM (gerada no CRM).');
        }
        return new HttpClient($baseUrl, (string) $key['key_id'], (string) $key['secret'], (string) $config['env'], $settings->antibotCookie($crypto));
    }
}
