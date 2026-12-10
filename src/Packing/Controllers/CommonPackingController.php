<?php

namespace Tcg\Common\Packing\Controllers;

use Tcg\Common\Models\Product;

class CommonPackingController
{
    private const DEFAULT_MASS = 0.1;
    private const DEFAULT_DIMENSION = 1;

    /**
     * A box whose max weight is not set (null, zero or less) has no weight limit. It is given this value.
     */
    private const NO_WEIGHT_LIMIT = 999999999;

    private $boxes;

    private int $j;

    public function __construct(array $boxes)
    {
        $boxes       = array_map(function ($box) {
            // The sizes the packing works with. A caller that supplies them (the Shopify app does) keeps them;
            // otherwise they are the box's own sides.
            $dimension = $box['dimension'] ?? [];
            if (!isset($dimension['length'], $dimension['width'], $dimension['height'])) {
                $dimension = [
                    'length' => (float)$box['length'],
                    'width'  => (float)$box['width'],
                    'height' => (float)$box['height'],
                ];
            }
            if (!isset($dimension['volume'])) {
                $dimension['volume'] = $dimension['length'] * $dimension['width'] * $dimension['height'];
            }
            $box['dimension'] = $dimension;

            $maxWeight = $box['max_weight'] ?? null;
            if ($maxWeight === null || $maxWeight <= 0.0) {
                $maxWeight = self::NO_WEIGHT_LIMIT;
            }
            $box['max_weight'] = $maxWeight;

            return $box;
        }, $boxes);
        $this->boxes = $boxes;
        $this->j     = 0;
    }

    public function getBoxes()
    {
        return $this->boxes;
    }

    /**
     * The first box the item fits into by size. Weight is not considered.
     */
    public function getFitsIndex(Product $item)
    {
        $fitsIndex = null;
        foreach ($this->boxes as $key => $box) {
            if (
                $item->dimension['length'] <= $box['dimension']['length'] &&
                $item->dimension['width'] <= $box['dimension']['width'] &&
                $item->dimension['height'] <= $box['dimension']['height']
            ) {
                $fitsIndex = (int)$key;
                break;
            }
        }

        return $fitsIndex;
    }

    public function anyItemsTooHeavy(array $items): bool
    {
        $maxWeight = 0.0;
        foreach ($this->boxes as $box) {
            if ($box['max_weight'] > $maxWeight) {
                $maxWeight = $box['max_weight'];
            }
        }
        foreach ($items as $item) {
            if (($item->dimension['mass'] ?? 0.0) > $maxWeight) {
                return true;
            }
        }

        return false;
    }

    /**
     * Splits an order into items that travel on their own (too big or too heavy for the boxes), items marked to be
     * packed one per parcel, containers, and items to be packed together into boxes.
     */
    public function partitionItems(array $items, $containersEnabled = false): array
    {
        $tooBigOrHeavyItems = [];
        $singleItems        = [];
        $containerItems     = [];

        // First, set aside items heavier than the highest weight limit set on any box.
        // Boxes without a limit do not count here; when no box has a limit, no item is too heavy.
        $highestWeightLimit = $this->highestWeightLimit();
        if ($highestWeightLimit > 0.0) {
            foreach ($items as $key => $item) {
                if (($item->dimension['mass'] ?? 0.0) > $highestWeightLimit) {
                    $tooBigOrHeavyItems[] = $item;
                    unset($items[$key]);
                }
            }
        }

        // Next, set aside the configured single parcel items
        foreach ($items as $key => $item) {
            if (isset($item->options['single_parcel_item']) && $item->options['single_parcel_item']) {
                $singleItems[] = $item;
                unset($items[$key]);
            }
        }

        // Next, find any items that no box takes, on size and weight together, and set them aside
        foreach ($items as $key => $item) {
            // Double check item dimensions are sorted
            $sizes = [$item->dimension['length'], $item->dimension['width'], $item->dimension['height']];
            rsort($sizes);
            $item->dimension['length'] = $sizes[0];
            $item->dimension['width']  = $sizes[1];
            $item->dimension['height'] = $sizes[2];
            if (!$this->fitsABox($sizes, (float)($item->dimension['mass'] ?? 0.0))) {
                $tooBigOrHeavyItems[] = $item;
                unset($items[$key]);
            }
        }

        // Next, identify any container items and set them apart
        if ($containersEnabled) {
            foreach ($items as $key => $item) {
                $isContainer = $item->options['is_container'];
                if ($isContainer) {
                    $quantity = $item->quantity;
                    for ($i = 0; $i < $quantity; $i++) {
                        $item->quantity   = 1;
                        $containerItems[] = $item;
                    }
                    unset($items[$key]);
                }
            }
        }

        // Whatever is left are items that fit into at least one box
        return [$tooBigOrHeavyItems, $singleItems, $containerItems, $items];
    }

