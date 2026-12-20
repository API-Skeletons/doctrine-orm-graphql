<?php

declare(strict_types=1);

namespace ApiSkeletons\Doctrine\ORM\GraphQL\Resolve;

use ApiSkeletons\Doctrine\ORM\GraphQL\Cache\QueryResultCache;
use ApiSkeletons\Doctrine\ORM\GraphQL\Config;
use ApiSkeletons\Doctrine\ORM\GraphQL\Event\QueryBuilder as QueryBuilderEvent;
use ApiSkeletons\Doctrine\ORM\GraphQL\Exception\Pagination as PaginationException;
use ApiSkeletons\Doctrine\ORM\GraphQL\Filter\QueryBuilder as QueryBuilderFilter;
use ApiSkeletons\Doctrine\ORM\GraphQL\Pagination\PaginationService;
use ApiSkeletons\Doctrine\ORM\GraphQL\Trait\DatabaseValue;
use ApiSkeletons\Doctrine\ORM\GraphQL\Trait\FetchPage;
use ApiSkeletons\Doctrine\ORM\GraphQL\Type\Entity\Entity;
use ApiSkeletons\Doctrine\ORM\GraphQL\Type\Entity\EntityTypeContainer;
use Closure;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\Select;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;
use League\Event\EventDispatcher;
use Throwable;

use function array_chunk;
use function array_flip;
use function array_slice;
use function array_values;
use function assert;
use function class_exists;
use function count;
use function in_array;
use function is_int;
use function is_object;
use function is_string;
use function serialize;
use function str_contains;

/**
 * Build a resolver for collections
 */
final class ResolveCollectionFactory
{
    use DatabaseValue;
    use FetchPage;

    /** The most sources matched by one IN list */
    private const int CHUNK_SIZE = 1000;

    /**
     * Batches waiting to be loaded, keyed by the field and its arguments.  A
     * batch is removed when it is loaded, so nothing outlives an execution.
     *
     * @var array<string, CollectionBatch>
     */
    private array $batches = [];

    public function __construct(
        protected readonly EntityManager $entityManager,
        protected readonly Config $config,
        protected readonly EntityTypeContainer $entityTypeContainer,
        protected readonly EventDispatcher $eventDispatcher,
        protected readonly PaginationService $paginationService,
        protected readonly QueryResultCache $queryResultCache,
    ) {
    }

    public function get(Entity $entity): Closure
    {
        return function (mixed $source, array $args, mixed $context, ResolveInfo $info) {
            assert(is_object($source));

            // A subclass which is not exposed is resolved as its exposed parent
            $entityClassName = $this->entityTypeContainer->getExposedClass($source);

            // If an alias map exists, check for an alias
            $targetCollectionName = $info->fieldName;
            if (in_array($info->fieldName, $this->entityTypeContainer->get($entityClassName)->getExtractionMap(), true)) {
                $targetCollectionName = array_flip($this->entityTypeContainer
                    ->get($entityClassName)->getExtractionMap())[$info->fieldName] ?? $info->fieldName;
            }

            $targetClassName = $this->entityManager->getMetadataFactory()
                ->getMetadataFor($entityClassName)
                ->getAssociationTargetClass($targetCollectionName);

            // Get the target entity
            $targetEntity = $this->entityTypeContainer->get($targetClassName);

            // Get event name
            $sourceEntity = $this->entityTypeContainer->get($entityClassName);
            $eventName    = $sourceEntity->getEntityMetadata()->associations[$targetCollectionName]->eventName ?? null;

            $sourceIdentifier = $this->getBatchableIdentifier($entityClassName, $targetCollectionName, $source);

            if ($eventName === null && $this->config->getBatchAssociations() && $sourceIdentifier !== null) {
                return $this->deferToBatch(
                    $targetEntity,
                    $entityClassName,
                    $targetClassName,
                    $targetCollectionName,
                    $source,
                    $sourceIdentifier,
                    $args,
                    $info,
                );
            }

            return $this->buildPagination(
                entity: $targetEntity,
                entityClassName: $entityClassName,
                associationName: $targetCollectionName,
                source: $source,
                eventName: $eventName,
                objectValue: $source,
                args: $args,
                context: $context,
                info: $info,
            );
        };
    }

