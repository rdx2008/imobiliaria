<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // WhatsApp Cloud API (Meta). Um app da Meta para todas as imobiliárias:
    // o app_secret assina os webhooks (S-35). Sem segredo, o webhook recusa tudo.
    // driver "log" grava as mensagens como enviadas sem chamar a Meta (desenvolvimento).
    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'log'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
    ],

    // IA de atendimento (OpenAI). Sem chave, a IA não responde e
    // a conversa vai direto para o corretor.
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('AI_MODEL', 'gpt-5-mini'),
        'effort' => env('AI_EFFORT', 'low'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
    ],

];
