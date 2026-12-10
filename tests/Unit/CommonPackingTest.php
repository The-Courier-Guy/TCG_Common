<?php

namespace Tcg\Common\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tcg\Common\Packing\Controllers\CommonPackingController;
use Tcg\Common\Models\Product;

class CommonPackingTest extends TestCase
{
    public function testDefaultDimensionsAreUsed()
    {
        $standardItems     = $this->getStandardEmptyItems();
        foreach ($standardItems as $item) {
            $this->assertNotEmpty($item->dimension);
            $this->assertArrayHasKey('length', $item->dimension);
            $this->assertArrayHasKey('width', $item->dimension);
            $this->assertArrayHasKey('height', $item->dimension);
            $this->assertArrayHasKey('mass', $item->dimension);
            $dimension = $item->dimension;
            $this->assertGreaterThan(0, $dimension['length']);
            $this->assertGreaterThan(0, $dimension['width']);
            $this->assertGreaterThan(0, $dimension['height']);
            $this->assertGreaterThan(0, $dimension['mass']);
        }
    }
    public function testCalculateMultiFittingItems()
    {
        $standardItems     = $this->getStandardItems();
        $boxes             = $this->getBoxes();
        $packingController = new CommonPackingController($boxes);
        $parcels           = $packingController->calculateMultiFittingItems($standardItems);
        $this->assertNotEmpty($parcels);
        $this->assertCount(2, $parcels);
        $this->assertEquals($this->getExpectedParcels(), $parcels);
    }

    public function testCalculateMultiFittingItemsRespectsBoxMaxWeight()
    {
        $boxes = [
            [
                'id'         => 1,
                'length'     => 30.0,
                'width'      => 30.0,
                'height'     => 30.0,
                'max_weight' => 1.7,
                'volume'     => 30 * 30 * 30,
                'dimension'  => [
                    'length' => 30,
                    'width'  => 30,
                    'height' => 30,
                    'volume' => 30 * 30 * 30,
                ],
            ],
        ];
        $items = [
            new Product('product-6', 10.0, 'Product 6cm', 'variant-6', 17, [
                'length' => 6,
                'width'  => 6,
                'height' => 6,
                'mass'   => 0.1,
            ]),
            new Product('product-5', 10.0, 'Product 5cm', 'variant-5', 5, [
                'length' => 5,
                'width'  => 5,
                'height' => 5,
                'mass'   => 0.1,
            ]),
        ];

        $packingController = new CommonPackingController($boxes);
        $parcels           = $packingController->calculateMultiFittingItems($items);

        // 22 items x 0.1kg = 2.2kg total, which cannot fit in one 1.7kg box
        $this->assertCount(2, $parcels);
        $totalMass = 0;
        foreach ($parcels as $parcel) {
            $this->assertLessThanOrEqual(1.7 + 0.0001, $parcel['mass']);
            $this->assertEquals(30, $parcel['length']);
            $this->assertEquals(30, $parcel['width']);
            $this->assertEquals(30, $parcel['height']);
            $totalMass += $parcel['mass'];
        }
        $this->assertEqualsWithDelta(2.2, $totalMass, 0.001);
    }

    public function testCalculateMultiFittingItemsWithUnlimitedWeightBox()
    {
        $boxes = [
            [
                'id'         => 1,
                'length'     => 10.0,
                'width'      => 10.0,
                'height'     => 10.0,
                'max_weight' => 5.0,
                'volume'     => 10 * 10 * 10,
                'dimension'  => [
                    'length' => 10,
                    'width'  => 10,
                    'height' => 10,
                    'volume' => 10 * 10 * 10,
                ],
            ],
            [
                'id'         => 2,
                'length'     => 30.0,
                'width'      => 30.0,
                'height'     => 30.0,
                'max_weight' => 0, // not set
                'volume'     => 30 * 30 * 30,
                'dimension'  => [
                    'length' => 30,
                    'width'  => 30,
                    'height' => 30,
                    'volume' => 30 * 30 * 30,
                ],
            ],
        ];
        $items = [
            new Product('product-10', 10.0, 'Product 10cm', 'variant-10', 4, [
                'length' => 10,
                'width'  => 10,
                'height' => 10,
                'mass'   => 0.5,
            ]),
            new Product('product-5', 10.0, 'Product 5cm', 'variant-5', 4, [
                'length' => 5,
                'width'  => 5,
                'height' => 5,
                'mass'   => 0.2,
            ]),
        ];

        $packingController = new CommonPackingController($boxes);
        $parcels           = $packingController->calculateMultiFittingItems($items);

        // The unlimited-weight (max_weight 0 -> normalised to a very large number) 30x30x30 box
        // carries every item, so everything fits in a single parcel
        $this->assertCount(1, $parcels);
        $parcel = $parcels[0];
        $this->assertEquals(30, $parcel['length']);
        $this->assertEquals(30, $parcel['width']);
        $this->assertEquals(30, $parcel['height']);
        $this->assertEquals(999999999, $parcel['maxWeight']);
        $this->assertEqualsWithDelta(2.8, $parcel['mass'], 0.001);
    }

