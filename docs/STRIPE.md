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
   - le mensuel (récurrent) : toujours un `price_data` au montant du devis signé, jamais le `Price` du forfait (voir §2.2) ;
   - l'acompte 50 % de la création : ligne **ponctuelle** `price_data` (CAD), montant = `Quote::getDepositCents()`.
5. Le client paie. La première facture contient donc `[acompte 50 %]` + `[premier mois]`, payés ensemble. Les mensualités suivantes sont prélevées à la **date anniversaire** de ce paiement.
6. Le webhook `checkout.session.completed` marque le devis `deposit_paid`, seulement si `payment_status` vaut `paid`. Aucun `InvoiceItem` n'est créé par le webhook.
7. Le solde de 50 % de la création est facturé **à la livraison** (voir §5).
8. Quand l'abonnement prend fin dans Stripe, le webhook `customer.subscription.deleted` passe le devis à `cancelled` : il ne compte plus dans les revenus mensuels, et Matthieu reçoit un courriel.

> Ancienne approche (abandonnée) : le webhook ajoutait l'acompte comme `InvoiceItem` rattaché à la subscription. Stripe l'attachait alors à la **deuxième** facture, pas à la première. La ligne ponctuelle dans la session corrige ce défaut.

Référence Stripe officielle : « Subscriptions with one-time setup fees » (`https://stripe.com/docs/billing/subscriptions/setup-fees`).

---

## 2. Configuration côté Stripe Dashboard

### 2.1 Compte

Le compte Stripe doit être configuré pour le **Canada** (`Account country: Canada`). Sinon les Prices CAD ne pourront pas être créés correctement et les paiements seront convertis en USD.

### 2.2 Mensuel : pas de Price à créer

Le mensuel part toujours vers Stripe en `price_data`, au montant du devis signé (`Quote::getTotalMonthlyCents()`), même quand c'est le mensuel standard du forfait (59 / 79 / 99 $).

> Ancienne approche (abandonnée le 2027-01-01) : le `Price` du forfait servait quand le mensuel du devis égalait celui du forfait en base. Rien ne comparait ce montant à celui du `Price` : avec un `Price` resté à 49 $, un devis signé à 79 $/mois était facturé 49 $/mois, sans erreur.

La colonne `packages.stripe_monthly_price_id`, les variables `STRIPE_PRICE_*` et la commande `app:packages:set-stripe-price` existent encore, mais **n'ont plus aucun effet sur le paiement**. Les `Price` déjà créés dans Stripe restent utiles aux abonnements qui les utilisent : ne pas les supprimer.

**Ne pas activer Stripe Tax automatique** : Matthieu est petit fournisseur, pas de TPS/TVQ à percevoir.

### 2.3 Acomptes : pas de Price non plus

Les acomptes 50 % ne sont **pas** des Prices Stripe. Ils sont calculés côté serveur :

| Forfait | Création totale | Acompte |
|---|---|---|
| STARTER | 1 199 $ CAD | **599,50 $** |
| STANDARD | 2 099 $ CAD | **1 049,50 $** |
| PREMIUM | 3 499 $ CAD | **1 749,50 $** |

L'acompte est une ligne ponctuelle `price_data` de la Checkout Session (construite par `CheckoutSessionParams`), à `Quote::getDepositCents()` = `round(total de la création / 2)`. Avec des montants personnalisés ou des options, l'acompte peut varier ; il est affiché avec les cents quand ils sont non nuls.

---

### 2.4 Moyens de paiement : carte seulement

La session impose `payment_method_types: ['card']`. Apple Pay et Link restent proposés (vérifié sur la page Stripe). Sans cette ligne, Stripe ajoute les moyens activés dans le Dashboard, dont Klarna, qui ne prend pas en charge les paiements entre entreprises (`https://docs.stripe.com/payments/klarna`) et coûte plus cher.

> ⚠ **Future montée de `stripe/stripe-php`** : la version 15 utilise l'API `2024-06-20`. À partir de l'API `2026-09-30.endive`, `payment_method_types` est refusé (erreur 400) : le renommer `allowed_payment_method_types` dans `CheckoutSessionParams`. Vérifié le 2027-01-01 avec les deux versions.

---

## 3. Webhook

### 3.1 Endpoint à configurer

Dashboard Stripe → **Developers → Webhooks → Add endpoint** :

