<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

afterEach(fn () => Factory::flushState());

test('the seeder creates a creator who can log in, without using factories', function () {
    // Factories need Faker, which a production (--no-dev) install does not have.
    Factory::guessFactoryNamesUsing(fn () => throw new RuntimeException('Factories are unavailable in production.'));

    $this->seed();

    $creator = User::sole();

    expect($creator->email)->toBe('leonardo@atelier.test')
        ->and($creator->role)->toBe(UserRole::Creator)
        ->and($creator->hasVerifiedEmail())->toBeTrue();

    $this->post(route('login.store'), [
        'email' => 'leonardo@atelier.test',
        'password' => 'password',
    ])->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($creator);
});
