<?php

use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;

it('finds a user by ID', function (): void {
    $this->fakeZendesk([['user' => ['id' => 55, 'role' => 'agent', 'active' => true]]]);

    $user = zendesk()->findUser(55);

    expect($user->id)->toBe(55)->and($user->role)->toBe('agent');
    $this->assertZendeskRequest('GET', 'users/55.json');
});

it('finds the user the authenticated client acts as', function (): void {
    $this->fakeZendesk([['user' => ['id' => 77, 'role' => 'admin', 'active' => true]]]);

    expect(zendesk()->currentUser()->id)->toBe(77);
    $this->assertZendeskRequest('GET', 'users/me.json');
});

it('tells whether a user can act as an agent', function (array $attributes, bool $expected): void {
    expect(UserResponse::from(['id' => 55, ...$attributes])->isActiveAgent())->toBe($expected);
})->with([
    'active agent' => [['role' => 'agent', 'active' => true], true],
    'active admin' => [['role' => 'admin', 'active' => true], true],
    'end user' => [['role' => 'end-user', 'active' => true], false],
    'inactive agent' => [['role' => 'agent', 'active' => false], false],
    'suspended agent' => [['role' => 'agent', 'active' => true, 'suspended' => true], false],
]);
