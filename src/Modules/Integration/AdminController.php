<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Controller;
use App\Core\Crypto;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Modules\Integration\Handlers\ContactSync;
use RuntimeException;
use Throwable;

/**
 * Administração → Integração com o CRM (docs/integracao-crm.md, §9 and §10): settings, keys, connection test,
 * failure queue with "Reenviar", review list of ambiguous matches, recent log. Admins only.
 * Secrets: a generated CRM → ERP secret is shown once in the response to the POST and never again;
 * the ERP → CRM secret and the anti-bot cookie are write-only.
 */
final class AdminController extends Controller
{
    private const BASE = '/admin/integration';

    public function index(Request $request): Response
    {
        return $this->page();
    }

    public function saveSettings(Request $request): Response
    {
        $settings = new Settings($this->db);
        $url = rtrim(trim($request->str('crm_base_url')), '/');
        if ($url !== '') {
            try {
                new HttpClient($url, 'x', 'x', (string) $this->app->config['env']); // validates scheme and host only
            } catch (RuntimeException $e) {
                return $this->redirect(self::BASE, $e->getMessage(), 'danger');
            }
        }
        $settings->set('crm_base_url', $url === '' ? null : $url);
        $settings->set('enabled', $request->str('enabled') === '1' ? '1' : '0');
        $settings->set('sync_leads', $request->str('sync_leads') === '1' ? '1' : '0');
        $cookie = trim($request->str('antibot_cookie'));
        if ($request->str('clear_cookie') === '1') {
            $settings->setAntibotCookie($this->crypto(), '');
        } elseif ($cookie !== '') {
            if (!preg_match('/^[A-Za-z0-9_.-]{1,64}=[^;\s]{1,512}$/', $cookie)) {
                return $this->redirect(self::BASE, 'O cookie anti-bot tem o formato nome=valor.', 'danger');
            }
            $settings->setAntibotCookie($this->crypto(), $cookie);
        }
        return $this->redirect(self::BASE, 'Configurações salvas.');
    }

    /** "Testar conexão": GET /ping on the CRM, checking currency, clock and contract version. */
    public function test(Request $request): Response
    {
        try {
            $result = CrmConnection::client($this->db, $this->app->config)->request('GET', '/ping');
        } catch (Throwable $e) {
            return $this->redirect(self::BASE, $e->getMessage(), 'danger');
        }
        IntegrationLog::write($this->db, 'out', 'GET /ping', $result['status'] ?: null, $result['latency_ms'], $result['error']);
        $json = is_array($result['json']) ? $result['json'] : [];
        if ($result['status'] !== 200 || ($json['ok'] ?? false) !== true) {
            $reason = $result['error'] ?? match ($result['status']) {
                0 => 'sem resposta',
                401, 403 => 'credencial recusada pelo CRM (confira key_id e segredo, e se a chave está ativa lá)',
                503 => 'a integração está desligada no CRM',
                default => 'HTTP ' . $result['status'],
            };
            return $this->redirect(self::BASE, 'Falha no teste: ' . $reason . '.', 'danger');
        }
        $problems = [];
        if (($json['system'] ?? null) !== 'crm') {
            $problems[] = 'a URL não aponta para o CRM';
        }
        if (($json['currency'] ?? null) !== 'BRL') {
            $problems[] = 'a moeda do CRM não é BRL';
        }
        if (($json['contract_version'] ?? null) !== ApiController::CONTRACT_VERSION) {
            $problems[] = 'versão de contrato diferente';
        }
        $remote = is_string($json['server_time'] ?? null) ? strtotime($json['server_time']) : false;
        $skew = $remote === false ? null : abs(time() - $remote);
        if ($skew === null) {
            $problems[] = 'relógio do CRM ilegível';
        } elseif ($skew > Verifier::CLOCK_SKEW) {
            $problems[] = "relógios com {$skew} s de diferença (o máximo aceito é " . Verifier::CLOCK_SKEW . ' s): acerte o horário dos servidores';
        }
        if ($problems !== []) {
            return $this->redirect(self::BASE, 'Conectou, mas: ' . implode('; ', $problems) . '.', 'danger');
        }
        $message = sprintf('Conexão com o CRM "%s" funcionando (%d ms).', (string) ($json['instance'] ?? ''), $result['latency_ms']);
        if ($skew > 60) {
            return $this->redirect(self::BASE, $message . " Atenção: relógios com {$skew} s de diferença.", 'warning');
        }
        return $this->redirect(self::BASE, $message);
    }

