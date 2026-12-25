<?php

namespace App\Services\Shop\Payments;

use RuntimeException;

/** The payment company said no to a refund: no money moved and none will. */
final class RefundRefused extends RuntimeException {}
