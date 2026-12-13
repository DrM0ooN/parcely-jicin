<?php

declare(strict_types=1);

namespace ParcelMap\Domain;

/**
 * A cadastral unit (katastralni uzemi) identified by its six-digit CUZK code.
 */
final class CadastralUnit
{
    public function __construct(
        public readonly int $code,
        public readonly string $name,
    ) {
    }
}
