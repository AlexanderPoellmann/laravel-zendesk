<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\UnexpectedResponseException;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use InvalidArgumentException;

/**
 * GET /api/v2/tickets/{id}/comments.json, newest first, page by page with cursor pagination.
 *
 * The next page is requested with `page[after]` set to `meta.after_cursor`, never from
 * `links.next`: that is an absolute URL, and RequestRunner only sends paths relative to the
 * configured Zendesk host, so credentials cannot go to another host.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/tickets/ticket_comments/#list-comments
 * @see https://developer.zendesk.com/api-reference/introduction/pagination/#using-cursor-pagination
 */
class FindTicketComment
{
    private const string OPERATION = 'find ticket comment';

    private const int COMMENTS_PER_PAGE = 100;

    public function __construct(private RequestRunner $runner) {}

    /**
     * @throws InvalidArgumentException for $maxPages below 1, before anything is sent.
     * @throws UnexpectedResponseException a page without `comments`, or with `meta.has_more` but no `meta.after_cursor`.
     */
    public function execute(int $ticketId, string $body, ?int $commentId = null, int $maxPages = 5): ?CommentResponse
    {
        if ($maxPages < 1) {
            throw new InvalidArgumentException("At least one page of comments must be searched, [{$maxPages}] given.");
        }

        $cursor = null;

        for ($page = 1; $page <= $maxPages; $page++) {
            $query = ['page[size]' => self::COMMENTS_PER_PAGE];

            if ($cursor !== null) {
                $query['page[after]'] = $cursor;
            }

            $query['sort'] = '-created_at';

            $response = $this->runner->send(self::OPERATION, 'GET', "tickets/{$ticketId}/comments.json", ['query' => $query]);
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

            if ($response->json('meta.has_more') !== true) {
                return null;
            }

            $cursor = $response->json('meta.after_cursor');

            if (! is_string($cursor) || $cursor === '') {
                throw $this->runner->unexpected($response, self::OPERATION, 'with [meta.has_more] but without [meta.after_cursor]');
            }
        }

        return null;
    }
}