    /**
     * @param array $box
     * @param array $itemDims
     *
     * @return int
     */
    public function getMaxPackingConfiguration(array $box, array $itemDims): int
    {
        $boxMaxWeight    = (float)($box['max_weight'] ?? 0.0);
        if ($boxMaxWeight <= 0.0) {
            return 0;
        }
        $boxPermutations = [
            [0, 1, 2],
            [0, 2, 1],
            [1, 0, 2],
            [1, 2, 0],
            [2, 1, 0],
            [2, 0, 1]
        ];
        $box             = ($box['dimension'] ?? null) ? array_values($box['dimension']) : $box;
        $maxItems        = 0;
        foreach ($boxPermutations as $boxPermutation) {
            $boxItems        = (int)($box[0] / $itemDims[$boxPermutation[0]]);
            $boxItems        *= (int)($box[1] / $itemDims[$boxPermutation[1]]);
            $boxItems        *= (int)($box[2] / $itemDims[$boxPermutation[2]]);
            $boxMaxMassItems = $boxMaxWeight > 0.0 ? (int)floor($boxMaxWeight / $itemDims[3]) : $boxItems;
            $boxItems        = min($boxItems, $boxMaxMassItems);
            $maxItems        = max($maxItems, $boxItems);
        }

        return $maxItems;
    }

    /**
     * Packs items that each fit a box into as few boxes as it can.
     *
     * Every box in turn is tried as the smallest box allowed, and the attempt with the fewest parcels, then the
     * least volume, is used. This is the packing of the released Shopify app. Where that packing would leave items
     * out of the parcels, the best attempt that takes every item is used instead.
     */
    public function calculateMultiFittingItems(array $fittingItems, $isContainer = false, $container = null): array
    {
        if (empty($fittingItems)) {
            return [];
        }

        if ($isContainer && $container !== null) {
            return $this->fillContainer($fittingItems, $container);
        }

        // Longest items first. The sort keeps the order of items of the same length.
        $fittingItems = array_values($fittingItems);
        usort($fittingItems, fn(Product $a, Product $b) => $b->dimension['length'] <=> $a->dimension['length']);

        // How many of each item each box takes by size alone
        $fits = [];
        foreach ($fittingItems as $itemKey => $item) {
            foreach ($this->boxes as $boxKey => $box) {
                $fits[$boxKey][$itemKey] = self::maxItemsBySize(self::boxSides($box), self::itemDims($item));
            }
        }

        $attempts = [];
        foreach (array_keys($fits) as $boxKey) {
            $attempts[] = $this->packStartingAt($fittingItems, $fits, (int)$boxKey);
        }

        // The released app takes the first attempt that needs one parcel, else the smallest of them all
        $chosen = null;
        foreach ($attempts as $attempt) {
            if (count($attempt['parcels']) === 1) {
                $chosen = $attempt;
                break;
            }
        }
        $byParcelsThenVolume = fn(array $a, array $b) => $this->sort1($a['parcels'], $b['parcels']);
        if ($chosen === null && !empty($attempts)) {
            $sorted = $attempts;
            usort($sorted, $byParcelsThenVolume);
            $chosen = $sorted[0];
        }
        if ($chosen !== null && $chosen['complete']) {
            return self::numberParcels($chosen['parcels']);
        }

        // That attempt leaves items out. Use the best packing that takes everything: one of the other attempts,
        // or the items packed one by one into whichever box takes most of each.
        $completeAttempts   = array_values(array_filter($attempts, fn(array $attempt) => $attempt['complete']));
        $completeAttempts[] = ['parcels' => $this->packIntoBestBoxes($fittingItems), 'complete' => true];
        usort($completeAttempts, $byParcelsThenVolume);

        return self::numberParcels($completeAttempts[0]['parcels']);
    }

