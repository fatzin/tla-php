<?php

// What Uri\Rfc3986\Uri and Uri\WhatWg\Url take, give and throw. The host has those two classes itself.

namespace Uri {
class UriException extends \Exception {}
class UriError extends \Error {}
class InvalidUriException extends UriException {}
enum UriComparisonMode { case IncludeFragment; case ExcludeFragment; }
}

namespace Uri\WhatWg {
class InvalidUrlException extends \Uri\InvalidUriException
{
    public readonly array $errors;

    public function __construct(string $message = '', array $errors = [], int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        if (!array_is_list($errors) || array_any($errors, static fn ($error) => !$error instanceof UrlValidationError)) {
            throw new \ValueError('Uri\WhatWg\InvalidUrlException::__construct(): Argument #2 ($errors) must be a list of Uri\WhatWg\UrlValidationError');
        }
        $this->errors = $errors;
    }
}
enum UrlValidationErrorType
{
    case DomainToAscii;
    case DomainToUnicode;
    case DomainInvalidCodePoint;
    case HostInvalidCodePoint;
    case Ipv4EmptyPart;
    case Ipv4TooManyParts;
    case Ipv4NonNumericPart;
    case Ipv4NonDecimalPart;
    case Ipv4OutOfRangePart;
    case Ipv6Unclosed;
    case Ipv6InvalidCompression;
    case Ipv6TooManyPieces;
    case Ipv6MultipleCompression;
    case Ipv6InvalidCodePoint;
    case Ipv6TooFewPieces;
    case Ipv4InIpv6TooManyPieces;
    case Ipv4InIpv6InvalidCodePoint;
    case Ipv4InIpv6OutOfRangePart;
    case Ipv4InIpv6TooFewParts;
    case InvalidUrlUnit;
    case SpecialSchemeMissingFollowingSolidus;
    case MissingSchemeNonRelativeUrl;
    case InvalidReverseSoldius;
    case InvalidCredentials;
    case HostMissing;
    case PortOutOfRange;
    case PortInvalid;
    case FileInvalidWindowsDriveLetter;
    case FileInvalidWindowsDriveLetterHost;
}
final readonly class UrlValidationError
{
    public string $context;
    public UrlValidationErrorType $type;
    public bool $failure;

    public function __construct(string $context, UrlValidationErrorType $type, bool $failure)
    {
        $this->context = $context;
        $this->type = $type;
        $this->failure = $failure;
    }
}
}
