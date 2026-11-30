<?php

namespace App\Shared\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Éligibilité au cache HTTP plein-page (§6.1, §7.2b du document de design "Refonte de la page
 * d'accueil : actu du jour, carte pays, favoris, cache") : marque `Cache-Control: public,
 * s-maxage=<ttl>` sur les réponses des pages publiques anonymes, pour que le kernel `HttpCache`
 * (activé en production uniquement, voir `public/index.php`) puisse les servir sans repasser par
 * PHP/MySQL.
 *
 * Volontairement restrictif plutôt que l'inverse : seules les routes listées, en GET, réussies
 * (le cache ne doit jamais figer une erreur), et seulement si la requête ne porte aucun cookie de
 * session — `hasPreviousSession()` ne vérifie que la *présence* du cookie, jamais sa validité, ce
 * qui est volontaire : un cookie expiré/corrompu doit simplement faire échouer l'authentification
 * plus loin dans la pile, pas empêcher cette vérification bon marché de s'exécuter. Un
 * contributeur connecté ou un visiteur venant de s'inscrire à la newsletter (flash de
 * `NewsletterController::subscribe`) porte ce cookie et reçoit donc toujours un rendu live — voir
 * §10 du document de design.
 *
 * `base.html.twig` lit `app.flashes(...)` sur *chaque* page (même sans message à afficher), ce qui
 * démarre la session Symfony et déclenche par défaut le filet de sécurité générique
 * d'`AbstractSessionListener` : celui-ci écrase `Cache-Control` en `private, must-revalidate` dès
 * qu'une session a été touchée pendant la requête, qu'elle ait servi à quelque chose ou non. Pour
 * un visiteur sans cookie de session entrant (notre condition ci-dessus) et sans flash à afficher,
 * cette session ne contient jamais rien d'utilisateur et n'est de toute façon jamais persistée
 * (aucun `Set-Cookie` envoyé dans ce cas — voir `AbstractSessionListener::onKernelResponse()`) :
 * on peut donc explicitement désactiver ce filet pour les réponses qu'on vient de décider
 * cacheables, via l'en-tête d'échappement documenté par la classe elle-même.
 */
final class PublicPageCacheSubscriber implements EventSubscriberInterface
{
    private const CACHEABLE_ROUTES = [
        'app_home',
        'app_country_index',
        'app_country_show',
        'app_synthesis_index',
        'app_synthesis_show',
    ];

    public function __construct(
        #[Autowire('%page_cache.ttl%')] private readonly int $ttl,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onKernelResponse'];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$request->isMethod('GET')
            || !$response->isSuccessful()
            || $request->hasPreviousSession()
            || !\in_array($request->attributes->get('_route'), self::CACHEABLE_ROUTES, true)
        ) {
            return;
        }

        $response->setPublic();
        $response->setSharedMaxAge($this->ttl);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, true);
    }
}
