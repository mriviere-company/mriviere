# Devis validé avant paiement — conception

Date : 2026-11-28 · Statut : à valider par Matthieu

## 1. Intention

Aujourd'hui, un client qui termine le formulaire `/devis` (4 étapes) est redirigé **immédiatement** vers Stripe Checkout et paie l'acompte + le premier mois sans que Matthieu ait vu la demande.

Matthieu veut s'interposer entre la demande et le paiement, pour deux raisons :

1. **Maîtriser sa charge** : ne pas se retrouver avec trop de projets payés en même temps. Il veut accepter les devis **un par un**.
2. **Recadrer les demandes sous-estimées** : un client qui prend STARTER alors que son projet relève de STANDARD (ou plus) coûterait plus cher que le prix payé. Matthieu doit pouvoir corriger avant que le client paie.

Nouveau parcours : le client envoie une **demande de devis** → Matthieu **accepte**, **modifie puis accepte**, ou **refuse** dans l'admin → seulement après acceptation, le client reçoit un lien, **signe électroniquement le devis**, puis paie.

La signature sert à **couvrir Matthieu** : disposer d'un devis signé, sous forme de **PDF envoyé au client et archivé**, opposable en cas de contestation (notamment l'engagement de 12 mois).

## 2. Objectifs, non-objectifs, anti-objectifs

**Objectifs**

- Le formulaire public en 4 étapes reste le même ; l'étape 4 envoie une demande, sans paiement.
- Dans l'admin, sur la fiche d'un devis : Accepter / Modifier puis accepter / Refuser.
- « Modifier » couvre (option B choisie) : **changer de forfait**, **ajuster le montant de création et/ou le montant mensuel**, **ajouter un message au client** expliquant l'écart.
- Après acceptation, le client reçoit un courriel (dans sa langue) avec un lien sécurisé vers une page « Votre devis » sur le site, qui affiche le devis validé (forfait, montants, message de Matthieu), lui fait **signer** le devis et les CGV, puis lui propose le paiement.
- La signature produit un **PDF signé** (devis + CGV acceptées + signature + bloc de preuve), envoyé en pièce jointe au client et à Matthieu, archivé sur le serveur et téléchargeable depuis l'admin.
- Le paiement reste Stripe Checkout en mode `subscription`, en CAD : le client paie **acompte 50 % + premier mois en une seule fois**, sur la première facture (c'est l'intention documentée dans `CLAUDE.md`, que le code actuel ne respecte pas — voir §5.4).
- Après refus, le client reçoit un courriel poli avec un message facultatif de Matthieu.

**Non-objectifs**

- Devis ligne par ligne (postes détaillés) — option C écartée.
- Compte client.
- PDF du devis **non signé** (seul le devis signé produit un PDF).
- Service tiers de signature (Yousign, Dropbox Sign, DocuSign…).
- Limite automatique de capacité (fermer le formulaire au-delà de N demandes), relances automatiques.
- Outil Stripe Quotes.

**Anti-objectifs** (échec même si « ça marche »)