- **Endpoint URL** : `https://rivierematthieu.com/stripe/webhook`
- **Events** :
  - `checkout.session.completed` — marque le devis `deposit_paid` (si le devis était `signed`), ou directement `active` si l'abonnement a déjà été annoncé ; une session terminée sans argent reçu (`payment_status` autre que `paid`) ne change rien et laisse une ligne dans le journal ; tout autre statut = paiement inattendu : enregistré + courriel d'alerte à Matthieu, **jamais** de remboursement automatique ; les rejeux sont ignorés
  - `customer.subscription.created` — lie le `subscription_id` au devis et le passe de `deposit_paid` à `active`. Après une carte refusée, il arrive **avant** le paiement : le devis reste `signed`, et c'est le paiement qui le passe à `active`
  - `invoice.payment_failed` — premier paiement refusé sur la page Stripe (`billing_reason` = `subscription_create`) : courriel « Premier paiement refusé », le client peut réessayer ; rien si le devis est déjà payé. Mensualité refusée : courriel d'alerte à Matthieu à chaque tentative (montant, prochaine tentative, lien de la facture) ; le statut du devis ne change pas et le site n'écrit pas au client. L'identifiant de l'abonnement est lu dans `parent.subscription_details` (API Stripe ≥ 2025-03-31), avec repli sur l'ancien champ `subscription`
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
'payment_method_types' => ['card'],
'line_items' => [
    $monthly,  // 'price_data' => ['currency' => 'cad', 'unit_amount' => $quote->getTotalMonthlyCents(), 'recurring' => month, ...]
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
- Webhook **live** créé avec son propre `whsec_…`

### 6.2 Procédure

1. Sur Stripe Dashboard, basculer du mode **Test** vers **Live**
2. Créer le webhook `https://rivierematthieu.com/stripe/webhook` en mode live
3. Mettre à jour `.env.local` (sur Hostinger) :
   ```
   STRIPE_SECRET_KEY=sk_live_<remplacer-par-votre-cle-secrete>
   STRIPE_WEBHOOK_SECRET=whsec_<remplacer-par-votre-secret-webhook>
   STRIPE_DASHBOARD_BASE=https://dashboard.stripe.com   (sans /test)
   ```
4. `php bin/console cache:clear --env=prod`
5. Test avec une **vraie carte** (idéalement la tienne) sur un parcours complet → si tout passe, bravo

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

1. Clés `sk_test_…`, `stripe listen --forward-to localhost:8000/stripe/webhook` et `STRIPE_WEBHOOK_SECRET` du CLI.
2. Envoyer une demande sur `/devis`, l'accepter depuis l'admin, ouvrir le lien du courriel, signer.
3. Payer avec la carte `4242 4242 4242 4242` (code postal obligatoire). Refaire un parcours avec `4000 0000 0000 0002` (refusée) puis `4242…` : un courriel « Premier paiement refusé », puis devis `active`.
4. Vérifier dans le Dashboard Stripe (mode test) : la **première facture** contient **deux lignes** (acompte 50 % + premier mois) pour le total affiché sur la page ; la subscription renouvelle à la date anniversaire ; devise CAD.
5. **Obligatoire — deuxième facture = mensuel seul.** Les *test clocks* ne s'attachent pas à un customer créé par Checkout : on ne peut pas avancer le temps sur ce parcours. Vérifier à la place l'**aperçu de la prochaine facture** de la subscription créée à l'étape 3 :
   - Dashboard Stripe (mode test) → **Abonnements** → la subscription → section **Prochaine facture** (*Upcoming invoice*) ;
   - ou en CLI : `stripe invoices upcoming --subscription sub_…` (sur une version d'API récente où cet endpoint a été retiré : `stripe invoices create_preview --subscription sub_…`).

   Attendu : **une seule ligne**, le mensuel du devis (`totalMonthly`, en CAD), **aucune ligne d'acompte**, datée de l'anniversaire du paiement. Une ligne d'acompte dans cet aperçu signifie qu'un `InvoiceItem` traîne sur le customer : ne pas passer en live.
6. Vérifier que le devis passe à `deposit_paid`, puis à `active`.
7. Cas inattendus : rejouer l'événement (`stripe events resend`) → ignoré ; payer un devis non signé → alerte courriel, pas de remboursement ; recliquer « Payer » juste après avoir payé, avant l'arrivée du webhook (par ex. `stripe listen` coupé) → message « paiement en cours de confirmation », aucune nouvelle session.
8. Refaire avec un devis accepté à montants/forfait modifiés, y compris l'aperçu de la deuxième facture (étape 5).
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
