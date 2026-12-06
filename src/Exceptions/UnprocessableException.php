<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

/**
 * Zendesk rejected the request as invalid (400 or 422), such as a RecordInvalid error; see details().
 */
class UnprocessableException extends ApiException {}
