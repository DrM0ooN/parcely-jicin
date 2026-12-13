<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use RuntimeException;

/**
 * A CPX file could not be read: it is not well-formed XML, or it does not
 * have the structure the CUZK publishes.
 */
final class CpxFormatException extends RuntimeException
{
}
