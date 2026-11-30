<?php

namespace App\Domain\Attendance\Printing\Drivers;

use App\Domain\Attendance\Printing\Contracts\PunchReceiptPrinterDriver;
use App\Domain\Attendance\Printing\Exceptions\PrinterException;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Support\PunchReceipt;

/**
 * Sends the receipt as plain text over a TCP socket (commonly port 9100 on network receipt/label
 * printers and print servers). connection: host, port (default 9100), encoding (default UTF-8),
 * feed_lines (default 4), cut_sequence_hex (optional, e.g. a vendor "cut" command in hex).
 *
 * Verified only against a local TCP listener in the automated tests. It has NOT been run against
 * any real printer; whether a given printer accepts plain text on this port (and how it renders
 * non-Latin text) must be confirmed on the real hardware.
 */
class RawSocketPrinterDriver implements PunchReceiptPrinterDriver
{
    public function validateConnection(array $connection): array
    {
        $errors = [];
        $host = $connection['host'] ?? null;
        $port = $connection['port'] ?? 9100;

        if (! is_string($host) || $host === '') {
            return ['connection.host is required.'];
        }

        if (! is_numeric($port) || (int) $port < 1 || (int) $port > 65535) {
            $errors[] = 'connection.port must be between 1 and 65535.';
        } elseif (! in_array((int) $port, (array) config('attendance_printing.raw_socket.allowed_ports', [9100]), true)) {
            $errors[] = 'connection.port is not in the allowed printer ports.';
        }

        $allowedHosts = (array) config('attendance_printing.raw_socket.allowed_hosts', []);
        if ($allowedHosts !== [] && ! in_array($host, $allowedHosts, true)) {
            $errors[] = 'connection.host is not in the allowed printer hosts.';
        }

        if ($this->isBlockedHost($host)) {
            $errors[] = 'connection.host must not be a loopback, link-local or unspecified address.';
        }

        if (isset($connection['encoding']) && ! in_array($connection['encoding'], mb_list_encodings(), true)) {
            $errors[] = 'connection.encoding is not a supported text encoding.';
        }

        if (isset($connection['cut_sequence_hex']) && (! is_string($connection['cut_sequence_hex']) || ! preg_match('/^([0-9a-fA-F]{2})*$/', $connection['cut_sequence_hex']))) {
            $errors[] = 'connection.cut_sequence_hex must be an even-length hexadecimal string.';
        }

        return $errors;
    }

    public function print(AttendancePrinter $printer, PunchReceipt $receipt): void
    {
        $connection = (array) $printer->connection;

        // Defence in depth: configuration is validated on save, but re-check at send time so a
        // row edited outside the API can never turn the worker into a generic socket client.
        $errors = $this->validateConnection($connection);
        if ($errors !== []) {
            throw new PrinterException('invalid_configuration', 'Printer connection is not valid: '.$errors[0], retryable: false);
        }

        $host = (string) $connection['host'];
        $port = (int) ($connection['port'] ?? 9100);
        $encoding = (string) ($connection['encoding'] ?? 'UTF-8');

        $text = $receipt->render((int) config('attendance_printing.receipt.width', 42));
        $payload = $encoding === 'UTF-8' ? $text : mb_convert_encoding($text, $encoding, 'UTF-8');
        $payload .= str_repeat("\n", (int) ($connection['feed_lines'] ?? 4));
        if (! empty($connection['cut_sequence_hex'])) {
            $payload .= hex2bin((string) $connection['cut_sequence_hex']);
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errno,
            $errstr,
            (float) config('attendance_printing.raw_socket.connect_timeout_seconds', 5),
        );

        if ($socket === false) {
            throw new PrinterException('connection_failed', "Could not connect to the printer ({$errno}).");
        }

        try {
            stream_set_timeout($socket, (int) config('attendance_printing.raw_socket.write_timeout_seconds', 5));

            $written = 0;
            $length = strlen($payload);
            while ($written < $length) {
                $chunk = @fwrite($socket, substr($payload, $written));
                if ($chunk === false || $chunk === 0) {
                    throw new PrinterException('write_failed', 'The printer connection closed or timed out while sending.');
                }
                $written += $chunk;
            }
            @fflush($socket);
        } finally {
            @fclose($socket);
        }
    }

    private function isBlockedHost(string $host): bool
    {
        // Test/dev escape hatch only (ATTENDANCE_PRINTING_BLOCK_LOOPBACK=false); never disable in production.
        if (! config('attendance_printing.raw_socket.block_loopback', true)) {
            return false;
        }

        if (strcasecmp($host, 'localhost') === 0) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false; // hostname: resolved by the OS at connect time
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return str_starts_with($host, '127.') || str_starts_with($host, '169.254.') || $host === '0.0.0.0';
        }

        $packed = inet_pton($host);

        return $packed === str_repeat("\0", 16)
            || $packed === str_repeat("\0", 15)."\1"
            || str_starts_with(strtolower($host), 'fe80:');
    }
}
