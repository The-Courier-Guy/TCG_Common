<?php

namespace Tcg\Common\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcg\Common\Tests\Unit\Support\ShopifyAppPacking;

require_once __DIR__ . '/Support/ShopifyAppPacking.php';

/**
 * This library must pack orders exactly as the released Shopify app does.
 *
 * tests/Fixtures/shopify-master-packing.json holds what the app's master branch packs for a set of orders, recorded
 * by running the app's own code (see tests/Fixtures/generate-master-packing-fixture.php). Every order here is packed
 * with this library, the way the app calls it, and the parcels must be the same: the same sizes, masses and values.
 * The order of the parcels is not compared.
 *
 * For some orders the app's master branch leaves items out of the parcels altogether. Those are not held to master's
 * result; the library must instead finish and pack the whole order.
 */
class MasterPackingParityTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../Fixtures/shopify-master-packing.json';

    private static ?array $fixture = null;

    public static function ordersMasterPacksInFull(): array
    {
        return self::orders(true);
    }

    public static function ordersMasterLeavesItemsOutOf(): array
    {
        return self::orders(false);
    }

    #[DataProvider('ordersMasterPacksInFull')]
    public function testPacksTheOrderLikeTheShopifyAppMaster(array $boxes, array $items, array $masterParcels): void
    {
        $libraryParcels = ShopifyAppPacking::pack($boxes, $items);

        $this->assertSame(
            self::describeParcels($masterParcels),
            self::describeParcels($libraryParcels),
            "Packing differs from the Shopify app's master branch (" . self::masterCommit() . ").\n" .
            self::describeOrder($boxes, $items)
        );
    }

    #[DataProvider('ordersMasterLeavesItemsOutOf')]
    public function testPacksTheWholeOrderWhereMasterLeavesItemsOut(
        array $boxes,
        array $items,
        array $masterParcels
    ): void {
        $libraryParcels = ShopifyAppPacking::pack($boxes, $items);

        $this->assertEqualsWithDelta(
            self::orderMass($items),
            array_sum(array_column($libraryParcels, 3)),
            0.0001,
            "The parcels do not carry the whole order.\n" . self::describeOrder($boxes, $items) .
            "\nMaster:  " . implode('; ', self::describeParcels($masterParcels)) .
            "\nLibrary: " . implode('; ', self::describeParcels($libraryParcels))
        );
    }

    private static function orders(bool $packedInFullByMaster): array
    {
        $orders = [];
        foreach (self::fixture()['cases'] as $case) {
            $masterMass = array_sum(array_column($case['parcels'], 3));
            $inFull     = abs($masterMass - self::orderMass($case['items'])) < 0.0001;
            if ($inFull === $packedInFullByMaster) {
                $orders[$case['name']] = [$case['boxes'], $case['items'], $case['parcels']];
            }
        }

        return $orders;
    }

    private static function fixture(): array
    {
        return self::$fixture ??= json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function masterCommit(): string
    {
        return substr(self::fixture()['source']['commit'], 0, 8);
    }

    /**
     * The mass of the order in kg. A product without a weight counts as 100 g, as in the app.
     */
    private static function orderMass(array $items): float
    {
        $mass = 0.0;
        foreach ($items as [$quantity, , , , $grams]) {
            $mass += $quantity * ($grams > 0 ? $grams : 100.0) / 1000.0;
        }

        return $mass;
    }

    /**
     * One line per parcel, sorted, so that two packings compare equal whatever order their parcels are in.
     */
    private static function describeParcels(array $parcels): array
    {
        $lines = array_map(
            fn(array $p) => sprintf(
                '%s x %s x %s cm, %s kg, value %s',
                self::number($p[0]),
                self::number($p[1]),
                self::number($p[2]),
                self::number($p[3]),
                self::number($p[4])
            ),
            $parcels
        );
        sort($lines);

        return $lines;
    }

    private static function describeOrder(array $boxes, array $items): string
    {
        $boxLines = array_map(
            fn(array $b) => sprintf(
                '%s x %s x %s cm, max %s',
                self::number($b[0]),
                self::number($b[1]),
                self::number($b[2]),
                $b[3] === null ? 'not set' : self::number($b[3]) . ' kg'
            ),
            $boxes
        );
        $itemLines = array_map(
            fn(array $i) => sprintf(
                '%d of %s x %s x %s cm, %s g%s',
                $i[0],
                self::number($i[1]),
                self::number($i[2]),
                self::number($i[3]),
                self::number($i[4]),
                $i[5] ? ', single-parcel item' : ''
            ),
            $items
        );

        return 'Boxes: ' . implode('; ', $boxLines) . "\nItems: " . implode('; ', $itemLines);
    }

    private static function number(float|int $value): string
    {
        $text = rtrim(rtrim(number_format((float)$value, 4, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
