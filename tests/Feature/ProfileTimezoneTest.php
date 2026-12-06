<?php

use App\Models\User;

beforeEach(function () {
    $this->withHeader('Referer', config('app.url'));
});

it('saves a time zone without touching the other profile fields', function () {
    $user = User::factory()->create([
        'name' => 'Keep Me',
        'timezone' => 'UTC',
        'locale' => 'ru',
        'email_notifications' => false,
    ]);

    $this->actingAs($user)->putJson('/api/profile/timezone', ['timezone' => 'Asia/Tbilisi'])
        ->assertOk()
        ->assertJsonPath('user.timezone', 'Asia/Tbilisi');

    $user->refresh();
    expect($user->timezone)->toBe('Asia/Tbilisi');
    expect($user->name)->toBe('Keep Me');
    expect($user->locale)->toBe('ru');
    expect($user->email_notifications)->toBeFalse();
});

it('rejects a time zone that is not an IANA identifier', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)->putJson('/api/profile/timezone', ['timezone' => 'Mars/Olympus'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('timezone');

    expect($user->refresh()->timezone)->toBe('UTC');
});

it('requires a time zone', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->putJson('/api/profile/timezone', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('timezone');
});

it('is closed to guests', function () {
    $this->putJson('/api/profile/timezone', ['timezone' => 'Asia/Tbilisi'])->assertUnauthorized();
});
