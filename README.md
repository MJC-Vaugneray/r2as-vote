# R2AS Vote

Un outil simple pour organiser des votes en ligne sans inscription, créé pour le réseau R2AS.
Symfony 7.4, PHP 8.5 (FrankenPHP), PostgreSQL 17, Tailwind.

## Fonctionnement

- Créer un vote envoie par email un **lien d'administration** (`/param-vote/<uuid>`). Il n'y a pas de comptes : qui possède le lien administre le vote.
- L'organisateur ajoute des propositions et des votants, un par un ou par import CSV. Chaque votant reçoit un **lien personnel** (`/vote/<uuid>`).
- Un votant répond pour, contre ou abstention, avec un poids de 1 à 10 voix. Une réponse est définitive : la base refuse un second vote.
- Les UUID sont des secrets : ne pas les journaliser ni les partager.

## Développement

```sh
docker compose run --rm --no-deps --entrypoint composer --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer frankenphp install
docker compose up -d --build
```

- Application : http://localhost:8080
- Emails (aucun ne part réellement) : http://localhost:8025

`var/` doit être inscriptible par le conteneur (`chmod -R a+rwX var`).

## Tests

Les tests vident la base `r2as_vote_test`, distincte de celle de développement.

```sh
docker compose exec postgres createdb -U r2as r2as_vote_test
alias t='docker compose exec -e APP_ENV=test -e MAILER_DSN=null://null -e PUBLIC_URL=https://vote.r2as.org -e "DATABASE_URL=postgresql://r2as:r2as@postgres:5432/r2as_vote_test?serverVersion=17&charset=utf8" frankenphp'
t php bin/console doctrine:migrations:migrate -n
t php bin/phpunit
t vendor/bin/phpstan analyse --memory-limit=1G
```

La CI joue ces contrôles et `composer audit` avant de construire l'image.

## Production

L'image `ghcr.io/asso-syntac/r2as-vote` applique les migrations au démarrage.

| Variable | Rôle |
| --- | --- |
| `APP_SECRET` | Secret de l'application, **à définir** (`change-me` par défaut dans `.env`) |
| `DATABASE_URL` | Connexion PostgreSQL |
| `MAILER_DSN` / `MAILER_FROM` | Envoi des emails et expéditeur |
| `PUBLIC_URL` | Adresse mise dans les emails, sans `/` final (défaut : `https://vote.r2as.org`) |
| `SENTRY_DSN` | Suivi des erreurs (facultatif) |
| `TRUSTED_PROXIES` | Proxys de confiance (défaut : réseaux privés) |

Ports : `80` (application, `/healthz`, `/metrics-app`) et `2019` (`/metrics` de Caddy, à ne pas exposer publiquement).

## Commandes

```sh
php bin/console app:events:list            # votes et liens d'administration
php bin/console app:events:stats [uuid]    # vue d'ensemble, ou détail d'un vote
php bin/console app:events:close <uuid>    # clore (--reopen pour rouvrir)
php bin/console app:events:purge --dry-run # supprimer les votes de plus de 730 jours
```

## Licence

Logiciel libre publié sous licence WTFPLv2.
