# État du projet — rivierematthieu.com

> À ouvrir en premier dans une nouvelle session : ce qui est en ligne, ce qui vient de changer, ce qui reste.
> L'architecture, les conventions et les règles sont dans `CLAUDE.md` et ne sont pas répétées ici.

Mis à jour le **2027-01-01**.

---

## 1. En bref

- Le site est **en production** sur `https://rivierematthieu.com` (Hostinger mutualisé). Premier déploiement enregistré le 2026-05-15, puis `./deploy.sh` à chaque mise à jour.
- Pour savoir ce qui est en ligne : dernière ligne de `var/log/releases.log` sur le serveur (date + commit).
- Le parcours complet est en ligne : demande de devis ou devis par téléphone → validation → signature → paiement Stripe (acompte + premier mois).
- La CI (`.github/workflows/ci.yml`) tourne sur chaque PR : `composer audit`, migrations, fixtures, PHPUnit, vue-tsc, Vitest, build, Playwright.

### Versions

Les versions exactes sont dans `composer.lock` et `package-lock.json`. Au 2027-01-01 : PHP 8.4, Symfony 8.2, Doctrine ORM 3.8, MariaDB 10.11+, Vue 3.5, Vue Router 5, Pinia 4, vue-i18n 11, Vite 8, PHPUnit 13, Vitest 5, Playwright 1.66.

**Gardées volontairement en arrière, ne pas mettre à jour** : `stripe/stripe-php` 15.10, `typescript` 5.9, `sass` 1. Le compte Stripe utilise la version d'API `2026-04-22.dahlia`.

### Tests (2027-01-01)

| Suite | Tests |
|---|---|
| PHPUnit (unitaires + intégration) | 326 |
| Vitest | 117 |
| Playwright (E2E, FR et EN) | 19 |

17 migrations Doctrine.

---

## 2. Ce qui existe

| Domaine | Contenu |
|---|---|
| Vitrine FR/EN | accueil, forfaits, fiche d'un forfait, profil, contact, mentions légales, CGV, `/nemotron-mcp`, sitemap et image de partage dynamiques |
| Devis | formulaire en 4 étapes, validation ou refus par l'admin, lien de paiement de 30 jours, signature électronique, PDF signé archivé, paiement |
| Devis par téléphone | `/admin/quotes/new`, prérempli par l'outil de prospection local |
| Abonnements | alerte à Matthieu quand le premier paiement ou une mensualité est refusé, ou quand l'abonnement prend fin |
| Désabonnement LCAP | lien signé dans chaque courriel de devis, page de confirmation, envoi refusé aux adresses désabonnées |
| Réservation d'appel | depuis l'accueil |
| Admin (FR) | tableau de bord, devis, rappels, messages, abonnements, sites clients, vue agrégée, profil |
| Super-admin | santé, statistiques et admins des sites clients, côté central (voir §4) |

Détails : `docs/STRIPE.md` (paiement), `docs/DEPLOY.md` (serveur), `docs/CENTRAL_DASHBOARD_BRIEF.md` (super-admin), `docs/ADD_PUBLIC_PAGE.md` (nouvelle page).

---

## 3. Derniers changements (2027-01-01)

Déployé ce jour-là (PR #18 à #23) : dépendances à jour, heure des rendez-vous téléphoniques enregistrée en UTC, alerte quand une mensualité est refusée.

Déployé le soir même (commit `c1ce29c`, PR #24 à #27) :

- **Abonnement terminé** (PR #25) : l'événement Stripe `customer.subscription.deleted` passe le devis à « Annulé », le retire des revenus mensuels et envoie un courriel à Matthieu. Le client ne reçoit rien du site. Les événements rejoués ou arrivés dans le désordre sont gérés. Le webhook réel reçoit cet événement depuis le 2027-01-01.
- **Petites corrections** (PR #24) : dates des courriels à l'admin en français et à l'heure du Québec ; `www.rivierematthieu.com` redirigé en 301 ; plus de ligne ajoutée à `var/log/deprecation.log` à chaque visite.
- **Anglais** (PR #26) : options des forfaits et biographie traduites, champ « Biographie (anglais) » dans l'admin, migration `Version20270101000000`.

Déployé ensuite, le même soir (commit `e4c8164`, PR #29) :

- **Paiement Stripe** : mensuel toujours facturé au montant signé (les `Price` ne servent plus), carte seulement (plus de Klarna), acompte enregistré seulement si l'argent est reçu, devis `active` même après une première carte refusée, courriel « Premier paiement refusé » distinct de la mensualité refusée.

---

## 4. Ce qui reste

### À faire par Matthieu

- **Tâches cron** `app:health:check-all` et `app:stats:sync-yesterday` : à créer dans hPanel quand il y aura un site client à superviser (`docs/DEPLOY.md` §10).

### Côté sites clients (super-admin)

Le côté central appelle ces adresses sur chaque site client, qui doit les fournir : `GET /api/super-admin/health`, `GET /api/super-admin/stats/summary`, `GET` et `POST /api/super-admin/admins`, `POST /api/super-admin/admins/{id}/enable` ou `/disable`.

### Limites connues

- Devis par téléphone : l'entreprise est obligatoire, donc pas de devis à un particulier.
- Désabonnement : l'admin ne peut pas le lever ; seule une nouvelle demande de la personne sur le site le fait.
- Désabonnement : la date du message « Cette adresse s'est désabonnée le… » (admin) est en UTC. Elle peut donc avancer d'un jour en soirée.
- Loi 25 : les adresses jamais désabonnées (`EmailRecipient`) sont gardées sans limite de durée.
- Quand un envoi échoue, l'erreur enregistrée dans les journaux peut contenir l'adresse du client.
- La page `/desabonnement/…` n'a pas de balise `noindex` (les pages de paiement et de confirmation en ont une).
- Les options des forfaits se modifient par migration, pas dans l'admin.

### Idées, sans urgence

- Ajouter `/forfaits/{slug}` au sitemap, et la vraie date de modification (`lastmod` vaut toujours la date du jour).
- Image de partage (`/og.png`) : utiliser Bricolage Grotesque au lieu de DejaVu Sans.
- Vérifier dans la CI que `fr.json` et `en.json` ont les mêmes clés.

---

## 5. Pièges

- `config/reference.php`, `config/schema.json` et `tsconfig.tsbuildinfo` se modifient tout seuls : **ne pas les committer**.
- `exemple.rivierematthieu.com` et `periples.rivierematthieu.com` sont dans des sous-dossiers du même `public_html`. Une règle du `.htaccess` racine doit viser un nom d'hôte exact. Après un déploiement qui y touche, vérifier ces deux sites et le webhook.
- Cloudflare est devant le site et garde `robots.txt` jusqu'à 4 h : après un déploiement, vérifier avec un paramètre (`/robots.txt?v=2`).
- `doctrine:fixtures:load` sans `--append` **vide la base**. Les devis des tests E2E se chargent avec `--group=e2e --append`.
- Avec `php -S`, les variables d'environnement du terminal ne remplacent pas `.env.local` : le serveur utilise alors la base locale.
- Dans un test, les courriels s'accumulent d'une requête à l'autre (Symfony 8.2) : compter le total, pas ceux de la dernière requête.
- Le dépôt est public : aucun secret ni donnée de client dans le code, les PR ou la documentation.

---

## 6. Avant une PR

```bash
php bin/phpunit
npm test
npm run type-check
npm run build
```

Ensuite, attendre la CI. Déploiement : `./deploy.sh --dry-run`, puis `./deploy.sh` (`docs/DEPLOY.md` §15).
