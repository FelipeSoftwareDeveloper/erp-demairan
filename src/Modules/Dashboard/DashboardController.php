<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Modules\Finance\FinanceService;
use App\Modules\Sales\SalesService;

final class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $modules = $this->app->modules;
        $data = ['title' => 'Painel'];
        $monthStart = date('Y-m-01');
        $monthEnd = date('Y-m-t');

        if ($modules->enabled('sales')) {
            (new SalesService($this->db))->refreshOverdue();
            $data['overdue'] = $this->db->all(
                "SELECT i.id, i.number, i.due_date, i.amount, i.paid_amount, c.name AS contact_name
                 FROM invoices i JOIN contacts c ON c.id = i.contact_id
                 WHERE i.status = 'overdue' ORDER BY i.due_date LIMIT 5"
            );
            $data['openProposals'] = $this->db->all(
                "SELECT p.id, p.number, p.title, p.status, p.total, c.name AS contact_name
                 FROM proposals p JOIN contacts c ON c.id = p.contact_id
                 WHERE p.status IN ('draft', 'sent', 'approved') ORDER BY p.updated_at DESC LIMIT 5"
            );
        }

        if ($modules->enabled('finance') && $this->auth->can('finance')) {
            $finance = new FinanceService($this->db);
            $data['summary'] = $finance->summary($monthStart, $monthEnd);
            $data['monthly'] = $finance->monthly(6);
        } elseif ($modules->enabled('sales')) {
            $data['receivable'] = (float) $this->db->value(
                "SELECT COALESCE(SUM(amount - paid_amount), 0) FROM invoices WHERE status IN ('pending', 'partial', 'overdue')"
            );
        }

        if ($modules->enabled('crm')) {
            $data['funnel'] = $this->db->pairs(
                "SELECT funnel_stage, COUNT(*) FROM contacts WHERE type = 'lead' AND funnel_stage IS NOT NULL AND archived_at IS NULL GROUP BY funnel_stage"
            );
            $data['pipelineValue'] = (float) $this->db->value(
                "SELECT COALESCE(SUM(expected_value), 0) FROM contacts WHERE type = 'lead' AND funnel_stage NOT IN ('lost', 'won') AND archived_at IS NULL"
            );
        }

        if ($modules->enabled('catalog')) {
            $data['lowStock'] = $this->db->all(
                'SELECT id, sku, name, stock_qty, min_stock FROM products WHERE track_stock = 1 AND active = 1 AND stock_qty <= min_stock ORDER BY name LIMIT 5'
            );
        }

        if ($modules->enabled('calendar')) {
            $data['upcoming'] = $this->db->all(
                'SELECT id, title, kind, starts_at, ends_at, all_day FROM events WHERE ends_at >= ? AND starts_at <= ? ORDER BY starts_at LIMIT 6',
                [date('Y-m-d H:i:s'), date('Y-m-d 23:59:59', strtotime('+14 days'))]
            );
        }

        if ($modules->enabled('hr')) {
            if ($this->auth->can('approve')) {
                $data['pendingLeaves'] = (int) $this->db->value("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending' AND user_id <> ?", [$this->auth->id()]);
                $data['pendingExpenses'] = (int) $this->db->value("SELECT COUNT(*) FROM expense_reports WHERE status = 'submitted' AND user_id <> ?", [$this->auth->id()]);
            }
            $data['awayToday'] = $this->db->all(
                "SELECT u.name, l.type, l.end_date FROM leave_requests l JOIN users u ON u.id = l.user_id
                 WHERE l.status = 'approved' AND l.start_date <= ? AND l.end_date >= ? ORDER BY u.name",
                [date('Y-m-d'), date('Y-m-d')]
            );
        }

        return $this->view('dashboard/index', $data);
    }
}
