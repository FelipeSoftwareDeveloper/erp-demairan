<?php

declare(strict_types=1);

use App\Core\Database;
use App\Modules\Finance\FinanceService;
use App\Modules\Hr\HrService;
use App\Modules\Sales\SalesService;

/**
 * Sample data for a software company that sells its own SaaS apps and custom ERP work.
 * Dates are relative to today so the dashboard always looks current.
 *
 * Every demo user signs in with the password in DEMO_PASSWORD (see README).
 */
final class DemoSeeder
{
    public const DEMO_PASSWORD = 'Erp@2026';

    private string $now;
    /** @var array<string, int> */
    private array $users = [];
    /** @var array<string, int> */
    private array $contacts = [];
    /** @var array<string, int> */
    private array $products = [];
    /** @var array<string, int> */
    private array $projects = [];

    public function __construct(private readonly Database $db)
    {
        $this->now = date('Y-m-d H:i:s');
    }

    public function run(): void
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM users') > 0) {
            throw new RuntimeException('O banco já tem dados. Use migrate:fresh --seed para recomeçar.');
        }
        $this->db->transaction(function (): void {
            $this->users();
            $this->contacts();
            $this->products();
            $this->projects();
            $this->sales();
            $this->costs();
            $this->hr();
            $this->events();
        });
    }

    private function d(string $modifier, string $format = 'Y-m-d'): string
    {
        return date($format, strtotime($modifier));
    }

    private function users(): void
    {
        $hash = password_hash(self::DEMO_PASSWORD, PASSWORD_DEFAULT);
        $people = [
            'marina' => ['Marina Alves', 'marina@erp.local', 'admin', 'Diretoria', 'CEO', '-4 years', '24000'],
            'rafael' => ['Rafael Souza', 'rafael@erp.local', 'manager', 'Engenharia', 'Tech lead', '-3 years', '19000'],
            'juliana' => ['Juliana Prado', 'juliana@erp.local', 'manager', 'Comercial', 'Head de vendas', '-2 years', '14000'],
            'thiago' => ['Thiago Lima', 'thiago@erp.local', 'employee', 'Engenharia', 'Desenvolvedor backend', '-20 months', '11500'],
            'camila' => ['Camila Rocha', 'camila@erp.local', 'employee', 'Engenharia', 'Desenvolvedora frontend', '-14 months', '10500'],
            'bruno' => ['Bruno Martins', 'bruno@erp.local', 'employee', 'Suporte', 'Analista de suporte', '-10 months', '6800'],
        ];
        foreach ($people as $key => [$name, $email, $role, $dept, $position, $hired, $cost]) {
            $this->users[$key] = $this->db->insert('users', [
                'name' => $name, 'email' => $email, 'password_hash' => $hash, 'role' => $role,
                'department' => $dept, 'position' => $position, 'hire_date' => $this->d($hired),
                'monthly_cost' => $cost, 'vacation_days_per_year' => 30, 'active' => 1,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }
    }

    private function contacts(): void
    {
        $u = $this->users;
        $rows = [
            // key, type, name, trade, doc, email, phone, city, uf, person, stage, source, expected, supplier cat, owner
            ['subs', 'client', 'Repasses Loja de Apps (consolidado)', 'Assinaturas SaaS', null, 'financeiro@lojadeapps.example', null, 'São Paulo', 'SP', 'Equipe de parcerias', 'won', 'app_store', null, null, 'juliana'],
            ['ventura', 'client', 'Grupo Ventura Varejo S.A.', 'Ventura', '12.345.678/0001-90', 'ti@ventura.example', '(11) 3456-7800', 'Campinas', 'SP', 'Paulo Henrique (CTO)', 'won', 'referral', '96000', null, 'juliana'],
            ['aurora', 'client', 'Casa Aurora Decoração Ltda', 'Casa Aurora', '23.456.789/0001-01', 'contato@casaaurora.example', '(31) 3222-1100', 'Belo Horizonte', 'MG', 'Fernanda Dias', 'won', 'app_store', '22000', null, 'juliana'],
            ['verde', 'client', 'Mercado Verde Orgânicos', 'Mercado Verde', '34.567.890/0001-12', 'compras@mercadoverde.example', '(41) 3030-4040', 'Curitiba', 'PR', 'Rodrigo Nunes', 'won', 'website', '18000', null, 'juliana'],
            ['bemtevi', 'lead', 'Loja Bem-Te-Vi Moda', 'Bem-Te-Vi', '45.678.901/0001-23', 'gestao@bemtevi.example', '(21) 2555-8899', 'Rio de Janeiro', 'RJ', 'Larissa Costa', 'negotiation', 'app_store', '6900', null, 'juliana'],
            ['lume', 'lead', 'Ateliê Lume', null, null, 'ola@atelielume.example', '(48) 99876-1122', 'Florianópolis', 'SC', 'Bianca Lume', 'new', 'website', '1100', null, 'juliana'],
            ['pet', 'lead', 'Pet Pátio Comércio', 'Pet Pátio', null, 'contato@petpatio.example', '(51) 3311-2244', 'Porto Alegre', 'RS', 'Diego Ramos', 'qualified', 'event', '4800', null, 'juliana'],
            ['sabor', 'lead', 'Sabor de Minas Empório', null, '56.789.012/0001-34', 'loja@sabordeminas.example', '(31) 98765-4321', 'Juiz de Fora', 'MG', 'Helena Faria', 'proposal', 'referral', '14500', null, 'juliana'],
            ['techparts', 'lead', 'TechParts Distribuidora', 'TechParts', '67.890.123/0001-45', 'diretoria@techparts.example', '(19) 3777-6655', 'Sorocaba', 'SP', 'Marcos Teixeira', 'negotiation', 'outbound', '58000', null, 'marina'],
            ['farol', 'lead', 'Livraria Farol', null, null, 'farol@livrariafarol.example', '(85) 3222-9090', 'Fortaleza', 'CE', 'Sérgio Lima', 'lost', 'website', '3500', null, 'juliana'],
            ['nuvemsul', 'supplier', 'NuvemSul Hospedagem Ltda', 'NuvemSul', '78.901.234/0001-56', 'faturamento@nuvemsul.example', null, 'Porto Alegre', 'RS', 'Atendimento corporativo', null, null, null, 'cloud', 'rafael'],
            ['codehub', 'supplier', 'CodeHub Licenças de Software', 'CodeHub', null, 'billing@codehub.example', null, 'São Paulo', 'SP', null, null, null, null, 'license', 'rafael'],
            ['mensageria', 'supplier', 'MensageriaBR API', 'MensageriaBR', '89.012.345/0001-67', 'financeiro@mensageriabr.example', null, 'Recife', 'PE', null, null, null, null, 'api', 'rafael'],
            ['traco', 'supplier', 'Estúdio Traço UX', 'Traço', '90.123.456/0001-78', 'ola@estudiotraco.example', '(11) 98888-7777', 'São Paulo', 'SP', 'Renata Traço', null, null, null, 'service', 'rafael'],
            ['tecnoequip', 'supplier', 'TecnoEquip Informática', 'TecnoEquip', '01.234.567/0001-89', 'vendas@tecnoequip.example', '(11) 4004-1234', 'Barueri', 'SP', null, null, null, null, 'hardware', 'marina'],
            ['vitrine', 'partner', 'Agência Vitrine Digital', 'Vitrine', null, 'parcerias@vitrinedigital.example', '(11) 97777-6666', 'São Paulo', 'SP', 'André Vitrine', null, 'referral', null, null, 'juliana'],
        ];
        foreach ($rows as [$key, $type, $name, $trade, $doc, $email, $phone, $city, $uf, $person, $stage, $source, $expected, $cat, $owner]) {
            $this->contacts[$key] = $this->db->insert('contacts', [
                'type' => $type, 'name' => $name, 'trade_name' => $trade, 'document' => $doc, 'email' => $email,
                'phone' => $phone, 'city' => $city, 'state' => $uf, 'contact_person' => $person,
                'funnel_stage' => $stage, 'lead_source' => $source, 'expected_value' => $expected,
                'supplier_category' => $cat, 'owner_id' => $this->users[$owner],
                'created_at' => $this->d('-' . random_int(30, 300) . ' days', 'Y-m-d H:i:s'), 'updated_at' => $this->now,
            ]);
        }

        $interactions = [
            ['ventura', 'juliana', 'meeting', 'Kick-off da customização', 'Alinhamos escopo do módulo de compras e o cronograma de entregas.', '-75 days'],
            ['ventura', 'rafael', 'call', 'Revisão da sprint 3', 'Cliente aprovou as telas de pedidos de compra.', '-12 days'],
            ['bemtevi', 'juliana', 'whatsapp', 'Dúvidas sobre o plano Enterprise', 'Quer avisos por WhatsApp e relatório de demanda reprimida.', '-6 days'],
            ['bemtevi', 'juliana', 'email', 'Proposta aprovada pelo cliente', 'Larissa confirmou por e-mail. Falta gerar o pedido.', '-1 day'],
            ['techparts', 'marina', 'meeting', 'Apresentação do Demairan ERP', 'Interesse em 15 licenças e módulo fiscal. Pediram desconto anual.', '-9 days'],
            ['sabor', 'juliana', 'call', 'Levantamento de necessidades', 'Loja na Nuvemshop, 1.200 SKUs. Quer integração com o ERP atual.', '-15 days'],
            ['pet', 'juliana', 'email', 'Envio de material', 'Enviamos o estudo de caso da Casa Aurora.', '-4 days'],
            ['farol', 'juliana', 'note', 'Perdido para concorrente', 'Escolheram uma solução mais barata, sem integração.', '-40 days'],
        ];
        foreach ($interactions as [$contact, $user, $kind, $subject, $body, $when]) {
            $this->db->insert('interactions', [
                'contact_id' => $this->contacts[$contact], 'user_id' => $this->users[$user], 'kind' => $kind,
                'subject' => $subject, 'body' => $body, 'occurred_at' => $this->d($when, 'Y-m-d 10:30:00'), 'created_at' => $this->now,
            ]);
        }
    }

    private function products(): void
    {
        $rows = [
            // sku, name, type, unit, cycle, price, cost, track, qty, min, description
            ['AVM-PRO', 'Avise-me Pro', 'saas_plan', 'month', 'monthly', '89.90', '12.00', 0, 0, 0, 'Aviso de reestoque por e-mail para lojas Nuvemshop e outras plataformas.'],
            ['AVM-ENT', 'Avise-me Enterprise', 'saas_plan', 'month', 'monthly', '249.90', '35.00', 0, 0, 0, 'Avisos por e-mail e WhatsApp, relatórios de demanda e múltiplas lojas.'],
            ['FRG-STD', 'Frete Grátis Inteligente', 'saas_plan', 'month', 'monthly', '59.90', '6.00', 0, 0, 0, 'Barra de frete grátis com metas por região.'],
            ['CWA-STD', 'Carrinho WhatsApp', 'saas_plan', 'month', 'monthly', '79.90', '18.00', 0, 0, 0, 'Recuperação de carrinho abandonado pelo WhatsApp.'],
            ['ERP-LIC', 'Demairan ERP · licença anual', 'software', 'license', 'yearly', '4800.00', '0', 1, 0, 5, 'Licença anual por usuário do ERP. Estoque = licenças disponíveis no lote contratado.'],
            ['ERP-FIS', 'Módulo fiscal (NF-e e NFS-e)', 'module', 'license', 'yearly', '1200.00', '180.00', 0, 0, 0, 'Emissão de notas fiscais integrada ao ERP.'],
            ['SRV-IMP', 'Implantação e configuração', 'service', 'project', 'once', '3500.00', '0', 0, 0, 0, 'Configuração inicial, importação de dados e treinamento.'],
            ['SRV-DEV', 'Hora de desenvolvimento', 'service', 'hour', 'hourly', '180.00', '0', 0, 0, 0, 'Customização e novas funcionalidades sob demanda.'],
            ['SRV-INT', 'Integração com marketplace / ERP', 'service', 'project', 'once', '6500.00', '0', 0, 0, 0, 'Integração de pedidos, estoque e catálogo.'],
            ['SRV-SUP', 'Suporte premium mensal', 'service', 'month', 'monthly', '900.00', '0', 0, 0, 0, 'Atendimento prioritário com SLA de 4 horas úteis.'],
            ['HW-NOTE', 'Notebook de desenvolvimento', 'item', 'unit', 'once', '0', '9800.00', 1, 0, 1, 'Equipamento da equipe, controlado por patrimônio.'],
            ['LIC-IDE', 'Licença de IDE (assento)', 'item', 'license', 'yearly', '0', '1100.00', 1, 0, 2, 'Assentos de IDE comprados em lote para a equipe.'],
        ];
        foreach ($rows as [$sku, $name, $type, $unit, $cycle, $price, $cost, $track, $qty, $min, $desc]) {
            $this->products[$sku] = $this->db->insert('products', [
                'sku' => $sku, 'name' => $name, 'type' => $type, 'description' => $desc, 'unit' => $unit,
                'billing_cycle' => $cycle, 'price' => $price, 'unit_cost' => $cost, 'track_stock' => $track,
                'stock_qty' => (string) $qty, 'min_stock' => (string) $min, 'active' => 1,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }

        $movements = [
            ['ERP-LIC', 'in', 50, 'Lote anual de licenças contratado', 'LOTE-2026', '-120 days'],
            ['ERP-LIC', 'out', 8, 'Licenças alocadas ao Grupo Ventura', 'PED Ventura', '-70 days'],
            ['ERP-LIC', 'out', 3, 'Licenças alocadas ao Mercado Verde', 'PED Mercado Verde', '-20 days'],
            ['HW-NOTE', 'in', 6, 'Compra de notebooks', 'NF 4471', '-200 days'],
            ['HW-NOTE', 'out', 5, 'Entregues à equipe', 'Patrimônio', '-190 days'],
            ['LIC-IDE', 'in', 8, 'Compra de assentos', 'NF 1208', '-150 days'],
            ['LIC-IDE', 'out', 7, 'Atribuídos à equipe de engenharia', null, '-149 days'],
        ];
        $balance = [];
        foreach ($movements as [$sku, $dir, $qty, $reason, $ref, $when]) {
            $balance[$sku] = ($balance[$sku] ?? 0) + ($dir === 'in' ? $qty : -$qty);
            $this->db->insert('stock_movements', [
                'product_id' => $this->products[$sku], 'direction' => $dir, 'quantity' => (string) $qty,
                'balance_after' => (string) $balance[$sku], 'reason' => $reason, 'reference' => $ref,
                'user_id' => $this->users['rafael'], 'moved_at' => $this->d($when, 'Y-m-d 09:00:00'),
            ]);
        }
        foreach ($balance as $sku => $qty) {
            $this->db->update('products', ['stock_qty' => (string) $qty], 'id = ?', [$this->products[$sku]]);
        }
    }

    private function projects(): void
    {
        $rows = [
            ['PRJ-AVM', 'Avise-me (produto)', null, 'AVM-PRO', 'active', '180000', '-18 months', null, 'Evolução e operação do app Avise-me.'],
            ['PRJ-ERP', 'Demairan ERP (produto)', null, 'ERP-LIC', 'active', '250000', '-10 months', '+8 months', 'Desenvolvimento do ERP próprio.'],
            ['PRJ-VEN', 'Customização ERP · Grupo Ventura', 'ventura', null, 'active', '85000', '-80 days', '+60 days', 'Módulo de compras e integração com o WMS do cliente.'],
            ['PRJ-AUR', 'Integração marketplace · Casa Aurora', 'aurora', null, 'done', '22000', '-150 days', '-60 days', 'Integração de catálogo e pedidos.'],
            ['PRJ-VER', 'Implantação ERP · Mercado Verde', 'verde', 'ERP-LIC', 'active', '15000', '-25 days', '+35 days', 'Implantação de 3 licenças do ERP com módulo fiscal.'],
        ];
        foreach ($rows as [$code, $name, $client, $product, $status, $budget, $start, $end, $desc]) {
            $this->projects[$code] = $this->db->insert('projects', [
                'code' => $code, 'name' => $name,
                'client_id' => $client ? $this->contacts[$client] : null,
                'product_id' => $product ? $this->products[$product] : null,
                'status' => $status, 'budget' => $budget, 'start_date' => $this->d($start),
                'end_date' => $end ? $this->d($end) : null, 'description' => $desc,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: float|int, 4: float|int}> $items  kind, sku|null, description, qty, price */
    private function proposal(string $contact, ?string $project, string $title, string $status, array $items, float $discount, string $created): int
    {
        $sales = new SalesService($this->db);
        $createdAt = $this->d($created, 'Y-m-d H:i:s');
        $id = $this->db->insert('proposals', [
            'number' => 'tmp-' . bin2hex(random_bytes(6)), 'contact_id' => $this->contacts[$contact],
            'project_id' => $project ? $this->projects[$project] : null, 'title' => $title, 'status' => 'draft',
            'valid_until' => date('Y-m-d', strtotime($createdAt . ' +30 days')),
            'scope' => "Escopo: $title. Inclui reuniões de alinhamento quinzenais e homologação com o cliente.",
            'terms' => 'Pagamento conforme cronograma de faturas. Valores sem impostos retidos.',
            'owner_id' => $this->users['juliana'], 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $rows = [];
        foreach ($items as $i => [$kind, $sku, $desc, $qty, $price]) {
            $rows[] = [
                'product_id' => $sku ? $this->products[$sku] : null, 'kind' => $kind, 'description' => $desc,
                'quantity' => number_format($qty, 2, '.', ''), 'unit_price' => number_format($price, 2, '.', ''),
                'total' => number_format($qty * $price, 2, '.', ''), 'position' => $i,
            ];
        }
        $subtotal = $sales->replaceItems('proposal_items', 'proposal_id', $id, $rows);
        $this->db->update('proposals', [
            'number' => $sales->number('PROP', $id, $createdAt),
            'status' => $status === 'converted' ? 'approved' : $status,
            'subtotal' => number_format($subtotal, 2, '.', ''),
            'discount' => number_format($discount, 2, '.', ''),
            'total' => number_format($subtotal - $discount, 2, '.', ''),
            'sent_at' => $status !== 'draft' ? date('Y-m-d H:i:s', strtotime($createdAt . ' +1 day')) : null,
            'decided_at' => in_array($status, ['approved', 'rejected', 'converted'], true) ? date('Y-m-d H:i:s', strtotime($createdAt . ' +5 days')) : null,
        ], 'id = ?', [$id]);
        return $id;
    }

    private function convert(int $proposalId, string $orderDate, string $status): array
    {
        $sales = new SalesService($this->db);
        $orderId = $sales->convertProposal($proposalId);
        $this->db->update('orders', ['order_date' => $this->d($orderDate), 'status' => $status], 'id = ?', [$orderId]);
        $this->db->update('proposals', ['updated_at' => $this->d($orderDate, 'Y-m-d H:i:s')], 'id = ?', [$proposalId]);
        return $this->db->find('orders', $orderId);
    }

    /** @param list<array{0: float, 1: string, 2: string, 3?: list<array{0: float, 1: string, 2: string}>}> $invoices amount, issue, due, payments[amount, date, method] */
    private function bill(array $order, array $invoices): void
    {
        $sales = new SalesService($this->db);
        foreach ($invoices as $n => $inv) {
            $id = $sales->createInvoice($order, [
                'amount' => number_format($inv[0], 2, '.', ''), 'issue_date' => $this->d($inv[1]),
                'due_date' => $this->d($inv[2]), 'description' => $order['title'] . ' · parcela ' . ($n + 1), 'notes' => null,
            ]);
            foreach ($inv[3] ?? [] as [$amount, $date, $method]) {
                $this->db->insert('payments', [
                    'invoice_id' => $id, 'amount' => number_format($amount, 2, '.', ''), 'paid_at' => $this->d($date),
                    'method' => $method, 'reference' => strtoupper($method) . '-' . random_int(10000, 99999),
                    'user_id' => $this->users['marina'], 'created_at' => $this->now,
                ]);
            }
            $sales->refreshInvoice($id);
        }
    }

    private function sales(): void
    {
        // Monthly SaaS subscription payouts, billed as one recurring order.
        $subsMonths = [];
        $subsTotal = 0.0;
        for ($i = 5; $i >= 0; $i--) {
            $amount = 104000 + (5 - $i) * 4300 + random_int(0, 2500);
            $monthStart = strtotime("first day of -$i months");
            $due = date('Y-m-10', $monthStart);
            $paidOn = $due > date('Y-m-d') ? date('Y-m-d') : $due;
            $subsMonths[] = [$amount, date('Y-m-01', $monthStart), $due, $paidOn];
            $subsTotal += $amount;
        }
        $subsTotal += 131000; // next month's payout, not yet billed
        $subsProposal = $this->proposal('subs', 'PRJ-AVM', 'Assinaturas SaaS · repasses da loja de apps', 'converted', [
            ['subscription', null, 'Repasses mensais consolidados das assinaturas (Avise-me, Frete Grátis, Carrinho WhatsApp)', 1, $subsTotal],
        ], 0, '-6 months');
        $subsOrder = $this->convert($subsProposal, 'first day of -5 months', 'in_progress');
        $this->bill($subsOrder, array_map(fn ($m) => [$m[0], $m[1], $m[2], [[$m[0], $m[3], 'transfer']]], $subsMonths));

        // Grupo Ventura: custom ERP work, three installments.
        $ventura = $this->proposal('ventura', 'PRJ-VEN', 'Customização do ERP e módulo de compras', 'converted', [
            ['implementation', 'SRV-IMP', 'Implantação e configuração do ambiente', 1, 3500],
            ['development', 'SRV-DEV', 'Desenvolvimento do módulo de compras', 420, 180],
            ['license', 'ERP-LIC', 'Licenças anuais do Demairan ERP', 8, 4800],
            ['support', 'SRV-SUP', 'Suporte premium (3 meses)', 3, 900],
        ], 2700, '-85 days');
        $order = $this->convert($ventura, '-78 days', 'in_progress');
        $third = round(((float) $order['total']) / 3, 2);
        $this->bill($order, [
            [$third, '-75 days', '-60 days', [[$third, '-61 days', 'boleto']]],
            [$third, '-40 days', '-25 days', [[20000, '-24 days', 'pix']]],
            [round((float) $order['total'] - 2 * $third, 2), '-5 days', '+25 days'],
        ]);

        // Casa Aurora: finished integration, fully paid.
        $aurora = $this->proposal('aurora', 'PRJ-AUR', 'Integração com marketplace', 'converted', [
            ['implementation', 'SRV-INT', 'Integração de catálogo, estoque e pedidos', 1, 6500],
            ['development', 'SRV-DEV', 'Ajustes de layout e regras de frete', 60, 180],
            ['subscription', 'AVM-ENT', 'Avise-me Enterprise (12 meses)', 12, 249.90],
        ], 0, '-155 days');
        $order = $this->convert($aurora, '-148 days', 'delivered');
        $this->bill($order, [[(float) $order['total'], '-145 days', '-130 days', [[(float) $order['total'], '-128 days', 'transfer']]]]);

        // Mercado Verde: open order, first invoice overdue.
        $verde = $this->proposal('verde', 'PRJ-VER', 'Implantação do Demairan ERP', 'converted', [
            ['license', 'ERP-LIC', 'Licenças anuais do Demairan ERP', 3, 4800],
            ['license', 'ERP-FIS', 'Módulo fiscal (NF-e e NFS-e)', 1, 1200],
            ['implementation', 'SRV-IMP', 'Implantação e treinamento', 1, 3500],
        ], 0, '-30 days');
        $order = $this->convert($verde, '-22 days', 'open');
        $this->bill($order, [[9500, '-20 days', '-5 days'], [(float) $order['total'] - 9500, '-2 days', '+28 days']]);

        // Open pipeline.
        $this->proposal('bemtevi', null, 'Avise-me Enterprise anual com suporte', 'approved', [
            ['subscription', 'AVM-ENT', 'Avise-me Enterprise (12 meses)', 12, 249.90],
            ['support', 'SRV-SUP', 'Suporte premium (3 meses)', 3, 900],
            ['implementation', 'SRV-IMP', 'Configuração de templates de aviso', 1, 1200],
        ], 300, '-8 days');
        $this->proposal('sabor', null, 'Integração da loja com o ERP atual', 'sent', [
            ['implementation', 'SRV-INT', 'Integração de pedidos e estoque', 1, 6500],
            ['development', 'SRV-DEV', 'Customizações de catálogo', 40, 180],
            ['subscription', 'CWA-STD', 'Carrinho WhatsApp (12 meses)', 12, 79.90],
        ], 0, '-12 days');
        $this->proposal('techparts', null, 'Demairan ERP para distribuição · 15 usuários', 'draft', [
            ['license', 'ERP-LIC', 'Licenças anuais do Demairan ERP', 15, 4800],
            ['license', 'ERP-FIS', 'Módulo fiscal (NF-e e NFS-e)', 1, 1200],
            ['implementation', 'SRV-IMP', 'Implantação, migração de dados e treinamento', 2, 3500],
        ], 5400, '-3 days');
        $this->proposal('farol', null, 'Avise-me Pro com implantação assistida', 'rejected', [
            ['subscription', 'AVM-PRO', 'Avise-me Pro (12 meses)', 12, 89.90],
            ['implementation', 'SRV-IMP', 'Implantação assistida', 1, 1500],
        ], 0, '-50 days');
    }

    private function costs(): void
    {
        $finance = new FinanceService($this->db);
        $c = $this->contacts;
        $p = $this->projects;

        for ($i = 5; $i >= 0; $i--) {
            $month = $this->d("first day of -$i months", 'Y-m');
            $day = fn (int $d) => $month . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
            $rows = [
                ['Servidores e banco gerenciado · Avise-me', 'cloud', 'direct', 3100 + random_int(0, 900), $day(5), $c['nuvemsul'], null, $p['PRJ-AVM'], 1],
                ['Ambientes de homologação · ERP', 'cloud', 'direct', 1200 + random_int(0, 500), $day(5), $c['nuvemsul'], null, $p['PRJ-ERP'], 1],
                ['Envio de WhatsApp e SMS (API)', 'cloud', 'direct', 650 + random_int(0, 450), $day(8), $c['mensageria'], null, $p['PRJ-AVM'], 1],
                ['Repositórios, CI e licenças da equipe', 'tools', 'indirect', 1450, $day(10), $c['codehub'], null, null, 1],
                ['Aluguel do escritório e condomínio', 'operational', 'indirect', 6500, $day(1), null, null, null, 1],
                ['Contabilidade e jurídico', 'third_party', 'indirect', 1800, $day(15), null, null, null, 1],
                ['Anúncios na loja de apps', 'marketing', 'indirect', 1500 + random_int(0, 1500), $day(20), null, null, null, 0],
            ];
            if ($i <= 2) {
                $rows[] = ['Design de interfaces · módulo de compras', 'third_party', 'direct', 4800, $day(18), $c['traco'], $c['ventura'], $p['PRJ-VEN'], 0];
            }
            if ($i === 5 || $i === 4) {
                $rows[] = ['Testes de integração com marketplace', 'third_party', 'direct', 2200, $day(12), $c['traco'], $c['aurora'], $p['PRJ-AUR'], 0];
            }
            foreach ($rows as [$desc, $cat, $nature, $amount, $date, $supplier, $client, $project, $recurring]) {
                if ($date > date('Y-m-d')) {
                    continue;
                }
                $productId = $project ? $this->db->value('SELECT product_id FROM projects WHERE id = ?', [$project]) : null;
                $this->db->insert('costs', [
                    'description' => $desc, 'category' => $cat, 'nature' => $nature, 'amount' => number_format($amount, 2, '.', ''),
                    'incurred_on' => $date, 'supplier_id' => $supplier, 'client_id' => $client, 'project_id' => $project,
                    'product_id' => $productId ?: null, 'source' => 'manual', 'recurring' => $recurring,
                    'created_at' => $this->now, 'updated_at' => $this->now,
                ]);
            }
            if ($i > 0) {
                $finance->bookPayroll($month); // current month's payroll is booked from the Finance screen
            }
        }
        $this->db->insert('costs', [
            'description' => 'Notebook para nova contratação', 'category' => 'operational', 'nature' => 'indirect', 'amount' => '9800.00',
            'incurred_on' => $this->d('-200 days'), 'supplier_id' => $c['tecnoequip'], 'source' => 'manual', 'recurring' => 0,
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function hr(): void
    {
        $hr = new HrService($this->db);
        $u = $this->users;
        $leaves = [
            ['thiago', 'vacation', '+18 days', '+31 days', 'Férias programadas.', 'approve', 'rafael'],
            ['camila', 'sick', '-16 days', '-15 days', 'Atestado médico.', 'approve', 'rafael'],
            ['bruno', 'personal', '+9 days', '+9 days', 'Mudança de apartamento.', null, null],
            ['rafael', 'vacation', '+40 days', '+49 days', 'Viagem em família.', null, null],
            ['juliana', 'personal', '-30 days', '-29 days', 'Evento pessoal.', 'reject', 'marina'],
        ];
        foreach ($leaves as [$user, $type, $start, $end, $reason, $decision, $approver]) {
            $s = $this->d($start);
            $e = $this->d($end);
            $id = $this->db->insert('leave_requests', [
                'user_id' => $u[$user], 'type' => $type, 'start_date' => $s, 'end_date' => $e,
                'business_days' => business_days($s, $e), 'reason' => $reason, 'status' => 'pending',
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
            if ($decision) {
                $hr->decideLeave($id, $u[$approver], $decision === 'approve', $decision === 'reject' ? 'Período de fechamento comercial. Vamos remarcar.' : null);
            }
        }

        $reports = [
            ['juliana', 'PRJ-VEN', 'Visita ao Grupo Ventura (Campinas)', 'approve', [
                ['-35 days', 'travel', 'Combustível e pedágio', 286.40],
                ['-35 days', 'meals', 'Almoço com o cliente', 214.00],
            ]],
            ['thiago', null, 'Curso de Kubernetes', 'submit', [
                ['-10 days', 'training', 'Curso online de Kubernetes', 549.00],
            ]],
            ['camila', 'PRJ-ERP', 'Ferramentas de prototipação', null, [
                ['-3 days', 'tools', 'Plano mensal de ferramenta de design', 119.00],
                ['-2 days', 'tools', 'Pacote de ícones', 89.00],
            ]],
        ];
        foreach ($reports as [$user, $project, $title, $flow, $items]) {
            $id = $this->db->insert('expense_reports', [
                'user_id' => $u[$user], 'project_id' => $project ? $this->projects[$project] : null, 'title' => $title,
                'status' => $flow ? 'submitted' : 'draft', 'submitted_at' => $flow ? $this->d('-5 days', 'Y-m-d H:i:s') : null,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
            foreach ($items as [$when, $cat, $desc, $amount]) {
                $this->db->insert('expense_items', [
                    'report_id' => $id, 'spent_on' => $this->d($when), 'category' => $cat,
                    'description' => $desc, 'amount' => number_format($amount, 2, '.', ''),
                ]);
            }
            $hr->recalcExpenseTotal($id);
            if ($flow === 'approve') {
                $hr->decideExpense($id, $u['marina'], true, 'Aprovado.');
            }
        }
    }

    private function events(): void
    {
        $u = $this->users;
        $p = $this->projects;
        $monday = strtotime('monday this week');
        $rows = [];
        for ($w = -1; $w <= 4; $w++) {
            $date = date('Y-m-d', strtotime("+$w week", $monday));
            $rows[] = ['Alinhamento semanal da equipe', 'meeting', "$date 09:30", "$date 10:15", 0, 'Sala principal e online', null];
        }
        $rows[] = ['Janela de deploy · Avise-me 3.4', 'deploy', $this->d('next thursday') . ' 22:00', $this->d('next thursday') . ' 23:30', 0, null, $p['PRJ-AVM']];
        $rows[] = ['Entrega da sprint 4 · Ventura', 'delivery', $this->d('+11 days') . ' 14:00', $this->d('+11 days') . ' 15:00', 0, 'Online com o cliente', $p['PRJ-VEN']];
        $rows[] = ['Go-live Mercado Verde', 'milestone', $this->d('+35 days') . ' 00:00', $this->d('+35 days') . ' 23:59', 1, null, $p['PRJ-VER']];
        $rows[] = ['Revisão de custos de nuvem', 'meeting', $this->d('+4 days') . ' 15:00', $this->d('+4 days') . ' 16:00', 0, null, null];
        $rows[] = ['Demo do ERP para TechParts', 'meeting', $this->d('+6 days') . ' 10:00', $this->d('+6 days') . ' 11:30', 0, 'Sorocaba (presencial)', null];
        $rows[] = ['Janela de deploy · ERP homologação', 'deploy', $this->d('-3 days') . ' 21:00', $this->d('-3 days') . ' 22:00', 0, null, $p['PRJ-ERP']];
        foreach ($rows as [$title, $kind, $start, $end, $allDay, $location, $project]) {
            $this->db->insert('events', [
                'title' => $title, 'kind' => $kind, 'starts_at' => $start . ':00', 'ends_at' => $end . ':00',
                'all_day' => $allDay, 'location' => $location, 'project_id' => $project,
                'created_by' => $u['rafael'], 'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }
    }
}