    public function testCalculateMultiFittingItemsMixedSizesInSingleBox()
    {
        $boxes = [
            [
                'id'         => 1,
                'length'     => 30.0,
                'width'      => 30.0,
                'height'     => 30.0,
                'max_weight' => 2.0,
                'volume'     => 30 * 30 * 30,
                'dimension'  => [
                    'length' => 30,
                    'width'  => 30,
                    'height' => 30,
                    'volume' => 30 * 30 * 30,
                ],
            ],
        ];
        $items = [
            new Product('product-20', 10.0, 'Product 20cm', 'variant-20', 1, [
                'length' => 20,
                'width'  => 20,
                'height' => 20,
                'mass'   => 1.0,
            ]),
            new Product('product-10', 10.0, 'Product 10cm', 'variant-10', 4, [
                'length' => 10,
                'width'  => 10,
                'height' => 10,
                'mass'   => 0.5,
            ]),
        ];

        $packingController = new CommonPackingController($boxes);
        $parcels           = $packingController->calculateMultiFittingItems($items);

        // 3kg of items cannot fit a 2kg box: the 20cm product and two 10cm products fill the first box,
        // the remaining two 10cm products go in a second box
        $this->assertCount(2, $parcels);
        $totalMass = 0;
        foreach ($parcels as $parcel) {
            $this->assertEquals(30, $parcel['length']);
            $this->assertEquals(30, $parcel['width']);
            $this->assertEquals(30, $parcel['height']);
            $this->assertEquals(2.0, $parcel['maxWeight']);
            $this->assertLessThanOrEqual(2.0, $parcel['mass']);
            $totalMass += $parcel['mass'];
        }
        $this->assertEqualsWithDelta(3.0, $totalMass, 0.001);
        $this->assertEqualsWithDelta(2.0, $parcels[0]['mass'], 0.001);
        $this->assertEqualsWithDelta(1.0, $parcels[1]['mass'], 0.001);
        $this->assertEqualsWithDelta(50.0, $parcels[0]['value'] + $parcels[1]['value'], 0.001);
    }

    public function testCalculateMultiFittingItemsHeavySmallAndLightLargeProducts()
    {
        $boxes = [
            [
                'id'         => 1,
                'length'     => 20.0,
                'width'      => 20.0,
                'height'     => 20.0,
                'max_weight' => 10.0,
                'volume'     => 20 * 20 * 20,
                'dimension'  => [
                    'length' => 20,
                    'width'  => 20,
                    'height' => 20,
                    'volume' => 20 * 20 * 20,
                ],
            ],
            [
                'id'         => 2,
                'length'     => 40.0,
                'width'      => 40.0,
                'height'     => 40.0,
                'max_weight' => 2.0,
                'volume'     => 40 * 40 * 40,
                'dimension'  => [
                    'length' => 40,
                    'width'  => 40,
                    'height' => 40,
                    'volume' => 40 * 40 * 40,
                ],
            ],
        ];
        $items = [
            new Product('product-10', 10.0, 'Product 10cm', 'variant-10', 3, [
                'length' => 10,
                'width'  => 10,
                'height' => 10,
                'mass'   => 5.0,
            ]),
            new Product('product-30', 10.0, 'Product 30cm', 'variant-30', 1, [
                'length' => 30,
                'width'  => 30,
                'height' => 30,
                'mass'   => 1.0,
            ]),
        ];

        $packingController = new CommonPackingController($boxes);
        $parcels           = $packingController->calculateMultiFittingItems($items);

        // The 30cm product only fits the 40cm box; the 5kg products are too heavy for it, so they use the 20cm box,
        // two per box (10kg limit)
        $this->assertCount(3, $parcels);

        $large = array_values(array_filter($parcels, fn($p) => $p['description'] === 'Product 30cm'));
        $this->assertCount(1, $large);
        $this->assertEquals(40, $large[0]['length']);
        $this->assertEquals(40, $large[0]['width']);
        $this->assertEquals(40, $large[0]['height']);
        $this->assertEquals(2.0, $large[0]['maxWeight']);
        $this->assertEqualsWithDelta(1.0, $large[0]['mass'], 0.001);

        $small = array_values(array_filter($parcels, fn($p) => $p['description'] === 'Product 10cm'));
        $this->assertCount(2, $small);
        $totalMass = 0;
        foreach ($small as $parcel) {
            $this->assertEquals(20, $parcel['length']);
            $this->assertEquals(20, $parcel['width']);
            $this->assertEquals(20, $parcel['height']);
            $this->assertEquals(10.0, $parcel['maxWeight']);
            $this->assertLessThanOrEqual(10.0, $parcel['mass']);
            $totalMass += $parcel['mass'];
        }
        $this->assertEqualsWithDelta(15.0, $totalMass, 0.001);
    }

