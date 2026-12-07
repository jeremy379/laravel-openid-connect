<?php

namespace OpenIDConnect\Tests\Unit;

use OpenIDConnect\Entities\IdentityEntity;
use OpenIDConnect\Entities\ScopeEntity;
use OpenIDConnect\Exceptions\IdentityEntityNotConfiguredException;
use OpenIDConnect\Repositories\IdentityRepository;
use OpenIDConnect\Tests\Fixtures\ApplicationIdentity;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class IdentityRepositoryTest extends TestCase
{
    public function test_it_throws_when_the_application_has_no_identity_entity()
    {
        $this->assertFalse(class_exists(\App\Entities\UserEntity::class));
        $this->assertFalse(class_exists(\App\Entities\IdentityEntity::class));

        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage('App\Entities\IdentityEntity');

        (new IdentityRepository())->getByIdentifier('1');
    }

    public function test_it_uses_the_given_entity_class()
    {
        $entity = (new IdentityRepository(IdentityEntity::class))->getByIdentifier('42');

        $this->assertInstanceOf(IdentityEntity::class, $entity);
        $this->assertSame('42', $entity->getIdentifier());
    }

    public function test_it_rejects_a_class_that_is_not_an_identity_entity()
    {
        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage(ScopeEntity::class);

        (new IdentityRepository(ScopeEntity::class))->getByIdentifier('1');
    }

    #[RunInSeparateProcess]
    public function test_it_resolves_the_entity_from_the_application()
    {
        eval('namespace App\Entities; class IdentityEntity extends \OpenIDConnect\Entities\IdentityEntity {}');

        $entity = (new IdentityRepository())->getByIdentifier('7');

        $this->assertInstanceOf(\App\Entities\IdentityEntity::class, $entity);
        $this->assertSame('7', $entity->getIdentifier());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_user_entity_takes_precedence_when_both_application_entities_exist(): void
    {
        class_alias(ApplicationIdentity::class, \App\Entities\UserEntity::class);
        class_alias(IdentityEntity::class, \App\Entities\IdentityEntity::class);

        $entity = (new IdentityRepository())->getByIdentifier('8');

        $this->assertInstanceOf(ApplicationIdentity::class, $entity);
        $this->assertSame('8', $entity->getIdentifier());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_invalid_preferred_entity_does_not_silently_fall_back(): void
    {
        class_alias(ScopeEntity::class, \App\Entities\UserEntity::class);
        class_alias(ApplicationIdentity::class, \App\Entities\IdentityEntity::class);
        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage('App\Entities\UserEntity');

        (new IdentityRepository())->getByIdentifier('8');
    }
}
