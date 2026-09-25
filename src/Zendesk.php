<?php

namespace AlexanderPoellmann\LaravelZendesk;

use AlexanderPoellmann\LaravelZendesk\Actions\CreateAnonymousRequest;
use AlexanderPoellmann\LaravelZendesk\Actions\CreateOrUpdateUser;
use AlexanderPoellmann\LaravelZendesk\Actions\CreateTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\DeleteTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\FindTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\ListTickets;
use AlexanderPoellmann\LaravelZendesk\Actions\UpdateTicket;
use AlexanderPoellmann\LaravelZendesk\Actions\UploadAttachment;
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
    ) {}

    /**
     * Mark the next proxied raw-client call as authenticated.
     *
     * This preserves the existing `zendesk()->authenticate()->tickets()` API
     * without leaking authentication into later anonymous operations.
     */
    public function authenticate(): self
    {
        $this->authenticateNextClientCall = true;

        return $this;
    }

    public function anonymousClient(): HttpClient
    {
        return $this->clients->anonymous();
    }

    public function authenticatedClient(): HttpClient
    {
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

    public function createOrUpdateUser(
        string $firstName,
        string $lastName,
        string $email,
        UserRoles $role = UserRoles::EndUser,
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

    /** @param  array<string, mixed>  $additionalAttributes */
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
}
