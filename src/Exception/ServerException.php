<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 500 and up: the API couldn't answer now. Try again later, after `retryAfter` seconds where it's given. */
final class ServerException extends ApiException {}
