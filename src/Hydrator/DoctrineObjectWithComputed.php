<?php

declare(strict_types=1);

namespace ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator;

use ApiSkeletons\Doctrine\ORM\GraphQL\Exception\Hydrator as HydratorException;
use ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy\FieldNamed;
use ApiSkeletons\Doctrine\ORM\GraphQL\Hydrator\Strategy\Strategy;
use ApiSkeletons\Doctrine\ORM\GraphQL\Trait\FindPropertyInHierarchy;
use Closure;
use Doctrine\Common\Collections\Collection;
use Doctrine\Inflector\Inflector;
use Doctrine\Inflector\InflectorFactory;
use Doctrine\Laminas\Hydrator\DoctrineObject;
use Doctrine\Persistence\ObjectManager;
use Laminas\Hydrator\Filter\FilterInterface;
use Laminas\Hydrator\Filter\FilterProviderInterface;
use Laminas\Hydrator\HydratorInterface;
use Laminas\Hydrator\NamingStrategy\NamingStrategyInterface;
use Laminas\Hydrator\Strategy\StrategyInterface;
use LogicException;
use Override;

use function array_key_exists;
use function array_keys;
use function explode;
use function get_class_methods;
use function in_array;
use function method_exists;

/**
 * Wraps a DoctrineObject hydrator to support computed fields
 *
 * Computed fields are extracted by calling entity methods.  extract()
 * merges them with the regular fields; the FieldResolver extracts the regular
 * fields and computes a computed field only when it is queried.
 *
 * DoctrineObject is final from doctrine-laminas-hydrator 4, so it is wrapped
 * rather than extended.  Each Strategy is given its field's name through
 * FieldNamed.  By value, a getter the entity has only through __call is
 * called after the Doctrine hydrator extracts.  By reference, properties are
 * read here, as the Doctrine hydrator cannot read a private property declared
 * on a parent class.
 */
final class DoctrineObjectWithComputed implements HydratorInterface
{
    use FindPropertyInHierarchy;

    private readonly DoctrineObject $hydrator;

    private readonly Inflector $inflector;

    /**
     * The strategies as they were added, by field
     *
     * @var array<string, StrategyInterface>
     */
    private array $strategies = [];

    /**
     * Map of computed field names to extraction callables
     *
     * @var array<string, callable(object, array<array-key, mixed>): mixed>
     */
    private array $computedFields = [];

    /**
     * The names of the computed fields which have arguments
     *
     * @var array<string, true>
     */
    private array $computedFieldsWithArguments = [];

    /**
     * The batch extractors of the batched computed fields, by name
     *
     * @var array<string, Closure(Collection<int|string, object>, array<array-key, mixed>): mixed>
     */
    private array $batchExtractors = [];

    public function __construct(
        private readonly ObjectManager $objectManager,
        private readonly bool $byValue = true,
    ) {
        $this->hydrator  = new DoctrineObject($objectManager, $byValue);
        $this->inflector = InflectorFactory::create()->build();
    }

    /**
     * Add a strategy for a field.  A Strategy is given the field's name.
     */
    public function addStrategy(string $name, StrategyInterface $strategy): void
    {
        $this->strategies[$name] = $strategy;

        $this->hydrator->addStrategy(
            $name,
            $strategy instanceof Strategy ? FieldNamed::for($strategy, $name) : $strategy,
        );
    }

    public function hasStrategy(string $name): bool
    {
        return isset($this->strategies[$name]);
    }

    /** The strategy of a field, as it was added */
    public function getStrategy(string $name): StrategyInterface
    {
        if (! isset($this->strategies[$name])) {
            throw new HydratorException('No strategy is added for field ' . $name . '.');
        }

        return $this->strategies[$name];
    }

    /** @param (callable(string, ?object): bool)|FilterInterface $filter */
    public function addFilter(string $name, callable|FilterInterface $filter): void
    {
        $this->hydrator->addFilter($name, $filter);
    }

    public function setNamingStrategy(NamingStrategyInterface $strategy): void
    {
        $this->hydrator->setNamingStrategy($strategy);
    }

