<?php

declare(strict_types=1);

namespace App\Modules\Integration\Handlers;

use RuntimeException;

/** The event's data cannot be applied as sent. Permanent: the event is not retried. */
final class InvalidEventData extends RuntimeException
{
}