    /** @return mixed[] */
    protected function buildPagination(
        Entity $entity,
        string $entityClassName,
        string $associationName,
        mixed $source,
        string|null $eventName,
        mixed ...$resolve,
    ): array {
        assert(class_exists($entityClassName));

        /** @psalm-suppress MixedArgument */
        $queryBuilder = $this->createSourceQueryBuilder(
            $entity,
            $entityClassName,
            $associationName,
            $source,
            $resolve['args'] ?? [],
        );

        // Decode pagination fields
        /** @psalm-suppress MixedArgument */
        $paginationFields = $this->paginationService->decodePaginationFields(
            $resolve['args'] ?? [],
        );

        $limit = $this->getLimit($entity, $entityClassName, $associationName);

        // A join a listener adds may give an entity several rows; the source's own does not
        $ownJoins = $this->getJoinAliases($queryBuilder);

        /**
         * Fire the event dispatcher using the passed event name.
         * Include all resolve variables.
         *
         * The event is dispatched before the rows are counted so a listener
         * may modify the QueryBuilder.  It therefore carries the requested
         * offset and limit rather than the final ones.
         */
        if ($eventName !== null) {
            $requested = $this->paginationService->calculateRequestedOffsetAndLimit(
                $paginationFields,
                $limit,
            );

            /** @psalm-suppress MixedArgument */
            $this->eventDispatcher->dispatch(
                new QueryBuilderEvent(
                    $eventName,
                    $queryBuilder,
                    $requested['offset'],
                    $requested['limit'],
                    ...$resolve,
                ),
            );
        }

        $this->orderByAssociation($queryBuilder, $entityClassName, $associationName);

        $info = $resolve['info'] ?? null;
        assert($info instanceof ResolveInfo || $info === null);

        return $this->paginationService->paginate(
            $paginationFields,
            $limit,
            $this->paginationService->needsCount($paginationFields, $info),
            // Paginator is deprecated as of ORM 3.7 in favour of OffsetPaginator, which
            // does not exist in ORM 2.x or ORM < 3.7. Keep Paginator until those are dropped.
            /** @psalm-suppress DeprecatedClass */
            static fn (): int => (new Paginator($queryBuilder->getQuery()))->count(),
            fn (int $offset, int $limit): array => $this->fetchPage($queryBuilder, $offset, $limit, $ownJoins),
        );
    }

    /**
     * Defer a source's collection to the batch for its field and arguments
     *
     * @param class-string            $sourceClassName
     * @param class-string            $targetClassName
     * @param array<array-key, mixed> $args
     */
    private function deferToBatch(
        Entity $targetEntity,
        string $sourceClassName,
        string $targetClassName,
        string $associationName,
        object $source,
        int|string $sourceIdentifier,
        array $args,
        ResolveInfo $info,
    ): Deferred {
        $key = $sourceClassName . "\0" . $associationName . "\0" . serialize($args);

        $batch = $this->batches[$key] ??= new CollectionBatch(
            $targetEntity,
            $sourceClassName,
            $targetClassName,
            $associationName,
            $args,
        );
        $batch->add($source, $sourceIdentifier, $this->needsCount($args, $info));

        return new Deferred(function () use ($key, $batch, $source): array {
            if (! $batch->isLoaded()) {
                // Sources registered from now on start a new batch
                if (($this->batches[$key] ?? null) === $batch) {
                    unset($this->batches[$key]);
                }

                // An error loading the batch is the error of every source's field,
                // as it would be for per-source queries
                try {
                    $this->loadBatch($batch);
                } catch (Throwable $error) {
                    $batch->setError($error);
                }
            }

            return $batch->getResult($source);
        });
    }

    /**
     * Whether a source's page needs the number of its rows.  An invalid
     * pagination argument is reported when the batch is loaded, for every
     * source, so here it is only counted.
     *
     * @param array<array-key, mixed> $args
     */
    private function needsCount(array $args, ResolveInfo $info): bool
    {
        try {
            return $this->paginationService->needsCount($this->paginationService->decodePaginationFields($args), $info);
        } catch (PaginationException) {
            return true;
        }
    }

