<?php

declare(strict_types=1);

namespace App\Modules\Integration\Handlers;

use App\Core\Database;
use App\Modules\Integration\Links;

/** account.upserted / account.deleted (docs/integracao-crm.md §7.2). */
final class AccountHandler
{
    private ContactSync $sync;

    public function __construct(private readonly Database $db, private readonly Links $links)
    {
        $this->sync = new ContactSync($db, $links);
    }

    /**
     * Contact fields from an account snapshot (also used by deal.won, §7.4 rule 1).
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    public function fields(array $a): array
    {
        $primary = is_array($a['primary_contact'] ?? null) ? $a['primary_contact'] : [];
        $name = ContactSync::str($a['name'] ?? null, 150);
        if ($name === null) {
            throw new InvalidEventData('Conta sem nome.');
        }
        return ContactSync::withStageDefault([
            'type' => ($a['is_customer'] ?? false) === true ? 'client' : 'lead',
            'name' => $name,
            'document' => ContactSync::str($a['document'] ?? null, 30),
            'contact_person' => ContactSync::str($primary['name'] ?? null, 150),
            'email' => ContactSync::str($a['email'] ?? null, 190) ?? ContactSync::str($primary['email'] ?? null, 190),
            'phone' => ContactSync::str($a['phone'] ?? null, 40) ?? ContactSync::str($primary['phone'] ?? null, 40),
            'website' => ContactSync::str($a['website'] ?? null, 255),
            'address' => ContactSync::str($a['billing_street'] ?? null, 255),
            'city' => ContactSync::str($a['billing_city'] ?? null, 100),
            'state' => ContactSync::uf($a['billing_state'] ?? null),
            'postal_code' => ContactSync::str($a['billing_postal_code'] ?? null, 20),
            'country' => ContactSync::str($a['billing_country'] ?? null, 60),
            'funnel_stage' => ContactSync::stage($a['funnel_stage'] ?? null),
            'owner_id' => $this->sync->ownerId($a['owner_email'] ?? null),
        ]);
    }

    /**
     * Upserts the ERP contact of a CRM account; returns the contact id or a review outcome.
     *
     * @param array<string, mixed> $a
     */
    public function save(array $a, int|string|null $force = null): Outcome|int
    {
        $id = self::accountId($a['id'] ?? null);
        $fields = $this->fields($a);
        return $this->sync->save('account', $id, $fields, $fields['document'], $fields['email'], $force);
    }

    /** @param array<string, mixed> $data */
    public function upserted(array $data, string $entityId, int|string|null $force = null): Outcome
    {
        if (self::accountId($data['id'] ?? null) !== $entityId) {
            throw new InvalidEventData('O id da conta não confere com o da entidade do evento.');
        }
        $result = $this->save($data, $force);
        return $result instanceof Outcome ? $result : Outcome::processed();
    }

    /** The ERP archives, never deletes: the contact may have orders and invoices. */
    public function deleted(array $data, string $entityId): Outcome
    {
        if (self::accountId($data['id'] ?? null) !== $entityId) {
            throw new InvalidEventData('O id da conta não confere com o da entidade do evento.');
        }
        $contactId = $this->links->local('account', $entityId, 'contact');
        if ($contactId === null) {
            return Outcome::ignored('Conta sem contato no ERP.');
        }
        $now = date('Y-m-d H:i:s');
        $this->db->update('contacts', ['archived_at' => $now, 'updated_at' => $now], 'id = ? AND archived_at IS NULL', [$contactId]);
        return Outcome::processed();
    }

    public static function accountId(mixed $id): string
    {
        if ((is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id))) {
            return (string) $id;
        }
        throw new InvalidEventData('Id de conta inválido.');
    }
}
