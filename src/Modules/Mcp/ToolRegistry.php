<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\App;
use PDOException;
use Throwable;

/**
 * The MCP tools. A tool is listed (and callable) only when its module is on and the current
 * user has its ability; the route behind each write re-checks everything anyway.
 */
final class ToolRegistry
{
    private const PROVIDERS = [
        Tools\CoreTools::class,
        Tools\CrmTools::class,
        Tools\SalesTools::class,
        Tools\CatalogTools::class,
        Tools\FinanceTools::class,
        Tools\HrTools::class,
        Tools\CalendarTools::class,
    ];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $tools = null;

    public function __construct(private readonly App $app)
    {
    }

    /** @return array<string, array<string, mixed>> tools the current user may use */
    public function available(): array
    {
        if ($this->tools === null) {
            $kit = new ToolKit($this->app);
            $this->tools = [];
            foreach (self::PROVIDERS as $provider) {
                foreach ($provider::tools($kit) as $tool) {
                    $this->tools[$tool['name']] = $tool;
                }
            }
        }
        return array_filter($this->tools, fn (array $t) => $this->app->modules->enabled($t['module'])
            && ($t['can'] === null || $this->app->auth->can($t['can'])));
    }

    /** @return list<array<string, mixed>> MCP tool descriptors */
    public function describe(): array
    {
        $out = [];
        foreach ($this->available() as $tool) {
            $schema = ['type' => 'object', 'properties' => $tool['properties'] ?: new \stdClass()];
            if ($tool['required']) {
                $schema['required'] = $tool['required'];
            }
            $out[] = [
                'name' => $tool['name'],
                'title' => $tool['title'],
                'description' => $tool['description'],
                'inputSchema' => $schema,
                'annotations' => [
                    'title' => $tool['title'],
                    'readOnlyHint' => $tool['kind'] === 'read',
                    'destructiveHint' => $tool['kind'] === 'delete',
                    'idempotentHint' => $tool['kind'] === 'read',
                    'openWorldHint' => false,
                ],
            ];
        }
        return $out;
    }

    /**
     * Runs a tool. Problems the assistant can fix come back as isError results, not protocol errors.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed> MCP CallToolResult
     */
    public function call(string $name, array $args): array
    {
        $tool = $this->available()[$name] ?? null;
        if ($tool === null) {
            return self::error("Ferramenta indisponível: $name. Ela não existe, o módulo está desligado ou seu papel não permite.");
        }
        foreach ($tool['required'] as $field) {
            if (!array_key_exists($field, $args) || $args[$field] === null || $args[$field] === '') {
                return self::error("Informe o campo obrigatório: $field.");
            }
        }
        $args = array_intersect_key($args, $tool['properties']); // unknown fields never reach the routes

        try {
            $data = ($tool['handler'])($args);
        } catch (ToolError $e) {
            return self::error($e->getMessage(), array_keys($e->fields));
        } catch (Throwable $e) {
            error_log('[mcp] ' . $name . ': ' . $e);
            return self::error($e instanceof PDOException
                ? 'Não conseguimos falar com o banco de dados agora. Tente de novo.'
                : 'Erro inesperado ao executar a ferramenta. Tente de novo.');
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        return ['content' => [['type' => 'text', 'text' => (string) $json]]];
    }

    /** @param list<string> $fields names of the fields with problems */
    private static function error(string $message, array $fields = []): array
    {
        $text = $message . ($fields ? ' (campos: ' . implode(', ', $fields) . ')' : '');
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }
}
