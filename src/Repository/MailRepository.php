<?php

namespace Lle\HermesBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\TypeTemplate;

/**
 * @method Mail|null find($id, $lockMode = null, $lockVersion = null)
 * @method Mail|null findOneBy(array $criteria, array $orderBy = null)
 * @method Mail[]    findAll()
 * @method Mail[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 * @method Mail[]    findByStatus(string $status)
 */
class MailRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Mail::class);
    }

    public function getDashboardMails(
        int $page = 1,
        int $number = 30,
        ?int $tenantId = null,
        ?TypeTemplate $typeTemplate = null,
    ): Paginator {
        $qb = $this->createQueryBuilder("m")
            ->orderBy("m.id", "DESC");

        if ($tenantId) {
            $qb->andWhere('m.tenantId = :id')
                ->setParameter('id', $tenantId);
        }

        if ($typeTemplate) {
            $qb->join('m.template', 't')
                ->andWhere('t.typeTemplate = :typeTemplate')
                ->setParameter('typeTemplate', $typeTemplate);
        }

        $paginator = new Paginator($qb);
        $paginator
            ->getQuery()
            ->setFirstResult($number * ($page - 1))
            ->setMaxResults($number);

        return $paginator;
    }

    public function findOldMails(\DateTime $date): array
    {
        return $this->createQueryBuilder("m")
            ->orWhere("m.sendingDate IS NOT NULL AND m.sendingDate < :date")
            ->orWhere("m.status LIKE :status AND m.createdAt < :date")
            ->andWhere("m.attachmentsDeleted = false")
            ->setParameter("date", $date)
            ->setParameter("status", Mail::STATUS_ERROR)
            ->getQuery()
            ->getResult();
    }
}
