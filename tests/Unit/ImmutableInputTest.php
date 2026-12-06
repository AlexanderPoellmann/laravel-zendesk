<?php

use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;

dataset('zendesk input objects', [
    TicketData::class => [fn (): TicketData => new TicketData('Help', 'Body'), 'subject', 'Changed'],
    TicketRequesterData::class => [fn (): TicketRequesterData => new TicketRequesterData('jane@example.com'), 'email', 'other@example.com'],
    CommentData::class => [fn (): CommentData => new CommentData('Body'), 'public', false],
    AnonymousRequestData::class => [fn (): AnonymousRequestData => new AnonymousRequestData(new AnonymousRequesterData(name: 'Jane', email: 'jane@example.com'), null, 'Help', 'Body'), 'body', 'Changed'],
    AnonymousRequesterData::class => [fn (): AnonymousRequesterData => new AnonymousRequesterData(name: 'Jane', email: 'jane@example.com'), 'email', ''],
    UserData::class => [fn (): UserData => new UserData(name: 'Jane', email: 'jane@example.com'), 'name', ''],
    AttachmentData::class => [fn (): AttachmentData => new AttachmentData('/tmp/a.pdf', 'application/pdf', 'a.pdf'), 'fileName', 'b.pdf'],
]);

it('cannot be changed after it was built', function (Closure $make, string $property, mixed $value): void {
    $data = $make();

    expect(fn () => $data->{$property} = $value)->toThrow(Error::class, 'Cannot modify readonly property');
})->with('zendesk input objects');

it('declares every constructor property public readonly', function (Closure $make): void {
    $class = new ReflectionClass($make());

    foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
        expect($parameter->isPromoted())->toBeTrue()
            ->and($class->getProperty($parameter->getName())->isReadOnly())->toBeTrue()
            ->and($class->getProperty($parameter->getName())->isPublic())->toBeTrue();
    }
})->with('zendesk input objects');

it('rejects an additionalAttributes comment that is not an array', function (Closure $make, string $subject): void {
    expect(fn () => $make('Please call me back.'))->toThrow(
        InvalidArgumentException::class,
        "The Zendesk {$subject} [additionalAttributes.comment] must be an array of comment fields, such as ['public' => false]; string given. Pass the comment text as [body].",
    );
})->with([
    'ticket' => [fn (mixed $comment): TicketData => new TicketData('Help', 'Body', additionalAttributes: ['comment' => $comment]), 'ticket'],
    'anonymous request' => [fn (mixed $comment): AnonymousRequestData => new AnonymousRequestData(new AnonymousRequesterData(name: 'Jane', email: 'jane@example.com'), null, 'Help', 'Body', additionalAttributes: ['comment' => $comment]), 'request'],
]);

it('names the type of an additionalAttributes comment that is not an array', function (mixed $comment, string $type): void {
    expect(fn () => new TicketData('Help', 'Body', additionalAttributes: ['comment' => $comment]))
        ->toThrow(InvalidArgumentException::class, "; {$type} given.");
})->with([
    'int' => [42, 'int'],
    'bool' => [false, 'bool'],
    'object' => [new stdClass, 'stdClass'],
]);

it('merges an additionalAttributes comment array and treats null as absent', function (?array $comment, array $expected): void {
    $ticket = new TicketData('Help', 'Body', uploads: ['token-1'], additionalAttributes: ['comment' => $comment]);
    $request = new AnonymousRequestData(new AnonymousRequesterData(name: 'Jane', email: 'jane@example.com'), null, 'Help', 'Body', uploads: ['token-1'], additionalAttributes: ['comment' => $comment]);

    expect($ticket->toPayload()['comment'])->toBe($expected)
        ->and($request->toPayload()['comment'])->toBe($expected);
})->with([
    'fields' => [['public' => false, 'body' => 'ignored'], ['public' => false, 'body' => 'Body', 'uploads' => ['token-1']]],
    'empty' => [[], ['body' => 'Body', 'uploads' => ['token-1']]],
    'null' => [null, ['body' => 'Body', 'uploads' => ['token-1']]],
]);
