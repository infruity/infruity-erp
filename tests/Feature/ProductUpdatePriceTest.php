<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\QaFixtures;
use Tests\TestCase;

/**
 * Inline price edit on the Produk list (PUT products/{id}/update-price). The page shows the status-specific message,
 * so the endpoint must answer with a clear status: 200 saved, 403 branch not bound to the account, 422 bad input.
 * Run: php vendor/bin/phpunit -c phpunit.mysql.xml --filter ProductUpdatePriceTest
 */
class ProductUpdatePriceTest extends TestCase
{
    use QaFixtures;

    private int $gba;
    private int $gkb;
    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlTestDatabase();
        $this->rememberCommittedBaseline();
        $this->gba = $this->makeBranch('GBA');
        $this->gkb = $this->makeBranch('GKB');
        $this->product = $this->makeProduct('Jus');
        $this->actAsRole($this->makeUser($this->superAdminRoleId(), [], [$this->gba]), 1);
    }

    protected function tearDown(): void
    {
        $this->cleanCommittedRows();
        parent::tearDown();
    }

    private function updatePrice(array $data)
    {
        return $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->putJson("/products/{$this->product}/update-price", $data);
    }

    public function test_saves_branch_price_for_a_bound_branch(): void
    {
        $this->updatePrice(['price' => '17000', 'branch_id' => (string) $this->gba])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame(17000, (int) DB::table('product_branch')
            ->where(['product_id' => $this->product, 'branch_id' => $this->gba])->value('price'));
    }

    /** The page sends this form: a real form PUT loses its fields on the production server. */
    public function test_the_page_saves_with_post_and_method_override(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->post("/products/{$this->product}/update-price", ['_method' => 'PUT', 'price' => '19000', 'branch_id' => (string) $this->gba], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertSame(19000, (int) DB::table('product_branch')
            ->where(['product_id' => $this->product, 'branch_id' => $this->gba])->value('price'));
    }

    public function test_no_page_sends_fields_with_a_real_form_put(): void
    {
        $senders = [
            'Modules/Master/Resources/views/products/index.blade.php' => '/update-price`',
            'Modules/Master/Resources/views/products/partials/create-script.blade.php' => "url: '/products/variants/' + id,",
            'public/assets/js/delivery-order-mobile.js' => 'url: `/delivery-order/set-selesai/',
        ];
        foreach ($senders as $file => $url) {
            $request = substr(strstr(file_get_contents(base_path($file)), $url), 0, 600);
            $this->assertStringContainsString("type: 'POST'", $request, $file);
            $this->assertStringContainsString("_method: 'PUT'", $request, $file);
        }
    }

    public function test_branch_zero_saves_the_base_price(): void
    {
        $this->updatePrice(['price' => '18000', 'branch_id' => '0'])->assertOk();

        $this->assertSame(18000, (int) DB::table('products')->where('id', $this->product)->value('price'));
    }

    public function test_branch_not_bound_to_the_account_is_forbidden(): void
    {
        $this->updatePrice(['price' => '17000', 'branch_id' => (string) $this->gkb])->assertForbidden();

        $this->assertFalse(DB::table('product_branch')
            ->where(['product_id' => $this->product, 'branch_id' => $this->gkb])->exists());
    }

    public function test_missing_branch_is_rejected_with_a_message(): void
    {
        $this->updatePrice(['price' => '17000'])->assertStatus(422)->assertJsonPath('success', false);
    }
}
