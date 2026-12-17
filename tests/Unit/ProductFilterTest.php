<?php

namespace Tests\Unit;

use App\Support\Products\ProductFilter;
use PHPUnit\Framework\TestCase;

class ProductFilterTest extends TestCase
{
    public function test_normalize_deduplicates_products_groups_and_attributes(): void
    {
        $filters = ProductFilter::normalize([
            [
                'product_id' => '12',
                'groups' => [
                    ['type_attribute_id' => '20', 'attribute_ids' => ['201', '202', '201']],
                    ['type_attribute_id' => 20, 'attribute_ids' => [202, 203]],
                    ['type_attribute_id' => 10, 'attribute_ids' => ['101']],
                ],
            ],
            [
                // Same logical clause, with another order and duplicate values.
                'product_id' => 12,
                'groups' => [
                    ['type_attribute_id' => 10, 'attribute_ids' => [101, 101]],
                    ['type_attribute_id' => 20, 'attribute_ids' => [203, 202, 201]],
                ],
            ],
            ['product_id' => '13', 'groups' => []],
            ['product_id' => 'invalid', 'groups' => []],
        ]);

        $this->assertSame([
            [
                'product_id' => 12,
                'groups' => [
                    ['type_attribute_id' => 10, 'attribute_ids' => [101]],
                    ['type_attribute_id' => 20, 'attribute_ids' => [201, 202, 203]],
                ],
            ],
            [
                'product_id' => 13,
                'groups' => [],
            ],
        ], $filters);
    }

    public function test_empty_groups_preserve_product_only_selection(): void
    {
        $this->assertSame([
            ['product_id' => 7, 'groups' => []],
        ], ProductFilter::normalize([
            ['product_id' => 7],
            ['product_id' => 7, 'groups' => []],
        ]));
    }
}
