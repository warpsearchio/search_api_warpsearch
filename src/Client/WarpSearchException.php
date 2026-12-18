<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Client;

use Drupal\search_api\SearchApiException;

/**
 * A failed WarpSearch API call.
 *
 * Carries the HTTP status (0 when the request never got an answer), the error
 * code from the response and the request id, so logs can be matched with the
 * WarpSearch side.
 */
class WarpSearchException extends SearchApiException {

  public function __construct(
    string $message,
    protected int $status = 0,
    protected ?string $errorCode = NULL,
    protected ?string $requestId = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, $status, $previous);
  }

  /**
   * The HTTP status, or 0 when there was no response.
   */
  public function getStatus(): int {
    return $this->status;
  }

  /**
   * The error code or type of the response, if any.
   */
  public function getErrorCode(): ?string {
    return $this->errorCode;
  }

  /**
   * The WarpSearch request id, if the response had one.
   */
  public function getRequestId(): ?string {
    return $this->requestId;
  }

}
