<?php

namespace AlexanderPoellmann\LaravelZendesk\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Illuminate\Http\Client\PendingRequest http()
 * @method static \Illuminate\Http\Client\PendingRequest anonymousHttp()
 * @method static \AlexanderPoellmann\LaravelZendesk\Resources\Tickets tickets()
 * @method static \AlexanderPoellmann\LaravelZendesk\Resources\Users users()
 * @method static \AlexanderPoellmann\LaravelZendesk\Resources\Requests requests()
 * @method static \AlexanderPoellmann\LaravelZendesk\Resources\Uploads uploads()
 * @method static \AlexanderPoellmann\LaravelZendesk\ZendeskTicket ticket(int $ticketId)
 * @method static mixed withoutRetries(\Closure $callback)
 * @method static mixed withTimeout(float $seconds, \Closure $callback)
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\TicketResponse createTicket(string $subject, string $body, ?\AlexanderPoellmann\LaravelZendesk\Enums\Priority $priority = null, array<int, string> $uploads = [], array<string, mixed> $additionalAttributes = []) Deprecated: use tickets()->create() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\TicketResponse createTicketFromData(\AlexanderPoellmann\LaravelZendesk\Data\TicketData $data) Deprecated: use tickets()->create() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\TicketResponse findTicket(int $ticketId, array<string, mixed> $query = []) Deprecated: use tickets()->find() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse listTickets(array<string, mixed> $query = []) Deprecated: use tickets()->list() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\TicketResponse updateTicket(int $ticketId, array<string, mixed> $attributes) Deprecated: use tickets()->update() instead.
 * @method static void deleteTicket(int $ticketId) Deprecated: use tickets()->delete() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\RequestResponse createAnonymousRequest(string $firstName, string $lastName, string $email, ?string $recipientEmailAddress, string $subject, string $body, ?\AlexanderPoellmann\LaravelZendesk\Enums\Priority $priority = null, array<int, string> $uploads = [], ?string $locale = null, array<int, array{id: int, value: mixed}> $customFields = [], ?int $ticketFormId = null, ?string $type = null, array<string, mixed> $additionalAttributes = []) Deprecated: use requests()->createAnonymous() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\RequestResponse createAnonymousRequestFromData(\AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData $data) Deprecated: use requests()->createAnonymous() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\UserResponse createOrUpdateUser(string $firstName, string $lastName, string $email, ?\AlexanderPoellmann\LaravelZendesk\Enums\UserRole $role = null, ?string $phone = null) Deprecated: use users()->createOrUpdate() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\UserResponse findUser(int $userId) Deprecated: use users()->find() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\UserResponse currentUser() Deprecated: use users()->me() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\UploadResponse uploadAttachment(string $filePath, string $mimeType, string $fileName) Deprecated: use uploads()->createAnonymous() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\UploadResponse uploadAnonymousAttachment(string $filePath, string $mimeType, string $fileName) Deprecated: use uploads()->createAnonymous() instead.
 * @method static \AlexanderPoellmann\LaravelZendesk\Data\UploadResponse uploadAuthenticatedAttachment(string $filePath, string $mimeType, string $fileName) Deprecated: use uploads()->create() instead.
 *
 * @see \AlexanderPoellmann\LaravelZendesk\Zendesk
 */
class Zendesk extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \AlexanderPoellmann\LaravelZendesk\Zendesk::class;
    }
}
