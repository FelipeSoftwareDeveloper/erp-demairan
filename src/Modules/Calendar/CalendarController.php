<?php

declare(strict_types=1);

namespace App\Modules\Calendar;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;
use DateTimeImmutable;

final class CalendarController extends Controller
{
    public function index(Request $request): Response
    {
        $month = $request->str('month');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = date('Y-m');
        }
        $first = new DateTimeImmutable("$month-01");
        // Grid starts on the Monday on or before the 1st and covers 6 weeks.
        $gridStart = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
        $gridEnd = $gridStart->modify('+41 days');

        $kind = $request->str('kind');
        $params = [$gridEnd->format('Y-m-d 23:59:59'), $gridStart->format('Y-m-d 00:00:00')];
        $sql = 'SELECT e.*, p.code AS project_code FROM events e LEFT JOIN projects p ON p.id = e.project_id
                WHERE e.starts_at <= ? AND e.ends_at >= ?';
        if (array_key_exists($kind, Labels::GROUPS['event_kind'])) {
            $sql .= ' AND e.kind = ?';
            $params[] = $kind;
        }
        $events = $kind === 'due' ? [] : $this->db->all($sql . ' ORDER BY e.all_day DESC, e.starts_at', $params);

        // Invoice due dates show up as read-only entries when the sales module is on.
        if ($this->app->modules->enabled('sales') && ($kind === '' || $kind === 'due')) {
            $dues = $this->db->all(
                "SELECT i.id, i.number, i.due_date, i.status, c.name AS contact_name FROM invoices i JOIN contacts c ON c.id = i.contact_id
                 WHERE i.status IN ('pending', 'partial', 'overdue') AND i.due_date BETWEEN ? AND ?",
                [$gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d')]
            );
            foreach ($dues as $due) {
                $events[] = [
                    'id' => null,
                    'title' => "Vencimento {$due['number']} · {$due['contact_name']}",
                    'kind' => 'due',
                    'starts_at' => $due['due_date'] . ' 00:00:00',
                    'ends_at' => $due['due_date'] . ' 23:59:00',
                    'all_day' => 1,
                    'url' => '/sales/invoices/' . $due['id'],
                ];
            }
        }

        $byDay = [];
        foreach ($events as $event) {
            $start = new DateTimeImmutable(substr((string) $event['starts_at'], 0, 10));
            $end = new DateTimeImmutable(substr((string) $event['ends_at'], 0, 10));
            if ($start < $gridStart) {
                $start = $gridStart;
            }
            if ($end > $gridEnd) {
                $end = $gridEnd;
            }
            for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
                $byDay[$d->format('Y-m-d')][] = $event;
            }
        }

        $weeks = [];
        for ($w = 0; $w < 6; $w++) {
            for ($i = 0; $i < 7; $i++) {
                $weeks[$w][] = $gridStart->modify('+' . ($w * 7 + $i) . ' days');
            }
        }

        $upcoming = $this->db->all(
            'SELECT * FROM events WHERE ends_at >= ? ORDER BY starts_at LIMIT 8',
            [date('Y-m-d H:i:s')]
        );

        return $this->view('calendar/index', [
            'title' => 'Agenda',
            'month' => $first,
            'weeks' => $weeks,
            'byDay' => $byDay,
            'kind' => $kind,
            'upcoming' => $upcoming,
            'prev' => $first->modify('-1 month')->format('Y-m'),
            'next' => $first->modify('+1 month')->format('Y-m'),
        ]);
    }

    public function create(Request $request): Response
    {
        $date = $request->str('date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        return $this->form(['starts_at' => "$date 09:00", 'ends_at' => "$date 10:00", 'kind' => 'meeting', 'all_day' => 0], null);
    }

    public function store(Request $request): Response
    {
        $data = $this->validated($request, '/calendar/events/create');
        $now = $this->now();
        $this->db->insert('events', $data + ['created_by' => $this->auth->id(), 'created_at' => $now, 'updated_at' => $now]);
        return $this->redirect('/calendar?month=' . substr($data['starts_at'], 0, 7), 'Evento criado.');
    }

    public function edit(Request $request, int $id): Response
    {
        $event = $this->editableEvent($id);
        return $this->form($event, $event);
    }

    public function update(Request $request, int $id): Response
    {
        $this->editableEvent($id);
        $data = $this->validated($request, "/calendar/events/$id/edit");
        $this->db->update('events', $data + ['updated_at' => $this->now()], 'id = ?', [$id]);
        return $this->redirect('/calendar?month=' . substr($data['starts_at'], 0, 7), 'Evento atualizado.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $event = $this->editableEvent($id);
        $this->db->delete('events', 'id = ?', [$id]);
        return $this->redirect('/calendar?month=' . substr((string) $event['starts_at'], 0, 7), 'Evento excluído.');
    }

    private function form(array $values, ?array $event): Response
    {
        return $this->view('calendar/form', [
            'title' => $event ? 'Editar evento' : 'Novo evento',
            'values' => $values,
            'event' => $event,
            'projects' => $this->projectOptions(),
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, string $back): array
    {
        $allDay = in_array($request->input('all_day'), ['1', 'on'], true);
        $body = $request->body;
        if ($allDay) {
            // All-day events only need dates; fill in the times.
            $body['starts_at'] = substr((string) ($body['start_date'] ?? ''), 0, 10) . ' 00:00';
            $body['ends_at'] = substr((string) ($body['end_date'] ?? $body['start_date'] ?? ''), 0, 10) . ' 23:59';
        }
        $validator = new \App\Core\Validator($body, [
            'title' => 'required|max:190',
            'kind' => 'required|' . Labels::in('event_kind'),
            'starts_at' => 'required|datetime',
            'ends_at' => 'required|datetime|after_or_equal:starts_at',
            'location' => 'max:190',
            'description' => 'max:5000',
            'project_id' => 'int',
        ], ['title' => 'Título', 'kind' => 'Tipo', 'starts_at' => 'Início', 'ends_at' => 'Fim', 'location' => 'Local', 'description' => 'Descrição', 'project_id' => 'Projeto']);
        if (!$validator->passes()) {
            $this->fail($validator->errors, $back);
        }
        $data = $validator->data;
        if ($data['kind'] === 'absence') {
            $this->fail(['kind' => 'Ausências entram na agenda pela aprovação em RH.'], $back);
        }
        $data['all_day'] = $allDay ? 1 : 0;
        return $data;
    }

    /** @return array<string, mixed> */
    private function editableEvent(int $id): array
    {
        $event = $this->findOrFail('events', $id);
        if ($event['leave_request_id']) {
            throw new HttpException(403, 'Esta ausência veio de uma solicitação aprovada em RH. Altere por lá.');
        }
        if ((int) $event['created_by'] !== $this->auth->id() && !$this->auth->can('manage')) {
            throw new HttpException(403, 'Só quem criou o evento ou um gestor pode alterá-lo.');
        }
        return $event;
    }
}
