# Configuration Stripe — pattern acompte + abonnement (Canada)

> Le projet utilise Stripe Checkout en mode `subscription`. L'acompte 50 % est une
> **ligne ponctuelle** (`price_data` sans récurrence) de la session Checkout, payée
> avec le premier mois. Compte Stripe **Canada**, devise **CAD** partout.

---

## 1. Vue d'ensemble

Pour chaque devis :

1. Le client envoie une demande (`POST /api/quotes`) : **aucun paiement, aucune session Stripe**.
2. Matthieu accepte le devis (éventuellement avec un autre forfait / d'autres montants et un message) ou le refuse. À l'acceptation, le client reçoit un courriel avec un lien sécurisé (30 jours) vers `/devis/paiement/{id}`.
3. Le client relit le devis et le signe (case + nom saisi + signature tracée) : un PDF signé (devis + CGV + bloc de preuve) est envoyé par courriel et archivé. Le devis passe à `signed`.
4. Seulement alors, `QuoteCheckoutService` ouvre une **Checkout Session** `mode=subscription` (`CheckoutSessionParams`) avec **deux lignes** :
   - le mensuel (récurrent) : le `Price` du forfait **uniquement si** le mensuel du devis égale le mensuel standard du forfait, sinon `price_data` avec le montant personnalisé ;
   - l'acompte 50 % de la création : ligne **ponctuelle** `price_data` (CAD), montant = `Quote::getDepositCents()`.
5. Le client paie. La première facture contient donc `[acompte 50 %]` + `[premier mois]`, payés ensemble. Les mensualités suivantes sont prélevées à la **date anniversaire** de ce paiement.
6. Le webhook `checkout.session.completed` marque le devis `deposit_paid`. Aucun `InvoiceItem` n'est créé par le webhook.
7. Le solde de 50 % de la création est facturé **à la livraison** (voir §5).
8. Quand l'abonnement prend fin dans Stripe, le webhook `customer.subscription.deleted` passe le devis à `cancelled` : il ne compte plus dans les revenus mensuels, et Matthieu reçoit un courriel.

> Ancienne approche (abandonnée) : le webhook ajoutait l'acompte comme `InvoiceItem` rattaché à la subscription. Stripe l'attachait alors à la **deuxième** facture, pas à la première. La ligne ponctuelle dans la session corrige ce défaut.

Référence Stripe officielle : « Subscriptions with one-time setup fees » (`https://stripe.com/docs/billing/subscriptions/setup-fees`).

---

## 2. Configuration côté Stripe Dashboard

### 2.1 Compte

Le compte Stripe doit être configuré pour le **Canada** (`Account country: Canada`). Sinon les Prices CAD ne pourront pas être créés correctement et les paiements seront convertis en USD.

### 2.2 Prices à créer

3 produits, chacun avec un seul Price récurrent mensuel :

| Produit | Price | Devise | Type | Variable env |
|---|---|---|---|---|
| **mriviere — Forfait STARTER** | 59,00 | CAD | Recurring monthly | `STRIPE_PRICE_STARTER` |
| **mriviere — Forfait STANDARD** | 79,00 | CAD | Recurring monthly | `STRIPE_PRICE_STANDARD` |
| **mriviere — Forfait PREMIUM** | 99,00 | CAD | Recurring monthly | `STRIPE_PRICE_PREMIUM` |

Paramètres exacts pour chaque Price :
- **Pricing model** : Standard pricing
- **Type** : Recurring
- **Billing period** : Monthly
- **Tax behavior** : Exclusive (laisse par défaut). **Ne pas activer Stripe Tax automatique** — Matthieu est petit fournisseur, pas de TPS/TVQ à percevoir.
- **Trial period** : aucun

⚠ Les 3 Price IDs (`price_xxxxxxxxxxxxxxx`) sont injectés dans **deux endroits** :
1. `.env.local` → `STRIPE_PRICE_STARTER` etc.
2. La table `packages` en BDD via les fixtures (qui lisent `$_ENV['STRIPE_PRICE_*']` au load)

Pour qu'un Price ID soit pris en compte par les forfaits existants, il faut soit recharger les fixtures (`./start-local.sh --reset-db` en local), soit faire un `UPDATE packages SET stripe_monthly_price_id = '...' WHERE slug = 'starter'`.

> ⚠ **Chaque `Price` Stripe de forfait doit être en CAD et égal à `Package.monthlyPriceCents`** (59 / 79 / 99 $). Le `Price` est utilisé tel quel quand le mensuel du devis est le mensuel standard du forfait : s'il diffère du montant en base, Stripe facture un autre montant que celui affiché et signé par le client. Vérifier après toute modification de prix.

### 2.3 Acomptes : pas de Price à créer

Les acomptes 50 % ne sont **pas** des Prices Stripe. Ils sont calculés côté serveur :

| Forfait | Création totale | Acompte |
|---|---|---|
| STARTER | 1 199 $ CAD | **599,50 $** |
| STANDARD | 2 099 $ CAD | **1 049,50 $** |
| PREMIUM | 3 499 $ CAD | **1 749,50 $** |

L'acompte est une ligne ponctuelle `price_data` de la Checkout Session (construite par `CheckoutSessionParams`), à `Quote::getDepositCents()` = `round(total de la création / 2)`. Avec des montants personnalisés ou des options, l'acompte peut varier ; il est affiché avec les cents quand ils sont non nuls.

---

## 3. Webhook

### 3.1 Endpoint à configurer

Dashboard Stripe → **Developers → Webhooks → Add endpoint** :

- **Endpoint URL** : `https://www.rivierematthieu.com/stripe/webhook`
- **Events** :
  - `checkout.session.completed` — marque le devis `deposit_paid` (si le devis était `signed`) ; tout autre statut = paiement inattendu : enregistré + courriel d'alerte à Matthieu, **jamais** de remboursement automatique ; les rejeux sont ignorés
  - `customer.subscription.created` — lie le `subscription_id` au devis et passe en `active`
  - `invoice.payment_failed` — mensualité refusée : courriel d'alerte à Matthieu à chaque tentative (montant, prochaine tentative, lien de la facture) ; le statut du devis ne change pas et le site n'écrit pas au client. L'identifiant de l'abonnement est lu dans `parent.subscription_details` (API Stripe ≥ 2025-03-31), avec repli sur l'ancien champ `subscription`
  - `customer.subscription.deleted` — abonnement terminé : le devis payé (`deposit_paid` ou `active`) passe à `cancelled` + courriel d'alerte à Matthieu (mensualité, date de fin, raison donnée par Stripe) ; le site n'écrit pas au client. S'il arrive avant l'événement de paiement (webhook en retard), le devis signé est annulé tout de suite et le paiement tardif ne le ranime pas. Un événement rejoué, un abonnement inconnu ou la fin d'un deuxième abonnement payé par erreur ne changent rien. Un abonnement jamais payé expire sans envoyer cet événement

> Une annulation **immédiate** dans Stripe envoie `customer.subscription.deleted` tout de suite. Une annulation **à la fin de la période** ne l'envoie qu'à cette date : d'ici là, le devis reste actif. Si les réglages de relance de Stripe annulent l'abonnement après plusieurs paiements refusés, l'événement arrive aussi, avec la raison « paiements refusés ».

### 3.2 Signing secret

Stripe affiche un `whsec_…` lors de la création du webhook. **Le copier immédiatement** (il ne sera plus affiché après) et le coller dans `.env.local` :

```ini
STRIPE_WEBHOOK_SECRET=whsec_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

Le contrôleur `StripeWebhookController.php` valide la signature à chaque requête via `Webhook::constructEvent()`. **Toute requête sans signature valide retourne 400** — c'est anti-rejeu et anti-spoof.

### 3.3 Tester en dev local

Installer la CLI Stripe :
```bash
# macOS
brew install stripe/stripe-cli/stripe

# Linux (.deb)
curl -s https://packages.stripe.dev/api/security/keypair/stripe-cli-gpg/public \
  | gpg --dearmor | sudo tee /usr/share/keyrings/stripe.gpg
echo "deb [signed-by=/usr/share/keyrings/stripe.gpg] https://packages.stripe.dev/stripe-cli-debian-local stable main" \
  | sudo tee -a /etc/apt/sources.list.d/stripe.list
sudo apt update && sudo apt install stripe
```

Puis :
```bash
stripe login                                                  # ouvre une page de login Stripe
stripe listen --forward-to localhost:8000/stripe/webhook      # forward + affiche le whsec_ test à mettre dans .env.local
stripe trigger checkout.session.completed                     # simuler un événement
```

Les événements simulés portent le bon format de signature, ils passeront le `Webhook::constructEvent`.

---

## 4. Côté code Symfony

### 4.1 Création de la session (`CheckoutSessionParams::build` via `StripeService`)

Résumé (voir `src/Service/Payment/CheckoutSessionParams.php`) :

```php
'mode' => 'subscription',
'line_items' => [
    $monthly,  // 'price' => stripeMonthlyPriceId, OU 'price_data' (recurring month, cad) si montant personnalisé
    $deposit,  // 'price_data' => ['currency' => 'cad', 'unit_amount' => $quote->getDepositCents(), ...] — ponctuel
],
'metadata' => ['quote_id' => ..., 'package' => ...],
'subscription_data' => ['metadata' => ...],
```

Une seule session ouverte par devis : réutilisée tant qu'elle est valide, expirée au refus et à la re-validation. Un devis non `signed` ne peut pas ouvrir de session. `StripeService::sessionState()` rapporte l'état de la session stockée : `open` (réutilisée), `complete` (le client a payé, webhook pas encore traité → `POST /api/quotes/{id}/checkout` répond 409 `payment_processing` au lieu d'ouvrir une deuxième session ; au refus/re-validation elle n'est ni expirée ni oubliée, pour que le webhook tardif la retrouve), `gone` (expirée, ou inconnue du compte : `resource_missing`, p. ex. un id `cs_test_…` lu avec les clés live → une nouvelle session est créée, rien à expirer).

### 4.2 Pas d'`InvoiceItem`

Le webhook n'ajoute plus rien à la facture : tout est dans la session Checkout.

### 4.3 Webhook handler (extrait)

```php
match ($event->type) {
    'checkout.session.completed' => $this->onCheckoutCompleted($event),
    'customer.subscription.created' => $this->onSubscriptionCreated($event),
    'customer.subscription.deleted' => $this->onSubscriptionDeleted($event),
    'invoice.payment_failed' => $this->onInvoiceFailed($event),
    default => null,
};
```

Détails dans `src/Controller/StripeWebhookController.php`.

---

## 5. Solde restant (50 % à la livraison)

Le code **ne facture pas automatiquement** le solde 50 % restant. Quand le site est livré, le solde doit être facturé manuellement. Plusieurs options :

### Option A : Lien de paiement Stripe one-shot (recommandé pour l'instant)

1. Dashboard Stripe → **Payment Links** → créer un lien pour le montant exact (599,50 / 1 049,50 / 1 749,50 $ aux tarifs standards)
2. Envoyer le lien au client par email
3. Stripe envoie une confirmation au client + à toi automatiquement

### Option B : Facture Stripe manuelle

Dashboard → **Billing → Invoices → Create invoice** sur le customer existant. Ajouter un line item « Solde 50 % création XXXXX ».

### Option C : Automatiser dans le projet (à faire plus tard)

Ajouter un endpoint admin `POST /api/admin/quotes/{id}/charge-balance` qui :
1. Crée un `Stripe\Invoice` lié au customer
2. Ajoute un `InvoiceItem` du montant restant (il s'agit du **solde**, pas de l'acompte, qui est une ligne de la session Checkout)
3. Finalise la facture (`->finalizeInvoice()`)
4. Met à jour le devis en `delivered` ou similaire

À considérer en Sprint 2 du projet.

---

## 6. Migration test → live

### 6.1 Prérequis

- Compte Stripe **activé pour les paiements live** (KYC complété)
- 3 Prices recréés en mode **live** (les Prices test ne sont pas réutilisables)
- Webhook **live** créé avec son propre `whsec_…`

### 6.2 Procédure

1. Sur Stripe Dashboard, basculer du mode **Test** vers **Live**
2. Recréer les 3 produits + Prices en CAD
3. Créer le webhook `https://www.rivierematthieu.com/stripe/webhook` en mode live
4. Mettre à jour `.env.local` (sur Hostinger) :
   ```
   STRIPE_SECRET_KEY=sk_live_<remplacer-par-votre-cle-secrete>
   STRIPE_WEBHOOK_SECRET=whsec_<remplacer-par-votre-secret-webhook>
   STRIPE_PRICE_STARTER=price_<id-stripe-starter>
   STRIPE_PRICE_STANDARD=price_<id-stripe-standard>
   STRIPE_PRICE_PREMIUM=price_<id-stripe-premium>
   STRIPE_DASHBOARD_BASE=https://dashboard.stripe.com   (sans /test)
   ```
   ⚠ Les `STRIPE_PRICE_*` ne servent qu'au **premier** chargement des fixtures. Le site lit le Price de chaque forfait dans la table `packages` : changer `.env.local` ne suffit pas.
5. Associer chaque forfait à son Price **live** (jamais de SQL direct) :
   ```bash
   php bin/console app:packages:set-stripe-price starter  price_<id-live-starter>  --env=prod
   php bin/console app:packages:set-stripe-price standard price_<id-live-standard> --env=prod
   php bin/console app:packages:set-stripe-price premium  price_<id-live-premium>  --env=prod
   ```
   La commande affiche l'ancien et le nouvel identifiant. `--clear` retire le Price d'un forfait (le paiement utilise alors un `price_data` au montant du devis).
6. `php bin/console cache:clear --env=prod`
7. Test avec une **vraie carte** (idéalement la tienne) sur un parcours complet → si tout passe, bravo

### 6.3 Sandboxer pour les tests post-déploiement

Si tu veux pouvoir tester sans carter de vraies sommes après mise en prod, garde une env `STRIPE_*_TEST` à part dans `.env.local` et un mécanisme de switch (par ex. `?test=1` dans l'URL admin pour basculer le service Stripe en mode test). Mais c'est une complexité optionnelle.

---

## 7. Côté admin

`/admin/subscriptions` affiche la liste des abonnements actifs en **lecture seule** via l'API Stripe. Toute modification (annulation, reschedule) doit se faire **dans le dashboard Stripe** — le central garde une vue, pas un état modifiable. Une annulation faite dans Stripe revient au site par le webhook (§3.1) : le devis passe seul à « Annulé ».

`/admin/quotes/{id}` montre les `stripe_*_id` du devis pour faciliter le débogage : copier le `stripe_subscription_id`, ouvrir Stripe → coller dans la barre de recherche.

---

## 8. Pièges connus

- **Currency casing** : Stripe attend `'cad'` minuscule, pas `'CAD'`. Toutes les lignes (`price_data`) utilisent `'cad'`.
- **Le `customer_email` dans Checkout Session ne crée pas le customer immédiatement** — il est créé quand la session est complétée. Donc avant le webhook `checkout.session.completed`, on n'a pas de `customer_id` dans le devis.
- **`subscription` field dans la session** : accessible après complétion seulement. Avant ça, le devis a juste le `checkout_session_id`.
- **`metadata` est limité à 50 keys et 500 chars par valeur**. On en utilise 2, donc OK.
- **Les remboursements partiels** sont possibles via le dashboard Stripe mais ne sont pas reflétés automatiquement dans le devis (le statut reste `deposit_paid`). À gérer manuellement si nécessaire.

---

## 9. Procédure de test (mode test Stripe)

1. Clés `sk_test_…`, Prices test en CAD égaux à `monthlyPriceCents`, `stripe listen --forward-to localhost:8000/stripe/webhook` et `STRIPE_WEBHOOK_SECRET` du CLI.
2. Envoyer une demande sur `/devis`, l'accepter depuis l'admin, ouvrir le lien du courriel, signer.
3. Payer avec la carte `4242 4242 4242 4242`.
4. Vérifier dans le Dashboard Stripe (mode test) : la **première facture** contient **deux lignes** (acompte 50 % + premier mois) pour le total affiché sur la page ; la subscription renouvelle à la date anniversaire ; devise CAD.
5. **Obligatoire — deuxième facture = mensuel seul.** Les *test clocks* ne s'attachent pas à un customer créé par Checkout : on ne peut pas avancer le temps sur ce parcours. Vérifier à la place l'**aperçu de la prochaine facture** de la subscription créée à l'étape 3 :
   - Dashboard Stripe (mode test) → **Abonnements** → la subscription → section **Prochaine facture** (*Upcoming invoice*) ;
   - ou en CLI : `stripe invoices upcoming --subscription sub_…` (sur une version d'API récente où cet endpoint a été retiré : `stripe invoices create_preview --subscription sub_…`).

   Attendu : **une seule ligne**, le mensuel du devis (`totalMonthly`, en CAD), **aucune ligne d'acompte**, datée de l'anniversaire du paiement. Une ligne d'acompte dans cet aperçu signifie qu'un `InvoiceItem` traîne sur le customer : ne pas passer en live.
6. Vérifier que le devis passe à `deposit_paid`.
7. Cas inattendus : rejouer l'événement (`stripe events resend`) → ignoré ; payer un devis non signé → alerte courriel, pas de remboursement ; recliquer « Payer » juste après avoir payé, avant l'arrivée du webhook (par ex. `stripe listen` coupé) → message « paiement en cours de confirmation », aucune nouvelle session.
8. Refaire avec un devis accepté à montants/forfait modifiés (mensuel personnalisé → `price_data`), y compris l'aperçu de la deuxième facture (étape 5).
9. Annuler l'abonnement (Dashboard, ou `stripe subscriptions cancel sub_…`) : le devis passe à `cancelled`, le revenu mensuel du tableau de bord baisse, un seul courriel d'alerte part. Rejouer l'événement d'annulation, puis celui du paiement : rien ne change et aucun courriel ne part.

---

## 10. Logs et débogage

`StripeWebhookController` log via Monolog (channel `request`). En cas de souci, vérifier `var/log/prod.log`.

Pour un debug live, activer `APP_DEBUG=1` temporairement (mais surtout pas en prod en permanence — fuit le trace) :
```ini
APP_ENV=prod
APP_DEBUG=1
```
puis `cache:clear --env=prod` et reproduire l'erreur. Ensuite remettre `APP_DEBUG=0`.

Stripe Dashboard → **Developers → Logs** offre une vue très utile : chaque appel API, chaque webhook, avec response code et payload. Premier endroit où regarder en cas de doute.
