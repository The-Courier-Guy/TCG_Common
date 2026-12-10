<?php

/**
 * Regenerates tests/Fixtures/shopify-master-packing.json.
 *
 * The fixture records what the released Shopify app (AppInlet/shopify-the-courier-guy, master) packs for a set of
 * orders, using that app's own packing code (ShipLogicController::tryGetParcelsAfter). MasterPackingParityTest then
 * requires this library to pack every one of those orders the same way.
 *
 * Usage, with a checkout of the Shopify app's master branch that has had `composer install` run:
 *
 *   php tests/Fixtures/generate-master-packing-fixture.php /path/to/shopify-the-courier-guy \\
 *       > tests/Fixtures/shopify-master-packing.json
 *
 * Only regenerate when a packing change has been agreed and released in the app; the commit is recorded in the file.
 */

use App\Http\Controllers\ShipLogicController;
use App\Models\TcgBox;
use App\Models\TcgService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;

const SHOP         = 'packing-parity.myshopify.com';
const RANDOM_SEED  = 25528;
const RANDOM_CASES = 400;

$app = rtrim($argv[1] ?? '', '/');
if ($app === '' || !is_file("$app/vendor/autoload.php")) {
    fwrite(STDERR, "Usage: php generate-master-packing-fixture.php /path/to/shopify-the-courier-guy\n");
    exit(1);
}
require "$app/vendor/autoload.php";
error_reporting(E_ALL & ~E_DEPRECATED);

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
Capsule::schema()->create('product_dimensions', function (Blueprint $table) {
    $table->increments('id');
    $table->string('shop')->nullable();
    $table->string('product_id')->nullable();
    $table->string('variant_id')->nullable();
    $table->float('length')->nullable();
    $table->float('width')->nullable();
    $table->float('height')->nullable();
    $table->float('grams')->nullable();
    $table->integer('single_parcel_item')->default(0);
    $table->timestamps();
});

/** A box row as saved in tcg_boxes: [length, width, height, max_weight]. */
function b(float $length, float $width, float $height, ?float $maxWeight): array
{
    return [$length, $width, $height, $maxWeight];
}

/** An order line: [quantity, length, width, height, grams, single_parcel_item]. Price is always 100.0. */
function i(int $quantity, float $length, float $width, float $height, float $grams, int $single = 0): array
{
    return [$quantity, $length, $width, $height, $grams, $single];
}

