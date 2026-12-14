<?php

namespace Lle\HermesBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;

/**
 * @method Recipient|null find($id, $lockMode = null, $lockVersion = null)
 * @method Recipient|null findOneBy(array $criteria, array $orderBy = null)
 * @method Recipient[]    findAll()
 * @method Recipient[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RecipientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Recipient::class);
    }

    /**
     * @return Recipient[]
     */
    public function findRecipientsSending(string $recipientStatus, string $mailStatus, int $limit): array
    {
        $qb = $this->createQueryBuilder('r');

        // One condition on the recipient, then on its mail (or the mail it is in copy of): the whole is parenthesized,
        // an `orWhere` after an `andWhere` is read as `A OR B` over the two complete conditions.
        return $qb
            ->leftJoin('r.mail', 'm')
            ->leftJoin('r.ccMail', 'cc')
            ->andWhere($qb->expr()->andX(
                '(m.sendAtDate IS NULL OR m.sendAtDate < :now)',
                'r.status IN (:status_r)',
                $qb->expr()->orX('m.status = :status_m', 'cc.status = :status_m'),
            ))
            ->setParameter('status_r', [$recipientStatus, Recipient::STATUS_RETRY])
            ->setParameter('status_m', $mailStatus)
            ->setParameter('now', new \DateTime())
            // oldest first: a recipient that fails does not come back before the ones waiting behind it
            ->orderBy('r.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countOpenRecipients(Mail $mail): int
    {
        $result = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.mail = :mail OR r.ccMail = :mail')
            ->andWhere('r.openDate IS NOT NULL')
            // A resent recipient is replaced by its copy, so it is not counted twice
            ->andWhere('r.status != :resent')
            ->setParameter('mail', $mail)
            ->setParameter('resent', Recipient::STATUS_RESENT)
            ->getQuery()
            ->getSingleScalarResult();

        return (int)$result;
    }
}
