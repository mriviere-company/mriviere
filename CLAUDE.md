# CLAUDE.md

Ce fichier guide Claude Code lorsqu'il intervient sur ce dépôt. Il décrit le **vrai** projet.

## Vue d'ensemble du projet

**rivierematthieu.com** (en ligne, hébergé chez Hostinger) est le site personnel et la vitrine commerciale de Matthieu Rivière, **travailleur autonome au Québec (Canada)**. Le site est **bilingue français + anglais**, sert à la fois de présentation commerciale et de démonstration des compétences techniques du propriétaire — il n'est pas réutilisé pour d'autres clients.

Stack :

| Domaine | Outils |
|---|---|
| Backend | PHP 8.4, **Symfony 8.2**, Doctrine ORM 3, MariaDB 10.11+ |
| Frontend | Vue 3.5 SPA **autonome** (Composition API + TypeScript strict), Vue Router 5, Pinia 4, **vue-i18n 11**, Vite 8 |
| Architecture front | **Atomic Design** (`atoms/molecules/organisms`) + design system maison (tokens SCSS + composants `Ui*`) |
| Architecture back | Symfony orienté **SOLID** : controllers fins, services à responsabilité unique, DTOs validés, repositories Doctrine, dépendances injectées par interface quand pertinent |
| Build | `vite-plugin-symfony` + `pentatrion/vite-bundle` 8.2 (résolution d'assets uniquement, pas de templating Twig pour la SPA) |
| Styles | SCSS + CSS custom properties (zéro framework CSS externe), **mobile-first** |
| Paiement | Stripe Checkout (mode `subscription` ; acompte 50 % en ligne ponctuelle de la session) — devise **CAD ($)** |
| PDF | `dompdf/dompdf` 3 — gabarits Twig `templates/pdf/` (devis signé), police DejaVu Sans embarquée, `isRemoteEnabled=false` |
| Hébergement | Hostinger mutualisé (PHP + MariaDB) |
| Tests | PHPUnit 13, Vitest 5, Playwright |

Périmètre fonctionnel :

- **Vitrine publique bilingue** (URLs canoniques en FR, locale persistée en `localStorage`) : accueil, forfaits (Starter 1 199 $ + 59 $/mois, Standard 2 099 $ + 79 $/mois, Premium 3 499 $ + 99 $/mois), profil, contact, devis multi-étapes, mentions légales, CGV.
- **Devis structuré et validé avant paiement** : formulaire 4 étapes pré-rempli depuis `?pkg=...`, calcul du total côté serveur, **aucun paiement à l'envoi**. Matthieu accepte (forfait/montants modifiables + message) ou refuse depuis l'admin ; accepté → courriel avec lien sécurisé (30 jours) vers `/devis/paiement/{id}` (« Votre devis ») → signature électronique (case + nom saisi + signature tracée) → PDF signé envoyé et archivé → paiement Stripe Checkout en CAD.
- **Devis par téléphone** : après un appel de prospection, l'outil local (`~/prospection`, dépôt séparé) ouvre `/admin/quotes/new#prefill=…` ; le fragment (JSON base64url `{v:1, company, name, email, phone, locale, package, one_shot, monthly, description}` ; les quatre dernières clés viennent de l'offre chiffrée de l'outil et sont facultatives) ne part jamais au serveur, le routeur le retire de l'adresse. Le devis est créé directement « accepté » (`origin = phone`) et part avec le courriel « Suite à notre conversation téléphonique » (FR/EN). Refuser un devis par téléphone le clôt sans courriel.
- **Désabonnement LCAP** : chaque courriel de devis porte un lien signé « Ne plus recevoir de courriels » vers `/desabonnement/{id}/{signature}` ; ouvrir la page ne change rien, seul « Confirmer » désabonne (les filtres anti-spam ouvrent les liens). Une adresse désabonnée ne reçoit plus aucun devis (création et re-validation refusées en 409), sauf si la personne refait elle-même une demande sur le site. Matthieu reçoit une alerte par courriel.
- **Réservation d'appel** (`CallbackRequest`) : modal accessible depuis l'accueil uniquement, créneau via `<input type="datetime-local">`, e-mail facultatif, anti-spam honeypot.
- **Stripe** : acompte 50 % = ligne ponctuelle de la session Checkout (mode `subscription`), payée avec le premier mois de l'abonnement, après validation et signature du devis (devise `cad`). Quand l'abonnement prend fin dans Stripe, le devis passe à « Annulé » et Matthieu reçoit un courriel ; le site n'écrit pas au client.
- **Back-office** (français uniquement, usage perso) : auth Symfony Security, dashboard, devis, messages contact, demandes d'appel, abonnements (lecture seule via API Stripe), édition du contenu profil.
- **Super-admin / central dashboard** (`ManagedSite`) : pings JWT EdDSA vers les clones clients pour suivre leur santé. Voir `docs/CENTRAL_DASHBOARD_BRIEF.md`.

## Identité visuelle

**Nom de marque** : « Studio de développement web — Matthieu Rivière ».
**Symbole** : badge filaire avec hexagone bleu (fichiers SVG dans `public/img/mriviere-mark.svg` clair / `mriviere-mark-inverse.svg` sombre, plus exports PNG en 32/64/180/512/1080 px pour favicons et OG image).

**Palette** (priorité décroissante, déclarée dans `assets/styles/tokens.scss`) :

| Nom | Hex | Rôle light mode | Rôle dark mode |
|---|---|---|---|
| **Navy** | `#0F2A5F` | accent principal (`--color-accent`) | sub-accent (`--color-accent-2`) |
| **Cobalt** | `#2B5BD7` | accent secondaire (`--color-accent-2`) | accent principal (Navy est trop sombre sur Ink) |
| **Ink** | `#0A0E1A` | texte (`--color-text`) | fond (`--color-bg`) |
| **Paper** | `#FAFAF7` | fond (`--color-bg`) | texte (`--color-text`) |

Le swap Navy/Cobalt entre light et dark est fait dans `tokens.scss` via les surcharges `[data-theme='dark']` — toujours utiliser `var(--color-accent)` et `var(--color-accent-2)` dans les composants, jamais les hex en dur.

**Contraste** : tout texte tient au moins 4,5:1 sur sa surface, dans les deux thèmes. Le texte, les liens et les icônes en couleur d'accent passent par `--color-accent-text` (survol `--color-accent-text-hover`), qui tient 4,5:1 sur `bg`, `bg-soft`, `bg-elev` et `accent-soft` ; `--color-accent` est réservé aux fonds (boutons, blanc dessus), aux bords et au focus.

Status colors (success/warn/danger) gardent leurs couleurs sémantiques classiques (vert/ambre/rouge) — distinctes de la marque pour rester reconnaissables.

**Typographie** :
- Display (titres, identitaire) : **Bricolage Grotesque Variable** (`@fontsource-variable/bricolage-grotesque`).
- Corps : **Inter Variable**.
- Mono (eyebrows, code, étiquettes) : `ui-monospace` system fallback chain.

Toujours passer par `var(--font-display)`, `var(--font-body)`, `var(--font-mono)` — jamais déclarer une font-family en dur dans un composant.

**Animations** : View Transitions API (Chrome 115+) entre les pages, en simple fondu enchaîné (ancienne page en fondu sortant 150 ms, nouvelle en fondu entrant 200 ms, sans délai ni mouvement ; repli `<Transition name="page">` identique dans `App.vue`). Une seule entrée au chargement : le héros de l'accueil, qui apparaît en fondu avec une montée de `--motion-rise` (8 px) sur `--transition-slow` (400 ms), et rien sous `prefers-reduced-motion: reduce`. Pas de scroll-snap ni d'apparition en cascade au défilement : tout le contenu est visible tout de suite, et chaque section prend la hauteur de son contenu.

**Règles visuelles** (issues du nettoyage de décembre 2026, à ne pas défaire) :
- Pas de texte en dégradé, pas de taches floues en fond, pas d'ombres colorées (`glow`, halos). La profondeur passe par les surfaces (`--color-bg-soft`, `--color-bg-elev`) et les filets `--color-border`.
- Étiquettes en casse normale (`.eyebrow`, titres de colonnes, en-têtes de tableau, tags) : mono, espacement `0.02em`, jamais `text-transform: uppercase`. Les sigles s'écrivent tels quels dans le texte (TPS/TVQ, CAD, PDF). Les noms de forfaits sont en casse de titre en base (`Starter`, `Standard`, `Premium`).
- Boutons arrondis avec `--radius-control` (10 px), jamais en pilule.
- Pas de soulèvement au survol (`translateY`, ombre ajoutée) : seules la couleur du texte, du fond ou du bord changent. Une carte mise en avant se distingue par son bord d'accent, pas par un fond teinté.

## Cadre fiscal et légal — Québec

- TPS/TVQ : « petit fournisseur » (revenus < 30 000 $ CAD / 4 trimestres) → pas de perception. Mention sur les factures : « TPS/TVQ non applicable — petit fournisseur ».
- Devise : **CAD ($)** uniquement. Stripe Account doit être au Canada.
- Loi applicable : droit civil québécois ; **Loi 25** (anciennement loi 64) pour la protection des renseignements personnels — pas le RGPD européen.
- Adresse légale : `3915 Croissant Olivier, Brossard (Québec) J4Y 2L2`. NEQ `2279489522`. Téléphone `+1 438 367 8089`.

## Internationalisation (i18n)

- **Bibliothèque** : `vue-i18n` v11 en mode Composition API. Configuration dans `assets/i18n/index.ts`.
- **Locales** : `fr` (par défaut) et `en`. Fichiers JSON dans `assets/locales/{fr,en}.json`.
- **Routes** : **URLs plates en français canonique**. Seule la home a trois variantes pour le SEO et le sitemap :
  - `/` → home, locale détectée via `localStorage` puis `navigator.language`, fallback `fr`.
  - `/fr` → home, force la locale `fr` (utilisée par hreflang/sitemap).
  - `/en` → home, force la locale `en` (utilisée par hreflang/sitemap).
  - Pages internes : `/forfaits`, `/profil`, `/devis`, `/contact`, `/mentions-legales`, `/cgv`, `/nemotron-mcp` (projet open source, lien dans le pied de page) — pas de préfixe locale, la locale vient de `localStorage`.
  - `/desabonnement/{id}/{signature}` : page du lien de désabonnement des courriels de devis ; la locale vient du `?locale=` du lien.
- **Helpers** dans `assets/router/index.ts` : `localePath('home' | 'pricing' | …)` retourne le slug FR canonique. `switchLocale(targetLocale)` met à jour la locale sans naviguer.
- **Détection initiale** : exact `/fr` ou `/en` dans le path → `localStorage` (`mriviere.locale`) → `navigator.language` → fallback `fr`.
- **Composants** : tout texte affiché passe par `t('clé')`. Jamais de chaîne FR ou EN en dur dans un `.vue`.
- **Textes venant de la base** (options des forfaits, biographie) : `localizedText(français, anglais)` dans `@/i18n` ; un texte anglais vide affiche le français. Anglais dans `Package.features[].labelEn` (modifiable par migration seulement) et `ProfileContent.bioEn` (modifiable dans l'admin).
- **Devises** : helper `formatMoney(cents)` dans `@/i18n` qui formate en `$ CAD` selon la locale (`fr-CA` ou `en-CA`).
- **SEO** : `/sitemap.xml` (servi par `SeoController`) liste les variantes `/`, `/fr`, `/en` avec balises `xhtml:hreflang`. `public/robots.txt` autorise tout et pointe vers le sitemap.

L'admin (`/admin/*`) reste en français — c'est l'interface du propriétaire.

---

## Commandes courantes

### Développement local

```bash
# Backend
symfony server:start              # https://localhost:8000
php bin/console cache:clear
php bin/console debug:router

# Frontend
npm run dev                       # Vite hot reload sur http://localhost:5173
npm run build                     # build production dans public/build
npm run type-check                # vue-tsc

# Base de données
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
php bin/console doctrine:fixtures:load --append=false
```

Script de bootstrap rapide : `./start-local.sh` (crée la BD si nécessaire, joue les migrations + fixtures, lance Vite et le serveur Symfony en parallèle).

### Tests

```bash
# PHPUnit (326 tests au 2027-01-01 : unitaires + intégration)
# Tests d'intégration utilisent dama/doctrine-test-bundle : chaque test est
# wrappé dans une transaction rollback à la fin → écritures DB invisibles
# entre tests. AdminWebTestCase fournit un client authentifié.
php bin/phpunit
php bin/phpunit --filter testCreateQuote

# Vitest (Vue/TS — 117 tests au 2027-01-01)
npm test
npm run test:watch

# E2E Playwright (19 tests au 2027-01-01, requiert Symfony server actif)
APP_ENV=prod symfony server:start --port=8000 --no-tls --daemon
# Fixtures E2E (devis pending/accepted avec jeton connu) à charger avant Playwright
php bin/console doctrine:fixtures:load --group=e2e --append --no-interaction
npx playwright test
```

CI complète sur GitHub Actions (`.github/workflows/ci.yml`) : `composer audit` + migrations + fixtures + PHPUnit + vue-tsc + Vitest + build + Playwright. Service MariaDB 10.11 + Symfony CLI installé pour le serveur prod.

### Stripe (dev local — Canada)

```bash
stripe listen --forward-to localhost:8000/stripe/webhook
stripe trigger checkout.session.completed
```

### Super-admin (clés EdDSA)

```bash
# Génération initiale (une seule fois, gitignored)
openssl genpkey -algorithm Ed25519 -out var/keys/super_admin_private.pem
openssl pkey -in var/keys/super_admin_private.pem -pubout -out var/keys/super_admin_public.pem
```

---

## Architecture

### Backend (`src/`)

```
src/
├── Command/            # app:health:check-all (cron 5 min), app:stats:sync-yesterday (cron 04h),
│                       # app:packages:set-stripe-price (sans effet sur le paiement depuis 2027-01, voir docs/STRIPE.md §2.2)
│                       # app:quotes:delete (supprime un devis de test ; sans argument : liste)
│                       # app:admin:set-password (mot de passe admin, saisie masquée ; aucun mot de passe par défaut)
│                       # app:mail:preview <type> <courriel> (aperçu d'un courriel du site ; sans argument valide : liste des types)
├── Config/             # Enums (PackageSlug, QuoteStatus, QuoteOrigin, MessageStatus)
├── Controller/
│   ├── Api/            # Endpoints publics (/api/packages, /api/quotes, /api/contact,
│   │                   #                    /api/callbacks, /api/profile,
│   │                   #                    /api/unsubscribe/{id}/{signature} GET état / POST confirmer)
│   ├── Admin/          # Back-office : Auth, Dashboard, Quote (dont POST /api/admin/quotes = devis par téléphone), Message, Callback,
│   │                   #               Subscription, Profile, ManagedSite, Aggregated, Upload
│   ├── SpaController.php          # Catch-all : émet le HTML d'amorçage de la SPA en PHP
│   │                              # (EntrypointRenderer + CsrfTokenManager) — aucun Twig
│   ├── OgImageController.php      # /og.png dynamique (GD, 1200×630, par route)
│   ├── SeoController.php          # /sitemap.xml dynamique (hreflang)
│   └── StripeWebhookController.php
├── DataFixtures/       # AppFixtures
├── Dto/                # Objets de requête validés
├── Entity/             # AdminUser, Package, Quote, ContactMessage, ProfileContent,
│                       # CallbackRequest, ManagedSite, SiteHealthCheck, SiteDailyStats, EmailRecipient
├── Exception/          # InvalidQuoteTransition, RecipientUnsubscribed (→ 409 dans les controllers),
│                       # InvalidPaymentLink, PaymentLinkExpired, PaymentAlreadyInProgress
├── Repository/         # Repositories Doctrine
├── Security/           # JsonAuthSuccess/Failure handlers
├── Twig/               # Filtres des courriels et du PDF : montants en CAD, dates à l'heure du Québec (quebec_datetime)
├── Util/               # EmailMasker (adresse masquée sur les pages publiques)
└── Service/                       # Services SOLID, 1 responsabilité chacun
    ├── MailerService.php          # locale-aware : quote_client_en si quote.locale = en
    ├── StripeService.php          # currency 'cad', success_url avec ?locale=
    ├── RequestPayloadDeserializer.php
    ├── Legal/
    │   └── CgvProvider.php            # lit config/legal/cgv.{fr,en}.json (page /cgv + annexe du PDF signé)
    ├── Payment/
    │   ├── CheckoutGateway.php        # interface de la session Checkout (implémentée par StripeService)
    │   ├── CheckoutSessionParams.php  # contenu de la session : mensuel + acompte ponctuel
    │   ├── FailedInvoice.php          # paiement refusé (premier ou mensuel), lu dans l'événement Stripe
    │   └── CancelledSubscription.php  # abonnement terminé, lu dans l'événement Stripe
    ├── Quote/
    │   ├── QuoteReviewService.php     # accept()/decline() admin, sous verrou de ligne ; refuse une adresse désabonnée
    │   ├── PhoneQuoteIssuer.php       # issue() : devis par téléphone créé « accepté » + courriel
    │   ├── QuoteSignatureService.php  # sign() : jeton → statut → expiration → preuve + PDF archivé + courriels
    │   └── SignatureImage.php         # valide la signature tracée (data URL PNG ≤ 200 000 octets)
    ├── Unsubscribe/
    │   ├── UnsubscribeLinks.php       # liens signés HMAC (clé dérivée d'APP_SECRET)
    │   └── UnsubscribeList.php        # linkFor() + règle de blocage blockedSince()
    ├── Pdf/
    │   ├── SignedQuotePdfRenderer.php # Twig pdf/signed_quote.html.twig → dompdf (Letter, FR/EN)
    │   └── SignedQuoteArchive.php     # archive write-once des PDF signés (var/signed-quotes/)
    └── SuperAdmin/
        ├── JwtSigner.php          # EdDSA via libsodium
        ├── SuperAdminClient.php   # health, statsSummary, listAdmins, createRemoteAdmin, …
        ├── HealthMonitor.php      # checkAll() + recordResponse() + alert email après 3 KO
        └── StatsSyncService.php   # syncYesterday() — pull stats clones, upsert SiteDailyStats
```

### Frontend (`assets/`)

Le front est une **SPA Vue 3 totalement autonome** (aucun rendu Twig dans le chemin client). Le shell HTML est émis par `SpaController` en PHP via `Pentatrion\ViteBundle\Service\EntrypointRenderer`.

L'arborescence des composants suit **Atomic Design** :

| Niveau | Rôle | Exemples actuels |
|---|---|---|
| `atoms/` | primitives sans état métier, réutilisables partout | `UiButton`, `UiField`, `UiTag`, `UiMonogram`, `UiSignaturePad` |
| `molecules/` | combinaisons d'atoms, avec un peu de structure | `UiCard`, `UiSparkline` |
| `organisms/` | blocs autonomes, souvent stateful, composent une section UI | `SiteHeader`, `SiteFooter`, `CallbackBookingModal`, `QuotePricingFields` (admin) |
| `views/` | pages (assemblage d'organisms, branchées au router) | `HomeView`, `QuoteView`, `admin/*` |

Tout nouveau composant doit choisir son niveau et y être créé. Les imports passent par les alias `@/components/atoms/*`, `@/components/molecules/*`, `@/components/organisms/*`. Les composants UI partagés (atoms + molecules) sont préfixés `Ui*` et constituent le **design system** : ils consomment uniquement les tokens (`var(--color-*)`, `var(--font-*)`, `var(--radius-*)`) déclarés dans `assets/styles/tokens.scss` — jamais d'hex ni de font-family en dur.

```
assets/
├── api/                # Client axios
├── components/
│   ├── atoms/          # UiButton, UiField, UiTag, UiMonogram (repli de la photo de profil),
│   │                   # UiSignaturePad (signature tracée) (+ __tests__/)
│   ├── molecules/      # UiCard, UiSparkline (courbes de trafic, admin)
│   └── organisms/      # SiteHeader (switcher langue), SiteFooter, CallbackBookingModal,
│                       # QuotePricingFields (forfait + montants, admin uniquement, en français)
├── composables/        # useTheme
├── i18n/               # vue-i18n config + helpers formatMoney et localizedText
├── locales/            # fr.json, en.json — toutes les chaînes UI
├── router/             # Vue Router avec routes plates (slugs FR canoniques)
├── stores/             # Pinia (packages, auth, quote)
├── styles/             # tokens.scss, reset.scss, utilities.scss, transitions.scss,
│                       # index.scss
├── types/              # Types TS partagés
├── utils/              # adminStatusLabels, money, quotePrefill
├── views/              # Pages publiques + admin/
├── App.vue             # Layout racine
└── main.ts             # Entry Vite
```

### Modèle de données

```
AdminUser              (1 unique seed via fixtures, ROLE_ADMIN)
Package                (slug enum, prix en cents CAD, features json {label, labelEn, included}, stripeMonthlyPriceId, sortOrder)
Quote                  (UUID v7 en BINARY(16), FK package, infos client, options json, totaux, status enum
                       pending|accepted|signed|declined|deposit_paid|active|cancelled, paymentTokenHash,
                       paymentTokenExpiresAt (30 j), acceptedAt, adminMessage, IDs Stripe,
                       locale fr|en — choisi le template d'email + ?locale en success_url,
                       origin web|phone — phone = créé depuis l'admin après un appel, courriel « Suite à notre appel »)
QuoteSignature         (FK Quote, nom saisi, image de signature, horodatage/IP/UA, version des CGV,
                       chemin + SHA-256 du PDF archivé ; invalidée à la re-validation du devis)
EmailRecipient         (une ligne par adresse ayant reçu un devis : cible du lien de désabonnement signé
                       HMAC dérivé d'APP_SECRET, unsubscribedAt = exclusion LCAP permanente ; survit à app:quotes:delete)
ContactMessage         (status enum unread/read/archived)
ProfileContent         (singleton, bio + bioEn + stack + links + photoUrl)
CallbackRequest        (name, email opt., phone, preferredSlot, message, status enum)
ManagedSite            (domain, label, publicKeyFingerprint, enabled, lastSeenAt, lastHealthStatus, lastHealthError, lastAppVersion)
SiteHealthCheck        (FK ManagedSite, status, latencyMs, appVersion, error, checkedAt)
SiteDailyStats         (FK ManagedSite, day unique, pageViews, uniqueVisitors, topPaths json, syncedAt)
```

### Stripe — pattern acompte + abonnement (Canada)

Stripe Checkout en mode `subscription` n'autorise qu'un seul `Price` récurrent par session, mais accepte des lignes ponctuelles en plus. L'acompte 50 % est donc **une ligne ponctuelle de la session** (plus d'`InvoiceItem` ajouté par le webhook : il tombait sur la 2ᵉ facture) :

1. Seul un devis `signed` ouvre une session (`QuoteCheckoutService` → `CheckoutSessionParams`, `mode=subscription`) avec deux `line_items` : le mensuel (toujours `price_data` au montant du devis signé, jamais le `Price` du forfait) et l'acompte (`price_data` ponctuel, `Quote::getDepositCents()`). Carte seulement (`payment_method_types`), pas de Klarna.
2. La première facture comprend `[acompte] + [premier mois]`, payés ensemble ; les mensualités suivantes sont prélevées à la date anniversaire de ce paiement ; le solde de 50 % de la création est facturé à la livraison.
3. Le webhook `checkout.session.completed` passe le devis `signed` à `deposit_paid` si `payment_status` vaut `paid`, ou à `active` si `customer.subscription.created` est arrivé avant (carte refusée puis acceptée). Paiement sur un devis non `signed` = inattendu : enregistré + alerte courriel, **jamais** de remboursement automatique ; les rejeux sont ignorés.
4. Le webhook `customer.subscription.deleted` passe le devis à `cancelled`, même s'il arrive avant l'événement de paiement, et alerte Matthieu. Les webhooks qui changent le statut d'un devis lisent sa ligne sous verrou.

**Important** : ne jamais renvoyer un `Price` Stripe dans la session : son montant peut différer de celui que le client a signé, sans aucune erreur.

`success_url` Stripe pointe vers `/devis/confirmation/{id}` (URL plate, pas de préfixe locale — la SPA charge la locale depuis `localStorage`).

Détails complets et procédure de mise en production dans **`docs/STRIPE.md`**.

### CGV — source unique

Le texte des CGV vit dans `config/legal/cgv.{fr,en}.json` (champ `version` identique dans les deux fichiers, à incrémenter à chaque modification). Lu par `CgvProvider` : alimente la page `/cgv` et l'annexe du PDF signé. Texte contractuel : relu par Matthieu avant mise en production.

### Devis signés — PDF et archive

À la signature (`QuoteSignatureService::sign()`), le serveur rend le devis signé en PDF (`SignedQuotePdfRenderer`, gabarit `templates/pdf/signed_quote.html.twig` : devis, montants via `Quote::getDepositCents()`, CGV intégrales en annexe, bloc de preuve avec empreinte SHA-256 du contenu signé), puis l'archive via `SignedQuoteArchive` :

- Dossier `var/signed-quotes/` par défaut, surchargeable par la variable d'environnement `SIGNED_QUOTES_DIR` (paramètre `app.signed_quotes_dir`, **chemin absolu obligatoire** : `SignedQuoteArchive` refuse un chemin relatif, qui se résoudrait sous `public/`). En prod Hostinger le projet vit dans `public_html/` : pointer `SIGNED_QUOTES_DIR` hors de `public_html` (`docs/DEPLOY.md` §6). En test : `var/cache/test/signed-quotes` (`config/services_test.yaml`).
- Hors de `public/`, gitignored (`/var/`), **exclu du `rsync --delete` de `deploy.sh`** — ne jamais retirer cette exclusion.
- Un fichier n'est jamais écrasé (`{quoteId}-{YmdHis}-{8 hex}.pdf`, ouverture en mode `x`) ; le chemin et le SHA-256 du fichier sont stockés dans `QuoteSignature`.
- Accès uniquement via `GET /api/admin/quotes/{id}/signatures/{signatureId}/pdf` (admin) ou l'endpoint client protégé par le jeton.
- À inclure dans les sauvegardes du serveur (`docs/DEPLOY.md` §14).

### Central super-admin dashboard

Lecture en cascade pour suivre l'état de plusieurs clones « clients » :

1. Génération d'une paire EdDSA (Ed25519) stockée dans `var/keys/super_admin_*.pem` (gitignored).
2. `JwtSigner::sign()` produit un JWT avec `aud`, `iat`, `exp` (5 min) et `jti` (UUID v4).
3. `SuperAdminClient::health(ManagedSite $site)` appelle `GET https://<domain>/api/super-admin/health` avec le JWT en `Authorization: Bearer …`.
4. Le clone client doit déclarer la clé publique (fingerprint) dans son `.env.local` et opt-in via `SUPER_ADMIN_ENABLED=true`. Réponse typée `HealthResponse` (statuts : `ok`, `unreachable`, `unauthorized`, `forbidden`, `opt_in_off` (404), `http_error`, `invalid_body`).
5. CRUD des sites supervisés via `/api/admin/sites` (entité `ManagedSite`).

Brief détaillé dans **`docs/CENTRAL_DASHBOARD_BRIEF.md`**. Le côté central est livré (signature, santé, historique, alertes, stats agrégées, admins distants). Ce qui reste (tâches cron, côté clones) est dans **`docs/STATUS.md`**.

---

## Standards de code

### PHP / Symfony — principes SOLID
- `declare(strict_types=1)` partout
- Typage strict, pas de `mixed` sauf nécessité
- Attributs natifs Symfony 8 (`#[Route]`, `#[CurrentUser]`, `#[IsGranted]`)
- DTOs validés via Symfony Validator avant toute logique métier
- Repositories étendent `ServiceEntityRepository`
- **S — Single responsibility** : un service = une responsabilité (`MailerService` envoie des emails, `StripeService` parle à Stripe, `JwtSigner` signe des JWT). Si une classe grossit au point de réclamer un sous-titre, on la coupe.
- **O — Open/closed** : on étend par injection (nouveau gateway, nouveau handler) plutôt que par `if`/`switch` explosifs dans une classe existante.
- **L — Liskov** : les enums (`PackageSlug`, `QuoteStatus`, `MessageStatus`) et value objects ne mentent pas sur leur contrat. Toute sous-classe ou implémentation respecte les pré/postconditions de la base.
- **I — Interface segregation** : on dépend d'interfaces étroites (`CsrfTokenManagerInterface`, `MailerInterface`) plutôt que d'objets gros. Pas d'interface fourre-tout.
- **D — Dependency inversion** : autowiring via constructeur, jamais de `new SomeService()` dans un controller. Les frontières externes (Stripe SDK, HTTP client, mailer) sont encapsulées dans un service du projet.

Conséquence pratique : les controllers restent fins (parsing/auth/HTTP), les services portent la logique métier, les entités restent des modèles de données.

### Vue / TypeScript — atomic design + design system
- Vue 3 Composition API uniquement (`<script setup lang="ts">`)
- TypeScript strict, pas de `any`
- Pinia pour l'état partagé, `ref`/`computed` pour le local
- Props et emits typés
- **Atomic Design strict** : tout nouveau composant choisit son niveau (`atoms/`, `molecules/`, `organisms/`) avant d'être créé. Un atom ne dépend d'aucun autre composant. Un molecule peut composer des atoms. Un organism peut composer atoms + molecules. Une view peut composer les trois.
- **Design system** : les composants `Ui*` (atoms/molecules) sont les seules briques visuelles partagées. Pas de duplication de bouton/champ/carte ad hoc dans les vues — on étend `Ui*` ou on crée un nouvel atom/molecule réutilisable.
- **Mobile first** : SCSS écrit du plus petit au plus grand, jamais `max-width` comme breakpoint principal
- Variables CSS : `var(--color-accent)`, jamais d'hex en dur. Idem fonts (`var(--font-display)`, `var(--font-body)`, `var(--font-mono)`).
- **i18n obligatoire** : chaque chaîne UI passe par `t()`. Toute nouvelle vue ajoute ses clés à `fr.json` ET `en.json`.

### Tests
- Un fichier source = un fichier de test
- Mocks aux frontières (axios, mailer, Stripe SDK)
- E2E sur les flux critiques en FR ET EN

---

## Règles absolues

- **Jamais de SQL direct** — toujours via migration Doctrine.
- **Twig est réservé aux documents rendus côté serveur** : `templates/emails/` (courriels) et `templates/pdf/` (PDF rendus par dompdf, ex. devis signé). Le shell HTML de la SPA est émis en PHP par `SpaController` ; aucun autre fichier `.twig` ne doit exister hors de ces deux dossiers.
- **Jamais de webhook Stripe sans validation de signature** (`Webhook::constructEvent`).
- **Jamais de `mail()` PHP natif** — Symfony Mailer uniquement.
- **Jamais de date brute dans un courriel à l'admin** — filtre Twig `quebec_datetime` (français, heure du Québec) ; la base est en UTC.
- **Jamais de variable CSS en dur dans un `.vue`** — toujours `var(--…)`.
- **Jamais de chaîne FR ou EN en dur dans un composant** — toujours `t('clé')` avec entrée dans les deux fichiers de locale.
- **Jamais d'EUR** — devise du site = CAD.
- **Jamais de référence à la France ou au RGPD** dans le contenu visible — le site est québécois (Loi 25, TPS/TVQ).
- **Jamais de préfixe `/fr/...` ou `/en/...` sur les pages internes** — les slugs sont en FR, la locale vit dans `localStorage`. Seule exception : `/fr` et `/en` pour la home (SEO/hreflang).

---

## Documentation

| Fichier | Contenu |
|---|---|
| `docs/STATUS.md` | Plan de reprise : ce qui est fait / ce qui reste (priorisé). À ouvrir en premier après un redémarrage de session. |
| `docs/DEPLOY.md` | Procédure Hostinger : §1-§12 manuel pour la première mise en ligne, §15 pour le déploiement automatisé via `deploy.sh` ou GitHub Actions. |
| `docs/STRIPE.md` | Configuration Stripe Canada, montants, moyens de paiement, webhook, migration test → live. |
| `docs/CENTRAL_DASHBOARD_BRIEF.md` | Architecture détaillée du super-admin dashboard. |
| `docs/ADD_PUBLIC_PAGE.md` | Checklist 8 étapes pour ajouter une page publique (URL FR canonique, vue Vue 3, route, i18n parité FR+EN, header/footer, OG meta dans `SpaController::resolveOgMeta`, sitemap, tests). |

---

## Déploiement Hostinger (résumé)

**Première mise en ligne** (manuel, à faire une fois) — `docs/DEPLOY.md` §1 à §12 :
1. Création BD MariaDB + utilisateur dédié
2. Upload SFTP (vendor/ inclus, sauf node_modules / var/cache / var/log / .git / tests)
3. `cp .env.example .env.local` puis renseigner DATABASE_URL Hostinger, MAILER_DSN Brevo (relais SMTP), STRIPE_*, APP_SECRET, PUBLIC_BASE_URL=https://rivierematthieu.com, SUPER_ADMIN_*
4. `php8.4 bin/console doctrine:migrations:migrate --no-interaction --env=prod`
5. `php8.4 bin/console doctrine:fixtures:load --append=false --env=prod` (1ère fois seulement)
   puis `php8.4 bin/console app:admin:set-password contact@rivierematthieu.com --env=prod` (les fixtures ne posent aucun mot de passe connu)
6. Stripe dashboard → webhook → URL `https://rivierematthieu.com/stripe/webhook` (`checkout.session.completed`, `customer.subscription.created`, `customer.subscription.deleted`, `invoice.payment_failed`)
7. SSL Let's Encrypt activé dans hPanel + vérifier `.htaccess` racine + `public/.htaccess` (HTTPS, CSP, HSTS). Le `.htaccess` racine redirige `www.rivierematthieu.com` en 301 ; `exemple.` et `periples.` vivent dans des sous-dossiers du même `public_html` : toute règle doit viser un nom exact
8. Créer `var/signed-quotes/` (ou le dossier de `SIGNED_QUOTES_DIR`) accessible en écriture par PHP (`chmod 750`) et l'inclure dans les **sauvegardes** — c'est l'archive légale des devis signés

**Déploiements suivants** (automatisé) — `docs/DEPLOY.md` §15 :

```bash
cp .deploy.env.example .deploy.env       # remplir SSH user/host/port/path/php-bin
./deploy.sh --dry-run                    # valider le rsync
./deploy.sh                              # build + sync + migrations + cache:clear
```

Variante GitHub Actions : `Actions → Deploy to Hostinger → Run workflow` (manual-trigger uniquement). Secrets requis : `HOSTINGER_SSH_KEY`, `HOSTINGER_SSH_USER`, `HOSTINGER_SSH_HOST`, `HOSTINGER_SSH_PORT`, `HOSTINGER_REMOTE_PATH`, `HOSTINGER_PHP_BIN` (optionnel).

**Pas de Docker** : Hostinger mutualisé n'expose pas de runtime container — c'est un stack LAMP partagé. `deploy.sh` utilise `rsync` + SSH, ce qui tient en un script lisible et coûte zéro infra.
