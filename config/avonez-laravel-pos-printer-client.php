<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Print Server
    |--------------------------------------------------------------------------
    |
    | A fallback print server for single-device installations and for local
    | development, used whenever no registered device is named. Terminals that
    | pair by scanning a QR code do not need these values: a scan stores its own
    | base URL and token against the device record.
    |
    */

    'base_url' => env('AVONEZ_POS_PRINTER_BASE_URL', 'http://127.0.0.1:9123'),

    'token' => env('AVONEZ_POS_PRINTER_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | API Endpoints
    |--------------------------------------------------------------------------
    |
    | The print server mounts its JSON API under a prefix and answers an
    | unauthenticated health check. Both are configurable because the server's
    | address changes between development and production.
    |
    */

    'api_prefix' => env('AVONEZ_POS_PRINTER_API_PREFIX', '/api'),

    'health_endpoint' => env('AVONEZ_POS_PRINTER_HEALTH_ENDPOINT', '/api/health'),

    /*
    |--------------------------------------------------------------------------
    | HTTP Client
    |--------------------------------------------------------------------------
    |
    | Timeouts apply to server-side calls only. The print server listens on the
    | local network, so a connect timeout of a few seconds keeps an unreachable
    | till from holding a web request open.
    |
    */

    'timeout' => (int) env('AVONEZ_POS_PRINTER_TIMEOUT', 10),

    'connect_timeout' => (int) env('AVONEZ_POS_PRINTER_CONNECT_TIMEOUT', 3),

    'retries' => (int) env('AVONEZ_POS_PRINTER_RETRIES', 0),

    'retry_delay' => (int) env('AVONEZ_POS_PRINTER_RETRY_DELAY', 100),

    /*
    |--------------------------------------------------------------------------
    | Owner Resolution
    |--------------------------------------------------------------------------
    |
    | Every device belongs to an owner, such as a branch or an organisation. The
    | package never guesses it: the host application supplies the owner at run
    | time, either by registering a closure from a service provider
    |
    |     AvonezPosPrinterClient::resolveOwnerUsing(fn () => auth()->user()->branch);
    |
    | or by naming a class here that implements the ResolvesPrinterOwner
    | contract. Until one is configured, any owner-scoped call fails loudly
    | rather than leaking devices across tenants.
    |
    */

    'owner' => [

        'resolver' => env('AVONEZ_POS_PRINTER_OWNER_RESOLVER'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Database Tables
    |--------------------------------------------------------------------------
    */

    'tables' => [

        'devices' => 'avonez_pos_printer_devices',

        'printers' => 'avonez_pos_printers',

        'assignments' => 'avonez_pos_printer_assignments',

        'jobs' => 'avonez_pos_printer_jobs',

    ],

    /*
    |--------------------------------------------------------------------------
    | Template Definitions
    |--------------------------------------------------------------------------
    |
    | A layout is stored data on the print server and an operator can correct
    | one while it is running, so this cache may lag by up to its TTL (0
    | disables it). A payload naming an attribute added since the cache was
    | filled is re-checked against the server once before it is refused, and
    | PrinterConnection::forgetTemplate() drops a definition outright when the
    | application knows a layout changed.
    |
    | With validation on, a template call naming an attribute the layout never
    | declared fails before the request is sent, instead of as a 422 from the
    | print server.
    |
    */

    'templates' => [

        'cache_ttl' => (int) env('AVONEZ_POS_PRINTER_TEMPLATE_CACHE_TTL', 300),

        'validate' => (bool) env('AVONEZ_POS_PRINTER_VALIDATE_ATTRIBUTES', true),

        // Ask the print server to refuse a template payload that omits required attributes,
        // instead of filling the gap with the layout's demo values.
        'strict' => (bool) env('AVONEZ_POS_PRINTER_STRICT_TEMPLATES', false),

    ],

    /*
    |--------------------------------------------------------------------------
    | Printer Roles
    |--------------------------------------------------------------------------
    |
    | Named jobs a terminal prints, each assignable to one printer on one
    | device. A role keeps the application from hard-coding printer names: ask
    | for the "kot" printer and the assignment decides which device and printer
    | that is.
    |
    */

    'roles' => [
        'receipt' => 'Customer receipt',
        'kot' => 'Kitchen order ticket',
        'bot' => 'Beverage order ticket',
        'label' => 'Product label',
        'document' => 'A4 document',
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | The package registers an authenticated JSON endpoint that hands a signed-in
    | operator the base URLs and tokens of their own devices, which the browser
    | needs because the print server is only reachable from the local network.
    |
    | Protect it: the response contains print server tokens. Add a "can:" entry
    | to the middleware stack, or name an authorization ability below, when more
    | than being logged in should be required.
    |
    */

    'routes' => [

        'enabled' => true,

        'prefix' => 'avonez-pos-printer',

        'middleware' => ['web', 'auth'],

        'name_prefix' => 'avonez-pos-printer.',

        'ability' => null,

    ],

    /*
    |--------------------------------------------------------------------------
    | Livewire Components
    |--------------------------------------------------------------------------
    |
    | Component aliases registered with Livewire. Set "enabled" to false to
    | register nothing and build your own interface on the models, the service
    | and the published JavaScript client.
    |
    | Dots, not "::": Livewire reads "::" as a component namespace, so an alias
    | spelled that way never resolves.
    |
    */

    'livewire' => [

        'enabled' => true,

        'components' => [

            'scan-printer' => 'avonez-pos-printer.scan-printer',

            'printer-devices' => 'avonez-pos-printer.printer-devices',

        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | QR Scanner
    |--------------------------------------------------------------------------
    |
    | Camera access requires a secure context: HTTPS, or localhost. Where the
    | browser has no BarcodeDetector and no decoder has been provided, the
    | scanner falls back to pasting the pairing payload by hand.
    |
    */

    'scanner' => [

        'facing_mode' => 'environment',

        'scan_interval' => 250,

    ],

];
