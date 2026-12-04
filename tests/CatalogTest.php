<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Catalog\StockService;
use App\Modules\Integration\Cursor;
use App\Core\Hooks;

/** Phase 2: catalog API for the CRM and product events in the outbox. */
final class CatalogTest extends TestCase
{
    private const KEY = 'dmr_erp_00112233445566cc';
    private string $secret;

    public function setUp(): void
    {
        parent::setUp();
        $this->secret = 'dmr_sk_' . bin2hex(random_bytes(32));
        $this->addInboundKey(self::KEY, $this->secret);
        $this->enableIntegration();
    }

    private function get(string $uri): array
    {
        $response = $this->signedCall('GET', $uri, '', self::KEY, $this->secret);
        return [$response->status, $this->json($response)];
    }

    private function productBody(array $overrides = []): array
    {
        return $overrides + [
            'sku' => 'saas-pro-m', 'name' => 'Plano Pro (mensal)', 'type' => 'saas_plan', 'unit' => 'month',
            'billing_cycle' => 'monthly', 'price' => '490,00', 'unit_cost' => '210,00', 'min_stock' => '0',
            'description' => 'Plano Pro', 'active' => '1',
        ];
    }

    // ---- API ----------------------------------------------------------------

    public function testProductRepresentation(): void
    {
        $id = $this->createProduct(['sku' => 'SAAS-PRO-M', 'name' => 'Plano Pro (mensal)', 'price' => '490', 'updated_at' => '2026-12-04 15:00:00']);
        [$status, $data] = $this->get("/api/integration/v1/products/$id");
        $this->assertSame(200, $status);
        $this->assertSame([
            'id' => $id, 'sku' => 'SAAS-PRO-M', 'name' => 'Plano Pro (mensal)', 'type' => 'saas_plan', 'description' => null,
            'unit' => 'month', 'billing_cycle' => 'monthly', 'price' => '490.00', 'currency' => 'BRL',
            'track_stock' => false, 'stock_qty' => null, 'active' => true,
            'updated_at' => '2026-12-04T18:00:00Z', // America/Sao_Paulo is UTC-3
        ], $data);

        $tracked = $this->createProduct(['track_stock' => 1, 'stock_qty' => '7.5']);
        $this->assertSame('7.50', $this->get("/api/integration/v1/products/$tracked")[1]['stock_qty']);

        [$status, $data] = $this->get('/api/integration/v1/products/999999');
        $this->assertSame(404, $status);
        $this->assertSame(['error' => ['code' => 'not_found']], $data);
    }

    public function testListWithoutUpdatedSinceHasOnlyActiveProducts(): void
    {
        $active = $this->createProduct();
        $this->createProduct(['active' => 0]);
        [$status, $data] = $this->get('/api/integration/v1/products');
        $this->assertSame(200, $status);
        $this->assertSame([$active], array_column($data['data'], 'id'));
        $this->assertSame(null, $data['next_cursor']);
    }

    public function testUpdatedSinceIncludesInactiveAndIsInclusive(): void
    {
        $this->createProduct(['updated_at' => '2026-11-30 20:59:59']);                      // 23:59:59Z, before
        $edge = $this->createProduct(['updated_at' => '2026-11-30 21:00:00']);              // exactly 2026-12-01T00:00:00Z
        $inactive = $this->createProduct(['active' => 0, 'updated_at' => '2026-12-02 10:00:00']);
        [$status, $data] = $this->get('/api/integration/v1/products?updated_since=2026-12-01T00:00:00Z');
        $this->assertSame(200, $status);
        $this->assertSame([$edge, $inactive], array_column($data['data'], 'id'));
        $this->assertSame(false, $data['data'][1]['active']);
    }