    /**
     * Fills one parcel: the first item still to be packed goes into the smallest box, from box $boxndx on, that
     * takes all that is left of it (or else the last box), and the space left over is filled with the other items.
     *
     * @param array $items
     * @param array $fits How many of each item each box takes by size, as [box key => [item key => count]]
     * @param int $boxndx
     *
     * @return array|null [[parcel], whether items are left, the items], or null when the box takes none of the item
     */
    public function fitItemsInRealBoxes(
        array $items,
        array $fits,
        int $boxndx = 0,
    ): ?array {
        $items1 = array_values($items);

        foreach ($fits as $fitKey => $fit) {
            if ((int)$fitKey < $boxndx) {
                unset($fits[$fitKey]);
            }
        }

        foreach ($items1 as $key => $item) {
            if ((int)$item->quantity <= 0) {
                continue;
            }

            $boxKey = $this->getBoxKey($fits, $key, $item->quantity);
            $entry  = $this->packBox($this->boxes[$boxKey], $items1, $key, $this->j + 1);
            if ($entry === null) {
                return null;
            }
            $this->j++;

            return [[$entry], self::unitsLeft($items1) > 0, $items1];
        }

        return null;
    }

    /**
     * One attempt at packing all the items, with box $boxKey as the smallest box allowed.
     *
     * @return array ['parcels' => array, 'complete' => bool] - complete is false when an item was left out because
     *               the box chosen for it takes none of it
     */
    private function packStartingAt(array $fittingItems, array $fits, int $boxKey): array
    {
        $remainingItems = unserialize(serialize($fittingItems));
        $parcels        = [];
        $anyItemsLeft   = self::unitsLeft($remainingItems) > 0;
        while ($anyItemsLeft) {
            $step = $this->fitItemsInRealBoxes($remainingItems, $fits, $boxKey);
            if ($step === null) {
                return ['parcels' => $parcels, 'complete' => false];
            }
            list($r2, $anyItemsLeft, $remainingItems) = $step;
            $parcels[] = $r2[0];
        }

        return ['parcels' => $parcels, 'complete' => true];
    }

    /**
     * Packs every item: each goes into the smallest box that takes all that is left of it, or else the box that
     * takes the most. An item no box takes (it fits only boxes whose weight limit is below its own weight) is sent
     * as it is, one parcel per unit.
     */
    private function packIntoBestBoxes(array $fittingItems): array
    {
        $items = unserialize(serialize($fittingItems));
        // Biggest first and, for items of one size, heaviest first
        usort($items, fn(Product $a, Product $b) => self::itemDims($b) <=> self::itemDims($a));
        $parcels = [];
        foreach ($items as $key => $item) {
            while ((int)$item->quantity > 0) {
                $bestBoxKey = null;
                $bestCount  = 0;
                foreach ($this->boxes as $boxKey => $box) {
                    $count = $this->maxItemsInBox($box, self::itemDims($item));
                    if ($count >= $item->quantity) {
                        $bestBoxKey = $boxKey;
                        break;
                    }
                    if ($count > $bestCount) {
                        $bestBoxKey = $boxKey;
                        $bestCount  = $count;
                    }
                }
                if ($bestBoxKey === null) {
                    array_push($parcels, ...$this->packTooBigOrHeavyItems([$item]));
                    $item->quantity = 0;
                    break;
                }
                $parcels[] = $this->packBox($this->boxes[$bestBoxKey], $items, $key, ++$this->j);
            }
        }

        return $parcels;
    }