    /**
     * Resolve the connection of every source in a batch.
     *
     * The source and target identifiers of every row are fetched, up to the
     * batch limit, with one query per chunk of sources.  They give each
     * source's number of rows and its page, and one query per chunk loads the
     * targets on a page.  Rows of which there are more than the batch limit
     * are paged for each source instead, and counted with one query only when
     * a page needs the count.
     */
    private function loadBatch(CollectionBatch $batch): void
    {
        $batch->markLoaded();

        $paginationFields = $this->paginationService->decodePaginationFields($batch->args);
        $limit            = $this->getLimit($batch->targetEntity, $batch->sourceClassName, $batch->associationName);
        $targetIds        = $this->fetchBatchTargetIds($batch);

        if ($targetIds !== null) {
            $pages = [];
            foreach ($batch->getSources() as [, $identifier]) {
                $pages[(string) $identifier] = $this->paginationService->calculateOffsetAndLimit(
                    $paginationFields,
                    $limit,
                    count($targetIds[(string) $identifier] ?? []),
                );
            }

            $pageTargets = $this->loadTargets($batch->targetClassName, $this->slicePages($targetIds, $pages));

            foreach ($batch->getSources() as [$source, $identifier]) {
                $batch->setResult($source, $this->buildResponse(
                    $pageTargets[(string) $identifier] ?? [],
                    $pages[(string) $identifier]['offset'],
                    count($targetIds[(string) $identifier] ?? []),
                ));
            }

            return;
        }

        // Too many rows to fetch at once: each source's page is queried
        $itemCounts = null;

        foreach ($batch->getSources() as [$source, $identifier]) {
            $batch->setResult($source, $this->paginationService->paginate(
                $paginationFields,
                $limit,
                $batch->needsCount(),
                function () use ($batch, $identifier, &$itemCounts): int {
                    $itemCounts ??= $this->countBatch($batch);

                    return $itemCounts[(string) $identifier] ?? 0;
                },
                function (int $offset, int $limit) use ($batch, $source): array {
                    $queryBuilder = $this->createSourceQueryBuilder(
                        $batch->targetEntity,
                        $batch->sourceClassName,
                        $batch->associationName,
                        $source,
                        $batch->args,
                    );
                    $this->orderByAssociation($queryBuilder, $batch->sourceClassName, $batch->associationName);

                    return $this->fetchPage($queryBuilder, $offset, $limit, $this->getJoinAliases($queryBuilder));
                },
            ));
        }
    }

    /**
     * The target identifiers of every source in a batch, in order, as each
     * source's own query would return its rows; or null when they number
     * more than the batch limit.  Only identifiers are fetched, so no entity
     * is loaded which is not on a page, and a target in several sources'
     * collections is fetched for each of them.
     *
     * @return array<string, list<int|string>>|null The database values of the target identifiers, by
     *                                               the database value of the source identifier
     */
    private function fetchBatchTargetIds(CollectionBatch $batch): array|null
    {
        $targetId  = $this->entityManager->getClassMetadata($batch->targetClassName)->getSingleIdentifierFieldName();
        $remaining = $this->config->getBatchLimit();

        $targetIds = [];
        foreach (array_chunk($this->getBatchIdentifiers($batch), self::CHUNK_SIZE) as $chunk) {
            $queryBuilder = $this->createBatchQueryBuilder($batch, $chunk, $parent);
            $this->orderByAssociation($queryBuilder, $batch->sourceClassName, $batch->associationName);
            $this->orderByIdentifier($queryBuilder);
            $hiddenSelects = $this->getHiddenSelects($queryBuilder);
            $queryBuilder
                ->select($parent['select'] . ' AS parent')
                ->addSelect('entity.' . $targetId . ' AS target')
                ->setMaxResults($remaining + 1);

            // A sort by a computed field orders by its hidden select
            foreach ($hiddenSelects as $hiddenSelect) {
                $queryBuilder->addSelect($hiddenSelect);
            }

            /** @var array<array{parent: int|string, target: int|string}> $rows */
            $rows = $queryBuilder->getQuery()->getScalarResult();

            if (count($rows) > $remaining) {
                return null;
            }

            $remaining -= count($rows);

            foreach ($rows as $row) {
                $targetIds[(string) $row['parent']][] = $row['target'];
            }
        }

        return $targetIds;
    }

