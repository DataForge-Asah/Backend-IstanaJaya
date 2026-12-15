<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ReceiptScan;
use App\Models\StockLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptApiTest extends TestCase
{
    use RefreshDatabase;

    private function createActiveUser(string $role = 'owner'): User
    {
        return User::query()->create([
            'name' => $role === 'owner' ? 'Pemilik Toko' : 'Staf Gudang',
            'username' => $role.'_'.uniqid(),
            'email' => $role.'_'.uniqid().'@istanajaya.test',
            'password' => 'password123',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    public function test_extract_receipt_requires_auth_and_proxies_to_fastapi(): void
    {
        $this->postJson('/api/v1/ai/extract-receipt', ['text' => 'LAMPU 5W'])
            ->assertUnauthorized();

        Sanctum::actingAs($this->createActiveUser('owner'));
        Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);

        Http::fake([
            '*/extract-receipt' => Http::response([
                'doc_type' => 'pembelian_supplier',
                'supplier' => 'Makmur Jaya',
                'invoice_number' => 'INV-100',
                'date' => '2026-12-14',
                'printed_total' => 75000,
                'model_name' => 'gemini-2.5-flash',
                'items' => [
                    [
                        'name' => 'BOLA LAMPU STARLUX 5W',
                        'model_code' => '',
                        'category' => 'Bola Lampu',
                        'qty' => 5,
                        'unit' => 'PCS',
                        'unit_price' => 15000,
                        'discount_percent' => 0,
                        'line_total' => 75000,
                        'handwritten_note' => '',
                        'uncertain' => false,
                    ],
                ],
            ], 200),
        ]);

        $this->postJson('/api/v1/ai/extract-receipt', [
            'text' => 'Makmur Jaya INV-100 BOLA LAMPU STARLUX 5W 5 PCS',
        ])->assertOk()
            ->assertJsonPath('data.doc_type', 'pembelian_supplier')
            ->assertJsonPath('data.invoice_number', 'INV-100')
            ->assertJsonCount(1, 'data.items');
    }

    public function test_receive_stock_requires_owner_role(): void
    {
        Sanctum::actingAs($this->createActiveUser('staff'));

        $this->postJson('/api/v1/stock/receive', [
            'lines' => [[
                'action' => 'new',
                'name' => 'BARANG BARU',
                'category' => 'Kabel',
                'qty' => 2,
            ]],
        ])->assertForbidden();
    }

    public function test_receive_stock_updates_existing_creates_new_and_prevents_duplicate_without_storing_supplier_pii(): void
    {
        $owner = $this->createActiveUser('owner');
        Sanctum::actingAs($owner);

        $bl = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        $existing = Product::query()->create([
            'kode_barang' => '00001415',
            'nama_barang' => 'BOLA LAMPU STARLUX EXO 5 W',
            'category_id' => $bl->id,
            'harga' => 15000,
            'qty' => 10,
            'satuan' => 'pcs',
        ]);

        $this->getJson('/api/v1/receipts/exists?supplier=Makmur%20Jaya&invoice_number=INV-2026-09')
            ->assertOk()
            ->assertJsonPath('data.exists', false);

        $payload = [
            'supplier' => 'Makmur Jaya Listrik',
            'invoice_number' => 'INV-2026-09',
            'date' => '2026-12-14',
            'force' => false,
            'lines' => [
                [
                    'action' => 'match',
                    'kode' => '00001415',
                    'name' => 'BOLA LAMPU STARLUX EXO 5 W',
                    'qty' => 5,
                    'unit' => 'PCS',
                ],
                [
                    'action' => 'new',
                    'name' => 'KABEL NYM 2X1.5 ETERNA',
                    'category' => 'Kabel',
                    'qty' => 3,
                    'unit' => 'ROL',
                ],
            ],
        ];

        $this->postJson('/api/v1/stock/receive', $payload)
            ->assertOk()
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.total', 2);

        $this->assertSame(15, $existing->fresh()->qty);
        $this->assertDatabaseHas('categories', ['name' => 'Kabel']);

        $newProduct = Product::query()->where('nama_barang', 'KABEL NYM 2X1.5 ETERNA')->firstOrFail();
        $this->assertSame(3, $newProduct->qty);
        $this->assertSame(0, $newProduct->harga); // never leaks supplier purchase price
        $this->assertMatchesRegularExpression('/^\d{8}$/', $newProduct->kode_barang);

        $this->assertSame(2, StockLog::query()->where('user_id', $owner->id)->where('change_type', 'IN')->count());

        // Duplicate check succeeds via one-way hash
        $this->getJson('/api/v1/receipts/exists?supplier=Makmur%20Jaya%20Listrik&invoice_number=INV-2026-09')
            ->assertOk()
            ->assertJsonPath('data.exists', true);

        $scan = ReceiptScan::query()->firstOrFail();
        $this->assertSame(64, strlen($scan->receipt_hash));

        // Second submit without force returns 409 Conflict
        $this->postJson('/api/v1/stock/receive', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'DUPLICATE_RECEIPT');

        // Re-submit with force=true succeeds
        $payload['force'] = true;
        $this->postJson('/api/v1/stock/receive', $payload)
            ->assertOk()
            ->assertJsonPath('data.direction', 'IN')
            ->assertJsonPath('data.updated', 1);
    }

    public function test_receive_stock_deducts_inventory_for_store_outgoing_receipt(): void
    {
        $owner = $this->createActiveUser('owner');
        Sanctum::actingAs($owner);

        $bl = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        $product = Product::query()->create([
            'kode_barang' => '00001415',
            'nama_barang' => 'BOLA LAMPU STARLUX EXO 5 W',
            'category_id' => $bl->id,
            'harga' => 15000,
            'qty' => 20,
            'satuan' => 'pcs',
        ]);

        // Reject creating new products on OUT receipt
        $this->postJson('/api/v1/stock/receive', [
            'doc_type' => 'penjualan',
            'direction' => 'OUT',
            'supplier' => 'Toko Istana Jaya Elektronik',
            'invoice_number' => 'NOTA-OUT-001',
            'lines' => [[
                'action' => 'new',
                'name' => 'BARANG TIDAK ADA',
                'category' => 'Bola Lampu',
                'qty' => 2,
            ]],
        ])->assertUnprocessable();

        // Reject deducting more than available stock
        $this->postJson('/api/v1/stock/receive', [
            'doc_type' => 'penjualan',
            'direction' => 'OUT',
            'supplier' => 'Toko Istana Jaya Elektronik',
            'invoice_number' => 'NOTA-OUT-001',
            'lines' => [[
                'action' => 'match',
                'kode' => '00001415',
                'name' => 'BOLA LAMPU STARLUX EXO 5 W',
                'qty' => 50,
            ]],
        ])->assertUnprocessable();

        // Valid outgoing receipt deducts stock and logs OUT
        $this->postJson('/api/v1/stock/receive', [
            'doc_type' => 'penjualan',
            'direction' => 'OUT',
            'supplier' => 'Toko Istana Jaya Elektronik',
            'invoice_number' => 'NOTA-OUT-001',
            'date' => '2026-12-15',
            'lines' => [[
                'action' => 'match',
                'kode' => '00001415',
                'name' => 'BOLA LAMPU STARLUX EXO 5 W',
                'qty' => 6,
                'unit' => 'PCS',
            ]],
        ])->assertOk()
            ->assertJsonPath('data.direction', 'OUT')
            ->assertJsonPath('data.doc_type', 'penjualan')
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.total_qty', 6);

        $this->assertSame(14, $product->fresh()->qty);
        $this->assertDatabaseHas('stock_logs', [
            'product_id' => $product->id,
            'user_id' => $owner->id,
            'change_type' => 'OUT',
            'qty_before' => 20,
            'qty_change' => -6,
            'qty_after' => 14,
        ]);
        $this->assertDatabaseHas('receipt_scans', [
            'doc_type' => 'penjualan',
            'items_count' => 1,
            'updated_count' => 1,
            'created_count' => 0,
        ]);
    }
}
