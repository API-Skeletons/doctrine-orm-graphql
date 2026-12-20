<?php

declare(strict_types=1);

namespace ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy;

use Doctrine\Laminas\Hydrator\Strategy\CollectionStrategyInterface;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Override;

/**
 * Gives a collection Strategy the name of its field, as FieldNamed does, and
 * passes what the Doctrine hydrator sets on a collection strategy to it
 *
 * @internal
 */
final class CollectionFieldNamed implements CollectionStrategyInterface
{
    public function __construct(
        private readonly Strategy&CollectionStrategyInterface $strategy,
        private readonly string $fieldName,
    ) {
    }

    #[Override]
    public function extract(mixed $value, object|null $object = null): mixed
    {
        return $this->strategy->extract($value, $object, $this->fieldName);
    }

    /** @param array<array-key, mixed>|null $data */
    #[Override]
    public function hydrate(mixed $value, array|null $data = null): mixed
    {
        return $this->strategy->hydrate($value, $data);
    }

    #[Override]
    public function setCollectionName(string $collectionName): void
    {
        $this->strategy->setCollectionName($collectionName);
    }

    #[Override]
    public function getCollectionName(): string
    {
        return $this->strategy->getCollectionName();
    }

    /**
     * @psalm-param ClassMetadata $classMetadata
     * @phpstan-param ClassMetadata<object> $classMetadata
     */
    #[Override]
    public function setClassMetadata(ClassMetadata $classMetadata): void
    {
        $this->strategy->setClassMetadata($classMetadata);
    }

    /**
     * @psalm-return ClassMetadata
     * @phpstan-return ClassMetadata<object>
     */
    #[Override]
    public function getClassMetadata(): ClassMetadata
    {
        return $this->strategy->getClassMetadata();
    }

    #[Override]
    public function setObject(object $object): void
    {
        $this->strategy->setObject($object);
    }

    #[Override]
    public function getObject(): object
    {
        return $this->strategy->getObject();
    }
}
