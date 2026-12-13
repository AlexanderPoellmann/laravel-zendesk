<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Actions\AddTicketComment;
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
use AlexanderPoellmann\LaravelZendesk\Actions\SearchTickets;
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
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;
use AlexanderPoellmann\LaravelZendesk\Exceptions\ConnectionException;
use AlexanderPoellmann\LaravelZendesk\Http\RequestRunner;
use AlexanderPoellmann\LaravelZendesk\Http\ZendeskConnection;
use AlexanderPoellmann\LaravelZendesk\Resources\Requests;
use AlexanderPoellmann\LaravelZendesk\Resources\Tickets;
use AlexanderPoellmann\LaravelZendesk\Resources\Uploads;
use AlexanderPoellmann\LaravelZendesk\Resources\Users;
use AlexanderPoellmann\LaravelZendesk\Support\Deprecations;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;

/**
 * The package's entry point: `zendesk()`, the `Zendesk` facade or an injected instance.
 *
 * The container binds it as scoped, so Octane and queue workers get one instance per request
 * or job. The resource objects it returns hold nothing but the actions they delegate to.
 */
class Zendesk
{
    /**
     * @internal Resolve the instance from the container (`zendesk()`, the facade or injection):
     *           the parameters change whenever an operation is added.
     */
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
        private AddTicketComment $addTicketCommentAction,
        private SearchTickets $searchTicketsAction,
    ) {}

    /**
     * An authenticated request for an endpoint this package does not cover: a raw escape hatch.
     *
     * The base URL is {scheme}://{subdomain}.{hostname}[:{port}]/api/v2/, so pass paths such as
     * "tickets/42/tags.json". The request carries the configured credentials (with
     * client_credentials, getting it may fetch an access token) and follows no redirects.
     * The package adds nothing else: no retries, no token refresh after a 401 and no exception
     * mapping, so check the response yourself, for example with ->throw().
     *
     * Inside withTimeout(), the request gets the time left when it is built as its timeout, so
     * build it right before you send it.
     *
     * @throws ConnectionException Inside withTimeout() with less than 0.1 seconds left.
     */
    public function http(): PendingRequest
    {
        return $this->withinDeadline($this->connection->authenticated());
    }

    /**
     * The same raw escape hatch as http(), without credentials.
     *
     * The base URL is {scheme}://{subdomain}.{hostname}[:{port}]/api/v2/; no redirects are followed, and
     * the package adds no retries and no exception mapping. Inside withTimeout() it works like http().
     *
     * @throws ConnectionException Inside withTimeout() with less than 0.1 seconds left.
     */
    public function anonymousHttp(): PendingRequest
    {
        return $this->withinDeadline($this->connection->anonymous());
    }

    /** Authenticated ticket operations: create, find, list, search, update, add a comment and delete. */
    public function tickets(): Tickets
    {
        return new Tickets(
            createTicketAction: $this->createTicketAction,
            findTicketAction: $this->findTicketAction,
            listTicketsAction: $this->listTicketsAction,
            updateTicketAction: $this->updateTicketAction,
            deleteTicketAction: $this->deleteTicketAction,
            addTicketCommentAction: $this->addTicketCommentAction,
            searchTicketsAction: $this->searchTicketsAction,
        );
    }

    /** Authenticated user operations: create or update, find and the current user. */
    public function users(): Users
    {
        return new Users(
            createOrUpdateUserAction: $this->createOrUpdateUserAction,
            findUserAction: $this->findUserAction,
            findCurrentUserAction: $this->findCurrentUserAction,
        );
    }

    /** End-user requests, such as an anonymous request from a contact form. */
    public function requests(): Requests
    {
        return new Requests(createAnonymousRequestAction: $this->createAnonymousRequestAction);
    }

    /** Attachment uploads, with or without credentials. */
    public function uploads(): Uploads
    {
        return new Uploads(uploadAttachmentAction: $this->uploadAttachmentAction);
    }

    /**
     * Operations on one ticket; creating the object sends no request.
     *
     * @throws InvalidArgumentException for an ID below 1.
     */
    public function ticket(int $ticketId): ZendeskTicket
    {
        return new ZendeskTicket(
            id: $ticketId,
            findTicketAction: $this->findTicketAction,
            updateTicketAction: $this->updateTicketAction,
            deleteTicketAction: $this->deleteTicketAction,
            findTicketRecipientsAction: $this->findTicketRecipientsAction,
            findTicketCommentAction: $this->findTicketCommentAction,
            addTicketCommentAction: $this->addTicketCommentAction,
        );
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

    /**
     * Run the callback with one time limit for all its Zendesk requests together.
     *
     * Every request of this instance ends within $seconds of this call: API requests, the OAuth
     * token request, retries and their waits, the resend after a 401, and several calls in a row.
     * Each request gets the time left as its timeout, which may be longer than the configured
     * `timeout`. A retry starts only with at least 1 second left, any other request with at least
     * 0.1 seconds. With less, it is not sent and throws a ConnectionException whose
     * outcomeUnknown() is false.
     *
     * The callback receives this instance. In nested calls the earlier deadline counts. It can be
     * combined with withoutRetries() in either order.
     *
     * Not covered: requests a custom TokenProvider sends itself, and a request from http() or
     * anonymousHttp() that is sent after the callback ended: it keeps the timeout it was built with.
     *
     * @template TResult
     *
     * @param  float  $seconds  At least 0.1.
     * @param  Closure(self): TResult  $callback
     * @return TResult
     *
     * @throws InvalidArgumentException for $seconds below 0.1, INF or NAN.
     */
    public function withTimeout(float $seconds, Closure $callback): mixed
    {
        return $this->connection->withTimeout($seconds, fn (): mixed => $callback($this));
    }

    /**
     * @param  array<int, string>  $uploads
     * @param  array<string, mixed>  $additionalAttributes
     *
     * @deprecated Use tickets()->create() with a TicketData instead.
     */
    public function createTicket(
        string $subject,
        string $body,
        ?Priority $priority = null,
        array $uploads = [],
        array $additionalAttributes = [],
    ): TicketResponse {
        $this->deprecated(__FUNCTION__, 'tickets()->create()');

        return $this->tickets()->create(new TicketData(
            subject: $subject,
            body: $body,
            priority: $priority,
            uploads: $uploads,
            additionalAttributes: $additionalAttributes,
        ));
    }

    /** @deprecated Use tickets()->create() instead. */
    public function createTicketFromData(TicketData $data): TicketResponse
    {
        $this->deprecated(__FUNCTION__, 'tickets()->create()');

        return $this->tickets()->create($data);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @deprecated Use tickets()->find() instead.
     */
    public function findTicket(int $ticketId, array $query = []): TicketResponse
    {
        $this->deprecated(__FUNCTION__, 'tickets()->find()');

        return $this->tickets()->find($ticketId, $query);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @deprecated Use tickets()->list() instead.
     */
    public function listTickets(array $query = []): TicketListResponse
    {
        $this->deprecated(__FUNCTION__, 'tickets()->list()');

        return $this->tickets()->list($query);
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @deprecated Use tickets()->update() instead.
     */
    public function updateTicket(int $ticketId, array $attributes): TicketResponse
    {
        $this->deprecated(__FUNCTION__, 'tickets()->update()');

        return $this->tickets()->update($ticketId, $attributes);
    }

    /** @deprecated Use tickets()->delete() instead. */
    public function deleteTicket(int $ticketId): void
    {
        $this->deprecated(__FUNCTION__, 'tickets()->delete()');

        $this->tickets()->delete($ticketId);
    }

    /**
     * A null recipient is left out of the request.
     *
     * @param  array<int, string>  $uploads
     * @param  array<int, array{id: int, value: mixed}>  $customFields
     * @param  array<string, mixed>  $additionalAttributes
     *
     * @deprecated Use requests()->createAnonymous() with an AnonymousRequestData instead.
     */
    public function createAnonymousRequest(
        string $firstName,
        string $lastName,
        string $email,
        ?string $recipientEmailAddress,
        string $subject,
        string $body,
        ?Priority $priority = null,
        array $uploads = [],
        ?string $locale = null,
        array $customFields = [],
        ?int $ticketFormId = null,
        ?string $type = null,
        array $additionalAttributes = [],
    ): RequestResponse {
        $this->deprecated(__FUNCTION__, 'requests()->createAnonymous()');

        return $this->requests()->createAnonymous(new AnonymousRequestData(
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

    /** @deprecated Use requests()->createAnonymous() instead. */
    public function createAnonymousRequestFromData(AnonymousRequestData $data): RequestResponse
    {
        $this->deprecated(__FUNCTION__, 'requests()->createAnonymous()');

        return $this->requests()->createAnonymous($data);
    }

    /** @deprecated Use users()->createOrUpdate() with a UserData instead. */
    public function createOrUpdateUser(
        string $firstName,
        string $lastName,
        string $email,
        ?UserRole $role = null,
        ?string $phone = null,
    ): UserResponse {
        $this->deprecated(__FUNCTION__, 'users()->createOrUpdate()');

        return $this->users()->createOrUpdate(new UserData(
            firstName: $firstName,
            lastName: $lastName,
            email: $email,
            phone: $phone,
            role: $role,
        ));
    }

    /** @deprecated Use users()->find() instead. */
    public function findUser(int $userId): UserResponse
    {
        $this->deprecated(__FUNCTION__, 'users()->find()');

        return $this->users()->find($userId);
    }

    /** @deprecated Use users()->me() instead. */
    public function currentUser(): UserResponse
    {
        $this->deprecated(__FUNCTION__, 'users()->me()');

        return $this->users()->me();
    }

    /** @deprecated Use uploads()->createAnonymous() with an AttachmentData instead. */
    public function uploadAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        $this->deprecated(__FUNCTION__, 'uploads()->createAnonymous()');

        return $this->uploads()->createAnonymous(new AttachmentData($filePath, $mimeType, $fileName));
    }

    /** @deprecated Use uploads()->createAnonymous() with an AttachmentData instead. */
    public function uploadAnonymousAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        $this->deprecated(__FUNCTION__, 'uploads()->createAnonymous()');

        return $this->uploads()->createAnonymous(new AttachmentData($filePath, $mimeType, $fileName));
    }

    /** @deprecated Use uploads()->create() with an AttachmentData instead. */
    public function uploadAuthenticatedAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        $this->deprecated(__FUNCTION__, 'uploads()->create()');

        return $this->uploads()->create(new AttachmentData($filePath, $mimeType, $fileName));
    }

    /** A raw request, limited to the time left inside withTimeout(). */
    private function withinDeadline(#[\SensitiveParameter] PendingRequest $request): PendingRequest
    {
        $deadline = $this->connection->deadline();

        if ($deadline === null) {
            return $request;
        }

        $deadline->assertTimeLeft('raw request', null, $this->connection->apiUrl(''));

        return $deadline->limit($request);
    }

    /** One E_USER_DEPRECATED per process for each deprecated method. */
    private function deprecated(string $method, string $replacement): void
    {
        Deprecations::triggerOnce(
            self::class.'::'.$method,
            sprintf('%s::%s() is deprecated and will be removed in 1.0; use %s instead.', self::class, $method, $replacement),
        );
    }
}