    /**
     * The hidden result variables a query selects, which a sort by a computed
     * field orders by
     *
     * @return list<string>
     */
    private function getHiddenSelects(QueryBuilder $queryBuilder): array
    {
        $hiddenSelects = [];

        /** @var list<Select> $selects */
        $selects = $queryBuilder->getDQLPart('select');
        foreach ($selects as $select) {
            foreach ($select->getParts() as $part) {
                if (! str_contains((string) $part, ' AS HIDDEN ')) {
                    continue;
                }

                $hiddenSelects[] = (string) $part;
            }
        }

        return $hiddenSelects;
    }

    /**
     * Take each source's page from its rows
     *
     * @param array<string, list<T>>                        $rowsBySource
     * @param array<string, array{offset: int, limit: int}> $pages
     *
     * @return array<string, list<T>>
     *
     * @template T
     */
    private function slicePages(array $rowsBySource, array $pages): array
    {
        $pageRows = [];
        foreach ($pages as $identifier => $page) {
            $pageRows[$identifier] = $page['limit'] > 0
                ? array_slice($rowsBySource[$identifier] ?? [], $page['offset'], $page['limit'])
                : [];
        }

        return $pageRows;
    }

    /**
     * Load the targets on each source's page, each target once, with one
     * query per chunk of identifiers
     *
     * @param class-string                    $targetClassName
     * @param array<string, list<int|string>> $pageTargetIds   The target identifiers of each page, by source identifier
     *
     * @return array<string, list<object>> The targets of each page, in order, by source identifier
     */
    private function loadTargets(string $targetClassName, array $pageTargetIds): array
    {
        $targetMetadata = $this->entityManager->getClassMetadata($targetClassName);
        $targetId       = $targetMetadata->getSingleIdentifierFieldName();

        $targetIds = [];
        foreach ($pageTargetIds as $ids) {
            foreach ($ids as $id) {
                $targetIds[(string) $id] = $id;
            }
        }

        $targets = [];
        foreach (array_chunk(array_values($targetIds), self::CHUNK_SIZE) as $chunk) {
            /** @var list<object> $entities */
            $entities = $this->getResults(
                $this->createQueryBuilder($targetClassName)
                    ->where('entity.' . $targetId . ' IN (:targets)')
                    ->setParameter('targets', $chunk),
            );

            foreach ($entities as $entity) {
                // Keyed by its identifier's database value, as the identifiers were selected
                /** @psalm-suppress MixedAssignment A database value may be of any type */
                $id = self::databaseValueOf(
                    $this->entityManager,
                    $targetMetadata,
                    $targetId,
                    $targetMetadata->getIdentifierValues($entity)[$targetId],
                );
                assert(is_int($id) || is_string($id));

                $targets[(string) $id] = $entity;
            }
        }

        $pageTargets = [];
        foreach ($pageTargetIds as $identifier => $ids) {
            $pageTargets[$identifier] = [];
            foreach ($ids as $id) {
                // A target removed since its identifier was selected is not on the page
                if (! isset($targets[(string) $id])) {
                    continue;
                }

                $pageTargets[$identifier][] = $targets[(string) $id];
            }
        }

        return $pageTargets;
    }

    /**
     * A query for the rows of a chunk of a batch's sources, filtered, and
     * sorted unless $sort is false.  $parent receives the expressions for each
     * row's source.
     *
     * @param list<int|string>                            $identifiers
     * @param array{select: string, groupBy: string}|null $parent
     *
     * @param-out array{select: string, groupBy: string} $parent
     */
    private function createBatchQueryBuilder(
        CollectionBatch $batch,
        array $identifiers,
        array|null &$parent,
        bool $sort = true,
    ): QueryBuilder {
        $queryBuilder = $this->createQueryBuilder($batch->targetClassName);
        $parent       = $this->restrictToSources(
            $queryBuilder,
            $batch->sourceClassName,
            $batch->associationName,
            $identifiers,
        );
        $this->applyFilters($queryBuilder, $batch->args, $batch->targetEntity, $sort);

        return $queryBuilder;
    }

    /**
     * The distinct identifiers of the sources in a batch
     *
     * @return list<int|string>
     */
    private function getBatchIdentifiers(CollectionBatch $batch): array
    {
        $identifiers = [];
        foreach ($batch->getSources() as [, $identifier]) {
            $identifiers[(string) $identifier] = $identifier;
        }

        return array_values($identifiers);
    }

