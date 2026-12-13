<?php

namespace AlexanderPoellmann\LaravelZendesk\Enums;

/**
 * What `tickets()->search()` sorts by, sent as `sort_by`.
 *
 * @see https://developer.zendesk.com/api-reference/ticketing/ticket-management/search/
 */
enum TicketSort: string
{
    case UpdatedAt = 'updated_at';
    case CreatedAt = 'created_at';
    case Priority = 'priority';
    case Status = 'status';
    case TicketType = 'ticket_type';
}
