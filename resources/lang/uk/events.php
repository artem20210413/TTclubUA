<?php

/*
 * Тексти пушів про зустрічі клубу (NotificationFactory::eventCreated / eventReminder).
 * :title — назва зустрічі, :day — «сьогодні», «завтра» або дата, :time — час, :place — «, місце» або порожньо.
 */
return [
    'push' => [
        'new_event' => [
            'title' => 'Нова зустріч TT Club 🏁',
            'body' => ':title — :day о :time:place. Будете? Відмітьтеся «Я буду» в застосунку.',
        ],
        'reminder_day' => [
            'title' => 'Нагадування про зустріч 📅',
            'body' => ':title — :day о :time:place.',
        ],
        'reminder_hour' => [
            'title' => 'Зустріч уже скоро ⏰',
            'body' => ':title — :day о :time:place. Чекаємо на вас!',
        ],
    ],

    'place_suffix' => ', :place',

    'day' => [
        'today' => 'сьогодні',
        'tomorrow' => 'завтра',
    ],
];
