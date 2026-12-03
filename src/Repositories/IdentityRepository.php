<?php

namespace OpenIDConnect\Repositories;

use OpenIDConnect\Exceptions\IdentityEntityNotConfiguredException;
use OpenIDConnect\Interfaces\IdentityEntityInterface;
use OpenIDConnect\Interfaces\IdentityRepositoryInterface;

class IdentityRepository implements IdentityRepositoryInterface
{
    /**
     * Entity classes looked up in the application, in order of preference.
     */
    private const APPLICATION_ENTITIES = [
        \App\Entities\UserEntity::class,
        \App\Entities\IdentityEntity::class,
    ];

    /**
     * @param class-string<IdentityEntityInterface>|null $entityClass
     * Entity to instantiate. When null, the entity is resolved from the application (see APPLICATION_ENTITIES).
     */
    public function __construct(
        private ?string $entityClass = null,
    ) {
    }

    public function getByIdentifier(string $identifier): IdentityEntityInterface
    {
        $className = $this->resolveEntityClass();

        $identityEntity = new $className();
        $identityEntity->setIdentifier($identifier);
        return $identityEntity;
    }

    /**
     * @return class-string<IdentityEntityInterface>
     * @throws IdentityEntityNotConfiguredException
     */
    private function resolveEntityClass(): string
    {
        $className = $this->entityClass;

        if ($className === null) {
            foreach (self::APPLICATION_ENTITIES as $candidate) {
                if (class_exists($candidate)) {
                    $className = $candidate;
                    break;
                }
            }
        }

        /**
         * There is deliberately no fallback to \OpenIDConnect\Entities\IdentityEntity: it returns the same
         * hard-coded example claims for every user, which must never end up in a real ID token.
         */
        if ($className === null) {
            throw IdentityEntityNotConfiguredException::missing(self::APPLICATION_ENTITIES);
        }

        if (!is_subclass_of($className, IdentityEntityInterface::class)) {
            throw IdentityEntityNotConfiguredException::invalid($className);
        }

        return $className;
    }
}
