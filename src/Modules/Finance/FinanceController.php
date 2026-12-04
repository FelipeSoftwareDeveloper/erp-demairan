<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;

final class FinanceController extends Controller
{
    public function index(Request $request): Response
    {
        $period = $request->str('period', 'year');
        [$from, $to, $label] = match ($period) {
            'month' => [date('Y-m-01'), date('Y-m-t'), 'Este mês'],
            'last_month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month')), 'Mês passado'],
            'quarter' => [date('Y-m-01', strtotime('first day of -2 months')), date('Y-m-t'), 'Últimos 3 meses'],
            'custom' => $this->customRange($request),
            default => [date('Y-01-01'), date('Y-12-31'), 'Este ano'],
        };
        if ($period === 'custom' && $from === null) {
            $period = 'year';
            [$from, $to, $label] = [date('Y-01-01'), date('Y-12-31'), 'Este ano'];
        }

        $finance = new FinanceService($this->db);
        $payrollBooked = (int) $this->db->value(
            'SELECT COUNT(*) FROM costs WHERE source = ? AND reference LIKE ?',
            ['payroll', 'payroll:' . date('Y-m') . ':%']
        );

        return $this->view('finance/index', [
            'title' => 'Visão financeira',
            'period' => $period,
            'periodLabel' => $label,
            'from' => $from,
            'to' => $to,
            'summary' => $finance->summary($from, $to),
            'monthly' => $finance->monthly(12),
            'byCategory' => $finance->costsByCategory($from, $to),
            'byProject' => $finance->byProject($from, $to),
            'byClient' => $finance->byClient($from, $to),
            'payrollBooked' => $payrollBooked,
            'currentMonth' => date('Y-m'),
        ]);
    }

    public function payroll(Request $request): Response
    {
        $month = $request->str('month', date('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > date('Y-m')) {
            return $this->redirect('/finance', 'Escolha um mês válido, até o mês atual.', 'danger');
        }
        $count = (new FinanceService($this->db))->bookPayroll($month);
        $label = MONTHS_PT[(int) substr($month, 5, 2)] . '/' . substr($month, 0, 4);
        return $this->redirect(
            '/finance',
            $count > 0 ? "Folha de $label lançada: $count colaboradores." : "A folha de $label já estava lançada para todos.",
        );
    }

    /** @return array{0: ?string, 1: ?string, 2: string} */
    private function customRange(Request $request): array
    {
        $from = $request->str('from');
        $to = $request->str('to');
        $valid = static fn (string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
        if (!$valid($from) || !$valid($to) || $from > $to) {
            return [null, null, ''];
        }
        return [$from, $to, date_br($from) . ' a ' . date_br($to)];
    }
}
