<?php

declare(strict_types=1);

namespace App\Modules\Hr;

use App\Core\Database;
use App\Support\Labels;
use RuntimeException;

/** Approval flows for leave requests and expense reports. */
final class HrService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Overlapping approved or pending leave for the same person (excluding $ignoreId). */
    public function hasOverlap(int $userId, string $start, string $end, ?int $ignoreId = null): bool
    {
        $sql = "SELECT COUNT(*) FROM leave_requests WHERE user_id = ? AND status IN ('pending', 'approved') AND start_date <= ? AND end_date >= ?";
        $params = [$userId, $end, $start];
        if ($ignoreId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $ignoreId;
        }
        return (int) $this->db->value($sql, $params) > 0;
    }

    /** Approves a leave request and puts the absence on the shared calendar. */
    public function decideLeave(int $id, int $approverId, bool $approve, ?string $note): void
    {
        $this->db->transaction(function (Database $db) use ($id, $approverId, $approve, $note): void {
            $leave = $db->find('leave_requests', $id) ?? throw new RuntimeException('Solicitação não encontrada.');
            if ($leave['status'] !== 'pending') {
                throw new RuntimeException('Esta solicitação já foi decidida.');
            }
            if ((int) $leave['user_id'] === $approverId) {
                throw new RuntimeException('Peça a outro gestor para decidir a sua própria solicitação.');
            }
            $now = date('Y-m-d H:i:s');
            $db->update('leave_requests', [
                'status' => $approve ? 'approved' : 'rejected',
                'approver_id' => $approverId,
                'decided_at' => $now,
                'decision_note' => $note,
                'updated_at' => $now,
            ], 'id = ?', [$id]);

            if ($approve) {
                $name = (string) $db->value('SELECT name FROM users WHERE id = ?', [$leave['user_id']]);
                $db->insert('events', [
                    'title' => $name . ' · ' . Labels::label('leave_type', $leave['type']),
                    'kind' => 'absence',
                    'starts_at' => $leave['start_date'] . ' 00:00:00',
                    'ends_at' => $leave['end_date'] . ' 23:59:00',
                    'all_day' => 1,
                    'leave_request_id' => $id,
                    'created_by' => $approverId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function cancelLeave(int $id): void
    {
        $this->db->transaction(function (Database $db) use ($id): void {
            $db->update('leave_requests', ['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            $db->delete('events', 'leave_request_id = ?', [$id]);
        });
    }

    public function recalcExpenseTotal(int $reportId): void
    {
        $total = (float) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM expense_items WHERE report_id = ?', [$reportId]);
        $this->db->update('expense_reports', [
            'total' => number_format($total, 2, '.', ''),
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$reportId]);
    }

    /** Approves or rejects an expense report. Approval books each item as a cost. */
    public function decideExpense(int $id, int $approverId, bool $approve, ?string $note): void
    {
        $this->db->transaction(function (Database $db) use ($id, $approverId, $approve, $note): void {
            $report = $db->find('expense_reports', $id) ?? throw new RuntimeException('Relatório não encontrado.');
            if ($report['status'] !== 'submitted') {
                throw new RuntimeException('Só relatórios enviados podem ser decididos.');
            }
            if ((int) $report['user_id'] === $approverId) {
                throw new RuntimeException('Peça a outro gestor para aprovar o seu próprio relatório.');
            }
            $now = date('Y-m-d H:i:s');
            $db->update('expense_reports', [
                'status' => $approve ? 'approved' : 'rejected',
                'approver_id' => $approverId,
                'decided_at' => $now,
                'decision_note' => $note,
                'updated_at' => $now,
            ], 'id = ?', [$id]);

            if (!$approve) {
                return;
            }
            $project = $report['project_id'] ? $db->find('projects', (int) $report['project_id']) : null;
            $owner = (string) $db->value('SELECT name FROM users WHERE id = ?', [$report['user_id']]);
            foreach ($db->all('SELECT * FROM expense_items WHERE report_id = ?', [$id]) as $item) {
                $db->insert('costs', [
                    'description' => "Reembolso · {$owner} · {$item['description']}",
                    'category' => Labels::EXPENSE_TO_COST[$item['category']] ?? 'other',
                    'nature' => $project ? 'direct' : 'indirect',
                    'amount' => $item['amount'],
                    'incurred_on' => $item['spent_on'],
                    'project_id' => $report['project_id'],
                    'client_id' => $project['client_id'] ?? null,
                    'product_id' => $project['product_id'] ?? null,
                    'source' => 'expense',
                    'reference' => 'expense:' . $id,
                    'recurring' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }
}
