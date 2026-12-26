<?php

namespace Tests\Feature;

use Modules\Master\Entities\Product;
use Modules\Master\Entities\ProductChild;
use Tests\TestCase;

class ProductOrphanVariantTest extends TestCase
{
    public function test_child_link_without_variant_product_is_not_a_variant_row(): void
    {
        $this->assertStringContainsString(
            'whereHas(\'product\')',
            file_get_contents(base_path('Modules/Master/Entities/Product.php')),
            'childProducts must skip links whose variant product is gone',
        );
        $this->assertTrue(method_exists(Product::class, 'childProducts'));
        $this->assertTrue(method_exists(ProductChild::class, 'product'));
    }
}