    public function testCursorWalksEveryProductOnceInStableOrder(): void
    {
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            // Several rows share the same updated_at: the id breaks the tie.
            $ids[] = $this->createProduct(['updated_at' => '2026-12-0' . (1 + intdiv($i, 3)) . ' 10:00:00']);
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            [$status, $data] = $this->get('/api/integration/v1/products?limit=3&updated_since=2026-01-01T00:00:00Z' . ($cursor ? '&cursor=' . $cursor : ''));
            $this->assertSame(200, $status);
            $seen = array_merge($seen, array_column($data['data'], 'id'));
            $cursor = $data['next_cursor'];
            $pages++;
        } while ($cursor !== null && $pages < 10);
        $this->assertSame($ids, $seen);
        $this->assertSame(3, $pages);
    }

    public function testLimitIsCappedAndBadParametersAre422(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->createProduct();
        }
        $this->assertSame(3, count($this->get('/api/integration/v1/products?limit=5000')[1]['data']));
        foreach (['limit=0', 'limit=abc', 'limit=-1', 'updated_since=yesterday', 'updated_since=2026-12-01T00:00:00', 'cursor=@@@', 'cursor=' . rtrim(base64_encode('[1,2]'), '=')] as $query) {
            [$status, $data] = $this->get('/api/integration/v1/products?' . $query);
            $this->assertSame(422, $status, $query);
            $this->assertSame(['error' => ['code' => 'invalid_parameter']], $data, $query);
        }
        $this->assertSame(null, Cursor::decode(Cursor::encode('not a date', 1)));
    }

    public function testCatalogNeedsTheCatalogScope(): void
    {
        $this->addInboundKey('dmr_erp_00112233445566dd', $this->secret, 'events:write');
        $response = $this->signedCall('GET', '/api/integration/v1/products', '', 'dmr_erp_00112233445566dd', $this->secret);
        $this->assertSame(403, $response->status);
    }

    /** Contract §11.6: unit_cost never leaves the ERP. */
    public function testUnitCostNeverAppears(): void
    {
        $id = $this->createProduct(['unit_cost' => '987.65', 'track_stock' => 1, 'stock_qty' => '3']);
        $list = $this->signedCall('GET', '/api/integration/v1/products?updated_since=2000-01-01T00:00:00Z', '', self::KEY, $this->secret)->body;
        $one = $this->signedCall('GET', "/api/integration/v1/products/$id", '', self::KEY, $this->secret)->body;
        (new StockService($this->db))->move($id, 'in', '1', 'Compra', null, null, date('Y-m-d'));
        foreach ([$list, $one, json_encode($this->outbox())] as $body) {
            $this->assertStringNotContains('unit_cost', $body);
            $this->assertStringNotContains('987.65', $body);
        }
    }

    // ---- events -------------------------------------------------------------

    public function testCreatingAndEditingAProductPublishesUpserted(): void
    {
        $this->actAs('manager');
        $this->screen('POST', '/catalog/products', $this->productBody());
        $id = (int) $this->db->value("SELECT id FROM products WHERE sku = 'SAAS-PRO-M'");
        $this->screen('POST', "/catalog/products/$id", $this->productBody(['price' => '520,00']));

        $events = $this->outbox();
        $this->assertSame(['product.upserted', 'product.upserted'], array_column($events, 'type'));
        $last = $events[1];
        $this->assertSame('erp', $last['source']);
        $this->assertSame(1, $last['version']);
        $this->assertSame(['type' => 'product', 'id' => (string) $id], $last['entity']);
        $this->assertSame('520.00', $last['data']['price']);
        $this->assertSame(1, preg_match('/^evt_[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $last['id']));
        $this->assertSame(1, preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $last['occurred_at']));
    }

    public function testDeactivatingAndDeletingPublishDeactivated(): void
    {
        $this->actAs('manager');
        $id = $this->createProduct(['sku' => 'OLD-1']);
        $this->screen('POST', "/catalog/products/$id", $this->productBody(['sku' => 'OLD-1', 'active' => '0']));
        $other = $this->createProduct(['sku' => 'GONE-1']);
        $this->screen('POST', "/catalog/products/$other/delete");

        $events = $this->outbox();
        $this->assertSame(['product.deactivated', 'product.deactivated'], array_column($events, 'type'));
        $this->assertSame(['id' => $id, 'sku' => 'OLD-1'], $events[0]['data']);
        $this->assertSame(['id' => $other, 'sku' => 'GONE-1'], $events[1]['data']);
    }

    public function testStockMovementPublishesTheNewBalance(): void
    {
        $this->actAs('manager');
        $id = $this->createProduct(['track_stock' => 1, 'stock_qty' => '10']);
        $this->screen('POST', "/catalog/products/$id/movements", ['direction' => 'out', 'quantity' => '4', 'reason' => 'Venda', 'moved_at' => date('Y-m-d')]);
        $events = $this->outbox();
        $this->assertSame(1, count($events));
        $this->assertSame('product.upserted', $events[0]['type']);
        $this->assertSame('6.00', $events[0]['data']['stock_qty']);

        // Refused movement (negative balance): nothing changes, nothing is published.
        $this->assertThrows(fn () => $this->screen('POST', "/catalog/products/$id/movements", ['direction' => 'out', 'quantity' => '99', 'reason' => 'Venda', 'moved_at' => date('Y-m-d')]));
        $this->assertSame(1, count($this->outbox()));
        $this->assertSame('6.00', number_format((float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$id]), 2));
    }

    public function testMovementOnInactiveProductPublishesNothing(): void
    {
        $id = $this->createProduct(['track_stock' => 1, 'stock_qty' => '10', 'active' => 0]);
        (new StockService($this->db))->move($id, 'in', '1', 'Ajuste', null, null, date('Y-m-d'));
        $this->assertSame([], $this->outbox());
    }

    public function testEventIsRolledBackWithItsChange(): void
    {
        $this->actAs('manager');
        // A later listener fails: the product update and its event must both disappear.
        Hooks::listen('catalog.product.saved', static function (): void {
            throw new \RuntimeException('boom');
        });
        $id = $this->createProduct(['sku' => 'KEEP-1', 'price' => '100']);
        try {
            $this->assertThrows(fn () => $this->screen('POST', "/catalog/products/$id", $this->productBody(['sku' => 'KEEP-1', 'price' => '200,00'])));
        } finally {
            Hooks::reset();
            $this->app->modules->registerListeners();
        }
        $this->assertSame([], $this->outbox());
        $this->assertSame('100.00', number_format((float) $this->db->value('SELECT price FROM products WHERE id = ?', [$id]), 2, '.', ''));
    }

    public function testNothingIsQueuedWhileTheIntegrationIsOff(): void
    {
        (new \App\Modules\Integration\Settings($this->db))->set('enabled', '0');
        $this->actAs('manager');
        $this->screen('POST', '/catalog/products', $this->productBody());
        $this->assertSame([], $this->outbox());

        $this->enableIntegration();
        $this->app->modules->setEnabled('integration', false);
        try {
            $this->screen('POST', '/catalog/products', $this->productBody(['sku' => 'OTHER-1']));
            $this->assertSame([], $this->outbox());
        } finally {
            $this->app->modules->setEnabled('integration', true);
        }
    }
}
