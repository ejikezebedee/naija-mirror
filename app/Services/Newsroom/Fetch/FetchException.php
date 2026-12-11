<?php

namespace App\Services\Newsroom\Fetch;

/**
 * An address that was refused or could not be read. The message is short, holds no secrets and no response content,
 * and is safe to store in a gate report.
 */
final class FetchException extends \RuntimeException {}
