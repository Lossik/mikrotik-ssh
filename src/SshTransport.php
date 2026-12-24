<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Ssh;

use Lossik\DeviceCommunication\AuthenticationException;
use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\Result;
use Lossik\DeviceCommunication\TimeoutException;
use Lossik\DeviceCommunication\TrapException;
use Lossik\DeviceCommunication\UnsupportedOperationException;
use phpseclib3\Net\SSH2;

/**
 * The RouterOS console over SSH as a Transport: `:serialize to=json` from 7.17, a length-prefixed text form below.
 *
 *     $transport = SshTransport::connect('10.0.0.1', 'admin', 'secret', new SshOptions(responseTimeout: 120));
 *
 * Every execute() runs one console line in its own exec channel (see CliCompiler). A line that fails is a
 * TrapException and the transport stays open. Any ConnectionException (the connection is lost, a time limit ran out)
 * closes the transport; every further call then throws ConnectionException without I/O.
 *
 * With SshOptions::$charset other than UTF-8 (e.g. 'windows-1250', what 2.x wrote) the values of a command are
 * converted to it and the output back to UTF-8, as the API transport does with ApiOptions::$charset.
 */
final class SshTransport implements ExportingTransport
{
    /**
     * The console's refusals of a print's proplist, after which the print runs once more without it (M1): a column
     * the menu does not have (RouterOS 7.1 … 7.24.5), and any proplist on a singleton menu such as /system/resource,
     * refused while the line is parsed (RouterOS 7.1 … 7.17.2, on both paths; F-D ssh, OL10).
     */
    private const PROPLIST_REFUSALS = [
        'input does not match any value of value-name',
        'expected end of command',
    ];

    private ?SSH2 $ssh;

    private ?string $consolePath = null;

    private ?string $routerOsVersion = null;

    private function __construct(SSH2 $ssh, private readonly string $marker, private readonly string $charset)
    {
        $this->ssh = $ssh;
    }

    /**
     * Opens the connection and logs in; the password is always sent, an empty one too, and first: the SSH method
     * `none` is tried only after the router refused the password (RouterOS 7 counts a refused `none` as a failed
     * login). So an account with an empty password logs in whatever password is given.
     *
     * @throws TimeoutException the SSH banner, handshake or login did not finish within connectTimeout
     * @throws ConnectionException the device is unreachable or closed the connection
     * @throws AuthenticationException wrong user name or password
     * @throws HostKeyException the router's host key is not one of SshOptions::$fingerprints (no login was sent)
     */
    public static function connect(
        string $host,
        string $user,
        string $password,
        SshOptions $options = new SshOptions(),
    ): self {
        $ssh = Connector::open(PasswordFirstSsh2::class, $host, $user, $password, $options);

        return new self($ssh, 'rosx-' . bin2hex(random_bytes(8)), $options->charset);
    }

