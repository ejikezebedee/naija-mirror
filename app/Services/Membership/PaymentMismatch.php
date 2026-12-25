<?php

namespace App\Services\Membership;

use RuntimeException;

/** The payment succeeded with another amount or currency than ours, so it does not count. */
final class PaymentMismatch extends RuntimeException {}
