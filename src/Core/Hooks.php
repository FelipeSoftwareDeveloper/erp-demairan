<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Tiny synchronous event bus between modules. A module fires a hook after changing data and
 * listeners run right away, on the same Database and inside the caller's transaction, so whatever
 * they write (e.g. the integration outbox) commits or rolls back together with the change.
 *
 * Listeners come from Module::listeners() (see ModuleRegistry::registerListeners) and run only
 * while their module is enabled. A listener that throws aborts the caller's transaction.
 *
 * Hooks fired today:
 *   catalog.product.saved    (Database $db, int $productId, ?array $before)
 *   catalog.product.deleted  (Database $db, array $deletedRow)
 *   catalog.stock.changed    (Database $db, int $productId)
 *   crm.contact.creating     (Database $db, array $data)   a listener may throw DomainException to refuse
 *                            creating a lead/client (or turning a supplier/partner into one); the message is shown
 */
final class Hooks
{
    /** @var array<string, list<callable>> */
    private static array $listeners = [];

    public static function listen(string $hook, callable $listener): void
    {
        self::$listeners[$hook][] = $listener;
    }

    public static function fire(string $hook, mixed ...$args): void
    {
        foreach (self::$listeners[$hook] ?? [] as $listener) {
            $listener(...$args);
        }
    }

    public static function reset(): void
    {
        self::$listeners = [];
    }
}
