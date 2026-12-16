<?php

use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->stranger = User::factory()->create();

    $this->car = Car::query()->forceCreate([
        'user_id' => $this->owner->id,
        'gene_id' => CarGene::query()->forceCreate(['name' => '8N'])->id,
        'model_id' => CarModel::query()->forceCreate(['name' => 'TT Coupe'])->id,
        'name' => 'Стара назва',
        'license_plate' => 'AA0001AA',
    ]);
});

function carAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

test('the owner can update their car', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/car/{$this->car->id}", ['name' => 'Нова назва'])
        ->assertOk();

    expect($this->car->fresh()->name)->toBe('Нова назва');
});

test('another member cannot update someone else\'s car', function () {
    $this->actingAs($this->stranger)
        ->postJson("/api/car/{$this->car->id}", ['name' => 'Чужа назва'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Ви можете змінювати лише власне авто.');

    expect($this->car->fresh()->name)->toBe('Стара назва');
});

test('an admin can update any car', function () {
    $this->actingAs(carAdmin())
        ->postJson("/api/car/{$this->car->id}", ['name' => 'Від адміна'])
        ->assertOk();

    expect($this->car->fresh()->name)->toBe('Від адміна');
});

test('the owner cannot hand the car over to another member', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/car/{$this->car->id}", ['user_id' => $this->stranger->id])
        ->assertForbidden()
        ->assertJsonPath('message', 'Змінити власника авто може лише адміністратор.');

    expect($this->car->fresh()->user_id)->toBe($this->owner->id);
});

test('the owner cannot unlink the car by sending an empty user_id', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/car/{$this->car->id}", ['user_id' => null])
        ->assertForbidden();

    expect($this->car->fresh()->user_id)->toBe($this->owner->id);
});

test('the owner sending their own user_id is not a change of owner', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/car/{$this->car->id}", ['user_id' => $this->owner->id, 'name' => 'Нова назва'])
        ->assertOk();

    expect($this->car->fresh()->name)->toBe('Нова назва');
});

test('an admin can change the owner of a car', function () {
    $this->actingAs(carAdmin())
        ->postJson("/api/car/{$this->car->id}", ['user_id' => $this->stranger->id])
        ->assertOk();

    expect($this->car->fresh()->user_id)->toBe($this->stranger->id);
});

test('an unknown color is rejected by validation', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/car/{$this->car->id}", ['color_id' => 999999])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('color_id');
});

test('another member cannot replace the photos of someone else\'s car', function () {
    $this->actingAs($this->stranger)
        ->post("/api/car/{$this->car->id}/collections", ['file' => UploadedFile::fake()->image('car.jpg')], ['Accept' => 'application/json'])
        ->assertForbidden();
});

test('adding photos to a missing car answers "Авто не існує" instead of a server error', function () {
    $this->actingAs($this->owner)
        ->post('/api/car/999999/collections', ['file' => UploadedFile::fake()->image('car.jpg')], ['Accept' => 'application/json'])
        ->assertStatus(400)
        ->assertJsonPath('message', 'Авто не існує');
});

test('another member cannot delete photos of someone else\'s car', function () {
    $this->actingAs($this->stranger)
        ->deleteJson("/api/car/{$this->car->id}/collections/1")
        ->assertForbidden();
});

test('the owner gets past the ownership check when deleting a photo', function () {
    // Фото з таким id немає: власник проходить перевірку і отримує звичайну відповідь «Фото не знайдено».
    $this->actingAs($this->owner)
        ->deleteJson("/api/car/{$this->car->id}/collections/999999")
        ->assertStatus(400)
        ->assertJsonPath('message', 'Фото не знайдено.');
});
