# Licences des dépendances

GEDv2 est un produit propriétaire ; il n'intègre **aucune GPL** (licence copyleft forte).
Les dépendances sont des bibliothèques liées, sous MIT, BSD, Apache ou LGPL, compatibles
avec une distribution propriétaire. LGPL est admise : la bibliothèque reste remplaçable et
n'impose pas de publier le code de l'application.

Fichier généré, jamais modifié à la main. Commande reproductible (aucune date, aucun réseau) :

```sh
php tools/banc/licences.php
```

Contrôle de fraîcheur et de conformité (sortie ≠ 0 si divergence) :

```sh
php tools/banc/licences.php --verifier
```

## PHP — 77 paquets (`composer.lock`)

| Paquet | Version | Licence | Portée |
|---|---|---|---|
| `fig/http-message-util` | 1.1.5 | MIT | production |
| `guzzlehttp/psr7` | 2.13.1 | MIT | production |
| `laravel/serializable-closure` | v2.1.0 | MIT | production |
| `myclabs/deep-copy` | 1.14.0 | MIT | développement |
| `nikic/fast-route` | 1.3.1 | BSD-3-Clause | production |
| `nikic/php-parser` | v5.9.0 | BSD-3-Clause | développement |
| `phar-io/manifest` | 2.0.4 | BSD-3-Clause | développement |
| `phar-io/version` | 3.2.1 | BSD-3-Clause | développement |
| `php-di/invoker` | 2.3.7 | MIT | production |
| `php-di/php-di` | 7.1.1 | MIT | production |
| `phpmailer/phpmailer` | v7.5.0 | LGPL-2.1-only | production |
| `phpstan/phpstan` | 2.2.16 | MIT | développement |
| `phpunit/php-code-coverage` | 11.0.12 | BSD-3-Clause | développement |
| `phpunit/php-file-iterator` | 5.1.1 | BSD-3-Clause | développement |
| `phpunit/php-invoker` | 5.0.1 | BSD-3-Clause | développement |
| `phpunit/php-text-template` | 4.0.1 | BSD-3-Clause | développement |
| `phpunit/php-timer` | 7.0.1 | BSD-3-Clause | développement |
| `phpunit/phpunit` | 11.5.56 | BSD-3-Clause | développement |
| `psr/container` | 2.0.2 | MIT | production |
| `psr/event-dispatcher` | 1.0.0 | MIT | production |
| `psr/http-factory` | 1.1.0 | MIT | production |
| `psr/http-message` | 2.0 | MIT | production |
| `psr/http-server-handler` | 1.0.2 | MIT | production |
| `psr/http-server-middleware` | 1.0.2 | MIT | production |
| `psr/log` | 3.0.2 | MIT | production |
| `psr/simple-cache` | 3.0.0 | MIT | production |
| `ralouphie/getallheaders` | 3.0.3 | MIT | production |
| `sebastian/cli-parser` | 3.0.2 | BSD-3-Clause | développement |
| `sebastian/code-unit` | 3.0.3 | BSD-3-Clause | développement |
| `sebastian/code-unit-reverse-lookup` | 4.0.1 | BSD-3-Clause | développement |
| `sebastian/comparator` | 6.3.3 | BSD-3-Clause | développement |
| `sebastian/complexity` | 4.0.1 | BSD-3-Clause | développement |
| `sebastian/diff` | 6.0.2 | BSD-3-Clause | développement |
| `sebastian/environment` | 7.2.1 | BSD-3-Clause | développement |
| `sebastian/exporter` | 6.3.2 | BSD-3-Clause | développement |
| `sebastian/global-state` | 7.0.2 | BSD-3-Clause | développement |
| `sebastian/lines-of-code` | 3.0.1 | BSD-3-Clause | développement |
| `sebastian/object-enumerator` | 6.0.1 | BSD-3-Clause | développement |
| `sebastian/object-reflector` | 4.0.1 | BSD-3-Clause | développement |
| `sebastian/recursion-context` | 6.0.3 | BSD-3-Clause | développement |
| `sebastian/type` | 5.1.3 | BSD-3-Clause | développement |
| `sebastian/version` | 5.0.2 | BSD-3-Clause | développement |
| `shipmonk/dead-code-detector` | 1.5.0 | MIT | développement |
| `slim/psr7` | 1.8.0 | MIT | production |
| `slim/slim` | 4.15.3 | MIT | production |
| `staabm/side-effects-detector` | 1.0.5 | MIT | développement |
| `symfony/console` | v8.0.15 | MIT | production |
| `symfony/deprecation-contracts` | v3.8.1 | MIT | production |
| `symfony/polyfill-ctype` | v1.37.0 | MIT | production |
| `symfony/polyfill-iconv` | v1.37.0 | MIT | production |
| `symfony/polyfill-intl-grapheme` | v1.43.3 | MIT | production |
| `symfony/polyfill-intl-normalizer` | v1.43.0 | MIT | production |
| `symfony/polyfill-mbstring` | v1.43.3 | MIT | production |
| `symfony/polyfill-php80` | v1.37.0 | MIT | production |
| `symfony/service-contracts` | v3.8.1 | MIT | production |
| `symfony/string` | v8.0.15 | MIT | production |
| `theseer/tokenizer` | 1.3.1 | BSD-3-Clause | développement |
| `twig/twig` | v3.31.1 | BSD-3-Clause | production |
| `yiisoft/access` | 2.0.2 | BSD-3-Clause | production |
| `yiisoft/arrays` | 3.2.2 | BSD-3-Clause | production |
| `yiisoft/cache` | 3.2.0 | BSD-3-Clause | production |
| `yiisoft/db` | 2.1.0 | BSD-3-Clause | production |
| `yiisoft/db-migration` | 2.2.0 | BSD-3-Clause | production |
| `yiisoft/db-mysql` | 2.0.0 | BSD-3-Clause | production |
| `yiisoft/files` | 2.1.1 | BSD-3-Clause | production |
| `yiisoft/friendly-exception` | 1.2.1 | BSD-3-Clause | production |
| `yiisoft/i18n` | 1.2.3 | BSD-3-Clause | production |
| `yiisoft/injector` | 1.2.2 | BSD-3-Clause | production |
| `yiisoft/network-utilities` | 1.2.2 | BSD-3-Clause | production |
| `yiisoft/rbac` | 2.1.2 | BSD-3-Clause | production |
| `yiisoft/rbac-db` | 2.1.0 | BSD-3-Clause | production |
| `yiisoft/strings` | 2.8.0 | BSD-3-Clause | production |
| `yiisoft/translator` | 3.2.2 | BSD-3-Clause | production |
| `yiisoft/validator` | 2.6.2 | BSD-3-Clause | production |
| `zbateson/mail-mime-parser` | 3.0.9 | BSD-2-Clause | production |
| `zbateson/mb-wrapper` | 2.0.1 | BSD-2-Clause | production |
| `zbateson/stream-decorators` | 2.1.1 | BSD-2-Clause | production |

## JavaScript — 3 paquets (`package-lock.json`)

| Paquet | Version | Licence | Portée |
|---|---|---|---|
| `@playwright/test` | 1.63.0 | Apache-2.0 | développement |
| `playwright` | 1.63.0 | Apache-2.0 | développement |
| `playwright-core` | 1.63.0 | Apache-2.0 | développement |

Les paquets de développement ne sont pas déployés chez le client ; ils figurent ici pour que
l'audit porte sur l'arbre complet, sans angle mort.
