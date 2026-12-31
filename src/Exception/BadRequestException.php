<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 400: the body wasn't JSON the API could read. */
final class BadRequestException extends ApiException {}
