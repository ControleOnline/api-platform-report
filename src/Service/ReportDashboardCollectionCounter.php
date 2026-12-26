<?php

/*
 * Counts a collection the same way its API list would (app-community#2253).
 *
 * The query goes through the ApiPlatform collection extensions registered for the resource, so the
 * declared filters (FilterExtension) and the domain security extensions (for example
 * OrderSecurityExtension) apply exactly as on `GET /orders?itemsPerPage=1`. Pagination, eager loading
 * and ordering are skipped because only the total matters.
 */

namespace ControleOnline\Service;

use ApiPlatform\Doctrine\Orm\Extension\EagerLoadingExtension;
use ApiPlatform\Doctrine\Orm\Extension\FilterEagerLoadingExtension;
use ApiPlatform\Doctrine\Orm\Extension\OrderExtension;
use ApiPlatform\Doctrine\Orm\Extension\PaginationExtension;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Doctrine\Persistence\ManagerRegistry;

class ReportDashboardCollectionCounter
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        private ManagerRegistry $managerRegistry,
        private iterable $collectionExtensions = []
    ) {
    }

    public function count(string $resourceClass, array $filters): int
    {
        $operation = $this->collectionOperation($resourceClass);
        $manager = $this->managerRegistry->getManagerForClass($resourceClass);
        if (!$operation || !$manager) {
            throw new \RuntimeException(sprintf('No collection for %s.', $resourceClass));
        }

        $identifiers = $manager->getClassMetadata($resourceClass)->getIdentifierFieldNames();
        $repository = $manager->getRepository($resourceClass);
        if (1 !== count($identifiers) || !method_exists($repository, 'createQueryBuilder')) {
            throw new \RuntimeException(sprintf('Unsupported collection %s.', $resourceClass));
        }

        $alias = 'o';
        $queryBuilder = $repository->createQueryBuilder($alias);
        $queryNameGenerator = new QueryNameGenerator();
        $context = [
            'filters' => $filters,
            'operation' => $operation,
            'resource_class' => $resourceClass,
        ];

        foreach ($this->collectionExtensions as $extension) {
            if ($extension instanceof PaginationExtension
                || $extension instanceof EagerLoadingExtension
                || $extension instanceof FilterEagerLoadingExtension
                || $extension instanceof OrderExtension
            ) {
                continue;
            }
            $extension->applyToCollection($queryBuilder, $queryNameGenerator, $resourceClass, $operation, $context);
        }

        $queryBuilder->resetDQLPart('orderBy');
        $queryBuilder->select(sprintf('COUNT(DISTINCT %s.%s)', $alias, $identifiers[0]));

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    private function collectionOperation(string $resourceClass): ?Operation
    {
        try {
            return $this->resourceMetadataCollectionFactory->create($resourceClass)->getOperation(null, true);
        } catch (\Throwable) {
            return null;
        }
    }
}
