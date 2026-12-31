<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 403: the key may not make this call. With the code `missing_scope`, `body['scopes']` lists the scopes it takes. */
final class PermissionException extends ApiException {}
