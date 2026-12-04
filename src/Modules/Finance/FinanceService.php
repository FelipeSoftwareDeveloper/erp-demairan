<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\Database;

/**
 * Cost control and revenue versus cost reports.
 * Date math stays in PHP and SQL only compares ranges, so the queries run unchanged on MySQL and PostgreSQL.
 */
final class FinanceService
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Books one payroll cost per active employee for a month ("YYYY-MM"). Skips people already booked.
     *
     * @return int number of entries created
     */
    public function bookPayroll(string $month): int
    {
        return $this->db->transaction(function (Database $db) use ($month): int {
            $created = 0;
            $now = date('Y-m-d H:i:s');
            $hireLimit = date('Y-m-t', strtotime($month . '-01'));
            $users = $db->all('SELECT id, name, department, monthly_cost, hire_date FROM users WHERE active = 1 AND monthly_cost > 0');
            foreach ($users as $user) {
                if ($user['hire_date'] && $user['hire_date'] > $hireLimit) {
                    continue;
                }
                $reference = "payroll:$month:{$user['id']}";
                if ($db->value('SELECT id FROM costs WHERE source = ? AND reference = ?', ['payroll', $reference])) {
                    continue;
                }
                $db->insert('costs', [
                    'description' => "Folha e encargos · {$user['name']}" . ($user['department'] ? " · {$user['department']}" : ''),
                    'category' => 'payroll',
                    'nature' => 'indirect',
                    'amount' => $user['monthly_cost'],
                    'incurred_on' => date('Y-m-t', strtotime($month . '-01')),
                    'source' => 'payroll',
                    'reference' => $reference,
                    'recurring' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $created++;
            }
            return $created;
        });
    }

    /** @return array{invoiced: float, received: float, costs: float, direct: float, indirect: float, margin: float, margin_pct: float|null, receivable: float} */
    public function summary(string $from, string $to): array
    {
        $invoiced = (float) $this->db->value(
            "SELECT COALESCE(SUM(amount), 0) FROM invoices WHERE status <> 'cancelled' AND issue_date BETWEEN ? AND ?",
            [$from, $to]
        );
        $received = (float) $this->db->value(
            'SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE i.status <> ? AND p.paid_at BETWEEN ? AND ?',
            ['cancelled', $from, $to]
        );
        $byNature = $this->db->pairs(
            'SELECT nature, COALESCE(SUM(amount), 0) FROM costs WHERE incurred_on BETWEEN ? AND ? GROUP BY nature',
            [$from, $to]
        );
        $direct = (float) ($byNature['direct'] ?? 0);
        $indirect = (float) ($byNature['indirect'] ?? 0);
        $costs = $direct + $indirect;
        $receivable = (float) $this->db->value(
            "SELECT COALESCE(SUM(amount - paid_amount), 0) FROM invoices WHERE status IN ('pending', 'partial', 'overdue')"
        );

        return [
            'invoiced' => $invoiced,
            'received' => $received,
            'costs' => $costs,
            'direct' => $direct,
            'indirect' => $indirect,
            'margin' => $received - $costs,
            'margin_pct' => $received > 0 ? ($received - $costs) / $received * 100 : null,
            'receivable' => $receivable,
        ];
    }

    /**
     * Received revenue and costs per month for the last $months months (including the current one).
     *
     * @return list<array{month: string, label: string, revenue: float, costs: float}>
     */
    public function monthly(int $months = 6, ?string $until = null): array
    {
        $end = new \DateTimeImmutable(($until ?? date('Y-m')) . '-01');
        $start = $end->modify('-' . ($months - 1) . ' months');
        $from = $start->format('Y-m-01');
        $to = $end->format('Y-m-t');

        $series = [];
        for ($d = $start; $d <= $end; $d = $d->modify('+1 month')) {
            $series[$d->format('Y-m')] = [
                'month' => $d->format('Y-m'),
                'label' => MONTHS_SHORT_PT[(int) $d->format('n')] . '/' . $d->format('y'),
                'revenue' => 0.0,
                'costs' => 0.0,
            ];
        }

        $payments = $this->db->all(
            "SELECT p.paid_at, p.amount FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE i.status <> 'cancelled' AND p.paid_at BETWEEN ? AND ?",
            [$from, $to]
        );
        foreach ($payments as $p) {
            $key = substr((string) $p['paid_at'], 0, 7);
            if (isset($series[$key])) {
                $series[$key]['revenue'] += (float) $p['amount'];
            }
        }
        foreach ($this->db->all('SELECT incurred_on, amount FROM costs WHERE incurred_on BETWEEN ? AND ?', [$from, $to]) as $c) {
            $key = substr((string) $c['incurred_on'], 0, 7);
            if (isset($series[$key])) {
                $series[$key]['costs'] += (float) $c['amount'];
            }
        }
        return array_values($series);
    }

    /** @return array<string, float> category => total */
    public function costsByCategory(string $from, string $to): array
    {
        $rows = $this->db->pairs(
            'SELECT category, COALESCE(SUM(amount), 0) FROM costs WHERE incurred_on BETWEEN ? AND ? GROUP BY category',
            [$from, $to]
        );
        $rows = array_map('floatval', $rows);
        arsort($rows);
        return $rows;
    }

    /**
     * Revenue received and costs per project (cost center).
     *
     * @return list<array<string, mixed>>
     */
    public function byProject(string $from, string $to): array
    {
        $projects = $this->db->all(
            'SELECT p.id, p.code, p.name, p.budget, p.status, c.name AS client_name
             FROM projects p LEFT JOIN contacts c ON c.id = p.client_id ORDER BY p.code'
        );
        $costs = $this->db->pairs(
            'SELECT project_id, COALESCE(SUM(amount), 0) FROM costs WHERE project_id IS NOT NULL AND incurred_on BETWEEN ? AND ? GROUP BY project_id',
            [$from, $to]
        );
        $costsAll = $this->db->pairs(
            'SELECT project_id, COALESCE(SUM(amount), 0) FROM costs WHERE project_id IS NOT NULL GROUP BY project_id'
        );
        $revenue = $this->db->pairs(
            "SELECT o.project_id, COALESCE(SUM(p.amount), 0)
             FROM payments p JOIN invoices i ON i.id = p.invoice_id JOIN orders o ON o.id = i.order_id
             WHERE o.project_id IS NOT NULL AND i.status <> 'cancelled' AND p.paid_at BETWEEN ? AND ?
             GROUP BY o.project_id",
            [$from, $to]
        );
        foreach ($projects as &$project) {
            $project['revenue'] = (float) ($revenue[$project['id']] ?? 0);
            $project['costs'] = (float) ($costs[$project['id']] ?? 0);
            $project['costs_total'] = (float) ($costsAll[$project['id']] ?? 0);
            $project['margin'] = $project['revenue'] - $project['costs'];
            $project['budget_used'] = (float) $project['budget'] > 0 ? $project['costs_total'] / (float) $project['budget'] * 100 : null;
        }
        return $projects;
    }

    /**
     * Revenue received and direct costs per client.
     *
     * @return list<array<string, mixed>>
     */
    public function byClient(string $from, string $to): array
    {
        $revenue = $this->db->pairs(
            "SELECT i.contact_id, COALESCE(SUM(p.amount), 0) FROM payments p JOIN invoices i ON i.id = p.invoice_id
             WHERE i.status <> 'cancelled' AND p.paid_at BETWEEN ? AND ? GROUP BY i.contact_id",
            [$from, $to]
        );
        $costs = $this->db->pairs(
            'SELECT client_id, COALESCE(SUM(amount), 0) FROM costs WHERE client_id IS NOT NULL AND incurred_on BETWEEN ? AND ? GROUP BY client_id',
            [$from, $to]
        );
        $ids = array_unique([...array_keys($revenue), ...array_keys($costs)]);
        if ($ids === []) {
            return [];
        }
        $names = $this->db->pairs(
            'SELECT id, name FROM contacts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_values($ids)
        );
        $rows = [];
        foreach ($ids as $id) {
            $r = (float) ($revenue[$id] ?? 0);
            $c = (float) ($costs[$id] ?? 0);
            $rows[] = ['id' => $id, 'name' => $names[$id] ?? '—', 'revenue' => $r, 'costs' => $c, 'margin' => $r - $c];
        }
        usort($rows, static fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        return $rows;
    }
}
