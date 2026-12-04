<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use RuntimeException;

final class ModulesController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->view('admin/modules', [
            'title' => 'Módulos',
            'modules' => $this->app->modules->all(),
            'registry' => $this->app->modules,
        ]);
    }

    public function toggle(Request $request, string $key): Response
    {
        $registry = $this->app->modules;
        $module = $registry->get($key) ?? throw new HttpException(404);
        if ($registry->isForcedOff($key)) {
            return $this->redirect('/admin/modules', 'Este módulo está desligado pela configuração do servidor (MODULES_DISABLED).', 'danger');
        }
        $enable = $request->str('enabled') === '1';
        try {
            $registry->setEnabled($key, $enable);
        } catch (RuntimeException $e) {
            return $this->redirect('/admin/modules', $e->getMessage(), 'danger');
        }
        return $this->redirect('/admin/modules', sprintf('%s %s.', $module->name(), $enable ? 'ligado' : 'desligado'));
    }
}
