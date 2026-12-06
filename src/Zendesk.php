<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Actions\CreateAnonymousRequest;
use AlexanderPoellmann\LaravelZendesk\Actions\CreateOrUpdateUser;
use AlexanderPoellmann\LaravelZendesk\Actions\CreateTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\DeleteTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindCurrentUser;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicketComment;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicketRecipients;
use AlexanderPoellmann\LaravelZendesk\Actions\FindUser;
use AlexanderPoellmann\LaravelZendesk\Actions\ListTickets;
use AlexanderPoellmann\LaravelZendesk\Actions\UpdateTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\UploadAttachment;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequestData;
use AlexanderPoellmann\LaravelZendesk\Data\AnonymousRequesterData;
use AlexanderPoellmann\LaravelZendesk\Data\AttachmentData;
use AlexanderPoellmann\LaravelZendesk\Data\RequestResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketData;
use AlexanderPoellmann\LaravelZendesk\Data\TicketListResponse;
use AlexanderPoellmann\LaravelZendesk\Data\TicketResponse;
use AlexanderPoellmann\LaravelZendesk\Data\UploadResponse;
use AlexanderPoellmann\LaravelZendesk\Data\UserData;
use AlexanderPoellmann\LaravelZendesk\Data\UserResponse;
use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use Closure;
use Illuminate\Http\Client\PendingRequest;

class Zendesk
{
    public function __construct(
        private RequestRunner $runner,
        private ZendeskConnection $connection,
        private CreateAnonymousRequest $createAnonymousRequestAction,
        private CreateOrUpdateUser $createOrUpdateUserAction,
        private CreateTicket $createTicketAction,
        private UploadAttachment $uploadAttachmentAction,
        private FindTicket $findTicketAction,
        private ListTickets $listTicketsAction,
        private UpdateTicket $updateTicketAction,
        private DeleteTicket $deleteTicketAction,
        private FindTicketRecipients $findTicketRecipientsAction,
        private FindTicketComment $findTicketCommentAction,
        private FindUser $findUserAction,
        private FindCurrentUser $findCurrentUserAction,
    ) {}

    /**
     * An authenticated request for an endpoint this package does not cover: a raw escape hatch.
     *
     * The base URL is {scheme}://{subdomain}.{hostname}[:{port}]/api/v2/, so pass paths such as
     * "tickets/42/tags.json". The request carries the configured credentials (with
     * client_credentials, getting it may fetch an access token) and follows no redirects.
     * The package adds nothing else: no retries, no token refresh after a 401 and no exception
     * mapping, so check the response yourself, for example with ->throw().
     */
    public function http(): PendingRequest
    {
        return $this->connection->authenticated();
    }

    /**
     * The same raw escape hatch as http(), without credentials.
     *
     * The base URL is {scheme}://{subdomain}.{hostname}[:{port}]/api/v2/; no redirects are followed, and
     * the package adds no retries and no exception mapping.
     */
    public function anonymousHttp(): PendingRequest
    {
        return $this->connection->anonymous();
    }

    /**
     * Create a user, or update the user Zendesk finds by this email address.
     *
     * The role is sent only when given, so an existing user's role is never
     * changed by accident. Zendesk creates a new user as an end user when no
     * role is sent.
     */
    public function createOrUpdateUser(
        string $firstName,
        string $lastName,
        string $email,
        ?UserRoles $role = null,
        ?string $phone = null,
    ): UserResponse {
        return $this->createOrUpdateUserAction->execute(new UserData(
            firstName: $firstName,
            lastName: $lastName,
            email: $email,
            phone: $phone,
            role: $role,
        ));
    }