    /** Generates a CRM → ERP key and shows its secret this one time. */
    public function generateKey(Request $request): Response
    {
        try {
            $key = (new Credentials($this->db, $this->crypto()))->generateInbound($this->auth->id());
        } catch (RuntimeException $e) {
            return $this->redirect(self::BASE, $e->getMessage(), 'danger');
        }
        $response = $this->page($key);
        $response->headers['Cache-Control'] = 'no-store';
        return $response;
    }

    public function addOutboundKey(Request $request): Response
    {
        try {
            (new Credentials($this->db, $this->crypto()))->addOutbound($request->str('key_id'), $request->str('secret'), $this->auth->id());
        } catch (RuntimeException $e) {
            return $this->redirect(self::BASE, $e->getMessage(), 'danger');
        }
        return $this->redirect(self::BASE, 'Chave ERP → CRM salva. Use "Testar conexão" para conferir.');
    }

    public function revokeKey(Request $request, int $id): Response
    {
        $this->findOrFail('integration_credentials', $id);
        (new Credentials($this->db, $this->crypto()))->revoke($id);
        return $this->redirect(self::BASE, 'Chave revogada. Ela deixa de funcionar imediatamente.');
    }

    public function resend(Request $request, int $id): Response
    {
        $this->findOrFail('integration_outbox', $id);
        Worker::resend($this->db, $id);
        return $this->redirect(self::BASE . '#falhas', 'Evento de volta na fila; sai na próxima execução do cron.');
    }

    public function resendAll(Request $request): Response
    {
        $ids = $this->db->all("SELECT id FROM integration_outbox WHERE status IN ('failed', 'dead')");
        foreach ($ids as $row) {
            Worker::resend($this->db, (int) $row['id']);
        }
        return $this->redirect(self::BASE . '#falhas', count($ids) . ' evento(s) de volta na fila.');
    }

    /** Applies a failed inbox event again. */
    public function retry(Request $request, int $id): Response
    {
        $row = $this->findOrFail('integration_inbox', $id);
        if ($row['status'] !== 'failed') {
            return $this->redirect(self::BASE . '#falhas', 'Só eventos com falha podem ser reprocessados.', 'danger');
        }
        $status = (new Inbox($this->db))->process($id);
        return $this->redirect(self::BASE . '#falhas', 'Reprocessado: ' . $status . '.', $status === 'failed' ? 'danger' : 'success');
    }

    /** Review decision for an ambiguous match: link to an existing contact, or create a new one. */
    public function resolve(Request $request, int $id): Response
    {
        $row = $this->findOrFail('integration_inbox', $id);
        if ($row['status'] !== 'review') {
            return $this->redirect(self::BASE . '#revisao', 'Este item já foi resolvido.', 'danger');
        }
        $choice = $request->str('contact');
        if ($choice !== 'new') {
            if (!ctype_digit($choice) || !in_array((int) $choice, $this->reviewCandidates($row), true)) {
                return $this->redirect(self::BASE . '#revisao', 'Escolha um dos contatos sugeridos ou "Criar novo".', 'danger');
            }
            $choice = (int) $choice;
        }
        $status = (new Inbox($this->db))->process($id, $choice);
        return $this->redirect(self::BASE . '#revisao', $status === 'processed' ? 'Vínculo resolvido.' : 'Resultado: ' . $status . '.', $status === 'processed' ? 'success' : 'danger');
    }

    /** "Sincronizar catálogo agora": every active product goes out again as product.upserted. */
    public function syncCatalog(Request $request): Response
    {
        if (!(new Settings($this->db))->enabled()) {
            return $this->redirect(self::BASE, 'Ligue a integração antes.', 'danger');
        }
        $count = $this->db->transaction(function (): int {
            $rows = $this->db->all('SELECT id FROM products WHERE active = 1 ORDER BY id');
            $publisher = new Publisher($this->db);
            foreach ($rows as $row) {
                $publisher->productChanged((int) $row['id']);
            }
            return count($rows);
        });
        return $this->redirect(self::BASE, "$count produto(s) na fila para o CRM.");
    }

    /** "Sincronizar clientes agora": the next cron run does a full account (and lead) sweep. */
    public function syncAccounts(Request $request): Response
    {
        (new Settings($this->db))->set('reconcile_since', null);
        return $this->redirect(self::BASE, 'Varredura completa de contas agendada para a próxima execução do cron.');
    }

