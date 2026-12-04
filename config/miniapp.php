<?php

return [
    'token' => env('TELEGRAM_BOT_TOKEN'),
    'reminder_chats' => env('TELEGRAM_REMINDER_CHATS'),
    'reminder_chat_id' => env('TELEGRAM_REMINDER_CHAT_ID'),
    'owner_id' => env('TELEGRAM_OWNER_ID'),
    'local_demo' => env('TELEGRAM_LOCAL_DEMO', false),
];