    /**
     * Count the rows of every source in a batch with one query per chunk of
     * sources
     *
     * @return array<string, int> The number of rows, by source identifier
     */
    private function countBatch(CollectionBatch $batch): array
    {
        $itemCounts = [];

        foreach (array_chunk($this->getBatchIdentifiers($batch), self::CHUNK_SIZE) as $chunk) {
            // An aggregate query is not sorted
            $queryBuilder = $this->createBatchQueryBuilder($batch, $chunk, $parent, false);
            $queryBuilder
                ->select($parent['select'] . ' AS parent')
                ->addSelect('COUNT(DISTINCT entity) AS total')
                ->groupBy($parent['groupBy']);

            /** @var array<array{parent: int|string, total: int|string}> $rows */
            $rows = $queryBuilder->getQuery()->getScalarResult();
            foreach ($rows as $row) {
                $itemCounts[(string) $row['parent']] = (int) $row['total'];
            }
        }

        return $itemCounts;
    }

    /**
     * The database value of the source's identifier if its collection can be
     * batched: the source and target each have a single identifier which is a
     * field, not an association as a derived identity has, and the database
     * value of the source's is an int or a string.  A collection is always
     * one-to-many or many-to-many.
     *
     * The rows of a batch are selected with their identifiers, which Doctrine
     * gives as database values, so the sources are matched by theirs.
     *
     * @param class-string $sourceClassName
     */
    private function getBatchableIdentifier(string $sourceClassName, string $associationName, object $source): int|string|null
    {
        $sourceMetadata = $this->entityManager->getClassMetadata($sourceClassName);
        $targetMetadata = $this->entityManager->getClassMetadata($sourceMetadata->getAssociationTargetClass($associationName));

        foreach ([$sourceMetadata, $targetMetadata] as $metadata) {
            if (
                count($metadata->getIdentifierFieldNames()) !== 1
                || $metadata->hasAssociation($metadata->getSingleIdentifierFieldName())
            ) {
                return null;
            }
        }

        $idField = $sourceMetadata->getSingleIdentifierFieldName();

        // A type converts null, the identifier of an entity which has none, to null
        /** @psalm-suppress MixedAssignment A database value may be of any type */
        $identifier = self::databaseValueOf(
            $this->entityManager,
            $sourceMetadata,
            $idField,
            $sourceMetadata->getIdentifierValues($source)[$idField] ?? null,
        );

        return is_int($identifier) || is_string($identifier) ? $identifier : null;
    }

    /**
     * A query for one source's collection, filtered
     *
     * @param class-string            $sourceClassName
     * @param array<array-key, mixed> $args
     */
    private function createSourceQueryBuilder(
        Entity $targetEntity,
        string $sourceClassName,
        string $associationName,
        mixed $source,
        array $args,
    ): QueryBuilder {
        $queryBuilder = $this->createQueryBuilder($targetEntity->getEntityClass());
        $this->restrictToSource($queryBuilder, $sourceClassName, $associationName, $source);
        $this->applyFilters($queryBuilder, $args, $targetEntity);

        return $queryBuilder;
    }