    /**
     * Puts what fits of the items into the container and returns it with the items still to be packed.
     */
    private function fillContainer(array $fittingItems, Product $container): array
    {
        // Biggest first and, for items of one size, heaviest first
        usort($fittingItems, fn(Product $a, Product $b) => self::itemDims($b) <=> self::itemDims($a));

        $container      = unserialize(serialize($container));
        $remainingItems = unserialize(serialize($fittingItems));
        $box            = reset($this->boxes);
        if ($box === false) {
            return [$container, $remainingItems];
        }

        foreach ($remainingItems as $key => $item) {
            if ((int)$item->quantity <= 0) {
                continue;
            }
            $entry = $this->packBox($box, $remainingItems, $key, $this->j + 1);
            if ($entry === null) {
                continue;
            }
            $this->j++;
            $container->price             += $entry['value'];
            $container->dimension['mass'] = (float)($container->dimension['mass'] ?? 0.0) + $entry['mass'];
            break;
        }

        return [$container, $remainingItems];
    }

    /**
     * Starts a parcel in $box with as many of item $key as it takes, then fills the space left over.
     *
     * @return array|null The parcel, or null when the box takes none of the item
     */
    private function packBox(array $box, array &$items, int $key, int $parcelNumber): ?array
    {
        $item     = $items[$key];
        $itemDims = self::itemDims($item);
        $maxItems = $this->maxItemsInBox($box, $itemDims);
        if ($maxItems <= 0) {
            return null;
        }

        $nItemsToAdd = min($maxItems, $item->quantity);
        $entry       = [
            'item'        => $parcelNumber,
            'description' => $item->description,
            'pieces'      => 1,
            'length'      => $box['dimension']['length'],
            'width'       => $box['dimension']['width'],
            'height'      => $box['dimension']['height'],
            'mass'        => $nItemsToAdd * $itemDims[3],
            'value'       => $nItemsToAdd * $item->price,
            'maxWeight'   => $box['max_weight'],
        ];
        $item->quantity -= $nItemsToAdd;

        // There are up to three spaces left over
        foreach (self::spaceLeftOver(self::boxSides($box), $itemDims, $nItemsToAdd) as $vbox) {
            $this->fitItemsInVbox($vbox, $items, $entry);
        }

        return $entry;
    }

    /**
     * The smallest box, of those given, that takes $itemCount of the item by size; the last one when none does.
     *
     * @param array $fits
     * @param int $key
     * @param int $itemCount
     *
     * @return int|string
     */
    private function getBoxKey($fits, $key, $itemCount)
    {
        $fitsSlug = 0;
        foreach ($fits as $i => $fit) {
            $fitsSlug = $i;
            if ($fit[$key] >= $itemCount) {
                break;
            }
        }

        return $fitsSlug;
    }