function namedCases(): array
{
    $small  = b(20, 20, 20, 20);
    $big    = b(40, 40, 40, 20);
    $medium = b(30, 20, 20, 5);
    $cube   = i(1, 20, 20, 20, 1000);

    return [
        'one item, one box'                            => [[$medium], [i(1, 5, 5, 5, 500)]],
        'several items fill part of one box'           => [[$medium], [i(2, 5, 5, 5, 2000)]],
        'weight splits across boxes'                   => [[$medium], [i(4, 5, 5, 5, 2100)]],
        'one heavy item per box'                       => [[b(30, 20, 20, 3)], [i(4, 5, 5, 5, 2000)]],
        'volume splits across boxes'                   => [[$small], [i(12, 10, 10, 10, 100)]],
        'box filled exactly to max weight'             => [[b(30, 30, 30, 2)], [i(3, 5, 5, 5, 1000)]],
        'weight limit with rounding (1.7 kg box)'      => [[b(30, 30, 30, 1.7)], [i(22, 5, 5, 5, 100)]],
        'max weight 0 means no limit'                  => [[b(30, 30, 30, 0)], [i(28, 5, 5, 5, 100)]],
        'max weight null means no limit'               => [[b(30, 30, 30, null)], [i(28, 5, 5, 5, 100)]],
        'all boxes without a limit, heavy items'       => [
            [b(20, 20, 20, 0), b(40, 40, 40, null)],
            [i(6, 10, 10, 10, 8000)],
        ],
        'limited and unlimited boxes together'         => [
            [b(20, 20, 20, 2), b(40, 40, 40, 0)],
            [i(10, 10, 10, 10, 500)],
        ],
        'smallest box that takes everything'           => [[$small, $big], [i(8, 10, 10, 10, 100)]],
        'bigger box when the small one is too small'   => [[$small, $big], [i(9, 10, 10, 10, 100)]],
        'remainder after a full big box'               => [[$small, $big], [i(70, 10, 10, 10, 100)]],
        'remainder with three boxes'                   => [[b(10, 10, 10, 20), $small, $big], [i(65, 10, 10, 10, 100)]],
        'two products share one box'                   => [
            [b(40, 30, 30, 20)],
            [i(4, 20, 15, 15, 300), i(6, 10, 10, 10, 100)],
        ],
        'small items fill space left by big items'     => [
            [b(40, 40, 40, 30)],
            [i(1, 40, 40, 30, 1000), i(8, 10, 10, 10, 100)],
        ],
        'heavy small and light large products'         => [
            [b(40, 40, 40, 5)],
            [i(2, 30, 30, 30, 200), i(6, 5, 5, 5, 1500)],
        ],
        'cube item and flat item, cube and flat boxes' => [
            [b(30, 30, 30, 20), b(40, 40, 5, 20)],
            [$cube, i(1, 35, 35, 3, 500)],
        ],
        'cube and flat, boxes without a limit'         => [
            [b(30, 30, 30, 0), b(40, 40, 5, 0)],
            [$cube, i(1, 35, 35, 3, 5000)],
        ],
        'three boxes, cube and flat items'             => [
            [b(10, 10, 10, 20), b(30, 30, 30, 20), b(40, 40, 5, 20)],
            [$cube, i(1, 35, 35, 3, 500)],
        ],
        'three products, two boxes'                    => [
            [b(30, 20, 20, 10), b(60, 40, 40, 25)],
            [i(3, 25, 15, 10, 800), i(5, 10, 10, 5, 250), i(2, 50, 30, 20, 3000)],
        ],
        'item too big for every box'                   => [[$medium], [i(1, 100, 50, 50, 3000)]],
        'too big item with fitting items'              => [[$medium], [i(2, 100, 50, 50, 3000), i(3, 5, 5, 5, 500)]],
        'item heavier than every box limit'            => [[$medium], [i(2, 10, 10, 10, 8000)]],
        'too heavy item with fitting items'            => [
            [$medium, b(40, 40, 40, 10)],
            [i(1, 10, 10, 10, 12000), i(4, 10, 10, 10, 1000)],
        ],
        'item fits the big box but is over its limit'  => [
            [b(20, 20, 20, 10), b(40, 40, 40, 2)],
            [i(2, 30, 30, 30, 3000)],
        ],
        'single-parcel item that fits a box'           => [[$medium], [i(3, 10, 10, 10, 500, 1)]],
        'single-parcel item too big for a box'         => [[$medium], [i(2, 50, 50, 50, 500, 1)]],
        'single-parcel item with ordinary items'       => [
            [$medium, $big],
            [i(2, 10, 10, 10, 500, 1), i(5, 10, 10, 10, 300)],
        ],
        'product with no dimensions or weight'         => [[$medium], [i(10, 0, 0, 0, 0)]],
        'default-size product, many units'             => [[b(10, 10, 10, 2)], [i(60, 0, 0, 0, 0)]],
        'product with weight but no dimensions'        => [[$medium], [i(7, 0, 0, 0, 1500)]],
        'box sides saved in any order'                 => [[b(20, 40, 30, 10)], [i(4, 35, 15, 15, 500)]],
        'item sides given in any order'                => [[b(40, 30, 20, 10)], [i(4, 15, 35, 15, 500)]],
        'unused box rows are ignored'                  => [
            [$medium, b(0, 0, 0, 0), b(0, 0, 0, null), b(0, 0, 0, 0)],
            [i(4, 5, 5, 5, 2100)],
        ],
        'box with one zero side is ignored'            => [
            [b(30, 20, 0, 5), b(40, 40, 40, 10)],
            [i(3, 10, 10, 10, 1000)],
        ],
        'two boxes of the same size, different limits' => [
            [b(30, 30, 30, 10), b(30, 30, 30, 2)],
            [i(6, 10, 10, 10, 1000)],
        ],
        'box sizes with decimals'                      => [[b(20.5, 20.5, 20.5, 5)], [i(9, 10, 10, 10, 100)]],
        'box sizes with decimals, item needs them'     => [[b(20.5, 20.5, 20.5, 5)], [i(2, 20.5, 10, 10, 100)]],
        'item sizes with decimals'                     => [[$medium], [i(10, 7.5, 2.5, 2.5, 150)]],
        'large order, one product'                     => [
            [$medium, b(60, 40, 40, 25)],
            [i(250, 10, 10, 5, 120)],
        ],
        'no boxes configured'                          => [[], [i(3, 10, 10, 10, 500)]],
        'only unused box rows'                         => [[b(0, 0, 0, 0)], [i(3, 10, 10, 10, 500)]],
    ];
}

