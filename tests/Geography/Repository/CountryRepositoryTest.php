<?php

namespace App\Tests\Geography\Repository;

use App\Geography\Entity\Country;
use App\Geography\Enum\Region;
use App\Geography\Repository\CountryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CountryRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private CountryRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(CountryRepository::class);

        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        parent::tearDown();
    }

    public function testFindActiveByRegionReturnsOnlyActiveCountriesInThatRegion(): void
    {
        $senegal = new Country('SN', 'Sénégal', 'Senegal');
        $senegal->setActive(true);
        $senegal->setRegion(Region::WEST_AFRICA);
        $inactiveMali = new Country('ML', 'Mali', 'Mali');
        $inactiveMali->setRegion(Region::WEST_AFRICA);
        $kenya = new Country('KE', 'Kenya', 'Kenya');
        $kenya->setActive(true);
        $kenya->setRegion(Region::EAST_AFRICA);
        foreach ([$senegal, $inactiveMali, $kenya] as $country) {
            $this->entityManager->persist($country);
        }
        $this->entityManager->flush();

        $codes = array_map(static fn (Country $c) => $c->getCode(), $this->repository->findActiveByRegion(Region::WEST_AFRICA));

        self::assertSame(['SN'], $codes);
    }

    public function testFindActiveByRegionReturnsEmptyArrayForRegionWithNoActiveCountry(): void
    {
        self::assertSame([], $this->repository->findActiveByRegion(Region::SOUTHERN_AFRICA));
    }
}
