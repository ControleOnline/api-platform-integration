<?php

declare(strict_types=1);

namespace ControleOnline\Service\Google;

use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/** Company of the Google Marketing endpoints, limited to the user's own companies like orders and invoices. */
class GoogleMarketingCompanyService
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly PeopleService $peopleService,
    ) {
    }

    /** @return People|null null for a malformed reference and for any company that is not the user's */
    public function find(mixed $reference): ?People
    {
        if (is_string($reference) && preg_match('#/people/(\d+)$#', $reference, $matches)) {
            $reference = $matches[1];
        }
        if (!is_int($reference) && !(is_string($reference) && ctype_digit($reference))) {
            return null;
        }

        $query = $this->manager->getRepository(People::class)->createQueryBuilder('company')
            ->andWhere('company.id = :company')
            ->setParameter('company', (int) $reference);
        $this->securityFilter($query, People::class, 'google_marketing', 'company');

        return $query->getQuery()->getOneOrNullResult();
    }

    public function securityFilter(QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
    {
        $companies = array_map(
            static fn (People $company): int => (int) $company->getId(),
            $this->peopleService->getMyCompanies()
        );

        if ($companies === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        $queryBuilder->andWhere(sprintf('%s.id IN(:companies)', $rootAlias));
        $queryBuilder->setParameter('companies', $companies);
    }
}
