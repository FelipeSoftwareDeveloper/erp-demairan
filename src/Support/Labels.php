<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every enumerated value in the app, with its pt-BR label and badge tone.
 * Tones: neutral, success, warning, danger, info, muted.
 */
final class Labels
{
    public const GROUPS = [
        'role' => [
            'admin' => ['Administrador', 'info'],
            'manager' => ['Gestor', 'success'],
            'employee' => ['Colaborador', 'neutral'],
        ],
        'contact_source' => [
            'crm' => ['Gerenciado no CRM', 'info'],
        ],
        'contact_type' => [
            'lead' => ['Lead', 'warning'],
            'client' => ['Cliente', 'success'],
            'supplier' => ['Fornecedor', 'info'],
            'partner' => ['Parceiro', 'neutral'],
        ],
        'funnel_stage' => [
            'new' => ['Novo', 'neutral'],
            'qualified' => ['Qualificado', 'info'],
            'proposal' => ['Proposta', 'info'],
            'negotiation' => ['Negociação', 'warning'],
            'won' => ['Ganho', 'success'],
            'lost' => ['Perdido', 'muted'],
        ],
        'supplier_category' => [
            'cloud' => ['Nuvem e infraestrutura', 'neutral'],
            'api' => ['APIs e integrações', 'neutral'],
            'license' => ['Licenças e ferramentas', 'neutral'],
            'service' => ['Serviços de terceiros', 'neutral'],
            'hardware' => ['Equipamentos', 'neutral'],
            'other' => ['Outros', 'neutral'],
        ],
        'lead_source' => [
            'website' => ['Site', 'neutral'],
            'app_store' => ['Loja de apps', 'neutral'],
            'referral' => ['Indicação', 'neutral'],
            'event' => ['Evento', 'neutral'],
            'outbound' => ['Prospecção ativa', 'neutral'],
            'other' => ['Outro', 'neutral'],
        ],
        'interaction_kind' => [
            'call' => ['Ligação', 'neutral'],
            'email' => ['E-mail', 'neutral'],
            'meeting' => ['Reunião', 'info'],
            'whatsapp' => ['WhatsApp', 'neutral'],
            'note' => ['Anotação', 'muted'],
        ],
        'product_type' => [
            'software' => ['Software / licença', 'info'],
            'saas_plan' => ['Plano SaaS', 'success'],
            'module' => ['Módulo', 'info'],
            'service' => ['Serviço', 'neutral'],
            'item' => ['Item / insumo', 'muted'],
        ],
        'billing_cycle' => [
            'once' => ['Pagamento único', 'neutral'],
            'monthly' => ['Mensal', 'neutral'],
            'yearly' => ['Anual', 'neutral'],
            'hourly' => ['Por hora', 'neutral'],
        ],
        'unit' => [
            'license' => ['Licença', 'neutral'],
            'month' => ['Mês', 'neutral'],
            'hour' => ['Hora', 'neutral'],
            'unit' => ['Unidade', 'neutral'],
            'project' => ['Projeto', 'neutral'],
        ],
        'movement_direction' => [
            'in' => ['Entrada', 'success'],
            'out' => ['Saída', 'warning'],
            'adjust' => ['Ajuste', 'neutral'],
        ],
        'proposal_status' => [
            'draft' => ['Rascunho', 'muted'],
            'sent' => ['Enviada', 'info'],
            'approved' => ['Aprovada', 'success'],
            'rejected' => ['Recusada', 'danger'],
            'converted' => ['Convertida em pedido', 'success'],
        ],
        'item_kind' => [
            'license' => ['Licença', 'neutral'],
            'subscription' => ['Assinatura', 'neutral'],
            'implementation' => ['Implantação', 'neutral'],
            'development' => ['Horas de desenvolvimento', 'neutral'],
            'support' => ['Suporte', 'neutral'],
            'other' => ['Outro', 'neutral'],
        ],
        'order_status' => [
            'open' => ['Aberto', 'info'],
            'in_progress' => ['Em execução', 'warning'],
            'delivered' => ['Entregue', 'success'],
            'cancelled' => ['Cancelado', 'muted'],
        ],
        'invoice_status' => [
            'pending' => ['Pendente', 'neutral'],
            'partial' => ['Parcial', 'info'],
            'paid' => ['Pago', 'success'],
            'overdue' => ['Atrasado', 'warning'],
            'cancelled' => ['Cancelado', 'muted'],
        ],
        'payment_method' => [
            'pix' => ['Pix', 'neutral'],
            'boleto' => ['Boleto', 'neutral'],
            'card' => ['Cartão', 'neutral'],
            'transfer' => ['Transferência', 'neutral'],
            'cash' => ['Dinheiro', 'neutral'],
        ],
        'project_status' => [
            'planned' => ['Planejado', 'neutral'],
            'active' => ['Em andamento', 'success'],
            'paused' => ['Pausado', 'warning'],
            'done' => ['Concluído', 'muted'],
        ],
        'cost_category' => [
            'cloud' => ['Infraestrutura e nuvem', 'neutral'],
            'tools' => ['Ferramentas e licenças', 'neutral'],
            'third_party' => ['Serviços de terceiros', 'neutral'],
            'payroll' => ['Folha e encargos', 'neutral'],
            'operational' => ['Despesas operacionais', 'neutral'],
            'marketing' => ['Marketing e vendas', 'neutral'],
            'travel' => ['Viagens e deslocamento', 'neutral'],
            'other' => ['Outros', 'neutral'],
        ],
        'cost_nature' => [
            'direct' => ['Direto', 'info'],
            'indirect' => ['Indireto', 'neutral'],
        ],
        'cost_source' => [
            'manual' => ['Lançamento manual', 'neutral'],
            'expense' => ['Reembolso aprovado', 'neutral'],
            'payroll' => ['Folha do mês', 'neutral'],
        ],
        'leave_type' => [
            'vacation' => ['Férias', 'success'],
            'sick' => ['Atestado médico', 'warning'],
            'personal' => ['Folga / assunto pessoal', 'info'],
            'parental' => ['Licença parental', 'info'],
            'other' => ['Outro', 'neutral'],
        ],
        'leave_status' => [
            'pending' => ['Aguardando aprovação', 'warning'],
            'approved' => ['Aprovada', 'success'],
            'rejected' => ['Recusada', 'danger'],
            'cancelled' => ['Cancelada', 'muted'],
        ],
        'expense_status' => [
            'draft' => ['Rascunho', 'muted'],
            'submitted' => ['Aguardando aprovação', 'warning'],
            'approved' => ['Aprovado', 'success'],
            'rejected' => ['Recusado', 'danger'],
            'reimbursed' => ['Reembolsado', 'info'],
        ],
        'expense_category' => [
            'travel' => ['Viagem e deslocamento', 'neutral'],
            'meals' => ['Alimentação', 'neutral'],
            'tools' => ['Software e ferramentas', 'neutral'],
            'cloud' => ['Nuvem (cartão pessoal)', 'neutral'],
            'equipment' => ['Equipamento', 'neutral'],
            'training' => ['Cursos e eventos', 'neutral'],
            'other' => ['Outros', 'neutral'],
        ],
        'event_kind' => [
            'meeting' => ['Reunião', 'info'],
            'delivery' => ['Entrega', 'success'],
            'deploy' => ['Janela de deploy', 'warning'],
            'absence' => ['Ausência', 'muted'],
            'milestone' => ['Marco', 'success'],
            'other' => ['Outro', 'neutral'],
        ],
    ];

    /** Maps expense categories to cost categories when an expense report is approved. */
    public const EXPENSE_TO_COST = [
        'travel' => 'travel',
        'meals' => 'operational',
        'tools' => 'tools',
        'cloud' => 'cloud',
        'equipment' => 'operational',
        'training' => 'operational',
        'other' => 'other',
    ];

    /** @return array<string, string> value => label */
    public static function options(string $group): array
    {
        return array_map(static fn (array $v) => $v[0], self::GROUPS[$group] ?? []);
    }

    public static function label(string $group, ?string $value): string
    {
        return $value === null ? '' : (self::GROUPS[$group][$value][0] ?? $value);
    }

    public static function tone(string $group, ?string $value): string
    {
        return $value === null ? 'neutral' : (self::GROUPS[$group][$value][1] ?? 'neutral');
    }

    /** "a,b,c" string for the Validator's in: rule */
    public static function in(string $group): string
    {
        return 'in:' . implode(',', array_keys(self::GROUPS[$group] ?? []));
    }
}