- Un client peut payer **sans** validation de Matthieu, ou **sans avoir signé**, par quelque chemin que ce soit (l'ancien appel direct à Stripe dans `POST /api/quotes` doit disparaître).
- Le PDF signé ne correspond pas exactement à ce que le client a vu et signé (montants, forfait, message, CGV).
- Un PDF signé est perdu (effacé par un déploiement) ou accessible publiquement.
- Stripe prélève un montant différent de celui affiché sur la page « Votre devis » (notamment le mensuel après modification).
- Le lien de paiement est devinable, ou la page expose les données d'un client à quelqu'un qui n'a pas le lien.
- Le site continue d'annoncer « acompte réglé immédiatement / à la commande » alors que ce n'est plus vrai.

## 3. Contraintes (du projet)

- Règles absolues de `CLAUDE.md` : migrations Doctrine uniquement, Twig réservé aux emails, signature webhook Stripe obligatoire, Symfony Mailer, CAD uniquement, aucune chaîne en dur dans les composants publics (`t()` + `fr.json` **et** `en.json`), pas de préfixe `/fr` `/en` sur les pages internes, tokens CSS uniquement.
- Back SOLID : controllers fins, DTOs validés, logique dans des services à responsabilité unique, Stripe encapsulé dans `StripeService`.
- Front Atomic Design + design system `Ui*`, mobile-first.
- Admin en français uniquement ; les vues admin existantes ont leurs libellés FR en dur — suivre ce qui existe.
- Hébergement Hostinger mutualisé : pas de worker ; un cron Symfony est possible mais à éviter si non nécessaire.
- Une session Stripe Checkout expire en 24 h maximum.
- `deploy.sh` synchronise avec `rsync --delete` et ne protège que `var/cache` et `var/log` : tout fichier créé sur le serveur ailleurs (ex. archives PDF) est **effacé au déploiement suivant** s'il n'est pas exclu.
- `deploy.sh` n'envoie **pas** `/assets/` sur le serveur : le back ne peut pas lire `assets/locales/*.json` en production (pertinent pour le texte des CGV dans le PDF).
- Bibliothèque PDF : pur PHP, compatible mutualisé (dompdf). Pas de binaire système (wkhtmltopdf, Chrome headless).

## 4. Approches envisagées

1. **Page « Votre devis » sur le site + session Stripe créée au clic** — *choisie.* Le lien envoyé par courriel pointe vers le site ; la session Stripe n'est créée que quand le client clique « Payer ». Permet une validité de 30 jours, montre le message et les modifications dans la langue du client, garde l'expérience sur le site.
2. **Lien Stripe Checkout direct dans le courriel d'acceptation** — écartée : la session expire en 24 h max (incompatible avec 30 jours), et les modifications/le message n'apparaîtraient que dans le courriel.
3. **Stripe Quotes** — écartée : sort le client du site bilingue vers une page Stripe générique, ne colle pas au schéma acompte-en-invoice-item actuel.

Pour la signature :

1. **Signature sur le site + PDF généré par le site** — *choisie.* Coût nul, le client reste sur le site, signe puis paie sur la même page. Valeur probante reposant sur le bloc de preuve et l'intégrité du document (LCCJTI au Québec : la signature identifie la personne et manifeste son consentement, le lien avec le document est maintenu). Proportionné à des contrats de 400–900 $ + mensuel. Matthieu peut faire relire le modèle de PDF par un juriste.
2. **Service tiers de signature** — écartée : plus solide en litige (tiers de confiance, horodatage certifié), mais abonnement payant, le client quitte le site pour signer puis revient payer, intégration externe à maintenir.

## 5. Ce qui a été décidé

### 5.1 Cycle de vie d'un devis

| Statut (`QuoteStatus`) | Sens | Libellé admin |
|---|---|---|
| `pending` (existant, **sens changé**) | Demande reçue, à examiner | « À examiner » |
| `accepted` (**nouveau**) | Validé par Matthieu, en attente de signature | « Accepté — attente signature » |
| `signed` (**nouveau**) | Signé par le client, en attente de paiement | « Signé — attente paiement » |
| `deposit_paid` (existant) | Acompte payé (webhook) | inchangé |
| `active` (existant) | Abonnement actif (webhook) | inchangé |
| `declined` (existant) | Refusé par Matthieu | « Refusé » |
| `cancelled` (existant) | inchangé, non utilisé par ce chantier | inchangé |

Transitions autorisées :

- `pending → accepted` (accepter, avec ou sans modifications)
- `pending → declined`
- `accepted → signed` (le client signe, §5.8)
- `accepted | signed → accepted` (re-valider : modifier à nouveau et/ou prolonger un lien expiré ; génère un **nouveau** lien, l'ancien devient invalide, nouveau courriel ; **une signature existante est invalidée** — le client doit re-signer la nouvelle version ; l'ancien PDF reste archivé pour l'historique)
- `accepted | signed → declined` (le PDF éventuel reste archivé)
- `signed → deposit_paid → active` (webhook Stripe)

Toute autre transition est refusée (ex. accepter un devis déjà payé ou refusé).

Les devis `pending` déjà en base (créés avec l'ancien parcours, jamais payés) apparaîtront simplement « À examiner » : c'est acceptable.

### 5.2 Lien de paiement

- Généré à chaque acceptation : jeton aléatoire (≥ 32 octets, encodé base64url). En base, on ne stocke que son **hash** (SHA-256) et sa date d'expiration ; comparaison en temps constant.
- **Validité : 30 jours** après l'acceptation, pour signer **et** payer. Passé ce délai, la page affiche « lien expiré, contactez-moi » ; Matthieu peut re-valider en un clic depuis l'admin (ce qui impose une nouvelle signature).
- URL : `/devis/paiement/{id}?t={jeton}&locale={fr|en}` — slug FR plat, cohérent avec `/devis/confirmation/{id}` ; `locale` suit le même mécanisme que la `success_url` Stripe actuelle (`assets/i18n/index.ts` lit déjà `?locale=`).
- L'acceptation par le client se fait par la **signature** (§5.8) ; le paiement n'est possible qu'ensuite.

### 5.3 Modification par Matthieu

Dans le formulaire d'acceptation (pré-rempli avec les valeurs actuelles du devis) :

- **Forfait** : liste des forfaits actifs. Changer de forfait pré-remplit les deux montants avec les prix standards du nouveau forfait.
- **Création** et **mensuel** : montants en dollars dans l'UI, stockés en cents. Strictement positifs.
- **Message au client** : facultatif, texte libre (affiché sur la page « Votre devis » et dans le courriel d'acceptation).

« Accepter » sans rien changer = acceptation simple.

### 5.4 Stripe

**Bogue existant corrigé par ce chantier — acompte.** Aujourd'hui la session ne contient que le prix mensuel ; l'acompte est ajouté par le webhook `checkout.session.completed` via `StripeService::addDepositInvoiceItem`. Or en mode `subscription`, Checkout a déjà finalisé et encaissé la première facture à ce moment-là : l'`InvoiceItem` part sur la facture **suivante** (acompte prélevé un mois plus tard, page Stripe qui n'affiche que le premier mois). `docs/STRIPE.md` affirme le contraire et doit être corrigé.

Nouveau fonctionnement :

- L'acompte (50 % du montant de création **du devis**, arrondi au cent) est une **ligne ponctuelle dans la session Checkout elle-même** (`line_items` avec `price_data` sans `recurring`, `currency=cad`, libellé « Acompte 50 % — création {forfait} » / EN). Stripe la facture sur la première facture avec le premier mois ; la page Stripe affiche le vrai total.
- Le webhook n'ajoute plus d'`InvoiceItem` ; `addDepositInvoiceItem` disparaît (ou n'est plus appelé).
- **Vérification obligatoire en mode test Stripe** avant de considérer le chantier terminé : la première facture d'un paiement de test contient acompte + premier mois, et la deuxième facture ne contient que le mensuel.

**Prix mensuel :**

- Si le montant mensuel du devis **égale** le prix mensuel standard de son forfait et que le forfait a un `stripeMonthlyPriceId` → utiliser ce `Price` (comme aujourd'hui).
- Sinon → prix créé à la volée dans la session (`price_data`, `currency=cad`, `recurring.interval=month`, montant du devis).
- **Le mensuel démarre au paiement** (décision de Matthieu) : premier mois prélevé avec l'acompte, puis chaque mois à la date anniversaire du paiement. Pas d'essai gratuit, pas d'ancrage au 1ᵉʳ du mois.

**Une seule session ouverte par devis :**

- Au clic « Payer » : si le devis a une session stockée, encore ouverte, et créée **après** la dernière acceptation → renvoyer son URL. Sinon → expirer l'ancienne session côté Stripe (si elle existe et est encore ouverte), en créer une nouvelle, la stocker.
- Au refus et à la re-validation : expirer la session stockée si elle est encore ouverte (les montants ont pu changer ; un devis refusé ne doit plus être payable).
- Un devis qui n'est pas `signed`, ou dont le lien a expiré, ne peut pas ouvrir de session.

**Paiement inattendu (fenêtre de course, ou client de l'ancien parcours en cours de paiement au moment du déploiement) :** quand `checkout.session.completed` arrive pour un devis qui n'est pas `signed` (`pending`, `accepted`, `declined`, déjà `deposit_paid`/`active`…), le webhook **enregistre** le paiement comme aujourd'hui (statut, ids Stripe), **journalise un avertissement** et **envoie un courriel d'alerte à Matthieu** avec la référence du devis et les ids Stripe. **Aucun remboursement ni annulation automatique** : Matthieu traite à la main depuis le dashboard Stripe. Le webhook retrouve le devis par l'id de session stocké, avec repli sur `client_reference_id` / `metadata.quote_id` (déjà envoyés).

**URLs :** `success_url` inchangée (`/devis/confirmation/{id}?locale=`) ; `cancel_url` → retour à la page « Votre devis » (avec jeton et locale).

### 5.4 bis Page de confirmation publique

`GET /api/quotes/{id}` (utilisé par `/devis/confirmation/{id}`) n'exige aucun jeton et l'id figure dans les liens de paiement, y compris ceux invalidés. Il ne renvoie donc plus que des champs non personnels : `id`, `status` et l'**e-mail masqué** (ex. `j•••@gmail.com`) ; plus de nom ni de montants. La page de confirmation affiche l'e-mail masqué.

### 5.5 Courriels (Twig, HTML + texte, FR + EN)

| Courriel | Déclencheur | Contenu |
|---|---|---|
| Accusé de réception client (**existant, à réécrire**) | Envoi de la demande | Demande reçue, Matthieu l'étudie et répond par courriel ; récapitulatif forfait + montants *indicatifs* ; aucun paiement demandé |
| Notification admin (existant) | Envoi de la demande | Inchangé + lien direct vers la fiche admin du devis |
| Devis accepté (**nouveau**) | Acceptation / re-validation | Forfait, création, mensuel, acompte, message de Matthieu, lien vers la page « Votre devis » (signer puis payer), date d'expiration |
| Devis refusé (**nouveau**) | Refus | Remerciement, message facultatif de Matthieu, invitation à le recontacter |
| Devis signé — client (**nouveau**) | Signature | Merci, PDF signé **en pièce jointe**, rappel du montant à payer et lien vers la page de paiement |
| Devis signé — admin (**nouveau**, FR seulement) | Signature | Référence, client, montants, PDF signé **en pièce jointe**, lien vers la fiche admin |
| Alerte paiement inattendu (**nouveau**, admin, FR seulement) | Webhook, §5.4 | Référence du devis, statut avant paiement, ids Stripe (session, customer, subscription), rappel « à traiter à la main » |

Langue = `quote.locale`, comme le reçu actuel. Mentions légales de pied de courriel identiques aux courriels existants.

### 5.6 Écrans

**Formulaire public `/devis`, étape 4** : le bloc « Acompte 50 % à régler immédiatement » devient un récapitulatif des montants *indicatifs* du forfait choisi, avec une mention du type « montant final confirmé après étude de votre projet ». Bouton : « Envoyer ma demande ». Après envoi → `/devis/confirmation/{id}` (page existante), dont le texte « en attente » dit que la demande est reçue et qu'une réponse arrivera par courriel.

**Nouvelle page publique `/devis/paiement/:id`** (vue `QuotePaymentView`) — états :
- chargement ;
- lien invalide (id ou jeton faux — même message dans les deux cas) ;
- lien expiré (invite à contacter Matthieu) ;
- déjà payé (renvoie vers la confirmation) ;
- refusé ;
- **à signer** (`accepted`) : devis complet — forfait (nom, pages), création, mensuel, acompte + premier mois à payer après signature, engagement, message de Matthieu s'il y en a un, date d'expiration du lien — puis le bloc de signature (§5.8). Le bouton de paiement n'apparaît pas ;
- **signé, à payer** (`signed`) : récapitulatif, mention « signé le … », lien de téléchargement du PDF signé (protégé par le jeton), bouton « Payer l'acompte » → Stripe.

Page non indexée (`noindex`) et absente du sitemap.

**Admin — fiche devis** (`QuoteDetailView`) : en plus de l'existant, un panneau d'actions visible pour `pending`, `accepted` et `signed` :
- formulaire d'acceptation (§5.3) + bouton « Accepter » ;
- bouton « Refuser » avec message facultatif et confirmation ;
- pour `accepted` / `signed` : date d'acceptation, date d'expiration du lien, indication « expiré » le cas échéant, message envoyé ; le même formulaire sert à re-valider (avertissement si le devis est signé : la re-validation annule la signature) ;
- dès qu'une signature existe (y compris après paiement) : nom du signataire, date/heure, IP, et bouton **Télécharger le PDF signé** ; les PDF des versions antérieures invalidées restent téléchargeables.

**Admin — liste des devis** (`QuotesView`) : libellés et filtre pour `accepted` et `signed` ; indication visuelle quand le lien a expiré.

**Admin — dashboard** : `pendingQuotes` compte désormais les devis « à examiner » ; ajouter un compteur « acceptés / signés en attente de paiement » (sert directement le suivi de charge).

### 5.8 Signature électronique et PDF signé

**Ce que fait le client** (page « Votre devis », statut `accepted`, lien valide) :

1. Lit le devis ; un lien ouvre les CGV.
2. Coche « J'ai lu et j'accepte le devis et les conditions générales de vente » (FR/EN).
3. Tape son **nom complet** (pré-rempli avec le nom du devis, modifiable).
4. **Trace sa signature** au doigt ou à la souris dans une zone dédiée, avec un bouton « Effacer ». Fonctionne au tactile, mobile-first.
5. Clique « Signer le devis ». Les trois éléments (case, nom, signature tracée) sont obligatoires.

**Ce que fait le serveur** à la signature :

- Vérifie jeton, expiration et statut `accepted`.
- Enregistre la preuve : nom saisi, image de la signature (PNG, taille bornée), date/heure (fuseau `America/Toronto`), IP, user-agent, e-mail du devis, version des CGV acceptée, langue.
- Génère le **PDF signé** dans la langue du devis, contenant :
  - en-tête de marque + identité légale (nom, adresse de Brossard, NEQ, téléphone, courriel) ;
  - référence et date du devis, coordonnées du client ;
  - forfait (nom, pages), création, mensuel, acompte 50 %, premier mois, engagement 12 mois, solde à la livraison, mention « TPS/TVQ non applicable — petit fournisseur » ;
  - message de Matthieu s'il y en a un ; brief du projet ;
  - **texte intégral des CGV acceptées**, en annexe ;
  - **bloc de signature et de preuve** : image de la signature, nom saisi, « signé électroniquement le … à … », IP, navigateur, e-mail, et une **empreinte SHA-256 du contenu signé** (données du devis + texte des CGV).
- Archive le PDF (§5.9), stocke en base son chemin et l'empreinte SHA-256 **du fichier** (pour vérifier plus tard qu'il n'a pas été altéré).
- Passe le devis en `signed`, envoie les deux courriels « devis signé » (client + admin) avec le PDF en pièce jointe.
- Un échec d'envoi de courriel n'annule pas la signature (le PDF est archivé et téléchargeable).

**Texte des CGV côté serveur** : les CGV vivent aujourd'hui dans `assets/locales/{fr,en}.json`, que le serveur ne reçoit pas en production. Il faut une **source unique** des CGV lisible par le back (pour le PDF) et par le front (page `/cgv`), avec un **identifiant de version** (ex. date) qui change quand le texte change. La forme exacte est laissée au constructeur ; la contrainte est : le texte dans le PDF est exactement celui que la page `/cgv` affichait au moment de la signature.

### 5.9 Archivage des PDF

- Dossier **hors de `public/`**, configurable par variable d'environnement (défaut sous `var/`), ignoré par git.
- **Exclu du `rsync --delete` de `deploy.sh`** (et de la variante GitHub Actions si elle a sa propre liste).
- Nom de fichier non devinable ou dossier non servi par Apache ; accès **uniquement** via l'endpoint admin authentifié ou l'endpoint client protégé par le jeton.
- Un PDF n'est jamais écrasé : une re-signature crée un nouveau fichier.
- `docs/DEPLOY.md` mentionne ce dossier dans les éléments à **sauvegarder**.

### 5.10 Règle Twig étendue

Le PDF est rendu depuis un gabarit HTML. La règle « Twig réservé aux emails » de `CLAUDE.md` devient « Twig réservé aux documents rendus côté serveur : `templates/emails/` et `templates/pdf/` ». `CLAUDE.md` est mis à jour en conséquence. Le gabarit PDF a ses propres styles (les tokens CSS de la SPA ne s'y appliquent pas) ; il reprend la palette et les polices de la marque si dompdf le permet, sinon des polices de repli lisibles.

### 5.7 Textes du site à mettre en cohérence (FR + EN)

Les chaînes qui annoncent un paiement immédiat doivent dire que le paiement a lieu **après validation du devis** :
`metaDeposit` (« Acompte 50 % à la commande »), `ctaCardQuoteDelay` (« acompte 50 % réglé sur Stripe »), `faq5A`, `quote.depositLabel` / `depositDetail` / `noticeStripe` / `submit`, `confirm.titlePending` / `confirm.next`, et l'article des **CGV** (`p3`, « dû à la commande, prélevé … au moment de la signature »). Chercher aussi d'autres occurrences (« acompte », « Stripe », « immédiat ») dans les deux fichiers de locale.

Elles doivent aussi décrire la facturation **réelle** (décision A de Matthieu) : acompte 50 % + premier mois payés ensemble au moment du paiement en ligne, après validation du devis ; mensualités suivantes à la date anniversaire de ce paiement ; solde de la création à la livraison. Aujourd'hui `faq5A` (« démarre le mois suivant la mise en ligne ») et CGV `p3` (« prélevé le 1ᵉʳ de chaque mois ») disent autre chose et se contredisent : les deux sont réécrits.

Les modifications des CGV sont du texte contractuel : Matthieu relit ces formulations avant mise en production.

## 6. Laissé au constructeur

- Découpage exact des services (ex. un service de transitions/revue, un service de jeton) tant que les controllers restent fins et que Stripe reste dans `StripeService`.
- Forme exacte des routes API et des DTOs (admin : accepter, refuser ; public : lire le devis via jeton, créer la session de paiement), codes HTTP d'erreur, réutilisation du rate limiter existant sur les routes publiques.
- Protection CSRF des nouvelles routes : suivre le mécanisme existant (`X-CSRF-Token` envoyé par `assets/api/client.ts`).
- Noms de colonnes et migration Doctrine (au minimum : hash du jeton, expiration, date d'acceptation, message admin, données de signature, chemin + empreinte du PDF) ; changement de forfait = mise à jour de la relation `package` existante. Conserver l'historique des PDF invalidés (table dédiée ou autre) est laissé au constructeur, tant qu'ils restent téléchargeables depuis l'admin.
- Composant de signature : nouvel atom/molecule du design system (`Ui*`), tracé maison (pointer events) ou petite bibliothèque, au choix.
- Choix de la police et mise en page du PDF dans les limites de dompdf.
- `price_data` avec `product` (produit Stripe du forfait) ou `product_data` (nom lisible), selon ce qui est le plus simple et donne une facture claire.
- Mise à jour des fixtures (au moins un devis `pending` et un `accepted` avec jeton connu en environnement de test, pour l'E2E).
- Tests, selon les règles du projet (un fichier source = un fichier de test, mocks aux frontières) :
  - unitaires : transitions autorisées/refusées, génération/vérification/expiration du jeton, choix `Price` existant vs `price_data` pour le mensuel, présence de la ligne d'acompte ponctuelle dans la session, réutilisation/expiration de la session ouverte ;
  - intégration : `POST /api/quotes` ne crée plus de session Stripe ; routes admin protégées (auth-guard) et happy path accepter/refuser ; route publique avec jeton valide/invalide/expiré/déjà payé ; signature (champs manquants, mauvais statut, lien expiré, succès → PDF archivé + empreinte stockée + statut `signed`) ; paiement refusé tant que non signé ; re-validation d'un devis signé → signature invalidée, ancien PDF conservé ; téléchargement du PDF (admin authentifié, client avec jeton, refusé sinon) ; `GET /api/quotes/{id}` ne renvoie plus de données personnelles ; webhook sur devis non `signed` → enregistré + alerte, sans remboursement ;
  - E2E FR **et** EN : envoi d'une demande → page de confirmation « reçue » ; page « Votre devis » avec un devis accepté de fixture → signature (tracé simulé à la souris) → bouton de paiement visible.
- Mise à jour de la documentation : `CLAUDE.md` (périmètre « Devis structuré », section Stripe, règle Twig), `docs/STRIPE.md`, `docs/STATUS.md`, `docs/DEPLOY.md` (dossier d'archives à sauvegarder, exclusion rsync).

## 7. Choix faits par Claude (à vérifier par Matthieu)

- Signature = case à cocher + nom saisi + signature tracée, les trois obligatoires.
- Le PDF contient le texte intégral des CGV en annexe.
- Re-valider un devis signé (mais non payé) annule la signature : le client re-signe la nouvelle version ; l'ancien PDF reste archivé.
- Le lien de 30 jours couvre signature et paiement.
- Règle Twig étendue à `templates/pdf/` (proposée, non contestée).
- Lien valable 30 jours, re-validable depuis l'admin.
- Le statut `pending` garde sa valeur technique mais signifie désormais « à examiner » ; pas de statut « expiré » stocké — l'expiration se déduit de la date du lien.
- Pas de conservation séparée du forfait/des montants demandés à l'origine : le message de Matthieu documente l'écart.
- Ajout d'un compteur « acceptés / signés en attente de paiement » sur le dashboard.
- Le délai de réponse annoncé au client reste « 24 h ouvrées » (cohérent avec les textes actuels).
- Correction du bogue d'acompte : ligne ponctuelle dans la session Checkout au lieu de l'`InvoiceItem` ajouté par le webhook.
- Une seule session Stripe ouverte par devis (réutilisée, ou expirée puis recréée) ; expiration au refus et à la re-validation.
- Paiement inattendu : enregistré + alerte courriel, **jamais** de remboursement ni d'annulation automatique.
- `GET /api/quotes/{id}` réduit à `id`, `status` et e-mail masqué.