    /**
     * Upload an attachment without authentication.
     *
     * This is intentionally the default for backwards compatibility and for
     * contact-form flows. Use uploadAuthenticatedAttachment() in backends that
     * require agent authentication for uploads.
     */
    public function uploadAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        return $this->uploadAttachmentAction->execute(new AttachmentData(
            filePath: $filePath,
            mimeType: $mimeType,
            fileName: $fileName,
        ));
    }

    public function uploadAnonymousAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        return $this->uploadAttachment($filePath, $mimeType, $fileName);
    }

    public function uploadAuthenticatedAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        return $this->uploadAttachmentAction->execute(new AttachmentData(
            filePath: $filePath,
            mimeType: $mimeType,
            fileName: $fileName,
        ), authenticated: true);
    }

    /**
     * @param  array<int, string>  $uploads
     * @param  array<string, mixed>  $additionalAttributes
     */
    public function createTicket(
        string $subject,
        string $body,
        Priorities $priority = Priorities::Normal,
        array $uploads = [],
        array $additionalAttributes = [],
    ): TicketResponse {
        return $this->createTicketAction->execute(new TicketData(
            subject: $subject,
            body: $body,
            priority: $priority,
            uploads: $uploads,
            additionalAttributes: $additionalAttributes,
        ));
    }

    public function createTicketFromData(TicketData $data): TicketResponse
    {
        return $this->createTicketAction->execute($data);
    }

    /**
     * @param  array<int, string>  $uploads
     * @param  array<int, array{id: int, value: mixed}>  $customFields
     * @param  array<string, mixed>  $additionalAttributes
     */
    public function createAnonymousRequest(
        string $firstName,
        string $lastName,
        string $email,
        string $recipientEmailAddress,
        string $subject,
        string $body,
        Priorities $priority = Priorities::Normal,
        array $uploads = [],
        ?string $locale = null,
        array $customFields = [],
        ?int $ticketFormId = null,
        ?string $type = null,
        array $additionalAttributes = [],
    ): RequestResponse {
        return $this->createAnonymousRequestAction->execute(new AnonymousRequestData(
            requester: new AnonymousRequesterData(
                firstName: $firstName,
                lastName: $lastName,
                email: $email,
                locale: $locale,
            ),
            recipientEmailAddress: $recipientEmailAddress,
            subject: $subject,
            body: $body,
            priority: $priority,
            uploads: $uploads,
            customFields: $customFields,
            ticketFormId: $ticketFormId,
            type: $type,
            additionalAttributes: $additionalAttributes,
        ));
    }

    public function createAnonymousRequestFromData(AnonymousRequestData $data): RequestResponse
    {
        return $this->createAnonymousRequestAction->execute($data);
    }

    /** @param  array<string, mixed>  $query */
    public function findTicket(int $ticketId, array $query = []): TicketResponse
    {
        return $this->findTicketAction->execute($ticketId, $query);
    }

    /** @param  array<string, mixed>  $query */
    public function listTickets(array $query = []): TicketListResponse
    {
        return $this->listTicketsAction->execute($query);
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateTicket(int $ticketId, array $attributes): TicketResponse
    {
        return $this->updateTicketAction->execute($ticketId, $attributes);
    }

    public function deleteTicket(int $ticketId): void
    {
        $this->deleteTicketAction->execute($ticketId);
    }

    /** Operations on one ticket; creating the object sends no request. */
    public function ticket(int $ticketId): ZendeskTicket
    {
        return new ZendeskTicket(
            id: $ticketId,
            findTicketAction: $this->findTicketAction,
            updateTicketAction: $this->updateTicketAction,
            deleteTicketAction: $this->deleteTicketAction,
            findTicketRecipientsAction: $this->findTicketRecipientsAction,
            findTicketCommentAction: $this->findTicketCommentAction,
        );
    }

    public function findUser(int $userId): UserResponse
    {
        return $this->findUserAction->execute($userId);
    }

    /** The user the authenticated client acts as. */
    public function currentUser(): UserResponse
    {
        return $this->findCurrentUserAction->execute();
    }

    /**
     * Run the callback with automatic read retries switched off.
     *
     * Only reads (GET and HEAD) are ever retried: after a connection failure, a 408 or 429
     * response or a 5xx response, at most three attempts in all. Every other request, such as
     * a create, update, delete, upload or anonymous request, is sent once whether or not this
     * method is used, so it only changes how reads behave. Use it when a read must fail on the
     * first error instead of being resent.
     *
     * The callback receives this instance. Retries stay off for every operation of this
     * instance until the callback returns or throws, also in nested calls, so wait for any
     * asynchronous work inside the callback. A rejected token is still refreshed once after a 401.
     *
     * @template TResult
     *
     * @param  Closure(self): TResult  $callback
     * @return TResult
     */
    public function withoutRetries(Closure $callback): mixed
    {
        return $this->runner->withoutRetries(fn (): mixed => $callback($this));
    }
}
