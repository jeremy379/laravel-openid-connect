<?php

namespace OpenIDConnect\Exceptions;

use OpenIDConnect\Interfaces\IdentityEntityInterface;
use RuntimeException;

class IdentityEntityNotConfiguredException extends RuntimeException
{
    /**
     * @param string[] $candidates
     */
    public static function missing(array $candidates): self
    {
        return new self(sprintf(
            "No identity entity found. Create one of [%s] implementing %s, "
            . "or set your own repository in the \"openid.repositories.identity\" config.",
            implode(", ", $candidates),
            IdentityEntityInterface::class,
        ));
    }

    public static function invalid(string $className): self
    {
        return new self(sprintf(
            "The identity entity %s must implement %s.",
            $className,
            IdentityEntityInterface::class,
        ));
    }
}
