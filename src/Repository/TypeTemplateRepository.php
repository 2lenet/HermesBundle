<?php

namespace Lle\HermesBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\TypeTemplate;

/**
 * @method TypeTemplate|null find($id, $lockMode = null, $lockVersion = null)
 * @method TypeTemplate|null findOneBy(array $criteria, array $orderBy = null)
 * @method TypeTemplate[]    findAll()
 * @method TypeTemplate[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TypeTemplateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TypeTemplate::class);
    }

    /**
     * Types proposed on the public unsubscribe page.
     *
     * @return TypeTemplate[]
     */
    public function findUnsubscribable(): array
    {
        return $this->findBy(['unsubscriptionsAllowed' => true], ['label' => 'ASC']);
    }

    /**
     * Types used by at least one mail (of the tenant, if given), for the dashboard tabs.
     *
     * @return TypeTemplate[]
     */
    public function findWithMails(?int $tenantId = null, ?\Closure $restrict = null): array
    {
        $qb = $this->createQueryBuilder('typeTemplate')
            ->distinct()
            ->join('typeTemplate.templates', 'template')
            ->join(Mail::class, 'mail', Join::WITH, 'mail.template = template')
            ->addOrderBy('typeTemplate.label', 'ASC');

        if ($restrict) {
            // what the user reaches (MultiTenantManager::filterByTenant()), given the query builder and its alias
            $restrict($qb, 'mail');
        } elseif ($tenantId) {
            $qb->andWhere('mail.tenantId = :tenantId')
                ->setParameter('tenantId', $tenantId);
        }

        return $qb->getQuery()->getResult();
    }
}
