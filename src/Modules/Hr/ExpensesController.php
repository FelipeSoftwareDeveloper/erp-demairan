<?php

declare(strict_types=1);

namespace App\Modules\Hr;

use App\Core\Controller;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;
use RuntimeException;

final class ExpensesController extends Controller
{
    public function index(Request $request): Response
    {
        $seesAll = $this->auth->can('approve');
        $where = [];
        $params = [];
        if (!$seesAll || $request->str('scope') === 'mine') {
            $where[] = 'r.user_id = ?';
            $params[] = $this->auth->id();
        }
        $status = $request->str('status');
        if (array_key_exists($status, Labels::GROUPS['expense_status'])) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        $sql = 'SELECT r.*, u.name AS user_name, p.code AS project_code,
                       (SELECT COUNT(*) FROM expense_items i WHERE i.report_id = r.id) AS items_count
                FROM expense_reports r JOIN users u ON u.id = r.user_id LEFT JOIN projects p ON p.id = r.project_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        return $this->view('hr/expenses/index', [
            'title' => 'Reembolsos',
            'page' => $this->db->paginate($sql, $params, "CASE WHEN r.status = 'submitted' THEN 0 ELSE 1 END, r.id DESC", max(1, $request->int('page', 1))),
            'status' => $status,
            'scope' => $request->str('scope'),
            'seesAll' => $seesAll,
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('hr/expenses/form', [
            'title' => 'Novo relatório de reembolso',
            'projects' => $this->projectOptions(),
        ]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'title' => 'required|max:190',
            'project_id' => 'int',
        ], ['title' => 'Título', 'project_id' => 'Projeto'], '/hr/expenses/create');

        if ($data['project_id'] && !$this->db->value('SELECT id FROM projects WHERE id = ?', [$data['project_id']])) {
            $this->fail(['project_id' => 'Projeto não encontrado.'], '/hr/expenses/create');
        }

        // Validate every line (and its receipt) before writing anything.
        $rows = $request->array('items');
        $files = $this->normalizeFiles($request->files['receipts'] ?? []);
        $items = [];
        $errors = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row) || (trim((string) ($row['description'] ?? '')) === '' && trim((string) ($row['amount'] ?? '')) === '')) {
                continue;
            }
            [$item, $error] = $this->parseItem($row, $files[$i] ?? null);
            if ($error) {
                $errors["items.$i"] = 'Linha ' . ((int) $i + 1) . ': ' . $error;
            } else {
                $items[] = $item;
            }
        }
        if (!$items && !$errors) {
            $errors['items'] = 'Adicione pelo menos uma despesa.';
        }
        if ($errors) {
            $this->fail($errors, '/hr/expenses/create', reset($errors));
        }

        $submit = $request->str('action') === 'submit';
        $id = $this->db->transaction(function (Database $db) use ($data, $items, $submit): int {
            $now = $this->now();
            $id = $db->insert('expense_reports', [
                'user_id' => $this->auth->id(),
                'project_id' => $data['project_id'],
                'title' => $data['title'],
                'status' => $submit ? 'submitted' : 'draft',
                'submitted_at' => $submit ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($items as $item) {
                $db->insert('expense_items', ['report_id' => $id] + $this->storeReceipt($item));
            }
            (new HrService($db))->recalcExpenseTotal($id);
            return $id;
        });

        return $this->redirect("/hr/expenses/$id", $submit ? 'Relatório enviado para aprovação.' : 'Rascunho salvo.');
    }

    public function show(Request $request, int $id): Response
    {
        $report = $this->loadReport($id);
        return $this->view('hr/expenses/show', [
            'title' => $report['title'],
            'report' => $report,
            'items' => $this->db->all('SELECT * FROM expense_items WHERE report_id = ? ORDER BY spent_on, id', [$id]),
            'isOwner' => (int) $report['user_id'] === $this->auth->id(),
            'costs' => $this->auth->can('finance')
                ? $this->db->all('SELECT id, description, amount FROM costs WHERE source = ? AND reference = ?', ['expense', "expense:$id"])
                : [],
        ]);
    }

    public function addItem(Request $request, int $id): Response
    {
        $report = $this->loadReport($id);
        $this->assertOwnerDraft($report);
        [$item, $error] = $this->parseItem($request->body, $this->normalizeFiles($request->files['receipt'] ?? [])[0] ?? null);
        if ($error) {
            $this->fail(['item' => $error], "/hr/expenses/$id", $error);
        }
        $this->db->transaction(function (Database $db) use ($id, $item): void {
            $db->insert('expense_items', ['report_id' => $id] + $this->storeReceipt($item));
            (new HrService($db))->recalcExpenseTotal($id);
        });
        return $this->redirect("/hr/expenses/$id", 'Despesa adicionada.');
    }

    public function deleteItem(Request $request, int $itemId): Response
    {
        $item = $this->findOrFail('expense_items', $itemId);
        $report = $this->loadReport((int) $item['report_id']);
        $this->assertOwnerDraft($report);
        $this->db->transaction(function (Database $db) use ($item): void {
            $db->delete('expense_items', 'id = ?', [$item['id']]);
            (new HrService($db))->recalcExpenseTotal((int) $item['report_id']);
        });
        $this->removeReceipt($item['receipt_path']);
        return $this->redirect('/hr/expenses/' . $item['report_id'], 'Despesa removida.');
    }

    public function receipt(Request $request, int $itemId): Response
    {
        $item = $this->findOrFail('expense_items', $itemId);
        $this->loadReport((int) $item['report_id']); // access check
        $file = $this->receiptDir() . '/' . basename((string) $item['receipt_path']);
        if (!$item['receipt_path'] || !is_file($file)) {
            throw new HttpException(404, 'Comprovante não encontrado.');
        }
        return Response::file($file, (string) $item['receipt_mime'], (string) ($item['receipt_name'] ?: basename($file)));
    }

    public function submit(Request $request, int $id): Response
    {
        $report = $this->loadReport($id);
        $this->assertOwnerDraft($report);
        if ((int) $this->db->value('SELECT COUNT(*) FROM expense_items WHERE report_id = ?', [$id]) === 0) {
            return $this->redirect("/hr/expenses/$id", 'Adicione pelo menos uma despesa antes de enviar.', 'danger');
        }
        $this->db->update('expense_reports', [
            'status' => 'submitted',
            'submitted_at' => $this->now(),
            'decision_note' => null,
            'updated_at' => $this->now(),
        ], 'id = ?', [$id]);
        return $this->redirect("/hr/expenses/$id", 'Relatório enviado para aprovação.');
    }

    public function decide(Request $request, int $id): Response
    {
        $approve = $request->str('decision') === 'approve';
        $note = mb_substr($request->str('note'), 0, 2000) ?: null;
        if (!$approve && $note === null) {
            return $this->redirect("/hr/expenses/$id", 'Explique o motivo da recusa para o colaborador.', 'danger');
        }
        try {
            (new HrService($this->db))->decideExpense($id, (int) $this->auth->id(), $approve, $note);
        } catch (RuntimeException $e) {
            return $this->redirect("/hr/expenses/$id", $e->getMessage(), 'danger');
        }
        return $this->redirect("/hr/expenses/$id", $approve ? 'Relatório aprovado e lançado nos custos.' : 'Relatório recusado.');
    }

    public function reimburse(Request $request, int $id): Response
    {
        $report = $this->findOrFail('expense_reports', $id);
        if ($report['status'] !== 'approved') {
            return $this->redirect("/hr/expenses/$id", 'Só relatórios aprovados podem ser marcados como reembolsados.', 'danger');
        }
        $this->db->update('expense_reports', ['status' => 'reimbursed', 'reimbursed_at' => date('Y-m-d'), 'updated_at' => $this->now()], 'id = ?', [$id]);
        return $this->redirect("/hr/expenses/$id", 'Reembolso registrado.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $report = $this->loadReport($id);
        $this->assertOwnerDraft($report);
        $receipts = $this->db->all('SELECT receipt_path FROM expense_items WHERE report_id = ?', [$id]);
        $this->db->delete('expense_reports', 'id = ?', [$id]);
        foreach ($receipts as $r) {
            $this->removeReceipt($r['receipt_path']);
        }
        return $this->redirect('/hr/expenses', 'Relatório excluído.');
    }

    /** @return array<string, mixed> */
    private function loadReport(int $id): array
    {
        $report = $this->db->one(
            'SELECT r.*, u.name AS user_name, a.name AS approver_name, p.code AS project_code, p.name AS project_name
             FROM expense_reports r JOIN users u ON u.id = r.user_id
             LEFT JOIN users a ON a.id = r.approver_id LEFT JOIN projects p ON p.id = r.project_id
             WHERE r.id = ?',
            [$id]
        ) ?? throw new HttpException(404);
        if ((int) $report['user_id'] !== $this->auth->id() && !$this->auth->can('approve') && !$this->auth->can('finance')) {
            throw new HttpException(403);
        }
        return $report;
    }

    /** Drafts and rejected reports can be changed (and resubmitted) by their owner only. */
    private function assertOwnerDraft(array $report): void
    {
        $statuses = ['draft', 'rejected'];
        if ((int) $report['user_id'] !== $this->auth->id()) {
            throw new HttpException(403, 'Só quem criou o relatório pode alterá-lo.');
        }
        if (!in_array($report['status'], $statuses, true)) {
            throw new HttpException(403, 'Relatórios enviados ou aprovados não podem ser alterados.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $file
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function parseItem(array $row, ?array $file): array
    {
        $description = trim((string) ($row['description'] ?? ''));
        $amount = parse_decimal((string) ($row['amount'] ?? ''));
        $date = (string) ($row['spent_on'] ?? '');
        $category = (string) ($row['category'] ?? '');

        if ($description === '' || mb_strlen($description) > 255) {
            return [[], 'descreva a despesa (até 255 caracteres).'];
        }
        if ($amount === null || (float) $amount <= 0) {
            return [[], 'informe um valor maior que zero.'];
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
            return [[], 'informe a data da despesa (não pode estar no futuro).'];
        }
        if (!array_key_exists($category, Labels::GROUPS['expense_category'])) {
            return [[], 'escolha uma categoria.'];
        }

        $receipt = null;
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $config = $this->app->config['uploads'];
            if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                return [[], 'não conseguimos receber o comprovante. Tente de novo.'];
            }
            if ($file['size'] > $config['max_bytes']) {
                return [[], 'o comprovante passa de 5 MB.'];
            }
            // Trust the file content, never the browser's declared type or the extension.
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
            if (!isset($config['mimes'][$mime])) {
                return [[], 'o comprovante deve ser PDF, JPG, PNG ou WEBP.'];
            }
            $receipt = ['tmp' => $file['tmp_name'], 'mime' => $mime, 'ext' => $config['mimes'][$mime], 'name' => mb_substr(basename((string) $file['name']), 0, 255)];
        }

        return [[
            'spent_on' => $date,
            'category' => $category,
            'description' => $description,
            'amount' => $amount,
            'receipt' => $receipt,
        ], null];
    }

    /** Moves the uploaded receipt to private storage with a random name. */
    private function storeReceipt(array $item): array
    {
        $receipt = $item['receipt'];
        unset($item['receipt']);
        if ($receipt === null) {
            return $item;
        }
        $dir = $this->receiptDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $name = bin2hex(random_bytes(16)) . '.' . $receipt['ext'];
        if (!move_uploaded_file($receipt['tmp'], "$dir/$name")) {
            throw new RuntimeException('Falha ao salvar o comprovante.');
        }
        return $item + ['receipt_path' => $name, 'receipt_name' => $receipt['name'], 'receipt_mime' => $receipt['mime']];
    }

    private function removeReceipt(?string $name): void
    {
        if ($name) {
            $file = $this->receiptDir() . '/' . basename($name);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function receiptDir(): string
    {
        return $this->app->config['uploads']['path'] . '/receipts';
    }

    /**
     * Turns PHP's $_FILES layout (name[i], tmp_name[i]…) into a list of files.
     *
     * @return array<int|string, array<string, mixed>>
     */
    private function normalizeFiles(array $files): array
    {
        if (!isset($files['name'])) {
            return [];
        }
        if (!is_array($files['name'])) {
            return [0 => $files];
        }
        $out = [];
        foreach ($files['name'] as $key => $name) {
            $out[$key] = [
                'name' => $name,
                'type' => $files['type'][$key] ?? '',
                'tmp_name' => $files['tmp_name'][$key] ?? '',
                'error' => $files['error'][$key] ?? UPLOAD_ERR_NO_FILE,
                'size' => $files['size'][$key] ?? 0,
            ];
        }
        return $out;
    }
}
