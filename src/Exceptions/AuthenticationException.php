<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

/**
 * Zendesk rejected the credentials (401) or denied access (403), or the token endpoint rejected the OAuth client.
 */
class AuthenticationException extends ApiException {}
