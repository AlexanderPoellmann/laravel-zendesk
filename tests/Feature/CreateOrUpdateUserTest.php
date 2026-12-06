<?php

use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;

it('creates or updates a user with authenticated credentials', function (): void {
    $this->fakeZendesk([['user' => [
        'id' => 123,
        'name' => 'Doe, John',
        'email' => 'john@example.com',
        'role' => 'agent',
        'verified' => true,
    ]]]);

    $user = zendesk()->users()->createOrUpdate(new UserData('John', 'Doe', 'john@example.com', '+431234567', UserRole::Agent));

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

    $user = zendesk()->users()->createOrUpdate(new UserData('Jane', 'Doe', 'jane@example.com'));

    expect($user->role)->toBe('agent');
    $this->assertZendeskRequest('POST', 'users/create_or_update.json', payload: ['user' => [
        'name' => 'Doe, Jane',
        'email' => 'jane@example.com',
    ]]);
});

it('sends a full name as given', function (): void {
    $this->fakeZendesk([['user' => ['id' => 55]]]);

    zendesk()->users()->createOrUpdate(new UserData(name: 'John Doe', email: 'john@example.com'));

    $this->assertZendeskRequest('POST', 'users/create_or_update.json', payload: ['user' => [
        'name' => 'John Doe',
        'email' => 'john@example.com',
    ]]);
});
