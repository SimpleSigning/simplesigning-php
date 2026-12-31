<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 429: too many calls. Wait `retryAfter` seconds. */
final class RateLimitException extends ApiException {}
