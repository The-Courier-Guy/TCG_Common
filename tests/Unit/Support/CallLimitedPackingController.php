<?php

namespace Tcg\Common\Tests\Unit\Support;

use RuntimeException;
use Tcg\Common\Packing\Controllers\CommonPackingController;

/**
 * The packing controller with a limit on box-filling passes, so that a packing loop that never ends fails a test
 * instead of hanging the run.
 */
class CallLimitedPackingController extends CommonPackingController
{
    private int $calls = 0;

    public function __construct(array $boxes, private int $callLimit)
    {
        parent::__construct($boxes);
    }

    public function fitItemsInRealBoxes(array $items, array $fits, int $boxndx = 0): ?array
    {
        if (++$this->calls > $this->callLimit) {
            throw new RuntimeException("Packing did not finish after $this->callLimit box-filling passes.");
        }

        return parent::fitItemsInRealBoxes($items, $fits, $boxndx);
    }
}
