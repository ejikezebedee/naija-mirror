<?php

namespace App\Services\Shop;

use RuntimeException;

/** Undoes a table that would do something else than the owner agreed to (ProductImport::run). */
final class NotWhatWasSeen extends RuntimeException {}
