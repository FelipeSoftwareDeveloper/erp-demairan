<?php

declare(strict_types=1);

namespace App\Modules\Integration\Handlers;

use App\Core\Database;
use App\Modules\Integration\Links;
use App\Support\Labels;

/**
 * Writes CRM accounts and leads into the ERP contacts table (the ERP's copy, docs/integracao-crm.md §2).
 * Shared by AccountHandler and LeadHandler: field cleanup, owner lookup, first-time matching and merge.
 */
final class ContactSync
{
    /** Tables and columns that point to a contact, moved when a lead is merged into its account. */
    private const REFERENCES = [
        ['interactions', 'contact_id'],
        ['proposals', 'contact_id'],
        ['orders', 'contact_id'],
        ['invoices', 'contact_id'],
        ['projects', 'client_id'],
        ['costs', 'client_id'],
        ['costs', 'supplier_id'],
    ];

    private const UF = [
        'acre' => 'AC', 'alagoas' => 'AL', 'amapa' => 'AP', 'amazonas' => 'AM', 'bahia' => 'BA', 'ceara' => 'CE',
        'distrito federal' => 'DF', 'espirito santo' => 'ES', 'goias' => 'GO', 'maranhao' => 'MA', 'mato grosso' => 'MT',
        'mato grosso do sul' => 'MS', 'minas gerais' => 'MG', 'para' => 'PA', 'paraiba' => 'PB', 'parana' => 'PR',
        'pernambuco' => 'PE', 'piaui' => 'PI', 'rio de janeiro' => 'RJ', 'rio grande do norte' => 'RN',
        'rio grande do sul' => 'RS', 'rondonia' => 'RO', 'roraima' => 'RR', 'santa catarina' => 'SC',
        'sao paulo' => 'SP', 'sergipe' => 'SE', 'tocantins' => 'TO',
    ];

    public function __construct(private readonly Database $db, private readonly Links $links)
    {
    }

    /** Trimmed string cut to $max characters; empty → null. Non-strings (except numbers) → null. */
    public static function str(mixed $value, int $max): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '');
        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** "SP", "sp", "São Paulo" → "SP"; anything else → null. */
    public static function uf(mixed $value): ?string
    {
        $value = self::str($value, 60);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^[A-Za-z]{2}$/', $value)) {
            $upper = strtoupper($value);
            return in_array($upper, self::UF, true) ? $upper : null;
        }
        $plain = strtolower(trim((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value)));
        $plain = preg_replace('/[^a-z ]/', '', $plain) ?? '';
        return self::UF[$plain] ?? null;
    }

    /** Funnel stage the ERP knows, else null (contract does not list the CRM values; see plan D5). */
    public static function stage(mixed $value): ?string
    {
        return is_string($value) && array_key_exists($value, Labels::GROUPS['funnel_stage']) ? $value : null;
    }

    public static function leadSource(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return is_string($value) && array_key_exists($value, Labels::GROUPS['lead_source']) ? $value : 'other';
    }

    /** Active user with this e-mail, or null. */
    public function ownerId(mixed $email): ?int
    {
        $email = self::str($email, 190);
        if ($email === null) {
            return null;
        }
        $id = $this->db->value('SELECT id FROM users WHERE LOWER(email) = ? AND active = 1', [mb_strtolower($email)]);
        return $id === null ? null : (int) $id;
    }

    /**
     * Existing ERP contacts that may be this CRM record, for the first sync (§9): by CNPJ/CPF, then by e-mail.
     * Only leads and clients not yet linked to anything in the CRM.
     *
     * @return list<int>
     */
    public function candidates(?string $document, ?string $email): array
    {
        $digits = $document === null ? '' : (preg_replace('/\D/', '', $document) ?? '');
        $unlinked = "type IN ('lead', 'client') AND archived_at IS NULL
                     AND NOT EXISTS (SELECT 1 FROM crm_links l WHERE l.local_type = 'contact' AND l.local_id = contacts.id)";
        if ($digits !== '') {
            $ids = [];
            foreach ($this->db->all("SELECT id, document FROM contacts WHERE document IS NOT NULL AND $unlinked") as $row) {
                if (preg_replace('/\D/', '', (string) $row['document']) === $digits) {
                    $ids[] = (int) $row['id'];
                }
            }
            if ($ids !== []) {
                return $ids;
            }
        }
        if ($email !== null) {
            return array_map('intval', array_column(
                $this->db->all("SELECT id FROM contacts WHERE LOWER(email) = ? AND $unlinked ORDER BY id", [mb_strtolower($email)]),
                'id'
            ));
        }
        return [];
    }

    /**
     * Finds or creates the contact for a remote record and writes $fields.
     * $force (from the review screen): an existing contact id, or "new" to create one.
     *
     * @param array<string, mixed> $fields
     * @return Outcome|int the contact id, or a review outcome when the match is ambiguous
     */
    public function save(string $remoteType, string $remoteId, array $fields, ?string $document, ?string $email, int|string|null $force = null): Outcome|int
    {
        $now = date('Y-m-d H:i:s');
        $contactId = $this->links->local($remoteType, $remoteId, 'contact');

        if ($contactId === null) {
            if ($force === 'new') {
                $contactId = null;
            } elseif (is_int($force)) {
                $contactId = $force;
            } else {
                $found = $this->candidates($document, $email);
                if (count($found) > 1) {
                    return Outcome::review('Mais de um contato do ERP corresponde: #' . implode(', #', $found) . '. Escolha qual vincular ou crie um novo.');
                }
                $contactId = $found[0] ?? null;
            }
        }

        $data = $fields + ['source' => 'crm', 'archived_at' => null, 'updated_at' => $now];
        if ($contactId !== null && $this->db->value('SELECT id FROM contacts WHERE id = ?', [$contactId])) {
            $this->db->update('contacts', $data, 'id = ?', [$contactId]);
        } else {
            $contactId = $this->db->insert('contacts', $data + ['created_at' => $now]);
        }
        $this->links->link('contact', $contactId, $remoteType, $remoteId);
        return $contactId;
    }

    /** Moves everything that points to $from over to $to, then archives $from. */
    public function merge(int $from, int $to): void
    {
        foreach (self::REFERENCES as [$table, $column]) {
            $this->db->update($table, [$column => $to], "$column = ?", [$from]);
        }
        $now = date('Y-m-d H:i:s');
        $this->db->update('contacts', ['archived_at' => $now, 'updated_at' => $now], 'id = ?', [$from]);
    }

    /** Default funnel stage for the type, as the contact form does. */
    public static function withStageDefault(array $fields): array
    {
        if ($fields['funnel_stage'] === null) {
            $fields['funnel_stage'] = $fields['type'] === 'client' ? 'won' : 'new';
        }
        return $fields;
    }
}
