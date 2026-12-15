<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\TypeTemplate;
use Lle\HermesBundle\Repository\MailRepository;
use Lle\HermesBundle\Repository\TypeTemplateRepository;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard lists the mails and their types with the restriction given by the controller
 * (MultiTenantManager::filterByTenant()): the tenant of the user, whatever it is, and not "no filter when it is null".
 */
class DashboardTenantFilterTest extends TestCase
{
    public function testTheTypesAreRestrictedByTheGivenFilterWithTheAliasOfTheMails(): void
    {
        $aliases = [];
        $restrict = static function (QueryBuilder $qb, string $alias) use (&$aliases): void {
            $aliases[] = $alias;
            $qb->andWhere($alias . '.tenantId IS NULL');
        };

        $dql = '';
        $repository = new TypeTemplateRepository($this->registry(TypeTemplate::class, $dql));
        $repository->findWithMails(null, $restrict);

        $this->assertSame(['mail'], $aliases);
        $this->assertStringContainsString('mail.tenantId IS NULL', $dql);
    }

    public function testTheMailsAreRestrictedByTheGivenFilterWithTheAliasOfTheMails(): void
    {
        $aliases = [];
        $restrict = static function (QueryBuilder $qb, string $alias) use (&$aliases): void {
            $aliases[] = $alias;
            $qb->andWhere($alias . '.tenantId IS NULL');
        };

        $dql = '';
        $repository = new MailRepository($this->registry(Mail::class, $dql));
        $repository->getDashboardMails(1, 30, null, null, $restrict);

        $this->assertSame(['m'], $aliases);
        $this->assertStringContainsString('m.tenantId IS NULL', $dql);
    }

    public function testWithoutFilterAndWithoutTenantNothingIsAdded(): void
    {
        $dql = '';
        (new MailRepository($this->registry(Mail::class, $dql)))->getDashboardMails();

        $this->assertStringNotContainsString('tenantId', $dql);
    }

    /**
     * @param class-string $class
     */
    private function registry(string $class, string &$dql): ManagerRegistry
    {
        $query = $this->createStub(Query::class);
        $methods = ['setMaxResults', 'setFirstResult', 'setParameters', 'setParameter', 'setCacheable', 'setHint'];
        foreach ($methods as $method) {
            $query->method($method)->willReturnSelf();
        }
        $query->method('getResult')->willReturn([]);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata($class));
        $em->method('getExpressionBuilder')->willReturn(new Expr());
        $em->method('createQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder($em));
        $em->method('createQuery')->willReturnCallback(function (string $text) use (&$dql, $query): Query {
            $dql = $text;

            return $query;
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);

        return $registry;
    }
}