    /**
     * The spaces left in a box (or in a space within one) once $count of an item are in it.
     *
     * @param array $sides [length, width, height] of the box or space
     * @param array $itemDims
     * @param int $count
     *
     * @return array Up to three spaces, each [longest side, middle side, shortest side]
     */
    private static function spaceLeftOver(array $sides, array $itemDims, int $count): array
    {
        $boxPermutations = [
            [0, 1, 2],
            [0, 2, 1],
            [1, 0, 2],
            [1, 2, 0],
            [2, 1, 0],
            [2, 0, 1]
        ];

        list($boxLength, $boxWidth, $boxHeight) = $sides;

        $usedHeight = $boxHeight;
        $useds      = [];
        foreach ($boxPermutations as $permutation) {
            $nl = min($count, (int)($boxLength / $itemDims[$permutation[0]]));
            $nw = min($count, (int)($boxWidth / $itemDims[$permutation[1]]));
            $na = $nl * $nw;
            $h  = 0;
            if ($na !== 0) {
                $h = ceil($count / $na) * $itemDims[$permutation[2]];
                if ($h <= $usedHeight) {
                    $usedHeight = $h;
                }
            }
            $useds[] = [$nl * $itemDims[$permutation[0]], $nw * $itemDims[$permutation[1]], $h];
        }

        $used = [];
        foreach ($useds as $u) {
            if (self::floatsAreEqual($u[2], $usedHeight)) {
                $used = $u;
                break;
            }
        }
        if (empty($used)) {
            return [];
        }

        $spaces = [
            [$used[0], $used[1], $boxHeight - $used[2]],
            [$boxLength - $used[0], $boxWidth, $boxHeight],
            [$boxLength, $boxWidth - $used[1], $boxHeight],
        ];

        $remainingBoxes = [];
        foreach ($spaces as $space) {
            rsort($space);
            if ($space[0] * $space[1] * $space[2] > 0) {
                $remainingBoxes[] = $space;
            }
        }

        return $remainingBoxes;
    }

    /**
     * Fills a space left over in a parcel with the first item that fits it, then the spaces that leaves.
     * The parcel never goes over the weight limit of its box.
     *
     * @param array $vbox [length, width, height] of the space
     * @param array $items1
     * @param array $entry The parcel being filled
     *
     * @return void
     */
    private function fitItemsInVbox(array $vbox, array &$items1, array &$entry)
    {
        foreach ($items1 as $itemvb) {
            if ((int)$itemvb->quantity <= 0) {
                continue;
            }

            // Calculate how many can be added
            $itemDims = self::itemDims($itemvb);
            $maxItems = self::maxItemsBySize($vbox, $itemDims);
            if ($maxItems === 0) {
                continue;
            }
            if (self::hasWeightLimit($entry['maxWeight'])) {
                $remainingWeight = $entry['maxWeight'] - $entry['mass'];
                $maxItems        = min($maxItems, (int)floor($remainingWeight / $itemDims[3]));
            }
            if ($maxItems <= 0) {
                continue;
            }

            // Else put items into this space
            $nitems = min($maxItems, $itemvb->quantity);

            $itemvb->quantity -= $nitems;
            $entry['mass']    += $nitems * $itemDims[3];
            $entry['value']   += $nitems * $itemvb->price;

            // Fill the spaces that are left in turn
            foreach (self::spaceLeftOver($vbox, $itemDims, $nitems) as $nextVbox) {
                $this->fitItemsInVbox($nextVbox, $items1, $entry);
            }
            break;
        }
    }

    /**
     * How many of an item a box takes: by size and, where the box has a weight limit, by weight.
     */
    private function maxItemsInBox(array $box, array $itemDims): int
    {
        $maxItems = self::maxItemsBySize(self::boxSides($box), $itemDims);
        if (self::hasWeightLimit($box['max_weight'])) {
            $maxItems = min($maxItems, (int)floor($box['max_weight'] / $itemDims[3]));
        }

        return $maxItems;
    }

    /**
     * How many of an item fit a box or space by size, trying the item each way round.
     */
    private static function maxItemsBySize(array $sides, array $itemDims): int
    {
        $boxPermutations = [
            [0, 1, 2],
            [0, 2, 1],
            [1, 0, 2],
            [1, 2, 0],
            [2, 1, 0],
            [2, 0, 1]
        ];
        $maxItems        = 0;
        foreach ($boxPermutations as $boxPermutation) {
            $boxItems = (int)($sides[0] / $itemDims[$boxPermutation[0]]);
            $boxItems *= (int)($sides[1] / $itemDims[$boxPermutation[1]]);
            $boxItems *= (int)($sides[2] / $itemDims[$boxPermutation[2]]);
            $maxItems = max($maxItems, $boxItems);
        }

        return $maxItems;
    }

