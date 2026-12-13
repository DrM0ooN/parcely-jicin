<?php

declare(strict_types=1);

namespace ParcelMap\Environment;

/**
 * Result of PhpIniEditor::enable(): the new file contents plus a list of the
 * changes that were made, so the caller can show them to the user.
 */
final class PhpIniEdit
{
    /**
     * @param list<string> $changes human-readable description of each change
     */
    public function __construct(
        public readonly string $contents,
        public readonly array $changes,
    ) {
    }

    public function hasChanges(): bool
    {
        return $this->changes !== [];
    }
}
