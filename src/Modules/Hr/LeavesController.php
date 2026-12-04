<?php

declare(strict_types=1);

namespace App\Modules\Hr;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;
use RuntimeException;

final class LeavesController extends Controller
{
    public function index(Request $request): Response
    {
        $isApprover = $this->auth->can('approve');
        $where = [];
        $params = [];
        if (!$isApprover || $request->str('scope') === 'mine') {
            $where[] = 'l.user_id = ?';
            $params[] = $this->auth->id();
        }
        $status = $request->str('status');
        if (array_key_exists($status, Labels::GROUPS['leave_status'])) {
            $where[] = 'l.status = ?';
            $params[] = $status;
        }
        $sql = 'SELECT l.*, u.name AS user_name, a.name AS approver_name
                FROM leave_requests l JOIN users u ON u.id = l.user_id LEFT JOIN users a ON a.id = l.approver_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        $year = date('Y');
        $usedDays = (int) $this->db->value(
            "SELECT COALESCE(SUM(business_days), 0) FROM leave_requests WHERE user_id = ? AND type = 'vacation' AND status = 'approved' AND start_date BETWEEN ? AND ?",
            [$this->auth->id(), "$year-01-01", "$year-12-31"]
        );

        return $this->view('hr/leaves/index', [
            'title' => 'Férias e ausências',
            'page' => $this->db->paginate($sql, $params, "CASE WHEN l.status = 'pending' THEN 0 ELSE 1 END, l.start_date DESC", max(1, $request->int('page', 1))),
            'status' => $status,
            'scope' => $request->str('scope'),
            'isApprover' => $isApprover,
            'usedDays' => $usedDays,
            'allowance' => (int) ($this->auth->user()['vacation_days_per_year'] ?? 30),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('hr/leaves/form', [
            'title' => 'Nova solicitação de ausência',
            'users' => $this->auth->can('approve') ? $this->db->pairs('SELECT id, name FROM users WHERE active = 1 ORDER BY name') : [],
        ]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'user_id' => 'int',
            'type' => 'required|' . Labels::in('leave_type'),
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'max:2000',
        ], ['user_id' => 'Colaborador', 'type' => 'Tipo', 'start_date' => 'Início', 'end_date' => 'Fim', 'reason' => 'Motivo'], '/hr/leaves/create');

        // Only approvers may file on behalf of someone else.
        $userId = $this->auth->can('approve') && $data['user_id'] ? (int) $data['user_id'] : (int) $this->auth->id();
        $days = business_days($data['start_date'], $data['end_date']);
        $errors = [];
        if ($days === 0 && $data['type'] === 'vacation') {
            $errors['end_date'] = 'O período escolhido não tem dias úteis.';
        }
        if ((strtotime($data['end_date']) - strtotime($data['start_date'])) / 86400 > 120) {
            $errors['end_date'] = 'O período passa de 120 dias. Divida em mais de uma solicitação.';
        }
        if ((new HrService($this->db))->hasOverlap($userId, $data['start_date'], $data['end_date'])) {
            $errors['start_date'] = 'Já existe uma solicitação pendente ou aprovada neste período.';
        }
        if ($errors) {
            $this->fail($errors, '/hr/leaves/create');
        }

        $now = $this->now();
        $this->db->insert('leave_requests', [
            'user_id' => $userId,
            'type' => $data['type'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'business_days' => $days,
            'reason' => $data['reason'],
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $this->redirect('/hr/leaves', 'Solicitação enviada para aprovação.');
    }

    public function decide(Request $request, int $id): Response
    {
        $approve = $request->str('decision') === 'approve';
        $note = mb_substr($request->str('note'), 0, 2000) ?: null;
        try {
            (new HrService($this->db))->decideLeave($id, (int) $this->auth->id(), $approve, $note);
        } catch (RuntimeException $e) {
            return $this->redirect('/hr/leaves', $e->getMessage(), 'danger');
        }
        return $this->redirect('/hr/leaves', $approve ? 'Ausência aprovada e incluída na agenda.' : 'Solicitação recusada.');
    }

    public function cancel(Request $request, int $id): Response
    {
        $leave = $this->findOrFail('leave_requests', $id);
        $own = (int) $leave['user_id'] === $this->auth->id();
        if (!$own && !$this->auth->can('approve')) {
            throw new HttpException(403);
        }
        if (!in_array($leave['status'], ['pending', 'approved'], true)) {
            return $this->redirect('/hr/leaves', 'Esta solicitação não pode ser cancelada.', 'danger');
        }
        if ($leave['status'] === 'approved' && $leave['start_date'] <= date('Y-m-d') && !$this->auth->can('approve')) {
            return $this->redirect('/hr/leaves', 'Ausências já iniciadas só podem ser canceladas por um gestor.', 'danger');
        }
        (new HrService($this->db))->cancelLeave($id);
        return $this->redirect('/hr/leaves', 'Solicitação cancelada.');
    }

    /** Who is away in the next weeks, as a day-by-day grid. */
    public function team(Request $request): Response
    {
        $start = new \DateTimeImmutable($request->str('from') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->str('from')) ? $request->str('from') : 'monday this week');
        $days = [];
        for ($i = 0; $i < 21; $i++) {
            $days[] = $start->modify("+$i days");
        }
        $from = $days[0]->format('Y-m-d');
        $to = end($days)->format('Y-m-d');

        $users = $this->db->all('SELECT id, name, department, position FROM users WHERE active = 1 ORDER BY department, name');
        $leaves = $this->db->all(
            "SELECT user_id, type, status, start_date, end_date FROM leave_requests
             WHERE status IN ('approved', 'pending') AND start_date <= ? AND end_date >= ?",
            [$to, $from]
        );
        $grid = [];
        foreach ($leaves as $leave) {
            foreach ($days as $day) {
                $d = $day->format('Y-m-d');
                if ($d >= $leave['start_date'] && $d <= $leave['end_date']) {
                    // Approved wins over pending on the same day.
                    if (($grid[$leave['user_id']][$d]['status'] ?? '') !== 'approved') {
                        $grid[$leave['user_id']][$d] = ['type' => $leave['type'], 'status' => $leave['status']];
                    }
                }
            }
        }

        $today = date('Y-m-d');
        $awayToday = 0;
        foreach ($users as $u) {
            if (($grid[$u['id']][$today]['status'] ?? '') === 'approved') {
                $awayToday++;
            }
        }

        return $this->view('hr/team', [
            'title' => 'Disponibilidade da equipe',
            'users' => $users,
            'days' => $days,
            'grid' => $grid,
            'awayToday' => $awayToday,
            'prev' => $start->modify('-21 days')->format('Y-m-d'),
            'next' => $start->modify('+21 days')->format('Y-m-d'),
        ]);
    }
}