    /**
     * The first execute() on a connection asks for the version (`:put [/system resource get version]`, one exec),
     * unless an export() that needed the version already did, and picks the path until close(): RouterOS 7.17 and
     * newer the JSON line of CliCompiler::compile(), anything else, an
     * unreadable answer included, the text line of CliCompiler::compileText() read by TextParser. consolePath()
     * tells which.
     *
     * A print whose proplist the console refuses is sent once more without the proplist, one more exec: a column the
     * menu does not have (RouterOS 7.1 and newer; see fillFlags()), and any proplist on a singleton menu such as
     * /system/resource (RouterOS 7.1 … 7.17.2; so every Client::version() there costs two execs).
     *
     * A change of several items is not atomic, on either path, like on the API: `set numbers=*1,*FFFF` changes `*1`
     * and then fails with "no such item" for `*FFFF` (TrapException; `*1` stays changed).
     *
     * @throws TrapException the console refused the line (the transport stays open); see above for several items
     * @throws TimeoutException no reply within responseTimeout ('responseTimeout'); the transport is closed
     * @throws ConnectionException the transport is closed, or got closed by this call
     * @throws ProtocolException a print answered with something other than rows, or the output is not valid in
     *                           SshOptions::$charset; the transport is closed
     * @throws UnsupportedOperationException the command or query has no CLI form (nothing is sent)
     * @throws \InvalidArgumentException a value cannot be converted to SshOptions::$charset (nothing is sent, the
     *                                   transport stays open)
     */
    public function execute(Command $command): Result
    {
        $ssh = $this->ssh;
        if ($ssh === null) {
            throw new ConnectionException('The transport is closed');
        }
        // both lines are checked before anything is sent, the version query included: whatever either path cannot
        // express is refused without I/O on any device
        $jsonLine = CliCompiler::compile($command, $this->marker, $this->charset);
        CliCompiler::compileText($command, $this->charset, null);
        $this->selectConsolePath();
        $text = $this->consolePath === 'text';
        $line = $text ? CliCompiler::compileText($command, $this->charset, $this->routerOsVersion) : $jsonLine;
        $output = $this->exec($line, 'command');
        try {
            if ($command->verb !== 'print') {
                return $text
                    ? CliCompiler::textResult($command, $output, $this->charset)
                    : CliCompiler::result($command, $output, $this->marker, $this->charset, false);
            }
            try {
                $rows = $this->rows($command, $output, $text);
            } catch (TrapException $e) {
                // M1 (owner's decision, outside the plan): a column the menu does not have in the proplist is refused
                // from RouterOS 7.1 on both paths; the print runs once more without the proplist, as on 6.x, and the
                // columns are reduced here. `proplist=running` on /ip/firewall/address-list gives the same error as
                // `proplist=nosuchcol` (pl-unknown): measured, F-D ssh MenuLiveTest green on 6.34 … 7.25rc3. Still
                // unmeasured [N]: its exact text inside `:local r [...]` of the text path (hence str_contains: a
                // suffix like ` (line 1 column N)`, or the `(:error; line 1)` of the JSON path). The second trigger
                // (owner's decision after F-D ssh, OL10): RouterOS 7.1 … 7.17.2 refuse any proplist on a singleton
                // menu with `expected end of command (line 1 column N)` while parsing the line, on the JSON path
                // before the inner `:onerror` can fall back. Another syntax error of the line is refused by the plain
                // print, too, at the cost of that one more exec.
                $plain = new Command($command->menu, 'print', [], $command->query);
                $plainLine = $text
                    ? CliCompiler::compileText($plain, $this->charset, $this->routerOsVersion)
                    : CliCompiler::compile($plain, $this->marker, $this->charset);
                if ($plainLine === $line || !self::refusesProplist($e->getMessage())) {
                    // no proplist was sent (6.x, an unknown version, only `.id`), or another refusal
                    throw $e;
                }
                // a separate exec outside this catch: any error of it is the TrapException of the call, no third print
                $rows = $this->rows($command, $this->exec($plainLine, 'command'), $text);
            }

            // the flags first (they need the .id of the rows), the requested columns last
            return new Result(self::projectRows($this->fillFlags($command, $rows), $command));
        } catch (ConnectionException $e) {
            // a ProtocolException: the output is not what the line prints
            $this->close();
            throw $e;
        }
    }

    /**
     * The textual configuration (`/export`). The text starts with a header that holds the time of the export.
     * `responseTimeout` applies to the whole export: a big configuration may need more than 60 s.
     *
     * `showSensitive` false always sends `hide-sensitive` and does not ask for the version. `showSensitive` true
     * sends `show-sensitive` on RouterOS 7 and when the version is unknown, and omits the flag on 6.x (that release
     * prints secrets by default and refuses `show-sensitive`).
     *
     * @param ?string $menu null or `/` is the whole configuration; any other menu is normalised like a Command
     *                      (`ip address` and `/ip/address` are `/ip address export`)
     * @param bool $verbose add `verbose` (the default values too)
     * @param bool $terse add `terse` (each item on one line, with its full menu path); RouterOS 6.40 and newer, an
     *                    older console refuses the line (TrapException)
     * @param bool $showSensitive include secrets; false always sends `hide-sensitive`
     * @throws TrapException the console refused the line; the transport stays open
     * @throws IncompleteExportException a menu was given up (`#error exporting`); the partial text is on the
     *                                   exception, not in the message; the transport stays open
     * @throws ProtocolException the export ended before the marker or has no header, or the output is not valid in
     *                           SshOptions::$charset (the default UTF-8 passes the bytes unchanged, unchecked); the
     *                           transport is closed
     * @throws TimeoutException no reply within responseTimeout ('responseTimeout'); the transport is closed
     * @throws ConnectionException the transport is closed, or got closed by this call
     * @throws UnsupportedOperationException the menu has no CLI form (nothing is sent, not even the version query)
     */
    public function export(
        ?string $menu = null,
        bool $verbose = false,
        bool $terse = false,
        bool $showSensitive = false,
    ): string {
        if ($this->ssh === null) {
            throw new ConnectionException('The transport is closed');
        }
        // a menu the line cannot express is refused before the version query
        $path = CliCompiler::exportPath($menu);
        if ($showSensitive) {
            $this->selectConsolePath();
        }
        $line = CliCompiler::exportLine(
            $path,
            $verbose,
            $terse,
            $showSensitive,
            $this->routerOsVersion,
            $this->marker,
        );
        $output = $this->exec($line, 'export');
        try {
            return CliCompiler::readExport($output, $this->marker, $this->charset);
        } catch (ConnectionException $e) {
            // a ProtocolException: the reply is not a finished export
            $this->close();
            throw $e;
        }
    }

    /**
     * The path picked by the first execute() of the connection, or by export() when that call has to know the
     * version: 'json' (RouterOS 7.17 and newer) or 'text'; null before either.
     */
    public function consolePath(): ?string
    {
        return $this->consolePath;
    }

