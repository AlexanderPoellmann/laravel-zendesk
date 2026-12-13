<?php

namespace AlexanderPoellmann\LaravelZendesk\Actions;

use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Enums\SortOrder;
use AlexanderPoellmann\LaravelZendesk\Enums\TicketSort;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use InvalidArgumentException;

/**
 * GET /api/v2/search.json for tickets, with their users sideloaded.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/ticket-management/search/
 */
class SearchTickets
{
    public const int MAX_PER_PAGE = 100;

    /** Zendesk returns at most this many results per query and answers 422 beyond them. */
    public const int MAX_RESULTS = 1000;

    private const string OPERATION = 'search tickets';

    public function __construct(private RequestRunner $runner) {}

    /**
     * @param  string  $query  Zendesk search syntax; "type:ticket" is added.
     *
     * @throws InvalidArgumentException for a blank query, or a page or page size Zendesk does not allow, before anything is sent.
     */
    public function execute(
        string $query,
        int $perPage = self::MAX_PER_PAGE,
        ?TicketSort $sortBy = null,
        ?SortOrder $sortOrder = null,
        int $page = 1,
    ): TicketListResponse {
        $query = trim($query);
        self::validate($query, $perPage, $page);

        $parameters = ['query' => 'type:ticket '.self::escape($query)];

        if ($sortBy !== null) {
            $parameters['sort_by'] = $sortBy->value;
        }

        if ($sortOrder !== null) {
            $parameters['sort_order'] = $sortOrder->value;
        }

        $parameters += ['per_page' => $perPage, 'page' => $page, 'include' => 'tickets(users)'];

        $response = $this->runner->send(self::OPERATION, 'GET', 'search.json', ['query' => $parameters]);
        $this->runner->requireKey($response, 'results', self::OPERATION);

        // requireKey() has checked that the body is a JSON object.
        $payload = (array) $response->json();

        return $this->runner->toData($response, self::OPERATION, fn (): TicketListResponse => TicketListResponse::listed($payload, 'results', 'ticket'));
    }

    /**
     * Query::build() leaves an existing "%XX" alone, so a typed "type%3Auser" would reach Zendesk
     * as "type:user". It also leaves ";" alone, which some servers read as "&".
     */
    private static function escape(string $query): string
    {
        return strtr($query, ['%' => '%25', ';' => '%3B']);
    }

    private static function validate(string $query, int $perPage, int $page): void
    {
        if ($query === '') {
            throw new InvalidArgumentException('A Zendesk ticket search needs a query, a blank one given.');
        }

        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new InvalidArgumentException('A Zendesk ticket search returns 1 to '.self::MAX_PER_PAGE." tickets per page, [{$perPage}] given.");
        }

        if ($page < 1) {
            throw new InvalidArgumentException("The page of a Zendesk ticket search must be at least 1, [{$page}] given.");
        }

        if (($page - 1) * $perPage >= self::MAX_RESULTS) {
            throw new InvalidArgumentException('Zendesk returns only the first '.self::MAX_RESULTS." results of a search: page [{$page}] with [{$perPage}] tickets per page is beyond them.");
        }
    }
}
