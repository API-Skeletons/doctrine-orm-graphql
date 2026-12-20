<?php

declare(strict_types=1);

namespace ApiSkeletonsTest\Doctrine\ORM\GraphQL\Unit\Hydrator\Strategy;

use ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy\AssociationDefault;
use ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy\CollectionFieldNamed;
use ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy\FieldNamed;
use ApiSkeletonsTest\Doctrine\ORM\GraphQL\Entity\Artist;
use ApiSkeletonsTest\Doctrine\ORM\GraphQL\Hydrator\Strategy\PrefixFieldName;
use ApiSkeletonsTest\Doctrine\ORM\GraphQL\TestCase;
use stdClass;

/**
 * A Strategy is wrapped with its field's name for the Doctrine hydrator
 */
class FieldNamedTest extends TestCase
{
    public function testExtractGivesTheFieldName(): void
    {
        $strategy = FieldNamed::for(new PrefixFieldName(), 'name');

        $this->assertInstanceOf(FieldNamed::class, $strategy);
        $this->assertSame('name:value', $strategy->extract('value'));
    }

    public function testHydrateIsPassedOn(): void
    {
        $strategy = FieldNamed::for(new PrefixFieldName(), 'name');

        $this->assertSame('value', $strategy->hydrate('value', []));
    }

    public function testACollectionStrategyStaysACollectionStrategy(): void
    {
        $associationDefault = new AssociationDefault();
        $strategy           = FieldNamed::for($associationDefault, 'performances');
        $value              = new stdClass();
        $object             = new stdClass();
        $classMetadata      = $this->getEntityManager()->getClassMetadata(Artist::class);

        $this->assertInstanceOf(CollectionFieldNamed::class, $strategy);
        $this->assertSame($value, $strategy->extract($value));

        $strategy->setCollectionName('performances');
        $strategy->setClassMetadata($classMetadata);
        $strategy->setObject($object);

        // Set on the wrapped strategy, and read through the wrapper
        $this->assertSame('performances', $associationDefault->getCollectionName());
        $this->assertSame('performances', $strategy->getCollectionName());
        $this->assertSame($classMetadata, $strategy->getClassMetadata());
        $this->assertSame($object, $strategy->getObject());
        $this->assertSame($object, $associationDefault->getObject());
    }

    public function testACollectionStrategyPassesHydrateOn(): void
    {
        $strategy = FieldNamed::for(new AssociationDefault(), 'performances');
        $value    = new stdClass();

        $this->assertSame($value, $strategy->hydrate($value, []));
    }
}
