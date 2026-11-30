<?php

use App\Kernel;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    $kernel = new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);

    // Cache HTTP plein-page (§6.1, §7.2 du document de design) : uniquement en production, où les
    // réponses marquées `public`/`s-maxage` par `PublicPageCacheSubscriber` peuvent réellement être
    // servies sans repasser par PHP/MySQL. En dev/test, le kernel nu reste inchangé.
    return 'prod' === $context['APP_ENV'] ? new HttpCache($kernel) : $kernel;
};