    /**
     * Extract a value through its field's strategy.  A Strategy is given
     * the field's name, which is the Doctrine field name, not a GraphQL alias.
     * Strategies which implement only the Laminas StrategyInterface are
     * called without it.
     *
     * This is applied to the values this class reads itself.  The Doctrine
     * hydrator applies the same strategies, through FieldNamed, to the values
     * it reads.
     */
    public function extractValue(string $name, mixed $value, object|null $object = null): mixed
    {
        $strategy = $this->strategies[$name] ?? null;

        if ($strategy === null) {
            return $value;
        }

        if ($strategy instanceof Strategy) {
            return $strategy->extract($value, $object, $name);
        }

        return $strategy->extract($value, $object);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param T                       $object
     *
     * @return T
     *
     * @template T of object
     */
    #[Override]
    public function hydrate(array $data, object $object): object
    {
        return $this->hydrator->hydrate($data, $object);
    }

    /**
     * Register a computed field for extraction: the GraphQL field name, a
     * callable that accepts the entity and the field's arguments and returns
     * its value, and whether the field has arguments.  A batched field also
     * has a batch extractor, a Closure that accepts a Collection of entities
     * and the field's arguments and returns their values, keyed by identifier.
     *
     * @param callable(object, array<array-key, mixed>): mixed                               $extractor
     * @param (Closure(Collection<int|string, object>, array<array-key, mixed>): mixed)|null $batchExtractor
     */
    public function addComputedField(
        string $fieldName,
        callable $extractor,
        bool $hasArguments = false,
        Closure|null $batchExtractor = null,
    ): void {
        $this->computedFields[$fieldName] = $extractor;

        if ($batchExtractor !== null) {
            $this->batchExtractors[$fieldName] = $batchExtractor;
        }

        if (! $hasArguments) {
            return;
        }

        $this->computedFieldsWithArguments[$fieldName] = true;
    }

    /**
     * Check if a computed field is registered
     */
    public function hasComputedField(string $fieldName): bool
    {
        return isset($this->computedFields[$fieldName]);
    }

    /**
     * Whether a computed field has arguments, so its value depends on them
     */
    public function hasComputedFieldArguments(string $fieldName): bool
    {
        return isset($this->computedFieldsWithArguments[$fieldName]);
    }

    /**
     * The batch extractor of a batched computed field, which is given a
     * Collection of entities, or null for a field which is not batched
     *
     * @return (Closure(Collection<int|string, object>, array<array-key, mixed>): mixed)|null
     */
    public function getBatchExtractor(string $fieldName): Closure|null
    {
        return $this->batchExtractors[$fieldName] ?? null;
    }

    /**
     * Get all registered computed field names
     *
     * @return string[]
     */
    public function getComputedFieldNames(): array
    {
        return array_keys($this->computedFields);
    }

    /**
     * The Doctrine hydrator's extract, and the values of getters the entity
     * has only through __call
     *
     * When neither getField() nor isField() exists as an explicit method, but
     * the entity implements __call, the getter is invoked through __call so
     * magic accessor patterns are honoured during extraction.
     *
     * @return array<array-key, mixed>
     */
    private function extractByValue(object $object): array
    {
        $data = $this->hydrator->extract($object);

        // Nothing extra to do if the entity doesn't use __call
        if (! method_exists($object, '__call')) {
            return $data;
        }

        $methods = get_class_methods($object);
        $filter  = $object instanceof FilterProviderInterface
            ? $object->getFilter()
            : $this->hydrator->getFilter();

        foreach ($this->getFieldNames($object) as $fieldName) {
            if (! $filter->filter($fieldName)) {
                continue;
            }

            $getter        = 'get' . $this->inflector->classify($fieldName);
            $isser         = 'is' . $this->inflector->classify($fieldName);
            $dataFieldName = $this->hydrator->extractName($fieldName, $object);

            // Skip fields already handled by the Doctrine hydrator (explicit
            // getter/isser found, or value already present in the extracted data)
            if (
                array_key_exists($dataFieldName, $data)
                || in_array($getter, $methods, true)
                || in_array($isser, $methods, true)
            ) {
                continue;
            }

            // Invoke getter via __call
            /** @psalm-suppress MixedMethodCall, MixedAssignment */
            $data[$dataFieldName] = $this->extractValue($fieldName, $object->$getter(), $object);
        }

        return $data;
    }

    /**
     * Extract values from an object using by-reference logic.
     *
     * The Doctrine hydrator reads each property through the entity's own
     * reflection class, which cannot see a private property declared on a
     * mapped superclass or parent entity.  Walk the class hierarchy instead.
     *
     * @return array<array-key, mixed>
     */
    private function extractByReference(object $object): array
    {
        // Psalm does not understand the ReflectionClass<covariant T> return
        // type of Doctrine\Persistence\Mapping\ClassMetadata::getReflectionClass()
        $refl   = $this->objectManager->getClassMetadata($object::class)->getReflectionClass();
        $filter = $object instanceof FilterProviderInterface
            ? $object->getFilter()
            : $this->hydrator->getFilter();

        // Data cannot be extracted from a readonly class, as the Doctrine hydrator reports
        if ($refl->isReadOnly()) {
            throw new LogicException(
                'this class "' . $object::class . '" is readonly, data can\'t be extracted',
            );
        }

        $data = [];

        foreach ($this->getFieldNames($object) as $fieldName) {
            if (! $filter->filter($fieldName)) {
                continue;
            }

            /** @psalm-suppress InvalidArgument ReflectionClass<covariant T>, as above */
            $reflProperty = $this->findPropertyInHierarchy($refl, $fieldName);

            // Doctrine fails to load metadata for a mapped property which is not declared
            // @codeCoverageIgnoreStart
            if ($reflProperty === null) {
                throw new HydratorException(
                    'Property ' . $fieldName . ' is not declared on ' . $refl->getName() . ' or any parent class',
                );
            }

            // @codeCoverageIgnoreEnd

            // Readonly and uninitialized properties are skipped, as the Doctrine hydrator does
            if ($reflProperty->isReadOnly() || ! $reflProperty->isInitialized($object)) {
                continue;
            }

            $dataFieldName = $this->hydrator->extractName($fieldName, $object);
            /** @psalm-suppress MixedAssignment */
            $data[$dataFieldName] = $this->extractValue($fieldName, $reflProperty->getValue($object), $object);
        }

        return $data;
    }

    /**
     * The names of the fields and associations of an entity.  An embeddable's
     * fields are named once, by the embeddable.
     *
     * @return list<string>
     */
    private function getFieldNames(object $object): array
    {
        $metadata = $this->objectManager->getClassMetadata($object::class);
        $names    = [];

        foreach ([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()] as $fieldName) {
            $names[explode('.', $fieldName)[0]] = true;
        }

        return array_keys($names);
    }

    /**
     * Extract values from object, including computed fields
     *
     * This method extracts the regular Doctrine fields, then adds computed
     * field values by calling registered extractors.  A computed field with
     * arguments has a value for each set of them, not one value, so it is
     * left out.  A batched computed field would be a query for each entity
     * extracted, so it is left out too, as is a mapped property of the
     * same name which is not exposed.
     *
     * @return array<array-key, mixed>
     */
    #[Override]
    public function extract(object $object): array
    {
        $data = $this->extractFields($object);

        foreach ($this->getComputedFieldNames() as $fieldName) {
            // A mapped property of the same name which is not exposed is not
            // the computed field's value
            if ($this->hasComputedFieldArguments($fieldName) || isset($this->batchExtractors[$fieldName])) {
                unset($data[$fieldName]);

                continue;
            }

            /** @psalm-suppress MixedAssignment */
            $data[$fieldName] = $this->extractComputedField($object, $fieldName);
        }

        return $data;
    }

    /**
     * Extract the regular Doctrine fields, without computing any computed
     * field.  A computed field may be costly, so the FieldResolver computes
     * one only when it is queried.
     *
     * @return array<array-key, mixed>
     */
    public function extractFields(object $object): array
    {
        return $this->byValue ? $this->extractByValue($object) : $this->extractByReference($object);
    }

    /**
     * Compute a registered computed field
     *
     * @param array<array-key, mixed> $args The field's arguments
     */
    public function extractComputedField(object $object, string $fieldName, array $args = []): mixed
    {
        return ($this->computedFields[$fieldName])($object, $args);
    }
}
