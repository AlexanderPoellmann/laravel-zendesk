<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\CommentData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Support\SafeUpdate;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * PUT /api/v2/tickets/{id}.json with only a `comment`: the Ticket Comments API has no endpoint to
 * create comments.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#creating-ticket-comments
 */
class AddTicketComment
{
    private const string OPERATION = 'add ticket comment';

    public function __construct(private RequestRunner $runner) {}

    /** @throws InvalidArgumentException for an empty $ifUnmodifiedSince, before anything is sent. */
    public function execute(int $ticketId, CommentData $comment, DateTimeInterface|string|null $ifUnmodifiedSince = null): TicketResponse
    {
        $attributes = ['comment' => $comment->toPayload(), ...SafeUpdate::attributes($ifUnmodifiedSince)];

        $response = $this->runner->send(self::OPERATION, 'PUT', "tickets/{$ticketId}.json", [
            'json' => ['ticket' => $attributes],
        ]);
        $ticket = $this->runner->requireKey($response, 'ticket', self::OPERATION);

        return $this->runner->toData($response, self::OPERATION, fn (): TicketResponse => TicketResponse::from($ticket));
    }
}
