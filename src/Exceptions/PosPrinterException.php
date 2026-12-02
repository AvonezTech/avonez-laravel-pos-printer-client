<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions;

use RuntimeException;

/**
 * Base class for every failure this package raises, so a consuming application
 * can catch all of them with one clause.
 */
class PosPrinterException extends RuntimeException {}
