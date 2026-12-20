<?php

declare(strict_types=1);

namespace ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy;

use Doctrine\Laminas\Hydrator\Strategy\CollectionStrategyInterface;
use Laminas\Hydrator\Strategy\StrategyInterface;
use Override;

/**
 * Gives a Strategy the name of its field.  The Doctrine hydrator calls a
 * strategy with the value and the object only, and it cannot be extended to
 * pass the name, so each field's strategy is wrapped in one of these.
 *
 * @internal
 */
final class FieldNamed implements StrategyInterface
{
    public function __construct(
        private readonly Strategy $strategy,
        private readonly string $fieldName,
    ) {
    }

    /**
     * A strategy wrapped with its field's name.  A collection strategy stays
     * a CollectionStrategyInterface, which the Doctrine hydrator requires
     */
    public static function for(Strategy $strategy, string $fieldName): StrategyInterface
    {
        return $strategy instanceof CollectionStrategyInterface
            ? new CollectionFieldNamed($strategy, $fieldName)
            : new self($strategy, $fieldName);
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
}