    public function testItemNoBoxTakesOnSizeAndWeightTogetherIsSetAside()
    {
        // The first box is big enough but its limit is too low; the second carries the weight but is too small.
        $packingController = new CommonPackingController([
            ['length' => 10.0, 'width' => 10.0, 'height' => 10.0, 'max_weight' => 2.0],
            ['length' => 3.0, 'width' => 3.0, 'height' => 3.0, 'max_weight' => 10.0],
        ]);
        $item = new Product('product-5kg', 100.0, 'Product 5kg', 'variant-5kg', 1, [
            'length' => 5,
            'width'  => 5,
            'height' => 5,
            'mass'   => 5.0,
        ]);

        [$tooBigOrHeavy, $singles, $containerItems, $dimensionBased] = $packingController->partitionItems([$item]);

        $this->assertSame([$item], $tooBigOrHeavy);
        $this->assertSame([], $singles);
        $this->assertSame([], $containerItems);
        $this->assertSame([], $dimensionBased);

        $parcels = $packingController->packTooBigOrHeavyItems($tooBigOrHeavy);
        $this->assertCount(1, $parcels);
        $this->assertEqualsWithDelta(5.0, $parcels[0]['mass'], 0.0001);
    }

    private function getStandardItems(): array
    {
        $product300g = new Product(
            'product-300g',
            10.0,
            'Product 300g',
            'variant-300g',
            7,
            [
                'length' => 0,
                'width'  => 0,
                'height' => 0,
                'mass'   => 0.3, // 300g
            ],
        );
        $product3kg  = new Product(
            'product-3kg',
            10.0,
            'Product 3kg',
            'variant-3kg',
            3,
            [
                'length' => 0,
                'width'  => 0,
                'height' => 0,
                'mass'   => 3.0, // 3kg
            ],
        );

        return [
            $product300g,
            $product3kg,
        ];
    }
    private function getStandardEmptyItems(): array
    {
        $product300g = new Product(
            'product-300g',
            10.0,
            'Product 300g',
            'variant-300g',
            7,
            [
                'length' => 0,
                'width'  => 0,
                'height' => 0,
                'mass'   => 0.0, // 300g
            ],
        );
        $product3kg  = new Product(
            'product-3kg',
            10.0,
            'Product 3kg',
            'variant-3kg',
            3,
            [
                'length' => 0,
                'width'  => 0,
                'height' => 0,
                'mass'   => 0.0, // 3kg
            ],
        );

        return [
            $product300g,
            $product3kg,
        ];
    }

    private function getBoxes(): array
    {
        return [
            [
                'id'         => 1,
                'length'     => 50.0,
                'width'      => 40.0,
                'height'     => 30.0,
                'max_weight' => 2.0, // kg
                'volume'     => 50 * 40 * 30,
                'dimension'  => [
                    'length' => 50,
                    'width'  => 40,
                    'height' => 30,
                    'volume' => 50 * 40 * 30,
                ],
            ],
            [
                'id'         => 2,
                'length'     => 80.0,
                'width'      => 70.0,
                'height'     => 60.0,
                'max_weight' => 10.0, // kg
                'volume'     => 80 * 70 * 60,
                'dimension'  => [
                    'length' => 80,
                    'width'  => 70,
                    'height' => 60,
                    'volume' => 80 * 70 * 60,
                ],
            ],
        ];
    }

    private function getExpectedParcels(): array
    {
        return [
            [
                'item'        => 1,
                'description' => 'Product 3kg',
                'pieces'      => 1,
                'length'      => 80,
                'width'       => 70,
                'height'      => 60,
                'mass'        => 9.9, // kg
                'value'       => 60.0, // example value
                'maxWeight'   => 10.0, // kg
            ],
            [
                'item'        => 2,
                'description' => 'Product 300g',
                'pieces'      => 1,
                'length'      => 50,
                'width'       => 40,
                'height'      => 30,
                'mass'        => 1.2, // kg
                'value'       => 40.0, // example value
                'maxWeight'   => 2.0, // kg
            ],
        ];
    }
}
