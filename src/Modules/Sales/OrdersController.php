<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;
use RuntimeException;

final class OrdersController extends Controller
{
    public function index(Request $request): Response
    {
        $where = [];
        $params = [];
        if (($q = $request->str('q')) !== '') {
            $where[] = '(' . $this->db->like('o.number') . ' OR ' . $this->db->like('o.title') . ' OR ' . $this->db->like('c.name') . ')';
            array_push($params, ...array_fill(0, 3, '%' . mb_strtolower($q) . '%'));
        }
        $status = $request->str('status');
        if (array_key_exists($status, Labels::GROUPS['order_status'])) {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }
        $sql = "SELECT o.*, c.name AS contact_name,
                       (SELECT COALESCE(SUM(i.amount), 0) FROM invoices i WHERE i.order_id = o.id AND i.status <> 'cancelled') AS invoiced
                FROM orders o JOIN contacts c ON c.id = o.contact_id"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        return $this->view('sales/orders/index', [
            'title' => 'Pedidos',
            'page' => $this->db->paginate($sql, $params, 'o.id DESC', max(1, $request->int('page', 1))),
            'q' => $q,
            'status' => $status,
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $order = $this->db->one(
            'SELECT o.*, c.name AS contact_name, c.document AS contact_document, p.number AS proposal_number,
                    pr.code AS project_code, pr.name AS project_name
             FROM orders o JOIN contacts c ON c.id = o.contact_id
             LEFT JOIN proposals p ON p.id = o.proposal_id LEFT JOIN projects pr ON pr.id = o.project_id
             WHERE o.id = ?',
            [$id]
        ) ?? throw new HttpException(404);

        (new SalesService($this->db))->refreshOverdue();
        return $this->view('sales/orders/show', [
            'title' => 'Pedido ' . $order['number'],
            'order' => $order,
            'items' => $this->db->all('SELECT * FROM order_items WHERE order_id = ? ORDER BY position', [$id]),
            'invoices' => $this->db->all('SELECT * FROM invoices WHERE order_id = ? ORDER BY issue_date, id', [$id]),
            'remaining' => (new SalesService($this->db))->uninvoiced($order),
        ]);
    }

    public function status(Request $request, int $id): Response
    {
        $order = $this->findOrFail('orders', $id);
        $target = $request->str('status');
        $allowed = [
            'open' => ['in_progress', 'cancelled'],
            'in_progress' => ['delivered', 'cancelled', 'open'],
            'delivered' => ['in_progress'],
            'cancelled' => ['open'],
        ];
        if (!in_array($target, $allowed[$order['status']] ?? [], true)) {
            return $this->redirect("/sales/orders/$id", 'Esta mudança de status não é permitida.', 'danger');
        }
        if ($target === 'cancelled') {
            $paid = (float) $this->db->value("SELECT COALESCE(SUM(paid_amount), 0) FROM invoices WHERE order_id = ? AND status <> 'cancelled'", [$id]);
            if ($paid > 0) {
                return $this->redirect("/sales/orders/$id", 'Há pagamentos recebidos neste pedido. Estorne-os antes de cancelar.', 'danger');
            }
            $this->db->update('invoices', ['status' => 'cancelled', 'updated_at' => $this->now()], "order_id = ? AND status <> 'paid'", [$id]);
        }
        $this->db->update('orders', ['status' => $target, 'updated_at' => $this->now()], 'id = ?', [$id]);
        return $this->redirect("/sales/orders/$id", 'Pedido marcado como ' . mb_strtolower(Labels::label('order_status', $target)) . '.');
    }

    public function invoice(Request $request, int $id): Response
    {
        $order = $this->findOrFail('orders', $id);
        if ($order['status'] === 'cancelled') {
            return $this->redirect("/sales/orders/$id", 'Pedidos cancelados não podem ser faturados.', 'danger');
        }
        $back = "/sales/orders/$id#invoices";
        $data = $this->validate($request, [
            'amount' => 'required|money|min:0.01',
            'issue_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:issue_date',
            'description' => 'max:190',
            'notes' => 'max:2000',
        ], ['amount' => 'Valor', 'issue_date' => 'Emissão', 'due_date' => 'Vencimento', 'description' => 'Descrição', 'notes' => 'Observações'], $back);

        try {
            $invoiceId = (new SalesService($this->db))->createInvoice($order, $data);
        } catch (RuntimeException $e) {
            $this->fail(['amount' => $e->getMessage()], $back, $e->getMessage());
        }
        return $this->redirect("/sales/invoices/$invoiceId", 'Fatura emitida.');
    }
}