    /**
     * The rows a print line printed, not yet reduced to the proplist.
     *
     * @return list<array<string, string>>
     * @throws TrapException the console refused the print
     * @throws ProtocolException the output is not what the print line prints
     */
    private function rows(Command $command, string $output, bool $text): array
    {
        return $text
            ? TextParser::parse($output, $this->charset)
            : CliCompiler::result($command, $output, $this->marker, $this->charset, false)->rows;
    }

    /** The console refused the proplist of a print (PROPLIST_REFUSALS). */
    private static function refusesProplist(string $refusal): bool
    {
        foreach (self::PROPLIST_REFUSALS as $needle) {
            if (str_contains($refusal, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** The version query execute() and export() share, at most once on a connection. */
    private function selectConsolePath(): void
    {
        if ($this->consolePath !== null) {
            return;
        }
        $selection = ConsolePath::fromVersion($this->exec(':put [/system resource get version]', 'version query'));
        $this->consolePath = $selection['path'];
        $this->routerOsVersion = $selection['version'];
    }

    private function exec(string $line, string $what): string
    {
        $ssh = $this->ssh;
        if ($ssh === null) {
            throw new ConnectionException('The transport is closed');
        }
        try {
            $output = $ssh->exec($line);
        } catch (\Exception $e) {
            $this->close();
            throw Connector::lost($e, 'The ' . $what);
        }
        if ($ssh->isTimeout()) {
            $this->close();
            throw new TimeoutException('No reply to the ' . $what . ' in time', 'responseTimeout');
        }
        if (!is_string($output)) {
            $this->close();
            throw new ConnectionException('The device did not run the ' . $what);
        }
        return $output;
    }

    /**
     * The flags `disabled`, `dynamic`, `invalid`, `running` the caller names in the proplist, where the console left
     * them out. `print as-value` prints them on RouterOS 7.23.8 and 7.24.5 (also `false`), not on 7.17.2 or 6.x.
     * For a flag missing in every row, one more line asks for the IDs of the items with the flag true
     * (CliCompiler::flagQuery()): `'true'` for those, `'false'` for the other rows. IDs compare in upper case (`find`
     * prints `*c`, the rows carry `*C`); the `.id` the console prints without being asked is what the rows are
     * matched by. No rows, or the flag in some row: no line, nothing overwritten.
     *
     * A flag the menu does not have: `find` finds nothing, the rows get `'false'` where the API has no such key. That
     * holds on every version and both paths: from 7.1 the console refuses a column the menu does not have in the
     * proplist ("input does not match any value of value-name"), and execute() then prints once more without the
     * proplist, as on 6.x (one more exec, only on that error or on the refusal of a proplist on a singleton menu,
     * "expected end of command"; any error of the second print is a TrapException). A
     * requested column that is not a flag and that the menu does not have is simply absent from the rows (unmeasured
     * [N]: that the API omits it, too). Known limit after that second print, the same as on 6.x: the attributes the
     * console prints only when the proplist names them (`actual-interface`, `routes`, `ipv6-routes`,
     * `last-logged-out`) are not in the rows.
     *
     * @param list<array<string, string>> $rows
     * @return list<array<string, string>>
     * @throws TrapException the console refused the find line
     */
    private function fillFlags(Command $command, array $rows): array
    {
        foreach (['disabled', 'dynamic', 'invalid', 'running'] as $flag) {
            if ($rows === [] || !in_array($flag, $command->proplist, true)) {
                continue;
            }
            foreach ($rows as $row) {
                if (array_key_exists($flag, $row)) {
                    continue 2;
                }
            }
            $ids = trim($this->exec(CliCompiler::flagQuery($command->menu, $flag), 'flag query'));
            if ($ids !== '' && preg_match('/^\*[0-9A-Fa-f]+(?:;\*[0-9A-Fa-f]+)*$/D', $ids) !== 1) {
                throw new TrapException(CliCompiler::decode($ids, $this->charset));
            }
            $found = $ids === '' ? [] : array_fill_keys(array_map('strtoupper', explode(';', $ids)), true);
            foreach ($rows as &$row) {
                $id = strtoupper($row['.id'] ?? '');
                $row[$flag] = isset($found[$id]) ? 'true' : 'false';
            }
            unset($row);
        }
        return $rows;
    }

    /** @param list<array<string, string>> $rows
     *  @return list<array<string, string>>
     */
    private static function projectRows(array $rows, Command $command): array
    {
        if ($command->proplist === []) {
            return $rows;
        }
        $columns = array_flip($command->proplist);
        return array_map(static fn (array $row): array => array_intersect_key($row, $columns), $rows);
    }

    public function close(): void
    {
        $ssh = $this->ssh;
        $this->ssh = null;
        $ssh?->disconnect();
    }

    public function isOpen(): bool
    {
        return $this->ssh !== null && $this->ssh->isConnected();
    }
}
