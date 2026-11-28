<?php

use App\Models\User;

beforeEach(function () {
    $this->withHeader('Referer', config('app.url'));
});

it('saves a supported locale without touching the other profile fields', function () {
    $user = User::factory()->create([
        'name' => 'Keep Me',
        'timezone' => 'Europe/Moscow',
        'locale' => 'en',
        'email_notifications' => false,
    ]);

    $this->actingAs($user)->putJson('/api/profile/locale', ['locale' => 'ru'])
        ->assertOk()
        ->assertJsonPath('user.locale', 'ru');

    $user->refresh();
    expect($user->locale)->toBe('ru');
    expect($user->name)->toBe('Keep Me');
    expect($user->timezone)->toBe('Europe/Moscow');
    expect($user->email_notifications)->toBeFalse();
});

it('rejects a locale outside the supported set', function () {
    $user = User::factory()->create(['locale' => 'en']);

    $this->actingAs($user)->putJson('/api/profile/locale', ['locale' => 'de'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('locale');

    expect($user->refresh()->locale)->toBe('en');
});

it('requires a locale', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->putJson('/api/profile/locale', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('locale');
});

it('is closed to guests', function () {
    $this->putJson('/api/profile/locale', ['locale' => 'ru'])->assertUnauthorized();
});
