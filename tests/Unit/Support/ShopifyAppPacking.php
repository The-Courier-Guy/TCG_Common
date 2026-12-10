<?php

namespace Tcg\Common\Tests\Unit\Support;

use Tcg\Common\Models\Product;
use Tcg\Common\Packing\Controllers\ShipLogicParcelController;

require_once __DIR__ . '/CallLimitedPackingController.php';

/**
 * Packs an order with this library the way the Shopify app does.
 *
 * The steps mirror App\Http\Controllers\ShipLogicController on the app's release/1.9.0 branch (the first release that
 * uses this library): its constructor, prepareItems() and tryGetParcelsAfter(). Keep them in step with the app.
 */
class ShopifyAppPacking
{
    private const DEFAULT_DIMENSION_CM = 1.0;
    private const DEFAULT_WEIGHT_GRAMS = 100.0;

    /**
     * @param array $boxRows [[length, width, height, max_weight], ...] as saved in tcg_boxes
     * @param array $itemRows [[quantity, length, width, height, grams, single_parcel_item], ...]
     * @param int $callLimit Give up after this many box-filling passes, so an endless loop fails instead of hanging
     *
     * @return array [[length, width, height, mass, value], ...]
     */
    public static function pack(array $boxRows, array $itemRows, int $callLimit = 5000): array
    {
        $parcelController = new ShipLogicParcelController(self::appBoxes($boxRows));
        $packer           = new CallLimitedPackingController(
            $parcelController->commonPackingController->getBoxes(),
            $callLimit
        );

        list($tooBigOrHeavyItems, $singles, , $dimensionBased) = $packer->partitionItems(self::appItems($itemRows));

        $parcels = array_merge(
            $packer->packSingleItems($singles),
            $packer->packTooBigOrHeavyItems($tooBigOrHeavyItems),
            $packer->packDimensionedItems($dimensionBased)
        );

        return array_map(
            fn(array $parcel) => [
                $parcel['length'] ?? 0,
                $parcel['width'] ?? 0,
                $parcel['height'] ?? 0,
                $parcel['mass'] ?? 0.0,
                $parcel['value'] ?? 0.0,
            ],
            array_values($parcels)
        );
    }

    /**
     * TcgService::tcgBoxes->toArray() followed by the ShipLogicController constructor.
     */
    private static function appBoxes(array $boxRows): array
    {
        $boxes = [];
        foreach ($boxRows as $index => [$length, $width, $height, $maxWeight]) {
            // TcgBox appends a whole-number "dimension" and "volume" to every row
            $sides = [(int)$length, (int)$width, (int)$height];
            rsort($sides);
            $volume  = (int)($length * $width * $height);
            $boxes[] = [
                'id'         => $index + 1,
                'length'     => $length,
                'width'      => $width,
                'height'     => $height,
                'max_weight' => $maxWeight,
                'volume'     => $volume,
                'dimension'  => [
                    'length' => $sides[0],
                    'width'  => $sides[1],
                    'height' => $sides[2],
                    'volume' => $volume,
                ],
            ];
        }

        foreach ($boxes as $key => $box) {
            $boxValues = [$box['length'], $box['width'], $box['height']];
            rsort($boxValues);
            foreach (['length', 'width', 'height'] as $index => $boxKey) {
                $boxes[$key][$boxKey] = $boxValues[$index];
            }
            if ((int)$box['length'] === 0 || (int)$box['width'] === 0 || (int)$box['height'] === 0) {
                unset($boxes[$key]);
            }
        }

        return $boxes;
    }

    /**
     * ShipLogicController::prepareItems().
     */
    private static function appItems(array $itemRows): array
    {
        $products = [];
        foreach ($itemRows as $index => [$quantity, $length, $width, $height, $grams, $single]) {
            $sides = [
                max(self::DEFAULT_DIMENSION_CM, (float)$length),
                max(self::DEFAULT_DIMENSION_CM, (float)$width),
                max(self::DEFAULT_DIMENSION_CM, (float)$height),
            ];
            rsort($sides);

            $product                                = new Product(
                (string)$index,
                100.0,
                "Item $index",
                (string)$index,
                $quantity
            );
            $product->dimension['length']           = $sides[0];
            $product->dimension['width']            = $sides[1];
            $product->dimension['height']           = $sides[2];
            $product->dimension['volume']           = $sides[0] * $sides[1] * $sides[2];
            $product->options['single_parcel_item'] = $single;
            $product->dimension['mass']             = ($grams > 0 ? $grams : self::DEFAULT_WEIGHT_GRAMS) / 1000.0;
            $products[]                             = $product;
        }

        usort($products, fn(Product $a, Product $b) => $b->dimension['length'] <=> $a->dimension['length']);

        return $products;
    }
}
