<?php

return [

    'free_intraday' => [
        'batch_files' => 32,
        'batch_seconds' => 20,
        'request_interval_ms' => 2500,
        'session_start' => '08:00',
        'session_end' => '22:01',
        // Verified against issuer listings and Xetra ISIN/EUR trade events on 2026-11-02.
        'yahoo_xetra_symbols' => [
            'US8740541094' => 'TKE.DE',
            'BGCZPX003174' => 'CZX.DE',
            'IE00B53L4X51' => 'SXRY.DE',
            'FR0007056841' => 'DJAM.DE',
            'IE0008RX29L5' => 'WDEY.DE',
            'FR0010930644' => 'AMEE.DE',
            'IE00BKWQ0P07' => 'SPYU.DE',
            'IE00BMH5Y327' => 'V9N.DE',
            'AT0000821103' => 'UN9.DE',
            // ISIN and ticker verified against the Xetra instrument reference file.
            'AT0000606306' => 'RAW.DE',
            'DE000A0D8Q23' => 'EXXX.DE',
            'FR0010405431' => 'LYMH.DE',
            'FR0010655746' => 'AMES.DE',
            'IE0002Y8CX98' => 'EUDF.DE',
            'IE000M7V94E1' => 'NUKL.DE',
            'IE00B3RBWM25' => 'VGWL.DE',
            'IE00BKWQ0F09' => 'SPYN.DE',
            'IE00BYPLS672' => 'USPY.DE',
            // Xetra ISIN and trading symbols verified against issuer and exchange listings.
            'LU1900066462' => 'LEER.DE',
            'IE000I8KRLL9' => 'SEC0.DE',
            'IE00BYXG2H39' => '2B70.DE',
            'IE00063FT9K6' => 'CEBS.DE',
            'IE000YYE6WK5' => 'DFEN.DE',
            'DE000A0H08K7' => 'EXH5.DE',
            'US88160R1014' => 'TL0.DE',
            'US67066G1040' => 'NVD.DE',
            'IE00BGV5VN51' => 'XAIX.DE',
            'DE000A0H08S0' => 'EXV9.DE',
            'IE00B5MTY077' => 'SC00.DE',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY', env('POSTMARK_TOKEN')),
    ],

    'cloudways' => [
        'connection' => env('CLOUDWAYS_CONNECTION'),
        'host' => env('CLOUDWAYS_HOST'),
        'port' => env('CLOUDWAYS_PORT', 3306),
        'database' => env('CLOUDWAYS_DATABASE'),
        'username' => env('CLOUDWAYS_USERNAME'),
        'password' => env('CLOUDWAYS_PASSWORD'),
        'connect_timeout' => env('CLOUDWAYS_CONNECT_TIMEOUT', 5),
        'ssl_ca' => env('CLOUDWAYS_SSL_CA'),
        'ssl_verify_server_cert' => env('CLOUDWAYS_SSL_VERIFY_SERVER_CERT', true),
        'sync_tables' => [
            'analyze_research_settings',
            'app_configs',
            'depot_transactions',
            'depots',
            'eodhd_exchanges',
            'index_watch_item_intraday_candles',
            'index_watch_item_prices',
            'index_watch_item_realtime_prices',
            'index_watch_items',
            'market_prices',
            'stock_holding_daily_prices',
            'stock_holding_intraday_candles',
            'stock_holding_intraday_prices',
            'stock_holding_source_candidates',
            'stock_holdings',
            'stock_price_quotes',
            'stock_prices',
            'stock_realtime_prices',
        ],
        'sync_table_scopes' => [
            'analyze_research_settings' => [
                'excluded_columns' => ['id'],
            ],
            'app_configs' => [
                'excluded_columns' => ['id'],
                'key_prefixes' => ['ui.preferences.user.'],
            ],
            'stock_holdings' => [
                'excluded_columns' => ['latest_realtime_price_id', 'market_listing_id', 'latest_market_price_id'],
            ],
        ],
        'deployment' => [
            'base_url' => env('CLOUDWAYS_API_BASE_URL', 'https://api.cloudways.com/api/v2'),
            'access_token' => env('CLOUDWAYS_API_ACCESS_TOKEN'),
            'server_id' => env('CLOUDWAYS_SERVER_ID'),
            'app_id' => env('CLOUDWAYS_APP_ID'),
            'branch' => env('CLOUDWAYS_DEPLOY_BRANCH', 'main'),
            'deploy_path' => env('CLOUDWAYS_DEPLOY_PATH'),
            'connect_timeout' => env('CLOUDWAYS_API_CONNECT_TIMEOUT', 5),
            'timeout' => env('CLOUDWAYS_API_TIMEOUT', 20),
            'operation_timeout' => env('CLOUDWAYS_DEPLOY_OPERATION_TIMEOUT', 7200),
            'poll_interval' => env('CLOUDWAYS_DEPLOY_POLL_INTERVAL', 3),
        ],
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'market_data' => [
        'free_only' => true,
        'central_enabled' => env('MARKET_DATA_CENTRAL_ENABLED', false),
        'mysqldump_binary' => env('STOCKS_MYSQLDUMP_BINARY', 'mysqldump'),
        'mysql_binary' => env('STOCKS_MYSQL_BINARY', 'mysql'),
        'session_overrides' => ['XETRA' => ['2026-12-30' => '14:10']],
        // Exchange-published trading dates, not national public holidays.
        // Extra venues without a verified closing time expose daily bars only from the next local day.
        'depot_calendars' => [
            // https://www.wienerborse.at/handel/handelsinformationen/handelskalender/
            'XWBO' => ['timezone' => 'Europe/Vienna', 'holidays' => [
                2026 => ['01-01', '04-03', '04-06', '05-01', '10-26', '12-24', '12-25', '12-31'],
                2027 => ['01-01', '03-26', '03-29', '10-26', '12-24', '12-31'],
            ]],
            // https://www.bolsasymercados.es/en/bme-exchange/trading/trading-calendar.html
            'XMAD' => ['timezone' => 'Europe/Madrid', 'holidays' => [
                2026 => ['01-01', '04-03', '04-06', '05-01', '12-25'],
                2027 => ['01-01', '03-26', '03-29'],
            ]],
            // https://www.euronext.com/en/trading/trading-hours-holidays
            'XPAR' => ['timezone' => 'Europe/Paris', 'holidays' => [
                2025 => ['01-01', '04-18', '04-21', '05-01', '12-25', '12-26'],
                2026 => ['01-01', '04-03', '04-06', '05-01', '12-25'],
                2027 => ['01-01', '03-26', '03-29'],
            ]],
            'XAMS' => ['timezone' => 'Europe/Amsterdam', 'holidays' => [
                2025 => ['01-01', '04-18', '04-21', '05-01', '12-25', '12-26'],
                2026 => ['01-01', '04-03', '04-06', '05-01', '12-25'],
                2027 => ['01-01', '03-26', '03-29'],
            ]],
            'XBRU' => ['timezone' => 'Europe/Brussels', 'holidays' => [
                2025 => ['01-01', '04-18', '04-21', '05-01', '12-25', '12-26'],
                2026 => ['01-01', '04-03', '04-06', '05-01', '12-25'],
                2027 => ['01-01', '03-26', '03-29'],
            ]],
            'XLIS' => ['timezone' => 'Europe/Lisbon', 'holidays' => [
                2025 => ['01-01', '04-18', '04-21', '05-01', '12-25', '12-26'],
                2026 => ['01-01', '04-03', '04-06', '05-01', '12-25'],
                2027 => ['01-01', '03-26', '03-29'],
            ]],
            'XDUB' => ['timezone' => 'Europe/Dublin', 'holidays' => [
                2025 => ['01-01', '04-18', '04-21', '05-01', '05-05', '12-25', '12-26'],
                2026 => ['01-01', '04-03', '04-06', '05-01', '05-04', '12-25', '12-28'],
                2027 => ['01-01', '03-26', '03-29', '05-03', '12-27', '12-28'],
            ]],
            'XMIL' => ['timezone' => 'Europe/Rome', 'holidays' => [
                2025 => ['01-01', '04-18', '04-21', '05-01', '08-15', '12-24', '12-25', '12-26', '12-31'],
                2026 => ['01-01', '04-03', '04-06', '05-01', '12-24', '12-25', '12-31'],
                2027 => ['01-01', '03-26', '03-29'],
            ]],
            'XOSL' => ['timezone' => 'Europe/Oslo', 'holidays' => [
                2025 => ['01-01', '04-17', '04-18', '04-21', '05-01', '05-29', '06-09', '12-24', '12-25', '12-26', '12-31'],
                2026 => ['01-01', '04-02', '04-03', '04-06', '05-01', '05-14', '05-25', '12-24', '12-25', '12-31'],
                2027 => ['01-01', '03-25', '03-26', '03-29', '05-06', '05-17', '12-24', '12-31'],
            ]],
            'XATH' => ['timezone' => 'Europe/Athens', 'holidays' => [
                2027 => ['01-01', '01-06', '03-15', '03-25', '03-26', '03-29', '04-30', '05-03', '06-21', '10-28', '12-24', '12-31'],
            ]],
        ],
    ],

    'eodhd' => [
        'enabled' => false,
        'key' => env('EODHD_API'),
        'base_url' => env('EODHD_BASE_URL', 'https://eodhd.com/api'),
        'connect_timeout' => env('EODHD_CONNECT_TIMEOUT', 5),
        'timeout' => env('EODHD_TIMEOUT', 20),
        'calls_per_hour' => env('EODHD_CALLS_PER_HOUR', 1000),
        'calls_per_day' => env('EODHD_CALLS_PER_DAY', 100000),
        'calls_used_today' => env('EODHD_CALLS_USED_TODAY', 0),
        'no_data_retry_hours' => env('EODHD_NO_DATA_RETRY_HOURS', 12),
    ],

    'bitstamp' => [
        'main' => [
            'key' => env('BITSTAMP_MAIN_KEY'),
            'secret' => env('BITSTAMP_MAIN_SECRET'),
        ],
        'sub' => [
            'key' => env('BITSTAMP_SUB_KEY'),
            'secret' => env('BITSTAMP_SUB_SECRET'),
        ],
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
