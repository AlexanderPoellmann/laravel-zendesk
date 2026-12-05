<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
use AlexanderPoellmann\LaravelZendesk\Data\CommentResponse;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use InvalidArgumentException;
use Throwable;

class FindTicketComment
{
    private const int COMMENTS_PER_PAGE = 100;

    public function __construct(private ZendeskClientFactory $clients) {}

    public function execute(int $ticketId, string $body, ?int $commentId = null, int $maxPages = 5): ?CommentResponse
    {
        if ($maxPages < 1) {
            throw new InvalidArgumentException("At least one page of comments must be searched, [{$maxPages}] given.");
        }

        try {
            for ($page = 1; $page <= $maxPages; $page++) {
                $response = $this->clients->authenticated()
                    ->tickets($ticketId)
                    ->comments()
                    ->findAll(['page' => $page, 'per_page' => self::COMMENTS_PER_PAGE, 'sort_order' => 'desc']);

                if (! isset($response->comments) || ! is_array($response->comments)) {
                    throw ZendeskException::unexpectedResponse('find ticket comment', 'comments');
                }

                foreach ($response->comments as $comment) {
                    if (($commentId === null || (int) ($comment->id ?? 0) === $commentId) && ($comment->body ?? null) === $body) {
                        return CommentResponse::from(
                            json_decode(json_encode($comment, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                        );
                    }
                }

                if (empty($response->next_page)) {
                    return null;
                }
            }
        } catch (ZendeskException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ZendeskException::requestFailed('find ticket comment', $exception);
        }

        return null;
    }
}
