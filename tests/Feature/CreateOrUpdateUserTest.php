<?php

use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;

it('creates or updates a user with authenticated credentials', function (): void {
    $this->fakeZendesk([['user' => [
        'id' => 123,
        'name' => 'Doe, John',
        'email' => 'john@example.com',
        'role' => 'agent',
        'verified' => true,
    ]]]);

    $user = zendesk()->createOrUpdateUser('John', 'Doe', 'john@example.com', UserRoles::Agent, '+431234567');

    expect($user->id)->toBe(123)->and($user->role)->toBe('agent')->and($user->verified)->toBeTrue();
    $this->assertZendeskRequest('POST', 'users/create_or_update.json', payload: ['user' => [
        'name' => 'Doe, John',
        'email' => 'john@example.com',
        'phone' => '+431234567',
        'role' => 'agent',
    ]]);
});
