<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Mcp\ToolError;
use App\Modules\Mcp\ToolKit as K;

final class CalendarTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        $kinds = array_values(array_diff(array_keys(\App\Support\Labels::GROUPS['event_kind']), ['absence', 'due']));
        $eventFields = [
            'title' => K::str('Título', 190),
            'kind' => K::enum('event_kind', 'Tipo (ausências entram pela aprovação em RH)', $kinds),
            'all_day' => K::bool('Dia inteiro (usa start_date/end_date em vez de starts_at/ends_at)'),
            'starts_at' => K::datetime('Início'),
            'ends_at' => K::datetime('Fim'),
            'start_date' => K::date('Primeiro dia, para eventos de dia inteiro'),
            'end_date' => K::date('Último dia, para eventos de dia inteiro (padrão = start_date)'),
            'location' => K::str('Local ou link', 190),
            'description' => K::str('Descrição', 5000),
            'project_id' => K::int('Projeto (id), opcional'),
        ];

        return [
            $k->tool('calendar_list_events', 'Ver agenda', 'Eventos da agenda compartilhada num período: reuniões, entregas, deploys, marcos, ausências aprovadas e vencimentos de faturas.', 'calendar',
                ['from' => K::date('Início; padrão hoje'), 'to' => K::date('Fim; padrão 30 dias depois do início'), 'kind' => K::enum('event_kind', 'Tipo')], [],
                function (array $a) use ($k) {
                    $from = K::validDate($a['from'] ?? null) ?? date('Y-m-d');
                    $to = K::validDate($a['to'] ?? null) ?? date('Y-m-d', strtotime("$from +30 days"));
                    if ($to < $from) {
                        throw new ToolError('O fim deve ser depois do início.');
                    }
                    $kind = (string) ($a['kind'] ?? '');
                    $events = [];
                    if ($kind !== 'due') {
                        $sql = 'SELECT e.id, e.title, e.kind, e.starts_at, e.ends_at, e.all_day, e.location, e.description, e.project_id, p.code AS project_code,
                                       e.leave_request_id, u.name AS created_by_name
                                FROM events e LEFT JOIN projects p ON p.id = e.project_id LEFT JOIN users u ON u.id = e.created_by
                                WHERE e.starts_at <= ? AND e.ends_at >= ?';
                        $params = ["$to 23:59:59", "$from 00:00:00"];
                        if ($kind !== '') {
                            $sql .= ' AND e.kind = ?';
                            $params[] = $kind;
                        }
                        $events = $k->db->all($sql . ' ORDER BY e.starts_at LIMIT 300', $params);
                    }
                    if ($k->moduleOn('sales') && ($kind === '' || $kind === 'due')) {
                        $dues = $k->db->all(
                            "SELECT i.id, i.number, i.due_date, i.status, i.amount, i.paid_amount, c.name AS contact_name FROM invoices i JOIN contacts c ON c.id = i.contact_id
                             WHERE i.status IN ('pending', 'partial', 'overdue') AND i.due_date BETWEEN ? AND ? ORDER BY i.due_date",
                            [$from, $to]
                        );
                        foreach ($dues as $d) {
                            $events[] = [
                                'id' => null, 'invoice_id' => $d['id'], 'kind' => 'due', 'all_day' => 1,
                                'title' => "Vencimento {$d['number']} · {$d['contact_name']}",
                                'starts_at' => $d['due_date'] . ' 00:00:00', 'ends_at' => $d['due_date'] . ' 23:59:00',
                                'balance' => number_format((float) $d['amount'] - (float) $d['paid_amount'], 2, '.', ''),
                            ];
                        }
                        usort($events, static fn ($x, $y) => strcmp((string) $x['starts_at'], (string) $y['starts_at']));
                    }
                    return ['from' => $from, 'to' => $to, 'events' => $events];
                }),

            $k->tool('calendar_create_event', 'Criar evento', 'Cria um evento na agenda compartilhada.', 'calendar',
                $eventFields, ['title', 'kind'],
                fn (array $a) => $k->bridge('POST', '/calendar/events', self::body($a), 'events'), 'write'),

            $k->tool('calendar_update_event', 'Alterar evento', 'Altera um evento criado por você (gestores alteram qualquer um). Envie só o que muda.', 'calendar',
                ['id' => K::int('Id do evento')] + $eventFields, ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $row = $k->findOr404('SELECT * FROM events WHERE id = ?', [$id]);
                    $current = [
                        'title' => $row['title'], 'kind' => $row['kind'], 'all_day' => (bool) $row['all_day'],
                        'starts_at' => substr((string) $row['starts_at'], 0, 16), 'ends_at' => substr((string) $row['ends_at'], 0, 16),
                        'start_date' => substr((string) $row['starts_at'], 0, 10), 'end_date' => substr((string) $row['ends_at'], 0, 10),
                        'location' => $row['location'], 'description' => $row['description'], 'project_id' => $row['project_id'],
                    ];
                    // New times without dates (or the reverse) must not be mixed with the old ones.
                    if (isset($a['starts_at']) && !isset($a['start_date'])) {
                        $a['start_date'] = substr((string) $a['starts_at'], 0, 10);
                    }
                    if (isset($a['ends_at']) && !isset($a['end_date'])) {
                        $a['end_date'] = substr((string) $a['ends_at'], 0, 10);
                    }
                    return $k->bridge('POST', "/calendar/events/$id", self::body(array_merge($current, array_diff_key($a, ['id' => 1]))));
                }, 'write'),

            $k->tool('calendar_delete_event', 'Excluir evento', 'Exclui um evento criado por você (gestores excluem qualquer um). Ausências se cancelam em RH.', 'calendar',
                ['id' => K::int('Id do evento')], ['id'],
                fn (array $a) => $k->bridge('POST', '/calendar/events/' . K::id($a) . '/delete'), 'delete'),
        ];
    }

    /** Shapes tool arguments like the event form (all_day uses dates, otherwise date-times). */
    private static function body(array $a): array
    {
        $allDay = !empty($a['all_day']);
        if ($allDay) {
            $a['start_date'] ??= isset($a['starts_at']) ? substr((string) $a['starts_at'], 0, 10) : null;
            $a['end_date'] ??= $a['start_date'];
        } elseif (empty($a['starts_at'])) {
            throw new ToolError('Informe starts_at e ends_at (ou all_day com start_date).');
        } else {
            $a['ends_at'] ??= date('Y-m-d H:i', strtotime((string) $a['starts_at']) + 3600);
        }
        $a['all_day'] = $allDay ? '1' : '';
        return $a;
    }
}
