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
use AlexanderPoellmann\LaravelZendesk\Contracts\ControlsRetries;
use AlexanderPoellmann\LaravelZendesk\Contracts\ZendeskClientFactory;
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
use AlexanderPoellmann\LaravelZendesk\Exceptions\ZendeskException;
use Closure;
use Zendesk\API\HttpClient;

/** @mixin HttpClient */
class Zendesk
{
    private bool $authenticateNextClientCall = false;

    public function __construct(
        private ZendeskClientFactory $clients,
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
     * Mark the next proxied raw-client call as authenticated.
     *
     * This preserves the existing `zendesk()->authenticate()->tickets()` API
     * without leaking authentication into later anonymous operations. The
     * next call on this instance uses up the mark, whatever it is: a package
     * method such as `ticket()` or `createTicket()` discards it, so it never
     * reaches a later raw-client call.
     */
    public function authenticate(): self
    {
        $this->authenticateNextClientCall = true;

        return $this;
    }

    public function anonymousClient(): HttpClient
    {
        $this->forgetAuthentication();

        return $this->clients->anonymous();
    }

    public function authenticatedClient(): HttpClient
    {
        $this->forgetAuthentication();

        return $this->clients->authenticated();
    }

    public function __call(string $method, array $arguments): mixed
    {
        $authenticated = $this->authenticateNextClientCall;
        $this->authenticateNextClientCall = false;

        $client = $authenticated
            ? $this->clients->authenticated()
            : $this->clients->anonymous();

        if (! method_exists($client, $method) && ! array_key_exists($method, HttpClient::getValidSubResources())) {
            throw ZendeskException::badMethod($method);
        }

        return $client->{$method}(...$arguments);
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
        $this->forgetAuthentication();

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
        $this->forgetAuthentication();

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
        $this->forgetAuthentication();

        return $this->uploadAttachment($filePath, $mimeType, $fileName);
    }

    public function uploadAuthenticatedAttachment(
        string $filePath,
        string $mimeType,
        string $fileName,
    ): UploadResponse {
        $this->forgetAuthentication();

        return $this->uploadAttachmentAction->execute(new AttachmentData(
            filePath: $filePath,
            mimeType: $mimeType,
            fileName: $fileName,
        ), authenticated: true);
    }

    /** @param  array<string, mixed>  $additionalAttributes */
    public function createTicket(
        string $subject,
        string $body,
        Priorities $priority = Priorities::Normal,
        array $uploads = [],
        array $additionalAttributes = [],
    ): TicketResponse {
        $this->forgetAuthentication();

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
        $this->forgetAuthentication();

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
        $this->forgetAuthentication();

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
        $this->forgetAuthentication();

        return $this->createAnonymousRequestAction->execute($data);
    }

    /** @param  array<string, mixed>  $query */
    public function findTicket(int $ticketId, array $query = []): TicketResponse
    {
        $this->forgetAuthentication();

        return $this->findTicketAction->execute($ticketId, $query);
    }

    /** @param  array<string, mixed>  $query */
    public function listTickets(array $query = []): TicketListResponse
    {
        $this->forgetAuthentication();

        return $this->listTicketsAction->execute($query);
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateTicket(int $ticketId, array $attributes): TicketResponse
    {
        $this->forgetAuthentication();

        return $this->updateTicketAction->execute($ticketId, $attributes);
    }

    public function deleteTicket(int $ticketId): void
    {
        $this->forgetAuthentication();

        $this->deleteTicketAction->execute($ticketId);
    }

    /** Operations on one ticket; creating the object sends no request. */
    public function ticket(int $ticketId): ZendeskTicket
    {
        $this->forgetAuthentication();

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
        $this->forgetAuthentication();

        return $this->findUserAction->execute($userId);
    }

    /** The user the authenticated client acts as. */
    public function currentUser(): UserResponse
    {
        $this->forgetAuthentication();

        return $this->findCurrentUserAction->execute();
    }

    /**
     * Run the callback with the clients' automatic retries switched off.
     *
     * The retry middleware resends only GET and HEAD requests, after a
     * connection error (including a response timeout) or a 408, 419 or 504
     * response, at most twice. Every other request, such as a create, update,
     * delete, upload or anonymous request, is sent once whether or not this
     * method is used, so it only changes how reads behave. Use it when a read
     * must fail on the first error instead of being resent.
     *
     * The callback receives this instance: make the calls through it, because
     * retries are switched off only for its clients. They stay off for both
     * clients until the callback returns or throws, so wait for any
     * asynchronous request inside the callback. A replacement client factory
     * must implement ControlsRetries to support this.
     *
     * @template TResult
     *
     * @param  Closure(self): TResult  $callback
     * @return TResult
     */
    public function withoutRetries(Closure $callback): mixed
    {
        $this->forgetAuthentication();

        if (! $this->clients instanceof ControlsRetries) {
            throw ZendeskException::retriesCannotBeDisabled($this->clients::class);
        }

        return $this->clients->withoutRetries(fn (): mixed => $callback($this));
    }

    /**
     * Discard an unused `authenticate()` mark.
     *
     * Every public method except the raw-client proxy calls this first, so a
     * mark that a package method did not use cannot reach a later raw-client
     * call and send it with the agent's credentials.
     */
    private function forgetAuthentication(): void
    {
        $this->authenticateNextClientCall = false;
    }
}
