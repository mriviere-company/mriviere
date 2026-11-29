# Devis par téléphone et désabonnement — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Permettre à Matthieu de créer depuis l'admin un devis « par téléphone » prérempli par l'outil de prospection, envoyé par un courriel « Suite à notre appel », avec un désabonnement LCAP respecté par tout le parcours devis.

**Architecture:** Le devis gagne une origine (`web` / `phone`). Un service `PhoneQuoteIssuer` crée et valide le devis dans une transaction puis l'envoie ; `MailerService::sendQuoteAccepted` choisit le gabarit selon l'origine. Une entité `EmailRecipient` (une ligne par adresse) porte à la fois le lien de désabonnement signé (HMAC dérivé d'`APP_SECRET`) et la date de désabonnement ; `UnsubscribeList` fournit les liens et bloque les envois. Côté SPA : page admin `/admin/quotes/new` (préremplissage par `#prefill=`) et page publique `/desabonnement/:id/:signature`.

**Tech Stack:** PHP 8.4, Symfony 8.2, Doctrine ORM 3 + migrations (MariaDB), Twig/Inky (courriels), Vue 3.5 + TypeScript + vue-i18n 10, PHPUnit 11 (dama), Vitest 2, Playwright.

**Spec:** `/home/edr/prospection/docs/superpowers/specs/2026-11-29-appels-et-devis-design.md` — §6 (site) et §7 (contrat) ; §1–§4 pour le contexte. Le reste concerne l'outil local, déjà livré.

## Global Constraints

- Règles de `CLAUDE.md` du dépôt : `declare(strict_types=1)`, SOLID (contrôleurs fins, un service = une responsabilité, DTO validés), **jamais de SQL direct hors migration Doctrine**, Twig seulement dans `templates/emails/` et `templates/pdf/`, CAD, aucun préfixe `/fr` `/en` sur les pages internes, tokens CSS `var(--…)` seulement, composants `Ui*`.
- Pages **publiques** : tout texte par `t()`, clés ajoutées dans `assets/locales/fr.json` **et** `en.json` (parité). Pages **admin** : en français, chaînes écrites dans le gabarit comme dans `QuotesView.vue` / `QuoteDetailView.vue` (l'admin n'utilise pas i18n).
- Aucun code ni document de l'outil de prospection dans ce dépôt (`deploy.sh` le synchroniserait) ; seule l'URL du spec est citée.
- Aucun renseignement personnel dans une URL envoyée au serveur ni dans les journaux : préremplissage par fragment `#`, lien de désabonnement sans courriel.
- Contrat de préremplissage (spec §7) : `/admin/quotes/new#prefill=<base64url sans « = » du JSON UTF-8>`, JSON `{"v": 1, "company", "name", "email", "phone", "locale"}` ; `v` entier 1, autres valeurs chaînes, seuls `v` et `company` toujours présents ; clés inconnues ignorées, champ appliqué seulement s'il est valide, `v` inconnu → formulaire vide.
- Bornes des champs, identiques au formulaire public et à l'acceptation : entreprise ≤ 128, nom 2–128, courriel valide ≤ 180, téléphone 6–32, description 10–5 000, message ≤ 2 000, montants > 0 et ≤ `AcceptQuoteRequest::MAX_CENTS` (999 999,99 $).
- Courriels : libellé du lien « Ne plus recevoir de courriels » (FR) / « Stop receiving these emails » (EN) dans le pied de page des courriels qui présentent un devis (devis web validé **et** devis par téléphone). Le devis signé avec PDF reste envoyé à une adresse désabonnée (transactionnel).
- Désabonnement : confirmation par `POST` seulement (jamais sur `GET`), lien valide tant que la ligne `EmailRecipient` existe (survit à `app:quotes:delete`), adresse normalisée `trim` + minuscules.
- Tests : `php bin/phpunit` (base de départ : 214 tests verts), `npm test` (53 verts), `npm run type-check`, `npm run build`, `npx playwright test` pour la tâche qui ajoute un e2e.

## Review Focus

1. Re-validation (« Accepter » à nouveau) d'un devis par téléphone : le client reçoit encore le gabarit « Suite à notre appel », jamais « j'ai étudié votre demande » (test Task 3).
2. Adresse écrite avec une autre casse ou des espaces (`Marie@Exemple.ca ` vs `marie@exemple.ca`) : même ligne `EmailRecipient`, même blocage (tests Task 2 et Task 4).
3. Lien de désabonnement falsifié, tronqué, identifiant inconnu ou non-UUID : 404 `link_invalid`, rien n'est écrit ; deuxième confirmation : idempotente, Matthieu n'est averti qu'une fois (tests Task 5).
4. Fragment de préremplissage invalide (pas du base64, JSON cassé, `v` = 2, courriel invalide, nom de 200 caractères) : aucun plantage, le formulaire reste vide ou le champ fautif est ignoré (tests Task 7).
5. Matthieu non connecté qui ouvre le lien : le fragment ne finit pas dans `?redirect=`, et le formulaire est prérempli après connexion (tests Task 7).

---

### Task 1: Origine du devis

**Files:**
- Create: `src/Config/QuoteOrigin.php`, `migrations/Version20261130000000.php`
- Modify: `src/Entity/Quote.php`, `src/Controller/Admin/QuoteAdminController.php` (`detail()` et `list()`)
- Test: `tests/Unit/Entity/QuoteTest.php` (existant s'il y en a un, sinon à créer), `tests/Integration/Admin/QuoteAdminControllerTest.php`

**Interfaces:**
- Produces: `enum QuoteOrigin: string { case Web = 'web'; case Phone = 'phone'; }` ; `Quote::getOrigin(): QuoteOrigin`, `Quote::setOrigin(QuoteOrigin $o): self` (défaut `Web`) ; colonne `quotes.origin VARCHAR(16) NOT NULL DEFAULT 'web'` ; `detail()` et chaque élément de `list()` exposent `'origin' => 'web'|'phone'`.

- [ ] **Step 1: Write the failing tests**
  - `QuoteTest::testOriginDefaultsToWebAndCanBePhone` : `new Quote(...)` → `getOrigin() === QuoteOrigin::Web` ; après `setOrigin(QuoteOrigin::Phone)` → `Phone`.
  - `QuoteAdminControllerTest::testDetailAndListExposeOrigin` : un devis `makeQuote()` mis en `Phone` et persisté → `GET /api/admin/quotes/{id}` renvoie `origin = phone` ; `GET /api/admin/quotes` contient un élément avec `origin = phone`.
- [ ] **Step 2: Run** `php bin/phpunit --filter 'Origin'` — Expected: FAIL (`QuoteOrigin` introuvable).
- [ ] **Step 3: Implement** l'enum, la propriété `#[ORM\Column(type: 'string', length: 16, enumType: QuoteOrigin::class, options: ['default' => 'web'])]`, la migration (`ALTER TABLE quotes ADD origin VARCHAR(16) DEFAULT 'web' NOT NULL`, `down` qui la retire, description en anglais comme les autres) et les deux clés JSON.
- [ ] **Step 4: Run** `php bin/phpunit` — Expected: tout passe (214 + 2).
- [ ] **Step 5: Commit** `feat(quote): web or phone origin`

---

### Task 2: Destinataires, lien signé et liste de désabonnement

**Files:**
- Create: `src/Entity/EmailRecipient.php`, `src/Repository/EmailRecipientRepository.php`, `migrations/Version20261130000100.php`, `src/Service/Unsubscribe/UnsubscribeLinks.php`, `src/Service/Unsubscribe/UnsubscribeList.php`, `src/Util/EmailMask.php`
- Modify: `config/services.yaml` (argument `$secret`), `CLAUDE.md` (modèle de données : `EmailRecipient`, `Quote.origin`)
- Test: `tests/Unit/Service/Unsubscribe/UnsubscribeLinksTest.php`, `tests/Unit/Util/EmailMaskTest.php`, `tests/Integration/Repository/UnsubscribeListTest.php`

**Interfaces:**
- Consumes: `Quote::getClientEmail()`, `getLocale()`, `getCreatedAt()`, `getOrigin()` (Task 1).
- Produces:
  - `EmailRecipient` (table `email_recipients`) : `id` UUID v7, `email` VARCHAR(180) **unique** (normalisé), `createdAt`, `unsubscribedAt` nullable ; `__construct(string $email)` normalise ; `getId(): Uuid`, `getEmail(): string`, `getUnsubscribedAt(): ?\DateTimeImmutable`, `isUnsubscribed(): bool`, `unsubscribe(\DateTimeImmutable $now): bool` (vrai seulement la première fois) ; `static normalize(string $email): string` (`mb_strtolower(trim())`).
  - `EmailRecipientRepository::findByEmail(string $email): ?EmailRecipient` (normalise) ; `findById(Uuid $id): ?EmailRecipient` ; `unsubscribedAmong(list<string> $emails): array<string, \DateTimeImmutable>` (clé = adresse normalisée).
  - `UnsubscribeLinks::__construct(string $secret, string $publicBaseUrl)` ; `sign(string $recipientId): string` (32 caractères hex = `substr(hash_hmac('sha256', $recipientId, hash_hmac('sha256', 'unsubscribe-link', $secret)), 0, 32)`) ; `verify(string $recipientId, string $signature): bool` (`hash_equals`) ; `url(EmailRecipient $r, string $locale): string` = `{base}/desabonnement/{id}/{signature}?locale={fr|en}`.
  - `UnsubscribeList::__construct(EntityManagerInterface, EmailRecipientRepository, UnsubscribeLinks)` ; `linkFor(Quote $quote): string` (trouve ou crée la ligne de l'adresse, `flush`, renvoie l'URL dans la langue du devis) ; `blockedSince(Quote $quote): ?\DateTimeImmutable` (date de désabonnement si elle bloque ce devis : adresse désabonnée **et** pas « devis web créé après le désabonnement ») ; `unsubscribedAt(string $email): ?\DateTimeImmutable`.
  - `EmailMask::mask(string $email): string` → `j***@exemple.ca` (premier caractère + `***` + `@domaine` ; adresse sans `@` → `***`).
  - `config/services.yaml` : `App\Service\Unsubscribe\UnsubscribeLinks: arguments: { $secret: '%kernel.secret%' }` (`$publicBaseUrl` vient du `bind` existant).

- [ ] **Step 1: Write the failing tests**
  - `UnsubscribeLinksTest` : `testSignatureIsStableAnd32Hex` ; `testVerifyRejectsTamperedOrTruncated` (un caractère changé, 31 caractères, chaîne vide, autre id → `false`) ; `testDifferentSecretGivesDifferentSignature` ; `testUrlHasNoEmailAndCarriesLocale` (URL = `https://exemple.test/desabonnement/{id}/{sig}?locale=en`, ne contient pas `@`).
  - `EmailMaskTest` : `marie@exemple.ca` → `m***@exemple.ca` ; `a@b.ca` → `a***@b.ca` ; `pas-un-courriel` → `***`.
  - `UnsubscribeListTest` (KernelTestCase, dama) : `testLinkForReusesOneRowPerAddressWhateverTheCase` (deux devis `Marie@Exemple.ca ` et `marie@exemple.ca` → une seule ligne, même URL hors `locale`) ; `testBlockedSinceForPhoneAndOldWebQuotes` (adresse désabonnée hier : devis `phone` → date ; devis `web` créé avant → date ; devis `web` créé après → `null`) ; `testUnsubscribeOnlyCountsOnce` (`unsubscribe()` vrai puis faux, date inchangée).
- [ ] **Step 2: Run** `php bin/phpunit --filter 'Unsubscribe|EmailMask'` — Expected: FAIL (classes introuvables).
- [ ] **Step 3: Implement** entité, dépôt, migration (`CREATE TABLE email_recipients (id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)', email VARCHAR(180) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', unsubscribed_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX uniq_email_recipients_email (email), PRIMARY KEY(id))` — générer avec `doctrine:migrations:diff` puis renommer/relire), services, `EmailMask`, câblage, et la ligne `CLAUDE.md`.
- [ ] **Step 4: Run** `php bin/phpunit` — Expected: tout passe.
- [ ] **Step 5: Commit** `feat(unsubscribe): one row per address, signed link and block rule`

---

### Task 3: Courriels — « Suite à notre appel », lien de désabonnement, alerte admin

**Files:**
- Create: `templates/emails/quote_phone.html.twig`, `quote_phone.txt.twig`, `quote_phone_en.html.twig`, `quote_phone_en.txt.twig`, `unsubscribe_admin.html.twig`, `unsubscribe_admin.txt.twig`
- Modify: `templates/emails/_layout.html.twig` (variable `unsubscribe_url`), `quote_accepted*.twig` (4 fichiers), `src/Service/MailerService.php`, `src/Service/Quote/QuoteReviewService.php`, `src/Command/MailPreviewCommand.php`
- Test: `tests/Unit/Service/MailerServiceTest.php`, `tests/Integration/Admin/QuoteAdminControllerTest.php`, `tests/Integration/Command/MailPreviewCommandTest.php`

**Interfaces:**
- Consumes: `QuoteOrigin` (Task 1), `UnsubscribeList::linkFor` (Task 2).
- Produces:
  - `MailerService::sendQuoteAccepted(Quote $quote, string $paymentUrl, string $unsubscribeUrl): void` — gabarit `quote_phone{_en}` si `origin = phone`, sinon `quote_accepted{_en}` ; sujets téléphone : « Votre devis — rivierematthieu.com » / « Your quote — rivierematthieu.com » (web inchangé) ; contexte + `unsubscribeUrl`.
  - `MailerService::sendUnsubscribeNotification(string $email, \DateTimeImmutable $at): void` — à l'admin, sujet `Désabonnement — {email}`.
  - Layout : `{% set unsubscribe_url = unsubscribe_url|default(null) %}` ; si défini, ligne de pied `<a href="{{ unsubscribe_url }}">Ne plus recevoir de courriels</a>` (EN : « Stop receiving these emails »). Les gabarits enfants qui présentent un devis font `{% set unsubscribe_url = unsubscribeUrl %}` ; les `.txt` ajoutent `Ne plus recevoir de courriels : {{ unsubscribeUrl }}` (EN : `Stop receiving these emails: …`).
  - `QuoteReviewService::accept()` appelle `UnsubscribeList::linkFor($quote)` avant l'envoi (dans le `try` existant : un échec reste journalisé et renvoie `false`).
  - `app:mail:preview` gagne le type `phone` (devis fictif en `origin = phone`) ; les aperçus passent une URL de désabonnement fictive `{base}/desabonnement/apercu/0?locale=…` et ne persistent rien.

Texte du courriel par téléphone (FR, relu par Matthieu avant mise en production) — titre « Votre devis », préheader « Suite à notre appel, voici le devis dont nous avons parlé. », contenu : « Bonjour {{ quote.clientName }}, » / « Suite à notre conversation téléphonique, voici le devis dont nous avons parlé : » + le même encadré de montants que `quote_accepted` (forfait, création, abonnement, acompte 50 %) + message de Matthieu + « Pour poursuivre : ouvrez la page « Votre devis », signez-le électroniquement, puis réglez l'acompte et le premier mois d'abonnement. » + bouton « Voir mon devis, le signer puis payer » + validité + « Au plaisir de travailler avec vous, Matthieu Rivière ». EN : « Hello {{ quote.clientName }}, » / « Following our phone call, here is the quote we discussed: » … bouton « View, sign and pay my quote » … « Looking forward to working with you, Matthieu Rivière ». `tax_note = true` comme `quote_accepted`.

Courriel admin : « {email} s'est désabonné(e) le {date Y-m-d H:i}. Le site n'enverra plus de courriel de devis à cette adresse. Pense à cliquer « Ne plus appeler » sur sa fiche dans l'outil de prospection. »

- [ ] **Step 1: Write the failing tests**
  - `MailerServiceTest::testPhoneQuoteUsesTheCallTemplateAndUnsubscribeLink` (FR et EN) : sujet attendu, le HTML contient « Suite à notre conversation téléphonique » (EN « Following our phone call ») et l'URL de désabonnement, et **pas** « j’ai étudié votre demande ».
  - `MailerServiceTest::testWebAcceptedQuoteAlsoCarriesTheUnsubscribeLink` : texte et HTML contiennent l'URL.
  - `MailerServiceTest::testUnsubscribeNotificationGoesToAdmin`.
  - `QuoteAdminControllerTest::testRevalidatingAPhoneQuoteResendsTheCallTemplate` : devis `phone` déjà `accepted`, `POST …/accept` → l'unique courriel contient « Suite à notre conversation téléphonique ».
  - `MailPreviewCommandTest::testPhonePreviewIsSentWithoutPersisting` : `type=phone` → 1 courriel, sujet « Votre devis — rivierematthieu.com », aucun devis ni `EmailRecipient` créé.
- [ ] **Step 2: Run** `php bin/phpunit --filter 'Mailer|MailPreview|Revalidating'` — Expected: FAIL (signature de `sendQuoteAccepted`, gabarits absents).
- [ ] **Step 3: Implement** gabarits, layout, `MailerService`, appel dans `QuoteReviewService`, type `phone` de l'aperçu ; adapter les appels existants à la nouvelle signature.
- [ ] **Step 4: Run** `php bin/phpunit` — Expected: tout passe.
- [ ] **Step 5: Commit** `feat(mail): phone-quote email, unsubscribe link in quote emails, admin alert`

---

### Task 4: API admin — créer un devis par téléphone, bloquer les adresses désabonnées

**Files:**
- Create: `src/Dto/CreatePhoneQuoteRequest.php`, `src/Service/Quote/PhoneQuoteIssuer.php`
- Modify: `src/Controller/Admin/QuoteAdminController.php`
- Test: `tests/Integration/Admin/QuoteAdminControllerTest.php`

**Interfaces:**
- Consumes: `QuoteOrigin`, `UnsubscribeList::blockedSince` / `linkFor` / `unsubscribedAt`, `EmailRecipientRepository::unsubscribedAmong`, `MailerService::sendQuoteAccepted`, `PaymentLinkTokens::issue()/url()/now()`.
- Produces:
  - `CreatePhoneQuoteRequest` (même style que `AcceptQuoteRequest`, propriétés publiques promues) : `package` (slug, requis), `clientCompany`, `clientName`, `clientEmail`, `clientPhone`, `locale` (`Choice(['fr','en'])`), `projectDescription`, `totalOneShot`, `totalMonthly`, `message` — bornes des Global Constraints.
  - `PhoneQuoteIssuer::issue(CreatePhoneQuoteRequest $dto, Package $package): array{quote: Quote, mailSent: bool}` — transaction : `new Quote(...)`, `setClientCompany`, `setLocale`, `setOrigin(Phone)`, `persist`, `accept($package, $dto->totalOneShot, $dto->totalMonthly, message nettoyé, jeton émis, expiration, maintenant)` ; puis `linkFor` + envoi dans un `try` qui journalise l'échec (`Phone quote email failed.`) et renvoie `mailSent = false`.
  - `POST /api/admin/quotes` (`name: 'create'`) : 400 champs invalides (forme `{error, fields}` existante) ; 400 forfait inactif ; **409** `{"error": "Cette adresse s'est désabonnée le AAAA-MM-JJ : aucun devis ne peut lui être envoyé par courriel."}` si `unsubscribedAt(email)` n'est pas nul ; sinon **201** `[...detail($q), 'mailSent' => bool]`.
  - `POST …/{id}/accept` : même 409 quand `blockedSince($q)` n'est pas nul (rien n'est modifié).
  - `detail()` gagne `'clientUnsubscribedAt' => ATOM|null` ; chaque élément de `list()` gagne `'clientUnsubscribed' => bool` (une seule requête `unsubscribedAmong` pour la page).

- [ ] **Step 1: Write the failing tests**
  - `testCreatePhoneQuoteIssuesAcceptedQuoteAndEmail` : `POST /api/admin/quotes` complet → 201, `status = accepted`, `origin = phone`, `clientCompany`, `mailSent = true`, `paymentLinkExpiresAt` non nul, `assertEmailCount(1)`, courriel adressé au client avec « Suite à notre conversation téléphonique ».
  - `testCreatePhoneQuoteValidatesFields` : courriel invalide, description de 5 caractères, montant 0, `locale = es` → 400 avec les clés correspondantes dans `fields`, aucun devis créé.
  - `testCreatePhoneQuoteRefusesUnsubscribedAddressWhateverTheCase` : `EmailRecipient('marie@exemple.ca')` désabonné, création avec `Marie@Exemple.ca ` → 409, message contenant « désabonnée », aucun devis créé, aucun courriel.
  - `testAcceptRefusesOldWebQuoteOfUnsubscribedAddress` et `testAcceptAllowsWebQuoteRequestedAfterUnsubscribing`.
  - `testDetailAndListShowUnsubscribed`.
- [ ] **Step 2: Run** `php bin/phpunit --filter QuoteAdminControllerTest` — Expected: FAIL (route absente, champs absents).
- [ ] **Step 3: Implement** DTO, service, action `create`, garde dans `accept`, champs JSON.
- [ ] **Step 4: Run** `php bin/phpunit` — Expected: tout passe.
- [ ] **Step 5: Commit** `feat(admin): create a phone quote, refuse unsubscribed addresses`

---

### Task 5: API publique de désabonnement

**Files:**
- Create: `src/Controller/Api/UnsubscribeController.php`
- Test: `tests/Integration/Api/UnsubscribeControllerTest.php`

**Interfaces:**
- Consumes: `EmailRecipientRepository::findById`, `UnsubscribeLinks::verify`, `EmailRecipient::unsubscribe`, `EmailMask::mask`, `MailerService::sendUnsubscribeNotification`.
- Produces:
  - `GET /api/unsubscribe/{id}/{signature}` → 200 `{"maskedEmail": "m***@exemple.ca", "unsubscribed": bool}` ;
  - `POST /api/unsubscribe/{id}/{signature}` → 200 `{"maskedEmail": …, "unsubscribed": true}` ; la première fois seulement : `flush` puis alerte admin (échec d'envoi journalisé, la réponse reste 200) ;
  - identifiant non-UUID, inconnu, ou signature invalide → **404** `{"error": "link_invalid"}`, rien n'est écrit.

- [ ] **Step 1: Write the failing tests**
  - `testGetShowsMaskedAddressWithoutEmailInResponse` (la réponse ne contient pas l'adresse en clair).
  - `testPostUnsubscribesOnceAndAlertsAdminOnce` : deux `POST` → 200 puis 200, `unsubscribedAt` posé une fois, `assertEmailCount(1)` au total, sujet `Désabonnement — marie@exemple.ca`.
  - `testInvalidLinksAre404AndWriteNothing` (paramétré) : signature modifiée, tronquée, id UUID inconnu, id `pas-un-uuid` — en GET et en POST ; aucune ligne modifiée, aucun courriel.
  - `testGetDoesNotUnsubscribe` : après un `GET`, `isUnsubscribed()` reste faux.
- [ ] **Step 2: Run** `php bin/phpunit --filter UnsubscribeControllerTest` — Expected: FAIL (404 Symfony sur une route inexistante, assertions de corps en échec).
- [ ] **Step 3: Implement** le contrôleur (fin : lecture, vérification, service ; même style JSON que `QuoteController`).
- [ ] **Step 4: Run** `php bin/phpunit` — Expected: tout passe.
- [ ] **Step 5: Commit** `feat(unsubscribe): public endpoints with signed links`

---

### Task 6: Page publique « Ne plus recevoir de courriels »

**Files:**
- Create: `assets/views/UnsubscribeView.vue`, `assets/api/unsubscribe.ts`, `assets/views/__tests__/UnsubscribeView.test.ts`, `tests/e2e/unsubscribe.spec.ts`
- Modify: `assets/router/index.ts` (route publique), `assets/locales/fr.json`, `assets/locales/en.json`, `assets/types/index.ts`
- Test: Vitest + Playwright ci-dessus

**Interfaces:**
- Consumes: endpoints de Task 5.
- Produces:
  - route `{ path: '/desabonnement/:id/:signature', name: 'unsubscribe', component: () => import('@/views/UnsubscribeView.vue'), meta: { titleKey: 'unsubscribe.title' } }` dans `publicRoutes` ; pas d'entrée sitemap ni de lien de menu ;
  - `assets/api/unsubscribe.ts` : `fetchUnsubscribe(id: string, signature: string): Promise<ApiResult<UnsubscribeState>>`, `confirmUnsubscribe(id: string, signature: string): Promise<ApiResult<UnsubscribeState>>` ; type `UnsubscribeState = { maskedEmail: string; unsubscribed: boolean }` ;
  - langue : `?locale=fr|en` du lien appliqué avec `setLocale()` à l'ouverture (même idée que la page de paiement) ;
  - états : chargement, formulaire (adresse masquée + bouton Confirmer), déjà désabonné / confirmé (message de fin), lien invalide (404) ; erreur réseau → message générique.
- Clés i18n `unsubscribe.*` (FR / EN) : `title` « Ne plus recevoir de courriels » / « Stop receiving emails » ; `lead` « Adresse concernée : {email} » / « Address: {email} » ; `confirm` « Confirmer » / « Confirm » ; `done` « C'est fait : je ne vous enverrai plus de courriel de devis à cette adresse. » / « Done: I will not send quote emails to this address anymore. » ; `invalid` « Ce lien n'est pas valide. » / « This link is not valid. » ; `error` « Une erreur est survenue, réessayez plus tard. » / « Something went wrong, please try again later. ».

- [ ] **Step 1: Write the failing tests**
  - Vitest (API mockée comme dans les tests de vues existants) : `affiche l'adresse masquée puis le message de fin après Confirmer` (vérifie qu'aucun appel `confirm` n'a lieu avant le clic) ; `affiche « déjà fait » quand unsubscribed est vrai au chargement` ; `affiche « lien invalide » sur 404` ; `applique la langue anglaise avec ?locale=en`.
  - Playwright `unsubscribe.spec.ts` : `/desabonnement/00000000-0000-7000-8000-000000000000/0000?locale=fr` → `h1` « Ne plus recevoir de courriels » et le message « Ce lien n'est pas valide. » ; même URL avec `locale=en` → textes anglais.
- [ ] **Step 2: Run** `npm test -- UnsubscribeView` — Expected: FAIL (vue introuvable).
- [ ] **Step 3: Implement** vue (composants `Ui*`, SCSS mobile first, tokens), module API, route, types, clés FR/EN en parité.
- [ ] **Step 4: Run** `npm test`, `npm run type-check`, `npm run build`, puis `npx playwright test unsubscribe` (serveur prod comme indiqué dans `CLAUDE.md`) — Expected: tout passe.
- [ ] **Step 5: Commit** `feat(unsubscribe): public confirmation page (FR/EN)`

---

### Task 7: Page admin « Nouveau devis » préremplie

**Files:**
- Create: `assets/views/admin/QuoteCreateView.vue`, `assets/utils/quotePrefill.ts`, `assets/utils/__tests__/quotePrefill.test.ts`, `assets/views/admin/__tests__/QuoteCreateView.test.ts`
- Modify: `assets/router/index.ts` (route admin + garde), `assets/views/admin/QuotesView.vue` (bouton, colonne/étiquette « Téléphone », étiquette « Désabonné »), `assets/views/admin/QuoteDetailView.vue` (origine, « Désabonné », message 409 de l'acceptation), `assets/types/index.ts`
- Test: Vitest ci-dessus (+ test de la garde dans un fichier existant de tests du routeur s'il y en a un, sinon dans `quotePrefill.test.ts`)

**Interfaces:**
- Consumes: `POST /api/admin/quotes` (Task 4), `usePackagesStore` (forfaits actifs avec `oneShotPrice` / `monthlyPrice`), `apiClient` / `call`, `centsToDollarsInput` / `dollarsToCents`.
- Produces:
  - `quotePrefill.ts` : `type QuotePrefill = { company?: string; name?: string; email?: string; phone?: string; locale?: 'fr' | 'en' }` ; `parsePrefill(hash: string): QuotePrefill` (vide si absent ou invalide ; base64url avec remplissage rétabli, `TextDecoder` UTF-8, `JSON.parse`, `v === 1`, chaque champ gardé seulement s'il respecte les bornes des Global Constraints) ; `PREFILL_STORAGE_KEY = 'mriviere.admin.prefill'` ; `takePendingPrefill(location: Location, storage: Storage): string` (renvoie `location.hash` s'il commence par `#prefill=`, sinon la valeur stockée ; vide la valeur stockée dans les deux cas).
  - route enfant admin `{ path: 'quotes/new', name: 'admin-quote-new', component: () => import('@/views/admin/QuoteCreateView.vue') }` **avant** `quotes/:id`.
  - garde : pour une route `requiresAuth` sans utilisateur, si `to.hash` commence par `#prefill=` il est mis dans `sessionStorage[PREFILL_STORAGE_KEY]`, et `redirect` reçoit `to.fullPath` **sans** le fragment.
  - `QuoteCreateView` : champs entreprise, nom du contact, courriel, téléphone, langue (Français / English), forfait (actifs), création et mensuel (remis aux prix du forfait à chaque changement de forfait, modifiables), description du projet (avec l'indication « visible par le client »), message au client ; au montage : `parsePrefill(takePendingPrefill(...))` appliqué puis `history.replaceState(null, '', location.pathname + location.search)` ; « Envoyer » → `POST /admin/quotes` ; 201 → navigation vers `admin-quote` du nouveau devis (avec mention « courriel non envoyé » si `mailSent` est faux) ; 400 → erreurs par champ ; 409 → message du serveur.

- [ ] **Step 1: Write the failing tests**
  - `quotePrefill.test.ts` : `décode un fragment UTF-8 avec accents, apostrophes et emoji` (fragment produit comme l'outil local : `btoa` d'UTF-8, `+`→`-`, `/`→`_`, `=` retirés) ; `ignore v ≠ 1, JSON cassé, non-base64` (→ `{}`) ; `écarte un courriel invalide et un nom de 200 caractères mais garde les autres champs` ; `ignore les clés inconnues` ; `takePendingPrefill préfère le fragment, sinon la valeur stockée, et vide le stockage`.
  - test de la garde : utilisateur non connecté, navigation vers `/admin/quotes/new#prefill=abc` → redirection `admin-login` avec `redirect = '/admin/quotes/new'` (sans `#`) et `sessionStorage[PREFILL_STORAGE_KEY] = '#prefill=abc'`.
  - `QuoteCreateView.test.ts` : `préremplit depuis le fragment puis l'efface de l'adresse` (espion sur `history.replaceState`) ; `remet les montants aux prix du forfait choisi` ; `affiche le message du serveur sur 409` ; `envoie les montants en cents`.
- [ ] **Step 2: Run** `npm test -- quotePrefill QuoteCreateView` — Expected: FAIL (modules introuvables).
- [ ] **Step 3: Implement** utilitaire, vue, route, garde, bouton « Nouveau devis » dans `QuotesView`, étiquettes « Téléphone » et « Désabonné » dans la liste et le détail, message 409 dans l'acceptation.
- [ ] **Step 4: Run** `npm test`, `npm run type-check`, `npm run build`, `php bin/phpunit` — Expected: tout passe.
- [ ] **Step 5: Commit** `feat(admin): new phone quote page prefilled from the prospecting tool`
