<?php

use App\Factories\NotificationFactory;
use App\Models\Car;
use App\Models\Mention;
use App\Models\User;

it('names the member who noticed the car, not the recipient', function () {
    $mention = new Mention;
    $mention->forceFill(['owner_id' => 1, 'caught_user_id' => 2, 'car_id' => 3]);
    $mention->setRelation('owner', (new User)->forceFill(['name' => 'Іван']));
    $mention->setRelation('caughtUser', (new User)->forceFill(['name' => 'Настя']));
    $mention->setRelation('car', (new Car)->forceFill(['license_plate' => 'AA1234BB']));

    $payload = NotificationFactory::mentionCreated($mention);

    expect($payload['body'])->toContain('Іван')
        ->and($payload['body'])->not->toContain('Настя')
        ->and($payload['user_id'])->toBe(2)
        ->and($payload['data']['sender_id'])->toBe(1);
});
