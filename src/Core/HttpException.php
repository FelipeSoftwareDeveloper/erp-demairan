<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class HttpException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message ?: match ($status) {
            403 => 'Você não tem permissão para acessar esta página.',
            404 => 'Página não encontrada.',
            419 => 'Sua sessão expirou. Recarregue a página e tente de novo.',
            default => 'Não conseguimos concluir agora. Tente de novo em alguns segundos.',
        });
    }
}
