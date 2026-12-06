<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;

/*
 * UserData and AnonymousRequesterData share one name rule (Data\Concerns\NamesAPerson):
 * "Last, First"; one part alone without a comma; both parts trimmed; a non-empty name wins.
 */

dataset('people', [
    'UserData' => [UserData::class],
    'AnonymousRequesterData' => [AnonymousRequesterData::class],
]);

it('sends the name by this rule', function (string $class, array $arguments, string $expected): void {
    $person = new $class(...$arguments, email: 'john@example.com');

    expect($person->fullName())->toBe($expected)
        ->and($person->toPayload()['name'])->toBe($expected);
})->with('people')->with([
    'first and last name' => [['firstName' => 'John', 'lastName' => 'Doe'], 'Doe, John'],
    'only a first name' => [['firstName' => 'John'], 'John'],
    'only a last name' => [['lastName' => 'Doe'], 'Doe'],
    'empty last name' => [['firstName' => 'John', 'lastName' => ''], 'John'],
    'empty first name' => [['firstName' => '', 'lastName' => 'Doe'], 'Doe'],
    'whitespace around both parts' => [['firstName' => "  John\t", 'lastName' => ' Doe '], 'Doe, John'],
    'whitespace-only last name' => [['firstName' => 'John', 'lastName' => '   '], 'John'],
    'whitespace-only first name' => [['firstName' => " \n", 'lastName' => 'Doe'], 'Doe'],
    'a full name' => [['name' => 'John Doe'], 'John Doe'],
    'a full name is not reordered' => [['name' => 'Doe, John Q.'], 'Doe, John Q.'],
    'a full name wins over first and last name' => [['firstName' => 'Jane', 'lastName' => 'Roe', 'name' => 'John Doe'], 'John Doe'],
    'a full name is trimmed' => [['name' => '  John Doe  '], 'John Doe'],
    'a blank full name falls back to first and last name' => [['firstName' => 'John', 'lastName' => 'Doe', 'name' => '   '], 'Doe, John'],
]);

it('rejects a person without a usable name', function (string $class, array $arguments): void {
    expect(fn () => new $class(...$arguments, email: 'john@example.com'))
        ->toThrow(InvalidArgumentException::class, 'A Zendesk user needs a name: give [name], [firstName] or [lastName].');
})->with('people')->with([
    'nothing' => [[]],
    'empty parts' => [['firstName' => '', 'lastName' => '']],
    'whitespace only' => [['firstName' => ' ', 'lastName' => "\t", 'name' => ' ']],
    'empty full name' => [['name' => '']],
]);

it('rejects a person without an email address', function (string $class, string $email): void {
    expect(fn () => new $class('John', 'Doe', $email))
        ->toThrow(InvalidArgumentException::class, 'A Zendesk user needs an email address, an empty [email] given.');
})->with('people')->with(['empty' => [''], 'whitespace only' => ['  ']]);

it('rejects a missing email address with named arguments', function (string $class): void {
    expect(fn () => new $class(name: 'John Doe'))->toThrow(InvalidArgumentException::class, 'email address');
})->with('people');

it('rejects a name that was emptied after construction when building the payload', function (string $class): void {
    $person = new $class('John', 'Doe', 'john@example.com');
    $person->firstName = '';
    $person->lastName = ' ';

    expect(fn () => $person->toPayload())->toThrow(InvalidArgumentException::class, 'needs a name');
})->with('people');

it('accepts a name and an email address as named arguments only', function (): void {
    expect((new UserData(name: 'John Doe', email: 'john@example.com'))->toPayload())
        ->toBe(['name' => 'John Doe', 'email' => 'john@example.com'])
        ->and((new AnonymousRequesterData(name: 'John Doe', email: 'john@example.com'))->toPayload())
        ->toBe(['name' => 'John Doe', 'email' => 'john@example.com']);
});

it('keeps every positional call of v0.2 working unchanged', function (): void {
    expect((new UserData('John', 'Doe', 'john@example.com'))->toPayload())
        ->toBe(['name' => 'Doe, John', 'email' => 'john@example.com'])
        ->and((new UserData('John', 'Doe', 'john@example.com', '+431234567'))->toPayload())
        ->toBe(['name' => 'Doe, John', 'email' => 'john@example.com', 'phone' => '+431234567'])
        ->and((new UserData('John', 'Doe', 'john@example.com', '+431234567', UserRole::Agent))->toPayload())
        ->toBe(['name' => 'Doe, John', 'email' => 'john@example.com', 'phone' => '+431234567', 'role' => 'agent'])
        ->and((new AnonymousRequesterData('John', 'Doe', 'john@example.com'))->toPayload())
        ->toBe(['name' => 'Doe, John', 'email' => 'john@example.com'])
        ->and((new AnonymousRequesterData('John', 'Doe', 'john@example.com', 'de-AT'))->toPayload())
        ->toBe(['name' => 'Doe, John', 'email' => 'john@example.com', 'locale' => 'de-AT']);
});

it('adds the full name as the last constructor parameter and makes every parameter optional', function (string $class): void {
    $parameters = (new ReflectionMethod($class, '__construct'))->getParameters();

    // Optional parameters only: PHP deprecates an optional parameter before a required one.
    expect(array_map(fn (ReflectionParameter $parameter): bool => $parameter->isOptional(), $parameters))->each->toBeTrue()
        ->and(end($parameters)->getName())->toBe('name')
        ->and(array_slice(array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters), 0, 3))
        ->toBe(['firstName', 'lastName', 'email']);
})->with('people');
