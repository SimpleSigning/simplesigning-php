<?php

declare(strict_types=1);

namespace SimpleSigning;

/** Which file of a request. */
enum FileKind: string
{
    /** The signed form with the certificate of completion after it: your evidence of who signed, when and from where. */
    case Signed = 'signed';

    /** The signed form alone, to pass on to somebody who shouldn't get the signers' addresses and devices. */
    case Document = 'document';

    /** The certificate of completion alone. */
    case Certificate = 'certificate';

    /** The form as it was sent. */
    case Original = 'original';
}
