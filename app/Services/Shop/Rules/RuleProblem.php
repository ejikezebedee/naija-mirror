<?php

namespace App\Services\Shop\Rules;

use RuntimeException;

/** Why a step did not work, in words the owner can read. Holds nothing about a buyer. */
final class RuleProblem extends RuntimeException {}