function randomCases(): array
{
    mt_srand(RANDOM_SEED);
    $pick      = fn(array $a) => $a[mt_rand(0, count($a) - 1)];
    $boxSides  = [10, 15, 20, 25, 30, 40, 50, 60];
    $itemSides = [1, 2, 5, 10, 15, 20, 30, 35, 40, 70];
    $limits    = [0.0, null, 1.7, 2.0, 5.0, 10.0, 20.0, 30.0];
    $grams     = [0, 100, 200, 300, 500, 1000, 2500, 5000, 25000];
    $cases     = [];
    for ($n = 1; $n <= RANDOM_CASES; $n++) {
        $decimals = mt_rand(1, 10) === 1;
        $boxes    = $items = [];
        for ($k = 0, $count = mt_rand(1, 4); $k < $count; $k++) {
            $sides = [$pick($boxSides), $pick($boxSides), $pick($boxSides)];
            if ($decimals && mt_rand(0, 1) === 1) {
                $sides[mt_rand(0, 2)] += 0.5;
            }
            $boxes[] = b($sides[0], $sides[1], $sides[2], $pick($limits));
        }
        if (mt_rand(1, 5) === 1) {
            $boxes[] = b(0, 0, 0, mt_rand(0, 1) === 1 ? 0.0 : null);
        }
        for ($k = 0, $count = mt_rand(1, 3); $k < $count; $k++) {
            $sides = [$pick($itemSides), $pick($itemSides), $pick($itemSides)];
            if ($decimals && mt_rand(0, 1) === 1) {
                $sides[mt_rand(0, 2)] += 0.5;
            }
            $quantity = mt_rand(1, 12);
            $mass     = $pick($grams);
            $items[]  = i($quantity, $sides[0], $sides[1], $sides[2], $mass, mt_rand(1, 20) === 1 ? 1 : 0);
        }
        $cases[sprintf('random %03d', $n)] = [$boxes, $items];
    }

    return $cases;
}

/** Packs one order with the app's own code and returns [[length, width, height, mass, value], ...]. */
function packWithApp(array $boxRows, array $itemRows, int $caseNumber): array
{
    $boxes = array_map(
        fn(array $row) => new TcgBox([
            'length'     => $row[0],
            'width'      => $row[1],
            'height'     => $row[2],
            'max_weight' => $row[3],
        ]),
        $boxRows
    );
    $service = new TcgService(['ship_logic_token' => 'token', 'free_shipping' => 0, 'shopify_shop' => SHOP]);
    $service->setRelation('tcgBoxes', new Collection($boxes));

    $items = [];
    foreach ($itemRows as $index => [$quantity, $length, $width, $height, $grams, $single]) {
        $productId = $caseNumber * 100 + $index;
        if ($single) {
            Capsule::table('product_dimensions')->insert([
                'shop'               => SHOP,
                'product_id'         => (string)$productId,
                'variant_id'         => (string)$productId,
                'length'             => $length,
                'width'              => $width,
                'height'             => $height,
                'grams'              => $grams,
                'single_parcel_item' => 1,
            ]);
        }
        $items[] = [
            'product_id' => $productId,
            'variant_id' => $productId,
            'name'       => "Item $index",
            'quantity'   => $quantity,
            'price'      => 100.0,
            'grams'      => $grams,
            'dimension'  => ['length' => $length, 'width' => $width, 'height' => $height],
        ];
    }

    $parcels = (new ShipLogicController($service))->tryGetParcelsAfter($items);

    return array_map(
        fn(array $p) => [
            $p['length'],
            $p['width'],
            $p['height'],
            round((float)$p['mass'], 6),
            round((float)$p['value'], 6),
        ],
        array_values($parcels)
    );
}

$commit = trim((string)shell_exec('git -C ' . escapeshellarg($app) . ' rev-parse HEAD'));
$branch = trim((string)shell_exec('git -C ' . escapeshellarg($app) . ' rev-parse --abbrev-ref HEAD'));
$dirty  = trim((string)shell_exec('git -C ' . escapeshellarg($app) . ' status --porcelain -- app'));
if ($dirty !== '') {
    fwrite(STDERR, "The app checkout has uncommitted changes under app/; refusing to record them.\n");
    exit(1);
}

$lines  = [];
$number = 0;
foreach (namedCases() + randomCases() as $name => [$boxes, $items]) {
    $number++;
    $lines[] = '    ' . json_encode(
        ['name' => $name, 'boxes' => $boxes, 'items' => $items, 'parcels' => packWithApp($boxes, $items, $number)],
        JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
    );
}

echo "{\n";
echo '  "source": ' . json_encode([
    'repository' => 'AppInlet/shopify-the-courier-guy',
    'branch'     => $branch,
    'commit'     => $commit,
    'entry'      => 'App\\Http\\Controllers\\ShipLogicController::tryGetParcelsAfter',
], JSON_UNESCAPED_SLASHES) . ",\n";
echo '  "format": ' . json_encode([
    'boxes'   => '[length, width, height, max_weight] as saved in tcg_boxes',
    'items'   => '[quantity, length, width, height, grams, single_parcel_item], price 100.0 each',
    'parcels' => '[length, width, height, mass kg, value]',
]) . ",\n";
echo "  \"cases\": [\n" . implode(",\n", $lines) . "\n  ]\n}\n";
