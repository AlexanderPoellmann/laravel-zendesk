<?php

namespace AlexanderPoellmann\LaravelZendesk\Exceptions;

use Throwable;

/**
 * No response arrived: the host could not be resolved or reached, the connection broke, or it timed out.
 */
class ConnectionException extends ZendeskException
{
    /** cURL errors that end a request before it is sent: couldn't resolve host, couldn't connect. */
    private const array NOT_SENT_CURL_ERRORS = [6, 7];

    protected ?int $curlError = null;

    /**
     * @param  string  $transportMessage  The cURL or transport message, already sanitised.
     * @param  int|null  $curlError  The cURL error number from the Guzzle handler context, if known.
     * @param  string|null  $requestBody  The request body as printed, within ErrorMapper's limits; null for none.
     */
    public static function fromTransportFailure(
        string $operation,
        string $method,
        string $url,
        string $transportMessage,
        ?int $curlError,
        ?string $requestBody = null,
        ?Throwable $previous = null,
    ): static {
        $message = sprintf('Zendesk operation [%s] failed: %s %s got no response: %s', $operation, strtoupper($method), $url, $transportMessage);

        if ($requestBody !== null) {
            $message .= ' Request body: '.$requestBody;
        }

        $exception = new static($message, 0, $previous);
        $exception->forRequest($operation, $method, $url);
        $exception->curlError = $curlError;

        return $exception;
    }

    /**
     * Whether Zendesk may have received and processed the request.
     *
     * False only when the request was certainly not sent: cURL error 6 (couldn't resolve host)
     * or 7 (couldn't connect). A timeout (28) and every other failure may have reached Zendesk,
     * so check before resending a write.
     */
    public function outcomeUnknown(): bool
    {
        return ! in_array($this->curlError, self::NOT_SENT_CURL_ERRORS, true);
    }
}
