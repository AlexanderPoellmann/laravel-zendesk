<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use InvalidArgumentException;

/**
 * GET /api/v2/tickets/{id}/comments.json, page by page with offset pagination.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#list-comments
 */
class FindTicketComment
{
    private const string OPERATION = 'find ticket comment';

    private const int COMMENTS_PER_PAGE = 100;

    public function __construct(private RequestRunner $runner) {}

    public function execute(int $ticketId, string $body, ?int $commentId = null, int $maxPages = 5): ?CommentResponse
    {
        if ($maxPages < 1) {
            throw new InvalidArgumentException("At least one page of comments must be searched, [{$maxPages}] given.");
        }

        for ($page = 1; $page <= $maxPages; $page++) {
            $response = $this->runner->send(self::OPERATION, 'GET', "tickets/{$ticketId}/comments.json", [
                // ticket_id is redundant, but v0.2 sent it as well, so the request stays the same.
                'query' => ['page' => $page, 'per_page' => self::COMMENTS_PER_PAGE, 'sort_order' => 'desc', 'ticket_id' => $ticketId],
            ]);
            $comments = $this->runner->requireKey($response, 'comments', self::OPERATION);

            foreach ($comments as $comment) {
                if (! is_array($comment)) {
                    continue;
                }

                $id = $comment['id'] ?? 0;

                if (($commentId === null || (is_numeric($id) && (int) $id === $commentId)) && ($comment['body'] ?? null) === $body) {
                    return $this->runner->toData($response, self::OPERATION, fn (): CommentResponse => CommentResponse::from($comment));
                }
            }

            if (empty($response->json('next_page'))) {
                return null;
            }
        }

        return null;
    }
}
