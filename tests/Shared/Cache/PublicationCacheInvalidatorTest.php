<?php

namespace App\Tests\Shared\Cache;

use App\Article\Entity\Article;
use App\Feed\Entity\Feed;
use App\Geography\Entity\Country;
use App\Geography\Enum\Region;
use App\Shared\Cache\PublicationCacheInvalidator;
use App\Shared\ValueObject\Language;
use App\Synthesis\Entity\Synthesis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PublicationCacheInvalidatorTest extends KernelTestCase
{
    private Store $store;

    protected function setUp(): void
    {
        self::bootKernel();
        $cacheDir = self::getContainer()->getParameter('kernel.cache_dir');
        $this->store = new Store($cacheDir.'/http_cache');

        // Hors contexte HTTP (comme ici, ou en CLI/worker réel — voir la config `default_uri` sous
        // `when@prod` dans config/packages/routing.yaml), le routeur générerait des URLs absolues
        // sur son hôte par défaut (`localhost`), qui ne correspondraient jamais à ce que purge()
        // doit effacer. On simule ici le même contexte que la production.
        self::getContainer()->get(UrlGeneratorInterface::class)->getContext()->setHost('afrique-actualites.com');
        self::getContainer()->get(UrlGeneratorInterface::class)->getContext()->setScheme('https');
    }

    public function testInvalidatingAnArticlePurgesHomeAndItsCountryPages(): void
    {
        $country = new Country('SN', 'Sénégal', 'Senegal');
        $country->setActive(true);
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $article = new Article('Titre', 'https://example.com/a', $feed, new \DateTimeImmutable());
        $article->addCountry($country);

        $homeFr = Request::create('https://afrique-actualites.com/fr/');
        $this->store->write($homeFr, new Response('cached'));
        $countryFr = Request::create('https://afrique-actualites.com/fr/pays/SN');
        $this->store->write($countryFr, new Response('cached'));

        self::getContainer()->get(PublicationCacheInvalidator::class)->invalidateArticle($article);

        self::assertNull($this->store->lookup($homeFr));
        self::assertNull($this->store->lookup($countryFr));
    }

    public function testInvalidatingACountrySynthesisPurgesItsOwnPage(): void
    {
        $country = new Country('CI', "Côte d'Ivoire", 'Ivory Coast');
        $weekStart = new \DateTimeImmutable('2026-11-24');
        $synthesis = Synthesis::forCountry($country, Language::FRENCH, $weekStart, $weekStart->modify('+7 days'));

        $synthesisFr = Request::create('https://afrique-actualites.com/fr/synthese/ci/2026-11-24');
        $this->store->write($synthesisFr, new Response('cached'));

        self::getContainer()->get(PublicationCacheInvalidator::class)->invalidateSynthesis($synthesis);

        self::assertNull($this->store->lookup($synthesisFr));
    }

    public function testInvalidatingARegionalSynthesisNeverAttemptsACountryPurge(): void
    {
        $weekStart = new \DateTimeImmutable('2026-11-24');
        $synthesis = Synthesis::forRegion(Region::WEST_AFRICA, Language::FRENCH, $weekStart, $weekStart->modify('+7 days'));

        $regionFr = Request::create('https://afrique-actualites.com/fr/synthese/afrique-ouest/2026-11-24');
        $this->store->write($regionFr, new Response('cached'));

        // Aucun pays à purger pour une synthèse régionale (`getCountry()` est `null`) — l'appel ne
        // doit pas lever d'exception, et doit tout de même purger sa propre page de région.
        self::getContainer()->get(PublicationCacheInvalidator::class)->invalidateSynthesis($synthesis);

        self::assertNull($this->store->lookup($regionFr));
    }
}