    /** @param array{key_id: string, secret: string}|null $newKey */
    private function page(?array $newKey = null): Response
    {
        $settings = new Settings($this->db);
        $review = $this->db->all("SELECT id, type, entity_id, payload, error, received_at FROM integration_inbox WHERE status = 'review' ORDER BY id LIMIT 50");
        foreach ($review as &$row) {
            $row['subject'] = self::subject($row);
            $ids = $this->reviewCandidates($row);
            $row['candidates'] = $ids === [] ? [] : $this->db->all(
                'SELECT id, name, document, email FROM contacts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id',
                $ids
            );
            unset($row['payload']);
        }
        unset($row);
        $lastInbound = $this->db->value("SELECT MAX(created_at) FROM integration_log WHERE direction = 'in' AND http_status BETWEEN 200 AND 299");

        return $this->view('integration/index', [
            'title' => 'Integração com o CRM',
            'enabled' => $settings->enabled(),
            'crmBaseUrl' => $settings->crmBaseUrl(),
            'syncLeads' => $settings->bool('sync_leads'),
            'hasCookie' => (string) $settings->get('antibot_cookie', '') !== '',
            'workerLastRun' => $settings->get('worker_last_run'),
            'reconcileSince' => $settings->get('reconcile_since'),
            'lastInbound' => $lastInbound,
            'keys' => (new Credentials($this->db, $this->crypto()))->list(),
            'newKey' => $newKey,
            'counts' => [
                'pending' => (int) $this->db->value("SELECT COUNT(*) FROM integration_outbox WHERE status = 'pending'"),
                'failed' => (int) $this->db->value("SELECT COUNT(*) FROM integration_outbox WHERE status IN ('failed', 'dead')"),
                'inboxFailed' => (int) $this->db->value("SELECT COUNT(*) FROM integration_inbox WHERE status = 'failed'"),
                'review' => (int) $this->db->value("SELECT COUNT(*) FROM integration_inbox WHERE status = 'review'"),
            ],
            'outboxFailures' => $this->db->all("SELECT id, type, entity_type, entity_id, status, attempts, last_error, created_at FROM integration_outbox WHERE status IN ('failed', 'dead') ORDER BY id DESC LIMIT 50"),
            'inboxFailures' => $this->db->all("SELECT id, type, entity_id, status, attempts, error, received_at FROM integration_inbox WHERE status IN ('failed', 'invalid') ORDER BY id DESC LIMIT 50"),
            'review' => $review,
            'log' => $this->db->all('SELECT direction, route, event_type, key_id, http_status, latency_ms, error, created_at FROM integration_log ORDER BY id DESC LIMIT 50'),
        ]);
    }

    /** Record the event is about (the account of a deal.won), for the review list. */
    private static function record(array $row): array
    {
        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        return $row['type'] === 'deal.won' && is_array($data['account'] ?? null) ? $data['account'] : $data;
    }

    /** @return array{name: string, document: ?string, email: ?string} */
    private static function subject(array $row): array
    {
        $r = self::record($row);
        $name = ContactSync::str($r['name'] ?? null, 150) ?? ContactSync::str($r['company'] ?? null, 150) ?? ('#' . $row['entity_id']);
        $email = ContactSync::str($r['email'] ?? null, 190);
        if ($email === null && is_array($r['primary_contact'] ?? null)) {
            $email = ContactSync::str($r['primary_contact']['email'] ?? null, 190);
        }
        return ['name' => $name, 'document' => ContactSync::str($r['document'] ?? null, 30), 'email' => $email];
    }

    /** @return list<int> contacts the review can link to: the same matches the handler found */
    private function reviewCandidates(array $row): array
    {
        if (!isset($row['payload'])) {
            $row['payload'] = $this->db->value('SELECT payload FROM integration_inbox WHERE id = ?', [$row['id']]);
        }
        $subject = self::subject($row);
        return (new ContactSync($this->db, new Links($this->db)))->candidates($subject['document'], $subject['email']);
    }

    private function crypto(): Crypto
    {
        $key = (string) $this->app->config['app_key'];
        if ($key === '') {
            throw new HttpException(500, 'Defina APP_KEY no .env (php erp key:generate) antes de usar a integração.');
        }
        return Crypto::fromKey($key);
    }
}
