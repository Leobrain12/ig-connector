<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Bitrix24 application
    |--------------------------------------------------------------------------
    |
    | Credentials of the Bitrix24 application (local or Marketplace) that owns
    | the open-line connector. `app_code` is the value `app.info` returns in
    | `CODE`; for a local application it equals the client id.
    |
    */

    'bitrix' => [
        'client_id' => env('BITRIX_CLIENT_ID'),
        'client_secret' => env('BITRIX_CLIENT_SECRET'),
        'application_token' => env('BITRIX_APPLICATION_TOKEN'),
        'app_code' => env('BITRIX_APP_CODE', env('BITRIX_CLIENT_ID')),
        'oauth_url' => env('BITRIX_OAUTH_URL', 'https://oauth.bitrix.info/oauth/token/'),

        'connector' => [
            'id' => env('BITRIX_CONNECTOR_ID', 'igc_direct'),
            'name' => env('BITRIX_CONNECTOR_NAME', 'Instagram Direct (коннектор)'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Meta application (Instagram API with Unified login)
    |--------------------------------------------------------------------------
    |
    | `app_id` and `app_secret` belong to the Meta application itself, not to
    | the "Instagram app" the dashboard also shows. `config_id` is the login
    | configuration created on the "API setup with Unified login" tab: it
    | carries the permissions, so no scopes are listed here.
    |
    | Unified login has no `message_echoes` webhook field: replies sent outside
    | the connector arrive in `messages` with `is_echo`.
    |
    | `human_agent.enabled` must stay off until Meta approves the Human Agent
    | feature for the application: without it only the 24-hour window works.
    |
    | Files of customers are not stored: Bitrix24 gets a signed link to this
    | connector, which reads the file from Meta on every request. `link_days`
    | is how long such a link works, `max_megabytes` the largest file passed on.
    |
    */

    'instagram' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'config_id' => env('META_LOGIN_CONFIG_ID'),
        'verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),

        'graph_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'login_url' => env('META_LOGIN_URL', 'https://www.facebook.com/dialog/oauth'),

        'webhook_fields' => array_filter(explode(',', (string) env('INSTAGRAM_WEBHOOK_FIELDS', 'messages'))),

        'standard_window_hours' => 24,

        'human_agent' => [
            'enabled' => (bool) env('INSTAGRAM_HUMAN_AGENT_ENABLED', false),
            'window_days' => 7,
        ],

        'max_text_bytes' => 1000,

        'attachments' => [
            'link_days' => (int) env('INSTAGRAM_ATTACHMENT_LINK_DAYS', 7),
            'max_megabytes' => (int) env('INSTAGRAM_ATTACHMENT_MAX_MEGABYTES', 100),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Housekeeping
    |--------------------------------------------------------------------------
    */

    'webhook_log_retention_days' => (int) env('WEBHOOK_LOG_RETENTION_DAYS', 30),

];
