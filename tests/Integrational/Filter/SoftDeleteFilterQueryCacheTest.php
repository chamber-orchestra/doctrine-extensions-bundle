<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Filter;

use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\SoftDeleteInterface;
use ChamberOrchestra\DoctrineExtensionsBundle\Entity\SoftDeleteTrait;
use ChamberOrchestra\DoctrineExtensionsBundle\Filter\SoftDeleteFilter;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Types\DatePointType;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[ORM\Entity]
#[ORM\Table(name: 'soft_article')]
class SoftArticle implements SoftDeleteInterface
{
    use SoftDeleteTrait;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public string $title = '';
}

/**
 * Real DQL + real (shared) query cache on PostgreSQL: the filter state must be part of the cache key.
 */
final class SoftDeleteFilterQueryCacheTest extends TestCase
{
    private const DQL = 'SELECT a.title FROM '.SoftArticle::class.' a ORDER BY a.id';

    private ArrayAdapter $queryCache;
    private EntityManager $em;

    protected function setUp(): void
    {
        if (!\Doctrine\DBAL\Types\Type::hasType(DatePointType::NAME)) {
            \Doctrine\DBAL\Types\Type::addType(DatePointType::NAME, DatePointType::class);
        }
        $this->queryCache = new ArrayAdapter();
        $this->em = $this->createEm();

        $tool = new SchemaTool($this->em);
        $meta = [$this->em->getClassMetadata(SoftArticle::class)];
        $tool->dropSchema($meta);
        $tool->createSchema($meta);

        $conn = $this->em->getConnection();
        $conn->executeStatement('INSERT INTO soft_article (title, deleted_datetime) VALUES (\'live\', NULL), (\'gone\', now())');
    }

    protected function tearDown(): void
    {
        (new SchemaTool($this->em))->dropSchema([$this->em->getClassMetadata(SoftArticle::class)]);
    }

    private function createEm(): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([__FILE__]);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new ORM\UnderscoreNamingStrategy());
        $config->setQueryCache($this->queryCache);
        $config->addFilter('soft_delete', SoftDeleteFilter::class);

        $conn = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => \getenv('DOCTRINE_EXT_TEST_DB_HOST') ?: 'db',
            'user' => 'saabcity',
            'password' => 'saabcity',
            'dbname' => 'doctrine_ext_audit_test',
        ]);
        $em = new EntityManager($conn, $config);
        $em->getFilters()->enable('soft_delete');

        return $em;
    }

    private function filter(EntityManager $em): SoftDeleteFilter
    {
        $f = $em->getFilters()->getFilter('soft_delete');
        self::assertInstanceOf(SoftDeleteFilter::class, $f);

        return $f;
    }

    /** @return list<string> */
    private function titles(EntityManager $em): array
    {
        $q = $em->createQuery(self::DQL);
        $titles = $q->getSingleColumnResult();
        $isNull = \str_contains($q->getSQL(), 'IS NULL');
        self::assertSame($isNull, ['live'] === $titles, 'SQL constraint and result must agree');

        return $titles;
    }

    public function testDisabledThenEnabled(): void
    {
        $filter = $this->filter($this->em);
        $filter->disableForEntity(SoftArticle::class);
        self::assertSame(['live', 'gone'], $this->titles($this->em));

        $filter->enableForEntity(SoftArticle::class);
        self::assertSame(['live'], $this->titles($this->em));
    }

    public function testEnabledThenDisabled(): void
    {
        self::assertSame(['live'], $this->titles($this->em));

        $this->filter($this->em)->disableForEntity(SoftArticle::class);
        self::assertSame(['live', 'gone'], $this->titles($this->em));
    }

    public function testNewEntityManagerSharingQueryCache(): void
    {
        $this->filter($this->em)->disableForEntity(SoftArticle::class);
        self::assertSame(['live', 'gone'], $this->titles($this->em));

        $em2 = $this->createEm();
        self::assertSame(['live'], $this->titles($em2));

        // and the other way round: cache warmed by the enabled EM, then a disabled one
        $this->filter($em2)->disableForEntity(SoftArticle::class);
        self::assertSame(['live', 'gone'], $this->titles($em2));
    }

    public function testRedundantTogglesKeepTheQueryCacheClean(): void
    {
        $filter = $this->filter($this->em);
        $filters = $this->em->getFilters();
        $hash = $filters->getHash();
        $filter->enableForEntity(SoftArticle::class);
        self::assertTrue($filters->isClean());
        self::assertSame($hash, $filters->getHash());

        $filter->disableForEntity(SoftArticle::class);
        $disabled = $filters->getHash();
        self::assertNotSame($hash, $disabled);
        $filter->disableForEntity(SoftArticle::class);
        self::assertTrue($filters->isClean());
        self::assertSame($disabled, $filters->getHash());
        self::assertSame(['live', 'gone'], $this->titles($this->em));
    }

    public function testHashIsStableAcrossToggleCycles(): void
    {
        $f = $this->filter($this->em);
        $f->disableForEntity(SoftArticle::class);
        $disabled = $this->em->getFilters()->getHash();
        $f->enableForEntity(SoftArticle::class);
        $enabled = $this->em->getFilters()->getHash();
        $f->disableForEntity(SoftArticle::class);
        $f->enableForEntity(SoftArticle::class);

        self::assertNotSame($disabled, $enabled);
        self::assertSame($enabled, $this->em->getFilters()->getHash());
    }
}
