<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class SecurityRemediationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = 'staff', bool $isActive = true, array $overrides = []): User
    {
        return User::query()->create(array_merge([
            'name' => ucfirst($role).' User',
            'username' => $role.'_'.uniqid(),
            'email' => $role.'_'.uniqid().'@istanajaya.test',
            'password' => 'Password123!',
            'role' => $role,
            'is_active' => $isActive,
        ], $overrides));
    }

    public function test_unauthenticated_access_to_all_protected_endpoints_is_rejected_with_401(): void
    {
        $category = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        $product = Product::query()->create([
            'kode_barang' => '00001001',
            'nama_barang' => 'LAMPU TEST',
            'category_id' => $category->id,
            'harga' => 10000,
            'qty' => 5,
        ]);

        // Public health remains reachable
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('status', 'ok');

        // All operational & auth-protected endpoints reject anonymous callers with 401
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Rogue Owner',
            'email' => 'rogue@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'owner',
        ])->assertUnauthorized();

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->putJson('/api/v1/auth/profile', [])->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout-all')->assertUnauthorized();

        $this->getJson('/api/v1/dashboard/summary')->assertUnauthorized();
        $this->getJson('/api/v1/categories')->assertUnauthorized();
        $this->postJson('/api/v1/categories', ['code' => 'XX', 'name' => 'Anon'])->assertUnauthorized();
        $this->getJson("/api/v1/categories/{$category->id}")->assertUnauthorized();
        $this->putJson("/api/v1/categories/{$category->id}", ['name' => 'X'])->assertUnauthorized();
        $this->deleteJson("/api/v1/categories/{$category->id}")->assertUnauthorized();

        $this->getJson('/api/v1/products')->assertUnauthorized();
        $this->getJson('/api/v1/products/lookup?code=00001001')->assertUnauthorized();
        $this->postJson('/api/v1/products', [])->assertUnauthorized();
        $this->getJson("/api/v1/products/{$product->id}")->assertUnauthorized();
        $this->putJson("/api/v1/products/{$product->id}", [])->assertUnauthorized();
        $this->deleteJson("/api/v1/products/{$product->id}")->assertUnauthorized();
        $this->postJson('/api/v1/products/import', ['rows' => []])->assertUnauthorized();

        $this->postJson("/api/v1/products/{$product->id}/stock", [
            'change_type' => 'IN',
            'amount' => 1,
        ])->assertUnauthorized();
        $this->getJson("/api/v1/products/{$product->id}/stock-logs")->assertUnauthorized();
        $this->getJson('/api/v1/stock-logs')->assertUnauthorized();

        $this->postJson('/api/v1/ai/classify', ['nama_barang' => 'LAMPU'])->assertUnauthorized();
        $this->postJson('/api/v1/ai/generate-description', ['nama_barang' => 'LAMPU'])->assertUnauthorized();
        $this->getJson('/api/v1/ai/logs')->assertUnauthorized();
    }

    public function test_non_owner_is_rejected_on_register_and_import_while_owner_succeeds(): void
    {
        Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);

        $staff = $this->createUser('staff');
        $staffToken = $staff->createToken('test')->plainTextToken;

        $this->withToken($staffToken)
            ->postJson('/api/v1/auth/register', [
                'name' => 'Escalated',
                'username' => 'escalated',
                'email' => 'escalated@istanajaya.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'owner',
            ])
            ->assertForbidden();

        $this->withToken($staffToken)
            ->postJson('/api/v1/products/import', [
                'rows' => [[
                    'kode_barang' => '00009010',
                    'nama_barang' => 'LAMPU STAFF',
                    'kategori' => 'Bola Lampu',
                    'harga' => 10000,
                    'qty' => 2,
                ]],
            ])
            ->assertForbidden();

        $owner = $this->createUser('owner');
        $ownerToken = $owner->createToken('test')->plainTextToken;

        $this->app['auth']->forgetGuards();

        $this->withToken($ownerToken)
            ->postJson('/api/v1/auth/register', [
                'name' => 'New Staff',
                'username' => 'newstaff',
                'email' => 'newstaff@istanajaya.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'staff',
            ])
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'staff');
    }

    public function test_deactivated_user_is_rejected_even_with_existing_sanctum_token(): void
    {
        $category = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        $product = Product::query()->create([
            'kode_barang' => '00001002',
            'nama_barang' => 'LAMPU DEACTIVATION',
            'category_id' => $category->id,
            'harga' => 15000,
            'qty' => 5,
        ]);

        $user = $this->createUser('owner');
        $token = $user->createToken('react-vite-client')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        // Deactivate via model update -> tokens revoked automatically AND Sanctum callback rejects
        $user->update(['is_active' => false]);
        $this->assertSame(0, $user->tokens()->count());

        // Even if a token existed in DB (e.g. out-of-band SQL deactivation without Eloquent hook),
        // Sanctum::authenticateAccessTokensUsing must still reject it with 401.
        $staleToken = $user->createToken('stale-bypass')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($staleToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($staleToken)->putJson('/api/v1/auth/profile', [
            'name' => 'Hacked',
            'username' => $user->username,
            'email' => $user->email,
        ])->assertUnauthorized();
        $this->withToken($staleToken)->postJson("/api/v1/products/{$product->id}/stock", [
            'change_type' => 'IN',
            'amount' => 1,
        ])->assertUnauthorized();
    }

    public function test_token_expiration_password_change_revocation_and_logout_all(): void
    {
        $this->assertSame(1440, config('sanctum.expiration'));

        $owner = $this->createUser('owner', true, [
            'username' => 'ownerrotate',
            'email' => 'ownerrotate@istanajaya.test',
        ]);

        $token1 = $owner->createToken('device-1')->plainTextToken;
        $token2 = $owner->createToken('device-2')->plainTextToken;

        // Password change must revoke ALL existing tokens
        $this->withToken($token1)
            ->putJson('/api/v1/auth/profile', [
                'name' => $owner->name,
                'username' => $owner->username,
                'email' => $owner->email,
                'current_password' => 'Password123!',
                'password' => 'NewPassword456!',
                'password_confirmation' => 'NewPassword456!',
            ])
            ->assertOk();

        $this->assertSame(0, $owner->tokens()->count());
        $this->app['auth']->forgetGuards();

        $this->withToken($token1)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($token2)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Test logout-all revokes all active tokens
        $token3 = $owner->createToken('device-3')->plainTextToken;
        $token4 = $owner->createToken('device-4')->plainTextToken;

        $this->withToken($token3)->postJson('/api/v1/auth/logout-all')->assertOk();
        $this->assertSame(0, $owner->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token4)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Test logout with all=true
        $token5 = $owner->createToken('device-5')->plainTextToken;
        $token6 = $owner->createToken('device-6')->plainTextToken;

        $this->withToken($token5)->postJson('/api/v1/auth/logout', ['all' => true])->assertOk();
        $this->assertSame(0, $owner->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token6)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Test Sanctum expiration enforcement (token older than 1440 minutes rejected)
        $expiredPlain = $owner->createToken('expired-device')->plainTextToken;
        $pat = PersonalAccessToken::findToken($expiredPlain);
        $pat->forceFill(['created_at' => now()->subMinutes(1441)])->save();

        $this->app['auth']->forgetGuards();
        $this->withToken($expiredPlain)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_stock_log_resource_hides_user_email_for_authenticated_staff(): void
    {
        $owner = $this->createUser('owner', true, [
            'username' => 'bossman',
            'email' => 'secret-owner@istanajaya.test',
        ]);
        $staff = $this->createUser('staff');
        $category = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        $product = Product::query()->create([
            'kode_barang' => '00001003',
            'nama_barang' => 'LAMPU AUDIT',
            'category_id' => $category->id,
            'harga' => 10000,
            'qty' => 5,
        ]);

        StockLog::query()->create([
            'product_id' => $product->id,
            'user_id' => $owner->id,
            'change_type' => 'IN',
            'qty_before' => 0,
            'qty_change' => 5,
            'qty_after' => 5,
            'note' => 'Initial',
        ]);

        $staffToken = $staff->createToken('staff')->plainTextToken;

        $this->withToken($staffToken)
            ->getJson('/api/v1/stock-logs')
            ->assertOk()
            ->assertJsonPath('data.0.user.username', 'bossman')
            ->assertJsonPath('data.0.user.role', 'owner')
            ->assertJsonMissingPath('data.0.user.email');

        $this->withToken($staffToken)
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonMissingPath('data.recent_stock_logs.0.user.email');
    }

    public function test_login_and_ai_rate_limiting_and_password_max_72_bytes(): void
    {
        $user = $this->createUser('staff', true, ['username' => 'ratelimituser']);
        $token = $user->createToken('staff')->plainTextToken;

        // Password > 72 chars rejected with 422 on login
        $this->postJson('/api/v1/auth/login', [
            'login' => 'ratelimituser',
            'password' => str_repeat('a', 73),
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // 5 login attempts allowed (1 already used above -> 4 more), 6th gets 429
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'login' => 'ratelimituser',
                'password' => 'wrongpass',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'login' => 'ratelimituser',
            'password' => 'wrongpass',
        ])->assertStatus(429);

        // AI rate limiter: 12 requests/min per user, 13th gets 429
        Http::fake([
            '*/classify' => Http::response([
                'predicted_category' => 'Bola Lampu',
                'confidence_score' => 0.9,
                'model_name' => 'v1',
            ], 200),
        ]);

        for ($i = 0; $i < 12; $i++) {
            $this->withToken($token)
                ->postJson('/api/v1/ai/classify', ['nama_barang' => 'LAMPU LED 5W'])
                ->assertOk();
        }

        $this->withToken($token)
            ->postJson('/api/v1/ai/classify', ['nama_barang' => 'LAMPU LED 5W'])
            ->assertStatus(429);
    }

    public function test_ai_generate_description_binds_prompt_to_db_product_and_sanitizes_upstream_errors(): void
    {
        $staff = $this->createUser('staff');
        $token = $staff->createToken('staff')->plainTextToken;

        $category = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        $product = Product::query()->create([
            'kode_barang' => '00004010',
            'nama_barang' => 'LAMPU ASLI DB 10W',
            'category_id' => $category->id,
            'harga' => 25000,
            'qty' => 10,
            'satuan' => 'pcs',
        ]);

        // apply_to_product=true requires a valid product_id
        $this->withToken($token)
            ->postJson('/api/v1/ai/generate-description', [
                'nama_barang' => 'BARANG PALSU',
                'apply_to_product' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id']);

        Http::fake([
            '*/generate-description' => Http::response([
                'deskripsi' => 'Deskripsi aman berbasis data produk DB.',
                'model_name' => 'gemini-2.5-flash',
            ], 200),
        ]);

        // Attacker tries to inject spoofed prompt fields while targeting real product_id
        $this->withToken($token)
            ->postJson('/api/v1/ai/generate-description', [
                'nama_barang' => 'PROMPT INJECTION PALSU',
                'kategori' => 'Kategori Palsu',
                'harga' => 1,
                'merek' => 'InjectedBrand',
                'product_id' => $product->id,
                'apply_to_product' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.applied_to_product', true);

        Http::assertSent(function (HttpClientRequest $request): bool {
            $body = $request->data();

            return $body['nama_barang'] === 'LAMPU ASLI DB 10W'
                && $body['kategori'] === 'Bola Lampu'
                && $body['harga'] === 25000
                && ! array_key_exists('merek', $body);
        });

        // Upstream 500 error detail must NOT leak to client
        Http::fake([
            '*/classify' => Http::response([
                'detail' => 'INTERNAL_GEMINI_API_KEY_ERROR_STACKTRACE',
            ], 500),
        ]);

        $errorResp = $this->withToken($token)
            ->postJson('/api/v1/ai/classify', ['nama_barang' => 'LAMPU TEST'])
            ->assertStatus(502);

        $this->assertStringNotContainsString('INTERNAL_GEMINI_API_KEY_ERROR_STACKTRACE', (string) $errorResp->json('message'));

        // ConnectionException must NOT leak FastAPI or port 8001
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 8001'));

        $connResp = $this->withToken($token)
            ->postJson('/api/v1/ai/classify', ['nama_barang' => 'LAMPU TEST'])
            ->assertStatus(503);

        $this->assertStringNotContainsString('8001', (string) $connResp->json('message'));
        $this->assertStringNotContainsString('FastAPI', (string) $connResp->json('message'));
    }

    public function test_stock_max_bounds_kode_barang_validation_import_ordering_and_like_escaping(): void
    {
        $owner = $this->createUser('owner');
        $token = $owner->createToken('owner')->plainTextToken;

        $catA = Category::query()->create(['code' => 'BL', 'name' => 'Bola Lampu']);
        Category::query()->create(['code' => 'CA', 'name' => 'Cat']);

        $product = Product::query()->create([
            'kode_barang' => '00007001',
            'nama_barang' => 'LAMPU MAX',
            'category_id' => $catA->id,
            'harga' => 10000,
            'qty' => 2147483640,
        ]);

        // Overflowing MAX_INT_VALUE (2147483647) via IN must fail cleanly with 422
        $this->withToken($token)
            ->postJson("/api/v1/products/{$product->id}/stock", [
                'change_type' => 'IN',
                'amount' => 10,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        // Exceeding MAX_INT_VALUE directly in request validation fails with 422
        $this->withToken($token)
            ->postJson("/api/v1/products/{$product->id}/stock", [
                'change_type' => 'OPNAME',
                'amount' => 2147483648,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        // Multibyte / non-digit kode_barang rejected in store & import
        $this->withToken($token)
            ->postJson('/api/v1/products', [
                'kode_barang' => 'éééé',
                'nama_barang' => 'UTF8 CODE',
                'category_id' => $catA->id,
                'harga' => 1000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['kode_barang']);

        $this->withToken($token)
            ->postJson('/api/v1/products/import', [
                'rows' => [[
                    'kode_barang' => 'éééé',
                    'nama_barang' => 'UTF8 IMPORT',
                    'kategori' => 'Bola Lampu',
                    'harga' => 1000,
                    'qty' => 1,
                ]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.0.kode_barang']);

        // Unsorted valid batch succeeds deterministically
        $this->withToken($token)
            ->postJson('/api/v1/products/import', [
                'rows' => [
                    [
                        'kode_barang' => '9002',
                        'nama_barang' => 'PRODUK B',
                        'kategori' => 'Bola Lampu',
                        'harga' => 2000,
                        'qty' => 5,
                    ],
                    [
                        'kode_barang' => '9001',
                        'nama_barang' => 'PRODUK A',
                        'kategori' => 'Bola Lampu',
                        'harga' => 1000,
                        'qty' => 3,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.created', 2);

        // LIKE wildcard escaping: '%' must NOT match unrelated rows
        $this->withToken($token)
            ->getJson('/api/v1/categories?search=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withToken($token)
            ->getJson('/api/v1/products?search=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Search > 100 chars rejected with 422
        $this->withToken($token)
            ->getJson('/api/v1/products?search='.str_repeat('a', 101))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['search']);

        // Optional pagination on categories
        $this->withToken($token)
            ->getJson('/api/v1/categories?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_user_seeder_uses_first_or_create_and_skips_production(): void
    {
        // In testing environment, creates default owner once
        $this->seed(UserSeeder::class);
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $this->assertTrue(Hash::check('owner123', $owner->password));

        // Rotate password & deactivate -> re-running UserSeeder must NOT overwrite
        $owner->update([
            'password' => 'RotatedSecret999!',
            'is_active' => false,
        ]);

        $this->seed(UserSeeder::class);
        $owner->refresh();

        $this->assertTrue(Hash::check('RotatedSecret999!', $owner->password));
        $this->assertFalse($owner->is_active);

        // In production environment, UserSeeder must not create default owner
        User::query()->delete();
        $this->app->detectEnvironment(fn (): string => 'production');
        (new UserSeeder)->run();
        $this->assertSame(0, User::query()->where('username', 'owner')->count());
    }
}
