<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

use Lossik\DeviceCommunication\Transport;

/**
 * A transport that can read the textual configuration (`/export`).
 */
interface ExportingTransport extends Transport
{
    /**
     * The text of `/export`, for backups and for comparing configurations.
     *
     * @param ?string $menu a menu and its sub-menus; null or `/` = the whole configuration
     * @param bool $verbose the default values too
     * @param bool $terse each item on one line with its full menu path (RouterOS 6.40 and newer, else TrapException)
     * @param bool $showSensitive passwords, keys and other secrets too; false leaves them out on every version
     * @throws \Lossik\DeviceCommunication\CommunicationException
     */
    public function export(
        ?string $menu = null,
        bool $verbose = false,
        bool $terse = false,
        bool $showSensitive = false,
    ): string;
}