    /** @param class-string $targetClassName */
    private function createQueryBuilder(string $targetClassName): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('entity')
            ->from($targetClassName, 'entity');
    }

    /**
     * Restrict a query to one source's collection
     *
     * @param class-string $sourceClassName
     */
    private function restrictToSource(
        QueryBuilder $queryBuilder,
        string $sourceClassName,
        string $associationName,
        mixed $source,
    ): void {
        $sourceMetadata = $this->entityManager->getClassMetadata($sourceClassName);
        $association    = $sourceMetadata->getAssociationMapping($associationName);

        if ($association['type'] === ClassMetadata::ONE_TO_MANY) {
            // One-to-many: the target entity holds the foreign key
            $mappedBy = $association['mappedBy'];
            assert(is_string($mappedBy));
            $queryBuilder->where('entity.' . $mappedBy . ' = :source');
        } else {
            // Many-to-many, from either side: the target must be a member of
            // this source's collection
            $queryBuilder
                ->innerJoin($sourceClassName, 'source', 'WITH', 'entity MEMBER OF source.' . $associationName)
                ->where('source = :source');
        }

        // Doctrine binds an entity as its identifier without converting it by
        // its type, so a single identifier is bound as its database value
        /** @psalm-suppress MixedAssignment The source is an entity */
        $parameter = $source;
        $idFields  = $sourceMetadata->getIdentifierFieldNames();

        // An entity without an identifier is bound as it is, for Doctrine to report
        /** @psalm-suppress MixedAssignment An identifier may be of any type */
        $identifier = is_object($source) ? $sourceMetadata->getIdentifierValues($source)[$idFields[0]] ?? null : null;
        if (count($idFields) === 1 && $sourceMetadata->hasField($idFields[0]) && $identifier !== null) {
            /** @psalm-suppress MixedAssignment A database value may be of any type */
            $parameter = self::databaseValueOf($this->entityManager, $sourceMetadata, $idFields[0], $identifier);
        }

        $queryBuilder->setParameter('source', $parameter);
    }

    /**
     * Restrict a query to the collections of several sources, identified by
     * their identifiers.  Returns the expression selecting each row's source
     * identifier and the path to group by it.
     *
     * @param class-string     $sourceClassName
     * @param list<int|string> $identifiers
     *
     * @return array{select: string, groupBy: string}
     */
    private function restrictToSources(
        QueryBuilder $queryBuilder,
        string $sourceClassName,
        string $associationName,
        array $identifiers,
    ): array {
        $sourceMetadata = $this->entityManager->getClassMetadata($sourceClassName);
        $association    = $sourceMetadata->getAssociationMapping($associationName);

        if ($association['type'] === ClassMetadata::ONE_TO_MANY) {
            $mappedBy = $association['mappedBy'];
            assert(is_string($mappedBy));
            $path = 'entity.' . $mappedBy;
            $queryBuilder->where($path . ' IN (:sources)');
            $parent = ['select' => 'IDENTITY(' . $path . ')', 'groupBy' => $path];
        } else {
            $path = 'source.' . $sourceMetadata->getSingleIdentifierFieldName();
            $queryBuilder
                ->innerJoin($sourceClassName, 'source', 'WITH', 'entity MEMBER OF source.' . $associationName)
                ->where($path . ' IN (:sources)');
            $parent = ['select' => $path, 'groupBy' => $path];
        }

        $queryBuilder->setParameter('sources', $identifiers);

        return $parent;
    }

    /**
     * Order a collection by its association's #[ORM\OrderBy], as Doctrine
     * orders it.  It follows any sort filter and any ordering of a
     * QueryBuilder listener, and precedes the identifier.
     *
     * @param class-string $sourceClassName
     */
    private function orderByAssociation(QueryBuilder $queryBuilder, string $sourceClassName, string $associationName): void
    {
        /** @var array<string, string> $orderBy */
        $orderBy = $this->entityManager->getClassMetadata($sourceClassName)
            ->getAssociationMapping($associationName)['orderBy'] ?? [];

        foreach ($orderBy as $fieldName => $direction) {
            $queryBuilder->addOrderBy('entity.' . $fieldName, $direction);
        }
    }

    /** @param array<array-key, mixed> $args */
    private function applyFilters(QueryBuilder $queryBuilder, array $args, Entity $entity, bool $sort = true): void
    {
        if (! isset($args['filter'])) {
            return;
        }

        /** @psalm-suppress MixedArgument */
        (new QueryBuilderFilter($this->config->getFilterDepth(), $this->config->getFilterConditions()))
            ->apply($args['filter'], $queryBuilder, $entity, $sort);
    }

    /**
     * The limit of an association: its own, else the target entity's, else
     * the configured limit
     *
     * @param class-string $sourceClassName
     */
    private function getLimit(Entity $targetEntity, string $sourceClassName, string $associationName): int
    {
        $sourceEntity     = $this->entityTypeContainer->get($sourceClassName);
        $associationLimit = $sourceEntity->getEntityMetadata()->associations[$associationName]->limit ?? null;

        $limit = $associationLimit !== null && $associationLimit !== 0
            ? $associationLimit
            : $targetEntity->getEntityMetadata()->limit;

        return $limit === 0 ? $this->config->getLimit() : $limit;
    }

    /**
     * @param mixed[] $results
     *
     * @return mixed[]
     */
    private function buildResponse(array $results, int $offset, int $itemCount): array
    {
        return $this->paginationService->buildPaginationResponse(
            $this->paginationService->buildEdges(array_values($results), $offset),
            $this->paginationService->buildCursors($offset, count($results)),
            $itemCount,
            $offset,
        );
    }
}
