<?php

namespace App\Services\Shop\Payments;

use RuntimeException;

/** The payment company answered, and its answer does not say whether it has a refund. The money may have gone. */
final class RefundUnclear extends RuntimeException {}
