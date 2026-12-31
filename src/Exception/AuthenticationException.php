<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 401: the key is missing, wrong or revoked. */
final class AuthenticationException extends ApiException {}
