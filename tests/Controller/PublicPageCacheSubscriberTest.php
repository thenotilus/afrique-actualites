<?php

namespace App\Tests\Controller;

use App\User\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Éligibilité au cache plein-page (§7.2b du document de design) : une réponse publique anonyme
 * sur une des cinq routes couvertes est marquée `public`/`s-maxage`, mais jamais pour un visiteur
 * connecté (cookie de session présent), une méthode non-GET, ou une route hors périmètre.
 */
final class PublicPageCacheSubscriberTest extends WebTestCase
{
    private ?EntityManagerInterface $entityManager = null;

    protected function tearDown(): void
    {
        if (null !== $this->entityManager) {
            $schemaTool = new SchemaTool($this->entityManager);
            $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
            $schemaTool->dropSchema($metadata);
        }

        parent::tearDown();
    }

    public function testAnonymousHomeResponseIsPubliclyCacheable(): void
    {
        $client = $this->bootClientWithSchema();
        $client->request('GET', '/fr/');

        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('public'));
        self::assertSame('300', $client->getResponse()->headers->getCacheControlDirective('s-maxage'));
    }

    public function testLoggedInVisitorHomeResponseIsNotPubliclyCacheable(): void
    {
        $client = $this->bootClientWithSchema();
        $this->createUser('lecteur@example.com');

        // `filter('form')->first()` attraperait le formulaire de recherche du header (rendu
        // avant celui de connexion sur toute page publique) : on cible le bon via son bouton.
        $crawler = $client->request('GET', '/fr/connexion');
        $form = $crawler->selectButton('Se connecter')->form([
            '_username' => 'lecteur@example.com',
            '_password' => 'password1234',
        ]);
        $client->submit($form);
        $client->followRedirect();

        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testSearchResponseIsUntouched(): void
    {
        $client = $this->bootClientWithSchema();
        $client->request('GET', '/fr/recherche');

        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testPostToACacheableRouteIsNeverMarkedPubliclyCacheable(): void
    {
        // app_home ne restreint pas sa route à GET : un POST atteint donc bien
        // ArticleController::home(). C'est la garde du subscriber lui-même (pas le routage) qui
        // doit empêcher la mise en cache.
        $client = $this->bootClientWithSchema();
        $client->request('POST', '/fr/');

        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    private function createUser(string $email): User
    {
        $user = new User($email);
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, 'password1234'));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function bootClientWithSchema(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        $client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->createSchema($metadata);

        return $client;
    }
}
