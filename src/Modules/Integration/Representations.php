<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * What the ERP shows the CRM (docs/integracao-crm.md, §6.2 and §7.3).
 * Every field is listed explicitly: nothing internal (unit_cost, margins, costs) can leak by accident.
 * Money and quantities are decimal strings with 2 places; times are ISO-8601 UTC.
 */
final class Representations
{
    /** Columns read for a product. unit_cost is deliberately not among them. */
    public const PRODUCT_COLUMNS = 'id, sku, name, type, description, unit, billing_cycle, price, track_stock, stock_qty, active, created_at, updated_at';

    /** @param array<string, mixed> $row */
    public static function product(array $row): array
    {
        $tracks = (int) $row['track_stock'] === 1;
        return [
            'id' => (int) $row['id'],
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'type' => (string) $row['type'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'unit' => (string) $row['unit'],
            'billing_cycle' => (string) $row['billing_cycle'],
            'price' => self::money($row['price']),
            'currency' => 'BRL',
            'track_stock' => $tracks,
            'stock_qty' => $tracks ? self::money($row['stock_qty']) : null,
            'active' => (int) $row['active'] === 1,
            'updated_at' => self::utc($row['updated_at'] ?? null, $row['created_at'] ?? null),
        ];
    }

    /**
     * order.updated data (§7.3). The lists of GET /customers/{id}/orders add updated_at.
     *
     * @param array<string, mixed> $row orders row
     */
    public static function order(array $row, ?string $crmAccountId, ?string $crmOpportunityId): array
    {
        return [
            'id' => (int) $row['id'],
            'number' => (string) $row['number'],
            'crm_opportunity_id' => self::remoteId($crmOpportunityId),
            'crm_account_id' => self::remoteId($crmAccountId),
            'status' => (string) $row['status'],
            'total' => self::money($row['total']),
            'order_date' => substr((string) $row['order_date'], 0, 10),
        ];
    }

    /**
     * invoice.upserted data (§7.3). The lists of GET /customers/{id}/invoices add updated_at.
     *
     * @param array<string, mixed> $row invoices row
     */
    public static function invoice(array $row, ?string $crmAccountId): array
    {
        return [
            'id' => (int) $row['id'],
            'number' => (string) $row['number'],
            'order_id' => (int) $row['order_id'],
            'crm_account_id' => self::remoteId($crmAccountId),
            'issue_date' => substr((string) $row['issue_date'], 0, 10),
            'due_date' => substr((string) $row['due_date'], 0, 10),
            'amount' => self::money($row['amount']),
            'paid_amount' => self::money($row['paid_amount']),
            'status' => (string) $row['status'],
        ];
    }

    /**
     * payment.received data (§7.3). A reversal (payment deleted in the ERP) repeats the payment with reversed: true.
     *
     * @param array<string, mixed> $row payments row
     */
    public static function payment(array $row, bool $reversed): array
    {
        return [
            'id' => (int) $row['id'],
            'invoice_id' => (int) $row['invoice_id'],
            'amount' => self::money($row['amount']),
            'paid_at' => substr((string) $row['paid_at'], 0, 10),
            'method' => (string) $row['method'],
            'reversed' => $reversed,
        ];
    }

    /** CRM id as stored in crm_links → number when numeric, as the CRM sends it. */
    public static function remoteId(?string $id): int|string|null
    {
        return $id === null ? null : (ctype_digit($id) ? (int) $id : $id);
    }

    public static function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }

    /**
     * Local database datetime (APP_TIMEZONE) → "YYYY-MM-DDTHH:MM:SSZ" in UTC.
     * Falls back to $fallback, then to the Unix epoch, so the field is never null.
     */
    public static function utc(?string $local, ?string $fallback = null): string
    {
        foreach ([$local, $fallback] as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            try {
                return (new DateTimeImmutable($value, new DateTimeZone(date_default_timezone_get())))
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format('Y-m-d\TH:i:s\Z');
            } catch (Throwable) {
            }
        }
        return '1970-01-01T00:00:00Z';
    }

    /** ISO-8601 with zone → local database datetime (APP_TIMEZONE), or null when invalid. */
    public static function localFromIso(string $iso): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $iso)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}
