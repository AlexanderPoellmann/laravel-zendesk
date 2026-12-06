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

it('does not send a role when none is given', function (): void {
    $this->fakeZendesk([['user' => [
        'id' => 55,
        'name' => 'Doe, Jane',
        'email' => 'jane@example.com',
        'role' => 'agent',
    ]]]);

    $user = zendesk()->createOrUpdateUser('Jane', 'Doe', 'jane@example.com');

    expect($user->role)->toBe('agent');
    $this->assertZendeskRequest('POST', 'users/create_or_update.json', payload: ['user' => [
        'name' => 'Doe, Jane',
        'email' => 'jane@example.com',
    ]]);
});
