<?php

declare(strict_types=1);

namespace App\Modules\Calendar;

use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'calendar';
    }

    public function name(): string
    {
        return 'Agenda compartilhada';
    }

    public function description(): string
    {
        return 'Reuniões, entregas, janelas de deploy, marcos e ausências aprovadas da equipe.';
    }

    public function icon(): string
    {
        return 'calendar';
    }

    public function nav(): array
    {
        return [['label' => 'Agenda', 'url' => '/calendar']];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/calendar'], function (Router $r): void {
            $r->get('', [CalendarController::class, 'index']);
            $r->get('/events/create', [CalendarController::class, 'create']);
            $r->post('/events', [CalendarController::class, 'store']);
            $r->get('/events/{id}/edit', [CalendarController::class, 'edit']);
            $r->post('/events/{id}', [CalendarController::class, 'update']);
            $r->post('/events/{id}/delete', [CalendarController::class, 'destroy']);
        });
    }
}