    /**
     * Whether at least one box takes the item, sides sorted longest first, on both size and weight.
     */
    private function fitsABox(array $itemSides, float $itemMass): bool
    {
        foreach ($this->boxes as $box) {
            if (self::hasWeightLimit($box['max_weight']) && $itemMass > $box['max_weight']) {
                continue;
            }
            $boxSides = [$box['length'], $box['width'], $box['height']];
            rsort($boxSides);
            $packingSides = self::boxSides($box);
            rsort($packingSides);
            if (
                $itemSides[0] <= $boxSides[0] && $itemSides[1] <= $boxSides[1] && $itemSides[2] <= $boxSides[2] &&
                $itemSides[0] <= $packingSides[0] &&
                $itemSides[1] <= $packingSides[1] &&
                $itemSides[2] <= $packingSides[2]
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The highest weight limit set on any box, or 0.0 when no box has one.
     */
    private function highestWeightLimit(): float
    {
        $highest = 0.0;
        foreach ($this->boxes as $box) {
            if (self::hasWeightLimit($box['max_weight']) && $box['max_weight'] > $highest) {
                $highest = (float)$box['max_weight'];
            }
        }

        return $highest;
    }

    private static function hasWeightLimit($maxWeight): bool
    {
        return $maxWeight > 0.0 && $maxWeight < self::NO_WEIGHT_LIMIT;
    }

    /**
     * [length, width, height] the packing uses for a box.
     */
    private static function boxSides(array $box): array
    {
        return [$box['dimension']['length'], $box['dimension']['width'], $box['dimension']['height']];
    }

    /**
     * [length, width, height, mass] of an item, with the defaults for anything not set.
     */
    private static function itemDims(Product $item): array
    {
        return [
            $item->dimension['length'] > 0.0 ? $item->dimension['length'] : self::DEFAULT_DIMENSION,
            $item->dimension['width'] > 0.0 ? $item->dimension['width'] : self::DEFAULT_DIMENSION,
            $item->dimension['height'] > 0.0 ? $item->dimension['height'] : self::DEFAULT_DIMENSION,
            $item->dimension['mass'] > 0.0 ? $item->dimension['mass'] : self::DEFAULT_MASS,
        ];
    }

    /**
     * Numbers the boxed parcels of a packing from 1.
     */
    private static function numberParcels(array $parcels): array
    {
        foreach ($parcels as $index => $parcel) {
            if (isset($parcel['item'])) {
                $parcels[$index]['item'] = $index + 1;
            }
        }

        return $parcels;
    }

    private static function unitsLeft(array $items): int
    {
        $units = 0;
        foreach ($items as $item) {
            $units += (int)$item->quantity;
        }

        return $units;
    }

    private static function floatsAreEqual($a, $b): bool
    {
        return abs($a - $b) < 0.0001;
    }

    private function sort1($a, $b)
    {
        if (count($a) === count($b)) {
            $aVol = 0.0;
            foreach ($a as $value) {
                $aVol += $this->packVol($value);
            }
            $bVol = 0.0;
            foreach ($b as $value) {
                $bVol += $this->packVol($value);
            }

            return $aVol <=> $bVol;
        }

        return count($a) <=> count($b);
    }

    /**
     * @param array $package
     *
     * @return float
     */
    private function packVol(array $package): float
    {
        return (float)$package['length'] * (float)$package['width'] * (float)$package['height'];
    }

    // Packing of different types of items (dimensioned, too heavy, single parcel, container).

    /**
     * Parcel up single items
     * They either fit into a box, or have their own dimensions
     *
     * @param array $items
     *
     * @return array
     */
    public function packSingleItems(array $items): array
    {
        $parcels = [];
        if (empty($items)) {
            return $parcels;
        }
        foreach ($items as $item) {
            $fitsIndex = $this->getFitsIndex($item);

            // If it fits in a box pack into the box
            if ($fitsIndex !== null) {
                for ($i = 0; $i < $item->quantity; $i++) {
                    $parcels[] = [
                        'mass'   => $item->dimension['mass'] ?? 0.1, // default to 0.1 kg
                        'value'  => $item->price,
                        'length' => $this->boxes[$fitsIndex]['dimension']['length'],
                        'width'  => $this->boxes[$fitsIndex]['dimension']['width'],
                        'height' => $this->boxes[$fitsIndex]['dimension']['height'],
                    ];
                }
            } else {
                // pack as an individual parcel
                for ($i = 0; $i < $item->quantity; $i++) {
                    $parcels[] = [
                        'mass'        => $item->dimension['mass'] ?? 0.1,
                        'value'       => $item->price,
                        'length'      => (float)($item->dimension['length'] > 0.0 ? $item->dimension['length'] : 1.0),
                        'width'       => (float)($item->dimension['width'] > 0.0 ? $item->dimension['width'] : 1.0),
                        'height'      => (float)($item->dimension['height'] > 0.0 ? $item->dimension['height'] : 1.0),
                        'description' => $item->description,
                    ];
                }
            }
        }

        return $parcels;
    }

    /**
     * Parcel up too-big or too-heavy items
     * They don't fit in boxes so have their own dimensions
     *
     * @param array $items
     *
     * @return array
     */
    public function packTooBigOrHeavyItems(array $items): array
    {
        $parcels = [];
        if (empty($items)) {
            return $parcels;
        }
        foreach ($items as $item) {
            // pack as an individual parcel
            for ($i = 0; $i < $item->quantity; $i++) {
                $parcels[] = [
                    'mass'        => $item->dimension['mass'] ?? 0.1,
                    'value'       => $item->price,
                    'length'      => (float)($item->dimension['length'] > 0.0 ? $item->dimension['length'] : 1.0),
                    'width'       => (float)($item->dimension['width'] > 0.0 ? $item->dimension['width'] : 1.0),
                    'height'      => (float)($item->dimension['height'] > 0.0 ? $item->dimension['height'] : 1.0),
                    'description' => $item->description,
                ];
            }
        }

        return $parcels;
    }

    /**
     * Calculate optimum packing into boxes based on product dimensions and weight
     *
     * @param array $fittingItems
     *
     * @return array
     */
    public function packDimensionedItems(array $fittingItems): array
    {
        $parcels = [];

        if (empty($fittingItems)) {
            return $parcels;
        }

        // Now the fitting items - use advanced algorithm
        return $this->calculateMultiFittingItems($fittingItems);
    }

    /**
     * @param array $containers
     * @param array $fittingItems
     *
     * @return array
     */
    public function packContainers(array $containers, array $fittingItems): array
    {
        $packedContainers = [];

        foreach ($containers as $container) {
            if (empty($fittingItems)) {
                $packedContainers[] = unserialize(serialize($container));
                $fittingItems       = unserialize(serialize($fittingItems));
            } else {
                $containerDimension = $container->dimension;
                unset($containerDimension['mass']);
                unset($containerDimension['volume']);
                $containerDimension = array_values($containerDimension);
                rsort($containerDimension);
                $containerDimension['volume'] = $containerDimension[0] * $containerDimension[1] * $containerDimension[2];
                // Now we need to try and fit the other items into the container
                $containerPackingController = new CommonPackingController([$container->dimension]);
                [$packedContainer, $fittingItems] = $containerPackingController->calculateMultiFittingItems(
                    $fittingItems,
                    true,
                    $container
                );
                $packedContainers[] = unserialize(serialize($packedContainer));
                $fittingItems       = unserialize(serialize($fittingItems));
            }
        }


        return [$packedContainers, $fittingItems];
    }
}
