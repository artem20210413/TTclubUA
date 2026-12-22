<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Пуші про зустрічі клубу
    |--------------------------------------------------------------------------
    |
    | 'push_window_start' / 'push_window_end' — пуші на телефон типу «event» доставляються лише в
    | цьому вікні (час застосунку, Europe/Kyiv). Пуш, що виник поза вікном, відкладається до його
    | початку; сповіщення в застосунку створюється одразу.
    |
    | 'reminders_enabled' — нагадування учасникам за 24 і за 2 години до зустрічі.
    | 'new_event_enabled' — пуш усім активним учасникам про нову зустріч TT Club.
    |
    */

    'push_window_start' => '08:00',
    'push_window_end' => '22:00',

    'reminders_enabled' => (bool) env('EVENT_PUSH_REMINDERS_ENABLED', true),
    'new_event_enabled' => (bool) env('EVENT_PUSH_NEW_EVENT_ENABLED', true),
];
