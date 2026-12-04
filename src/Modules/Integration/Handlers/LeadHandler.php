<?php

declare(strict_types=1);

namespace App\Modules\Integration\Handlers;

use App\Core\Database;
use App\Modules\Integration\Links;
use App\Modules\Integration\Settings;

/** lead.upserted / lead.converted (docs/integracao-crm.md §7.2). */
final class LeadHandler
{
    private ContactSync $sync;

    public function __construct(private readonly Database $db, private readonly Links $links)
    {
        $this->sync = new ContactSync($db, $links);
    }

    /** @param array<string, mixed> $data */
    public function upserted(array $data, string $entityId, int|string|null $force = null): Outcome
    {
        if (!(new Settings($this->db))->bool('sync_leads')) {
            return Outcome::ignored('Sincronização de leads desligada.');
        }
        $id = AccountHandler::accountId($data['id'] ?? null);
        if ($id !== $entityId) {
            throw new InvalidEventData('O id do lead não confere com o da entidade do evento.');
        }
        $existing = $this->links->local('lead', $id, 'contact');
        if ($existing !== null && $this->db->value('SELECT archived_at FROM contacts WHERE id = ?', [$existing]) !== null) {
            return Outcome::ignored('Lead já convertido e fundido na conta.');
        }

        $person = ContactSync::str($data['name'] ?? null, 150);
        $company = ContactSync::str($data['company'] ?? null, 150);
        if ($person === null && $company === null) {
            throw new InvalidEventData('Lead sem nome.');
        }
        $fields = ContactSync::withStageDefault([
            // A lead linked to a contact that became a client stays a client.
            'type' => $existing !== null && $this->db->value('SELECT type FROM contacts WHERE id = ?', [$existing]) === 'client' ? 'client' : 'lead',
            'name' => $company ?? $person,
            'contact_person' => $company !== null ? $person : null,
            'email' => ContactSync::str($data['email'] ?? null, 190),
            'phone' => ContactSync::str($data['phone'] ?? null, 40),
            'lead_source' => ContactSync::leadSource($data['lead_source'] ?? null),
            'funnel_stage' => ContactSync::stage($data['status'] ?? null),
            'owner_id' => $this->sync->ownerId($data['owner_email'] ?? null),
        ]);
        $result = $this->sync->save('lead', $id, $fields, null, $fields['email'], $force);
        return $result instanceof Outcome ? $result : Outcome::processed();
    }

    /**
     * Lead converted in the CRM. With an account: the lead's contact is merged into the account's contact
     * (or becomes it, when the account has none yet). Without an account (contract 1.1): it becomes a client.
     *
     * @param array<string, mixed> $data
     */
    public function converted(array $data, string $entityId): Outcome
    {
        $leadId = AccountHandler::accountId($data['lead_id'] ?? null);
        if ($leadId !== $entityId) {
            throw new InvalidEventData('O lead_id não confere com o da entidade do evento.');
        }
        $accountId = ($data['account_id'] ?? null) === null ? null : AccountHandler::accountId($data['account_id']);
        $leadContact = $this->links->local('lead', $leadId, 'contact');
        $now = date('Y-m-d H:i:s');

        if ($accountId === null) {
            if ($leadContact === null) {
                return Outcome::ignored('Lead sem contato no ERP.');
            }
            $this->db->update('contacts', ['type' => 'client', 'funnel_stage' => 'won', 'updated_at' => $now], 'id = ?', [$leadContact]);
            return Outcome::processed();
        }

        $accountContact = $this->links->local('account', $accountId, 'contact');
        if ($leadContact === null) {
            return Outcome::ignored('Lead sem contato no ERP; a conta chega pelo account.upserted.');
        }
        if ($accountContact === null) {
            // The account has not arrived yet: the lead's contact becomes the account's contact.
            $this->links->link('contact', $leadContact, 'account', $accountId);
            $this->db->update('contacts', ['type' => 'client', 'funnel_stage' => 'won', 'updated_at' => $now], 'id = ?', [$leadContact]);
            return Outcome::processed();
        }
        if ($accountContact !== $leadContact) {
            $this->sync->merge($leadContact, $accountContact);
        }
        return Outcome::processed();
    }
}
