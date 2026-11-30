<?php

namespace App\Geography\Repository;

use App\Geography\Entity\Country;
use App\Geography\Enum\Region;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Country>
 */
class CountryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Country::class);
    }

    public function findOneByCode(string $code): ?Country
    {
        return $this->findOneBy(['code' => $code]);
    }

    /** Annuaire des pays publics (§3.13, prompt de conception parcours 1.E). @return list<Country> */
    public function findActive(): array
    {
        return $this->findBy(['active' => true], ['nameFr' => 'ASC']);
    }

    /**
     * Pays actifs d'une région donnée (refonte accueil, carte + favoris §7.1) : sert à construire
     * la liste des codes pays d'une synthèse de repli régional (`Synthesis::getCountry()` à
     * `null`), pour que le tri "favoris d'abord" côté client sache promouvoir une carte régionale
     * dès qu'un des pays favoris du visiteur appartient à cette région.
     *
     * @return list<Country>
     */
    public function findActiveByRegion(Region $region): array
    {
        return $this->findBy(['active' => true, 'region' => $region], ['nameFr' => 'ASC']);
    }
}
