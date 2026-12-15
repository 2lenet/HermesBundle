<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Repository\RecipientRepository;
use PHPUnit\Framework\TestCase;

/**
 * Audit S11/Q2: the recipients to send come oldest first, so that one that fails does not come back before the ones
 * behind it, and the conditions are grouped.
 */
class RecipientRepositoryQueueTest extends TestCase
{
    public function testTheQueueIsOrderedAndItsConditionsAreGrouped(): void
    {
        $dql = $this->captureDql();

        $this->assertStringContainsString('ORDER BY r.id ASC', $dql);
        $this->assertStringContainsString(
            'WHERE ((m.sendAtDate IS NULL OR m.sendAtDate < :now)) AND r.status IN (:status_r)'
            . ' AND (m.status = :status_m OR cc.status = :status_m) ORDER BY',
            $dql,
        );
        $this->assertStringNotContainsString(') OR (', $dql);
    }

    private function captureDql(): string
    {
        $dql = '';
        $query = $this->createStub(Query::class);
        foreach (['setMaxResults', 'setFirstResult', 'setParameters', 'setCacheable', 'setHint'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $query->method('getResult')->willReturn([]);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(Recipient::class));
        $em->method('getExpressionBuilder')->willReturn(new Expr());
        $em->method('createQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder($em));
        $em->method('createQuery')->willReturnCallback(function (string $text) use (&$dql, $query): Query {
            $dql = $text;

            return $query;
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);

        (new RecipientRepository($registry))->findRecipientsSending(
            Recipient::STATUS_SENDING,
            Mail::STATUS_SENDING,
            10,
        );

        return $dql;
    }
}
