<?php

use App\Domain\Attendance\Printing\Drivers\RawSocketPrinterDriver;

/*
|--------------------------------------------------------------------------
| Attendance punch-receipt printing
|--------------------------------------------------------------------------
| No secrets live here. The only built-in driver is `raw_socket` (plain text over TCP, the
| de-facto "port 9100" network-printer protocol). Device make/model and printer make/model are
| NOT specified anywhere in the HERO sources, so nothing here is vendor-specific.
*/
return [
    // Master switch. When false no print job is ever created.
    'enabled' => (bool) env('ATTENDANCE_PRINTING_ENABLED', true),

    // Raw-movement sources that trigger an automatic receipt. Manual entries and approved
    // corrections never print automatically.
    'auto_print_sources' => ['device_ingest'],

    // Printer drivers by name. Add a class implementing PunchReceiptPrinterDriver to support
    // another protocol/vendor without touching the attendance domain.
    'drivers' => [
        'raw_socket' => RawSocketPrinterDriver::class,
    ],

    // Retry policy (seconds to wait after failed attempt 1, 2, 3...; the last value repeats).
    'max_attempts' => (int) env('ATTENDANCE_PRINTING_MAX_ATTEMPTS', 5),
    'retry_backoff_seconds' => [30, 120, 600, 1800],

    // A job stuck in "printing" longer than this is marked "uncertain" (it may or may not have
    // printed) and is NOT auto-retried: a person decides, so no duplicate paper receipt.
    'lock_timeout_seconds' => (int) env('ATTENDANCE_PRINTING_LOCK_TIMEOUT', 300),

    // Receipt rendering.
    'receipt' => [
        'width' => 42,
        'timezone' => env('ATTENDANCE_PRINTING_TIMEZONE', null), // null = app timezone
    ],

    // Network safety for the raw_socket driver (printers are normally on a private LAN, so private
    // ranges are allowed; loopback/link-local/metadata addresses never are).
    'raw_socket' => [
        'allowed_ports' => array_map('intval', array_filter(explode(',', (string) env('ATTENDANCE_PRINTING_ALLOWED_PORTS', '9100')))),
        // Optional allow-list of exact hosts/IPs. Empty = any non-blocked host.
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('ATTENDANCE_PRINTING_ALLOWED_HOSTS', ''))))),
        'block_loopback' => (bool) env('ATTENDANCE_PRINTING_BLOCK_LOOPBACK', true),
        'connect_timeout_seconds' => 5,
        'write_timeout_seconds' => 5,
    ],

    // Device ingestion endpoint.
    'ingest' => [
        'max_batch' => 200,
        'throttle' => (string) env('ATTENDANCE_INGEST_THROTTLE', '240,1'),
    ],
];
