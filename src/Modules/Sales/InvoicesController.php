<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;

final class InvoicesController extends Controller
{
    private function service(): SalesService
    {
        return new SalesService($this->db);
    }

    public function index(Request $request): Response
    {
        $this->service()->refreshOverdue();
        $where = [];
        $params = [];
        if (($q = $request->str('q')) !== '') {
            $where[] = '(' . $this->db->like('i.number') . ' OR ' . $this->db->like('c.name') . ' OR ' . $this->db->like('i.description') . ')';
            array_push($params, ...array_fill(0, 3, '%' . mb_strtolower($q) . '%'));
        }
        $status = $request->str('status');
        if (array_key_exists($status, Labels::GROUPS['invoice_status'])) {
            $where[] = 'i.status = ?';
            $params[] = $status;
        } elseif ($status === 'open') {
            $where[] = "i.status IN ('pending', 'partial', 'overdue')";
        }
        $sql = 'SELECT i.*, c.name AS contact_name, o.number AS order_number
                FROM invoices i JOIN contacts c ON c.id = i.contact_id JOIN orders o ON o.id = i.order_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        $summary = $this->db->one(
            "SELECT
                COALESCE(SUM(CASE WHEN status IN ('pending', 'partial') THEN amount - paid_amount ELSE 0 END), 0) AS open_amount,
                COALESCE(SUM(CASE WHEN status = 'overdue' THEN amount - paid_amount ELSE 0 END), 0) AS overdue_amount,
                COALESCE(SUM(CASE WHEN status <> 'cancelled' THEN paid_amount ELSE 0 END), 0) AS received
             FROM invoices"
        );

        return $this->view('sales/invoices/index', [
            'title' => 'Faturas',
            'page' => $this->db->paginate($sql, $params, 'i.due_date DESC, i.id DESC', max(1, $request->int('page', 1))),
            'q' => $q,
            'status' => $status,
            'summary' => $summary,
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $this->service()->refreshInvoice($id);
        $invoice = $this->db->one(
            'SELECT i.*, c.name AS contact_name, c.document AS contact_document, c.email AS contact_email, o.number AS order_number, o.title AS order_title
             FROM invoices i JOIN contacts c ON c.id = i.contact_id JOIN orders o ON o.id = i.order_id WHERE i.id = ?',
            [$id]
        ) ?? throw new HttpException(404);

        return $this->view('sales/invoices/show', [
            'title' => 'Fatura ' . $invoice['number'],
            'invoice' => $invoice,
            'payments' => $this->db->all(
                'SELECT p.*, u.name AS user_name FROM payments p LEFT JOIN users u ON u.id = p.user_id WHERE p.invoice_id = ? ORDER BY p.paid_at, p.id',
                [$id]
            ),
            'balance' => round((float) $invoice['amount'] - (float) $invoice['paid_amount'], 2),
        ]);
    }

    public function addPayment(Request $request, int $id): Response
    {
        $invoice = $this->findOrFail('invoices', $id);
        $back = "/sales/invoices/$id#payments";
        if (in_array($invoice['status'], ['paid', 'cancelled'], true)) {
            return $this->redirect($back, 'Esta fatura não aceita novos pagamentos.', 'danger');
        }
        $data = $this->validate($request, [
            'amount' => 'required|money|min:0.01',
            'paid_at' => 'required|date',
            'method' => 'required|' . Labels::in('payment_method'),
            'reference' => 'max:100',
            'notes' => 'max:2000',
        ], ['amount' => 'Valor', 'paid_at' => 'Data do pagamento', 'method' => 'Meio', 'reference' => 'Referência', 'notes' => 'Observações'], $back);

        $balance = round((float) $invoice['amount'] - (float) $invoice['paid_amount'], 2);
        if ((float) $data['amount'] > $balance + 0.001) {
            $this->fail(['amount' => 'O valor passa do saldo em aberto (' . money($balance) . ').'], $back);
        }
        if ($data['paid_at'] > date('Y-m-d')) {
            $this->fail(['paid_at' => 'A data do pagamento não pode estar no futuro.'], $back);
        }

        $this->db->transaction(function () use ($id, $data): void {
            $this->db->insert('payments', $data + [
                'invoice_id' => $id,
                'user_id' => $this->auth->id(),
                'created_at' => $this->now(),
            ]);
            $this->service()->refreshInvoice($id);
        });
        return $this->redirect($back, 'Pagamento registrado.');
    }

    public function deletePayment(Request $request, int $id): Response
    {
        $this->authorize('manage');
        $payment = $this->findOrFail('payments', $id);
        $this->db->transaction(function () use ($payment): void {
            $this->db->delete('payments', 'id = ?', [$payment['id']]);
            $this->service()->refreshInvoice((int) $payment['invoice_id']);
        });
        return $this->redirect('/sales/invoices/' . $payment['invoice_id'] . '#payments', 'Pagamento estornado.');
    }

    public function cancel(Request $request, int $id): Response
    {
        $this->authorize('manage');
        $invoice = $this->findOrFail('invoices', $id);
        if ((float) $invoice['paid_amount'] > 0) {
            return $this->redirect("/sales/invoices/$id", 'Estorne os pagamentos antes de cancelar a fatura.', 'danger');
        }
        $this->db->update('invoices', ['status' => 'cancelled', 'updated_at' => $this->now()], 'id = ?', [$id]);
        return $this->redirect("/sales/invoices/$id", 'Fatura cancelada.');
    }

    public function payments(Request $request): Response
    {
        $where = [];
        $params = [];
        $method = $request->str('method');
        if (array_key_exists($method, Labels::GROUPS['payment_method'])) {
            $where[] = 'p.method = ?';
            $params[] = $method;
        }
        $from = $request->str('from');
        $to = $request->str('to');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $where[] = 'p.paid_at >= ?';
            $params[] = $from;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $where[] = 'p.paid_at <= ?';
            $params[] = $to;
        }
        $sql = 'SELECT p.*, i.number AS invoice_number, c.name AS contact_name
                FROM payments p JOIN invoices i ON i.id = p.invoice_id JOIN contacts c ON c.id = i.contact_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $total = (float) $this->db->value("SELECT COALESCE(SUM(amount), 0) FROM ($sql) t", $params);

        return $this->view('sales/invoices/payments', [
            'title' => 'Pagamentos recebidos',
            'page' => $this->db->paginate($sql, $params, 'p.paid_at DESC, p.id DESC', max(1, $request->int('page', 1)), 30),
            'method' => $method,
            'from' => $from,
            'to' => $to,
            'total' => $total,
        ]);
    }
}
