<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

use Lossik\DeviceCommunication\TrapException;

/**
 * The export finished, but RouterOS gave up on a menu (`#error exporting …`) and went on.
 * The transport stays open. The partial text is {@see $export}; the message and traps() are only those lines,
 * because the export itself can hold secrets.
 */
final class IncompleteExportException extends TrapException
{
    /**
     * @param list<string> $lines the `#error exporting` lines
     * @param string $export the partial export, including those lines, unchanged
     */
    public function __construct(array $lines, public readonly string $export)
    {
        parent::__construct(
            implode("\n", $lines),
            null,
            array_map(static fn (string $line): array => ['message' => $line], $lines),
        );
    }
}
